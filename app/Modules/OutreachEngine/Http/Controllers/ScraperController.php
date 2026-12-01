<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use App\Modules\OutreachEngine\Services\AiContactSearchService;
use App\Modules\OutreachEngine\Services\BatchProgressService;
use App\Modules\OutreachEngine\Services\GeoGridService;
use App\Modules\OutreachEngine\Services\GridScrapeService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Support\OutreachException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Region sweeps: lay a grid over a province, then work the cells.
 *
 * Cron (outreach:scrape-grids) is the real engine. runBatch() exists so the screen
 * still advances on a machine where the cron entry has not been installed yet - it
 * works a few cells inline, inside a wall-clock budget, and hands back exactly the
 * payload progress() would.
 */
class ScraperController extends Controller
{
    /** Cells one inline runBatch() call may work. Cron does the rest. */
    const MAX_INLINE_GRIDS = 3;

    /**
     * Wall-clock ceiling for runBatch(), in seconds. A cell can spend ~2s per page
     * token plus network time, so three of them must never be allowed to run the
     * request into a gateway timeout with nothing to show for it.
     */
    const INLINE_BUDGET_SECONDS = 45;

    /** Upper bound the start form accepts. Google Places refuses a radius over 50 km. */
    const MAX_RADIUS_KM = 50.0;

    /**
     * The cell sizes the start form offers, smallest first.
     *
     * A fixed list rather than a free number box: the useful range is decided by
     * Google's 60-result ceiling and its 50 km radius limit, not by taste, and a
     * typed 7.3 km would only produce an odd grid nobody can reason about later.
     * Validation checks against this same list, so the form and the rule cannot
     * drift apart.
     *
     * @var array<int, float>
     */
    const RADIUS_OPTIONS = [5.0, 10.0, 20.0, 30.0, 50.0];

    /**
     * Optional ceilings on how many businesses one sweep may collect.
     *
     * 0 means no limit. The small values exist so the whole pipeline - scrape,
     * find emails, verify, campaign - can be run end to end in a couple of
     * minutes without waiting on a province or paying to enrich all of it.
     *
     * @var array<int, int>
     */
    const MAX_LEAD_OPTIONS = [0, 5, 10, 25, 50, 100, 250, 500, 1000];

    /**
     * One line of plain guidance per option, shown under the dropdown.
     *
     * @var array<string, string>
     */
    const RADIUS_HINTS = [
        '5' => 'Finest grid. Many more calls for the same businesses - only worth it for a dense keyword in a city.',
        '10' => 'Balanced. Roughly three times the calls of a 30 km sweep.',
        '20' => 'Fewer calls. A good middle for mixed keywords.',
        '30' => 'Recommended. Best for niche keywords (resort, dental clinic) that never fill a cell.',
        '50' => 'Widest Google allows. Cheapest per sweep; every populated cell will split.',
    ];

    /**
     * Cell size used when a settings row carries no usable default.
     *
     * Starting wide is close to a free bet, because the split is adaptive. A
     * 30 km cell that comes back under Google's 60-result ceiling is one call
     * and the province is done; a cell that fills up splits into four and the
     * 60 places it already returned are kept, not thrown away. So the coarse
     * start only ever costs something where there is genuine density, and that
     * is exactly where the extra calls are worth paying for.
     *
     * For a niche keyword the saving is the whole bill: "resort" across La Union
     * is 4 cells at 30 km against 24 at 10 km, and neither one saturates.
     *
     * The catch is that the subdivision floor is measured in halvings from the
     * starting radius, not in kilometres - so a wider start needs a lower
     * minGridRadiusKm to reach the same fineness. At 0.25 km min and depth 7 a
     * 30 km sweep bottoms out at 0.469 km, finer than the 0.625 km a 10 km
     * sweep managed, so dense city blocks are refined further than before
     * rather than less.
     */
    const DEFAULT_RADIUS_KM = 30.0;

    /**
     * Display the scraper screen.
     *
     * @return \Illuminate\View\View
     */
    public function index()
    {
        $userId = (int) Auth::id();
        $settings = (new SettingsResolver())->forUser($userId);
        $recentBatches = $this->recentBatches($userId);

        // The latest batch's progress goes into the page itself, so its state and the
        // Pause / Continue buttons are there even if the live checks cannot get through.
        $initialProgress = null;
        if (!empty($recentBatches)) {
            try {
                $payload = $this->progressPayload($userId, (string) $recentBatches[0]['batchId']);
                $initialProgress = $payload['counts']['total'] > 0 ? $payload : null;
            } catch (\Throwable $e) {
                Log::warning('[OutreachEngine] Scraper page could not pre-load progress: ' . $e->getMessage());
            }
        }

        return view('outreach::scraper', [
            'settings' => $settings,
            'regions' => (new GeoGridService())->regionLabels(),
            'recentBatches' => $recentBatches,
            'initialProgress' => $initialProgress,
            'hasPlacesKey' => $settings->hasPlacesKey(),
            'defaultRadiusKm' => (float) $settings->defaultGridRadiusKm,
            'minRadiusKm' => (float) $settings->minGridRadiusKm,
            'maxRadiusKm' => self::MAX_RADIUS_KM,
            'radiusOptions' => self::RADIUS_OPTIONS,
            'maxLeadOptions' => self::MAX_LEAD_OPTIONS,
            'radiusHints' => self::RADIUS_HINTS,
        ]);
    }

    /**
     * Tile a region into pending grid cells.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function start(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'businessType' => 'required|string|max:190',
                'regionLabel' => 'required|string|max:190',
                'radiusKm' => 'nullable|numeric|in:' . implode(',', self::RADIUS_OPTIONS),
                'maxLeads' => 'nullable|integer|in:' . implode(',', self::MAX_LEAD_OPTIONS),
            ], [
                'businessType.required' => 'Tell us what kind of business to look for.',
                'regionLabel.required' => 'Choose a region to search.',
                'radiusKm.in' => 'Choose one of the offered grid sizes.',
                'maxLeads.in' => 'Choose one of the offered lead limits.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            $userId = (int) Auth::id();

            try {
                $settings = (new SettingsResolver())->requireForUser($userId);
            } catch (OutreachException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            // Fail here rather than let every queued cell fail one by one later.
            if (!$settings->hasPlacesKey()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Add your Google Places API key under Lead Finder > Settings before starting a search.',
                ], 422);
            }

            $businessType = trim((string) $request->input('businessType'));
            $regionLabel = trim((string) $request->input('regionLabel'));
            // Whatever size is chosen, the sweep still covers the entire province
            // and saturated cells still subdivide down to minGridRadiusKm - the
            // choice sets where the grid STARTS, not how fine it can get.
            $radiusKm = $request->filled('radiusKm')
                ? (float) $request->input('radiusKm')
                : (float) $settings->defaultGridRadiusKm;

            if (!in_array($radiusKm, self::RADIUS_OPTIONS, true)) {
                $radiusKm = self::DEFAULT_RADIUS_KM;
            }

            try {
                // 0 (or absent) means uncapped; the service takes null for that.
                $maxLeads = (int) $request->input('maxLeads', 0);
                $maxLeads = in_array($maxLeads, self::MAX_LEAD_OPTIONS, true) && $maxLeads > 0 ? $maxLeads : null;

                $batchId = (new GridScrapeService($settings))
                    ->queueRegion($userId, $businessType, $regionLabel, $radiusKm, $maxLeads);
            } catch (OutreachException $e) {
                // Unknown region, radius that tiles to nothing - all user-fixable.
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            $progress = $this->progressPayload($userId, $batchId);

            return response()->json([
                'success' => true,
                'message' => 'Queued ' . $progress['counts']['total'] . ' search cells for ' . $regionLabel . '.',
                'data' => [
                    'batchId' => $batchId,
                    'gridCount' => $progress['counts']['total'],
                    'businessType' => $businessType,
                    'regionLabel' => $regionLabel,
                    'radiusKm' => $radiusKm,
                    'progress' => $progress,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('[OutreachEngine] Scraper start failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while starting the search.',
            ], 500);
        }
    }

    /**
     * Progress for one batch: per-status cell counts plus the newest leads found.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function progress(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $batchId = $this->resolveBatchId($request, $userId);

            if ($batchId === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'No search batch found for this account yet.',
                ], 404);
            }

            $payload = $this->progressPayload($userId, $batchId);

            if ($payload['counts']['total'] === 0) {
                // Either the id is a typo or it belongs to another admin. Same answer
                // for both, so the endpoint never confirms that a batch exists.
                return response()->json([
                    'success' => false,
                    'message' => 'That search batch could not be found.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Progress loaded.',
                'data' => $payload,
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Scraper progress failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while loading progress.',
            ], 500);
        }
    }

    /**
     * Work up to MAX_INLINE_GRIDS pending cells of a batch right now.
     *
     * QUEUE_CONNECTION is sync, so there is no worker to hand this to: the request
     * itself does the work, bounded by INLINE_BUDGET_SECONDS. The UI is expected to
     * call this on a timer until 'finished' comes back true.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function runBatch(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'batchId' => 'required|string|max:36',
            ], [
                'batchId.required' => 'Which search batch should we run?',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            $userId = (int) Auth::id();
            $batchId = (string) $request->input('batchId');

            $ownsBatch = OutreachSearchGrid::query()
                ->active()
                ->forUser($userId)
                ->forBatch($batchId)
                ->exists();

            if (!$ownsBatch) {
                return response()->json([
                    'success' => false,
                    'message' => 'That search batch could not be found.',
                ], 404);
            }

            try {
                $settings = (new SettingsResolver())->requireForUser($userId);
            } catch (OutreachException $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            // The default max_execution_time is shorter than the budget below, and a
            // half-processed cell is worse than a slow response.
            if (function_exists('set_time_limit')) {
                @set_time_limit(self::INLINE_BUDGET_SECONDS + 60);
            }

            $scraper = new GridScrapeService($settings);
            $deadline = microtime(true) + self::INLINE_BUDGET_SECONDS;
            $processed = 0;
            $newLeads = 0;
            $lastError = null;
            $triedIds = [];

            for ($i = 0; $i < self::MAX_INLINE_GRIDS; $i++) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $grid = OutreachSearchGrid::query()
                    ->active()
                    ->forUser($userId)
                    ->forBatch($batchId)
                    ->where('status', OutreachSearchGrid::STATUS_PENDING)
                    ->where('attempts', '<', OutreachSearchGrid::MAX_ATTEMPTS)
                    // A cell that failed retryably is pending again; retrying it in
                    // the same second would only spend its attempts on the same error.
                    ->when(!empty($triedIds), function ($query) use ($triedIds) {
                        return $query->whereNotIn('id', $triedIds);
                    })
                    ->orderBy('depth')
                    ->orderBy('id')
                    ->first();

                if (!$grid) {
                    break;
                }

                // Claim it with a conditional UPDATE before touching the network. If a
                // cron tick took the same row a millisecond earlier this affects zero
                // rows, and we simply look for another cell.
                $claimed = OutreachSearchGrid::query()
                    ->where('id', $grid->id)
                    ->where('status', OutreachSearchGrid::STATUS_PENDING)
                    ->update(['status' => OutreachSearchGrid::STATUS_PROCESSING]);

                if ($claimed !== 1) {
                    continue;
                }

                $triedIds[] = (int) $grid->id;
                $grid->refresh();
                $result = $scraper->processGrid($grid);
                $processed++;
                $newLeads += (int) ($result['new'] ?? 0);

                if (!empty($result['error'])) {
                    $lastError = (string) $result['error'];
                }

                // A refused key fails every cell the same way; the cell was handed
                // back untouched, so stop and let the screen show what to fix.
                if (!empty($result['fatal'])) {
                    break;
                }
            }

            $payload = $this->progressPayload($userId, $batchId, $processed);

            if ($lastError !== null) {
                $payload['lastError'] = $lastError;
            }

            return response()->json([
                'success' => true,
                'message' => $processed === 0
                    ? 'No pending cells were available to run.'
                    : 'Processed ' . $processed . ' cell(s), found ' . $newLeads . ' new lead(s).',
                'data' => $payload,
            ]);
        } catch (\Exception $e) {
            Log::error('[OutreachEngine] Scraper run-batch failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while running the search batch.',
            ], 500);
        }
    }

    /**
     * Stop a batch: soft-delete whatever has not started yet.
     *
     * Cells already 'processing' are left alone - they finish and report normally -
     * and every lead already found is kept.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function cancel(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'batchId' => 'required|string|max:36',
            ], [
                'batchId.required' => 'Which search batch should we cancel?',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            $userId = (int) Auth::id();
            $batchId = (string) $request->input('batchId');

            $batch = OutreachSearchGrid::query()
                ->active()
                ->forUser($userId)
                ->forBatch($batchId);

            if (!(clone $batch)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'That search batch could not be found.',
                ], 404);
            }

            $cancelled = (clone $batch)
                ->where('status', OutreachSearchGrid::STATUS_PENDING)
                ->update([
                    'delete_status' => 'deleted',
                    'lastError' => BatchProgressService::CANCELLED_NOTE,
                ]);

            return response()->json([
                'success' => true,
                'message' => $cancelled > 0
                    ? 'Paused: ' . $cancelled . ' cell(s) left for later. Continue picks them up.'
                    : 'Nothing left to pause - every cell has already started.',
                'data' => $this->progressPayload($userId, $batchId),
            ]);
        } catch (\Exception $e) {
            Log::error('[OutreachEngine] Scraper cancel failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while cancelling the search batch.',
            ], 500);
        }
    }

    /**
     * Region list for the dropdown, plus - when a region and radius are supplied -
     * how many cells that combination would tile into, so the admin sees the size of
     * the API bill before committing to it.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function regions(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $settings = (new SettingsResolver())->forUser($userId);
            $geo = new GeoGridService();

            $data = [
                'regions' => $geo->regionLabels(),
                'defaultRadiusKm' => (float) $settings->defaultGridRadiusKm,
                'minRadiusKm' => (float) $settings->minGridRadiusKm,
                'maxRadiusKm' => self::MAX_RADIUS_KM,
            ];

            if ($request->filled('regionLabel')) {
                $input = trim((string) $request->input('regionLabel'));
                $canonical = $geo->canonicalRegionLabel($input);
                $bounds = $canonical !== null ? $geo->boundsForRegion($canonical) : null;

                $radiusKm = (float) $request->input('radiusKm', $settings->defaultGridRadiusKm);
                $radiusKm = max((float) $settings->minGridRadiusKm, min(self::MAX_RADIUS_KM, $radiusKm));

                $estimatedCells = $bounds !== null ? $geo->estimateCellCount($bounds, $radiusKm) : 0;

                $data['match'] = [
                    'input' => $input,
                    // buildGrid() stops at MAX_GRID_CELLS. Past that the far end of
                    // the region is never queued, so the panel has to say so before
                    // anyone starts a sweep believing it covers the whole province.
                    'cellCap' => \App\Modules\OutreachEngine\Services\GeoGridService::MAX_GRID_CELLS,
                    'overCap' => $estimatedCells > \App\Modules\OutreachEngine\Services\GeoGridService::MAX_GRID_CELLS,
                    // Null means "we hold no bounding box for this" - the UI should say
                    // so instead of letting the admin queue a sweep that will be refused.
                    'canonical' => $canonical,
                    'known' => $bounds !== null,
                    'radiusKm' => round($radiusKm, 3),
                    'estimatedCells' => $estimatedCells,
                ];
            }

            return response()->json([
                'success' => true,
                'message' => 'Regions loaded.',
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('[OutreachEngine] Scraper regions failed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while loading the region list.',
            ], 500);
        }
    }

    // ==================== INTERNALS ====================

    /**
     * The one progress shape, shared by start(), progress(), runBatch() and cancel()
     * so the polling UI never has to branch on which call answered it.
     *
     * @param  int  $processedNow  Cells this request worked itself (runBatch only).
     */
    private function progressPayload(int $userId, string $batchId, int $processedNow = 0): array
    {
        $counts = [
            OutreachSearchGrid::STATUS_PENDING => 0,
            OutreachSearchGrid::STATUS_PROCESSING => 0,
            OutreachSearchGrid::STATUS_COMPLETED => 0,
            OutreachSearchGrid::STATUS_SPLIT => 0,
            OutreachSearchGrid::STATUS_FAILED => 0,
        ];

        $totalCells = 0;
        $resultsCount = 0;
        $newLeadsCount = 0;

        $rows = OutreachSearchGrid::query()
            ->active()
            ->forUser($userId)
            ->forBatch($batchId)
            ->selectRaw('status, COUNT(*) as cells, SUM(resultsCount) as results, SUM(newLeadsCount) as newLeads')
            ->groupBy('status')
            ->get();

        foreach ($rows as $row) {
            $cells = (int) $row->cells;
            $counts[$row->status] = $cells;
            $totalCells += $cells;
            $resultsCount += (int) $row->results;
            $newLeadsCount += (int) $row->newLeads;
        }

        $meta = OutreachSearchGrid::query()
            ->active()
            ->forUser($userId)
            ->forBatch($batchId)
            ->orderBy('id')
            ->first(['businessType', 'regionLabel', 'radiusKm', 'created_at']);

        // Failed cells, and pending ones waiting on a retry or on a working key -
        // the latter is exactly the "nothing is happening" a user needs explained.
        $lastFailure = OutreachSearchGrid::query()
            ->active()
            ->forUser($userId)
            ->forBatch($batchId)
            ->whereIn('status', [OutreachSearchGrid::STATUS_FAILED, OutreachSearchGrid::STATUS_PENDING])
            ->whereNotNull('lastError')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->value('lastError');

        $aiSettings = (new SettingsResolver())->forUser($userId);
        $aiSearch = new AiContactSearchService($aiSettings);
        $aiResearch = [
            'on' => $aiSearch->isAvailable(),
            'switchOn' => (bool) $aiSettings->aiWebSearchEnabled,
            'reason' => $aiSearch->unavailableReason(),
        ];

        // When the last cell was searched, and whether the sweep is working, stalled,
        // paused by a spending cap or stopped - the same reading Batch Search shows.
        $batchRow = OutreachBatch::query()->active()->forUser($userId)->where('batchId', $batchId)->first();
        $activity = (new BatchProgressService())->activity(
            $userId,
            [$batchId],
            $batchRow ? [$batchId => $batchRow] : []
        )[$batchId] ?? null;

        // 'split' cells are finished work even though they spawned children; the
        // children are separate pending rows and are already counted in the total.
        $settled = $counts[OutreachSearchGrid::STATUS_COMPLETED]
            + $counts[OutreachSearchGrid::STATUS_SPLIT]
            + $counts[OutreachSearchGrid::STATUS_FAILED];

        return [
            'batchId' => $batchId,
            'businessType' => $meta ? (string) $meta->businessType : '',
            'regionLabel' => $meta ? (string) $meta->regionLabel : '',
            'radiusKm' => $meta ? (float) $meta->radiusKm : 0.0,
            'startedAt' => $meta && $meta->created_at ? $meta->created_at->format('Y-m-d H:i:s') : null,
            'counts' => array_merge($counts, ['total' => $totalCells]),
            'percent' => $totalCells > 0 ? round(($settled / $totalCells) * 100, 1) : 0.0,
            'finished' => $totalCells > 0
                && $counts[OutreachSearchGrid::STATUS_PENDING] === 0
                && $counts[OutreachSearchGrid::STATUS_PROCESSING] === 0,
            'processedNow' => $processedNow,
            'resultsCount' => $resultsCount,
            'newLeadsCount' => $newLeadsCount,
            'leadsTotal' => OutreachLead::query()->active()->forUser($userId)->forBatch($batchId)->count(),
            'recentLeads' => $this->recentLeads($userId, $batchId),
            'lastError' => $lastFailure !== null ? (string) $lastFailure : null,
            'lastActivityAt' => $activity['lastActivityAt'] ?? null,
            'activity' => $activity,
            // After the map search: the email hunt for this batch's leads.
            'emails' => (new BatchProgressService())->emailStage($userId, [$batchId], $aiResearch['on'])[$batchId] ?? null,
            'aiResearch' => $aiResearch,
        ];
    }

    /**
     * Newest leads of a batch, flattened for the progress ticker.
     */
    private function recentLeads(int $userId, string $batchId, int $limit = 10): array
    {
        return OutreachLead::query()
            ->active()
            ->forUser($userId)
            ->forBatch($batchId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'businessName', 'category', 'city', 'province', 'email', 'phone', 'website', 'enrichmentStatus'])
            ->map(function ($lead) {
                return [
                    'id' => (int) $lead->id,
                    'businessName' => (string) $lead->businessName,
                    'category' => (string) $lead->category,
                    'location' => $lead->display_location,
                    'email' => $lead->email,
                    'phone' => $lead->phone,
                    'website' => $lead->website,
                    'enrichmentStatus' => (string) $lead->enrichmentStatus,
                ];
            })
            ->all();
    }

    /**
     * The user's latest batches, one row each, for the "recent searches" list.
     */
    private function recentBatches(int $userId, int $limit = 10): array
    {
        return OutreachSearchGrid::query()
            ->active()
            ->forUser($userId)
            ->selectRaw('batchId')
            ->selectRaw('MAX(businessType) as businessType')
            ->selectRaw('MAX(regionLabel) as regionLabel')
            ->selectRaw('COUNT(*) as totalCells')
            ->selectRaw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pendingCells")
            ->selectRaw('SUM(newLeadsCount) as newLeadsCount')
            ->selectRaw('MAX(created_at) as startedAt')
            ->groupBy('batchId')
            ->orderByRaw('MAX(created_at) DESC')
            ->limit($limit)
            ->get()
            ->map(function ($row) {
                return [
                    'batchId' => (string) $row->batchId,
                    'businessType' => (string) $row->businessType,
                    'regionLabel' => (string) $row->regionLabel,
                    'totalCells' => (int) $row->totalCells,
                    'pendingCells' => (int) $row->pendingCells,
                    'newLeadsCount' => (int) $row->newLeadsCount,
                    'startedAt' => (string) $row->startedAt,
                ];
            })
            ->all();
    }

    /**
     * The batch this request is about: the one asked for, or the user's most recent.
     */
    private function resolveBatchId(Request $request, int $userId): ?string
    {
        $batchId = trim((string) $request->input('batchId', ''));

        if ($batchId !== '') {
            return $batchId;
        }

        $latest = OutreachSearchGrid::query()
            ->active()
            ->forUser($userId)
            ->orderByDesc('id')
            ->value('batchId');

        return $latest !== null ? (string) $latest : null;
    }
}
