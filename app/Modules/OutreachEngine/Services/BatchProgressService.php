<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Keeps a batch's cached counters and pipeline stage in step with reality.
 *
 * The counters on outreach_batches are a cache of what the grid and lead tables
 * already know. This is the only thing that should write them - two writers
 * would drift, and a progress bar that disagrees with the data behind it is
 * worse than no progress bar.
 *
 * A sweep is Complete when three things are all true: no cell is still waiting,
 * no lead is still hunting for an address, and no address is still queued for
 * verification. Note what is NOT required - that leads were found, or that any
 * address turned out to be valid. A sweep of a province with no matching
 * businesses has genuinely finished; leaving it forever "scraping" would be a
 * lie, and would hide it from the completed list it belongs in.
 */
class BatchProgressService
{
    /**
     * Minutes without a searched cell before a sweep that still has cells waiting
     * reads as stalled. The scheduler works cells every two minutes, so ten quiet
     * minutes means several ticks went by without touching this sweep.
     */
    const STALL_MINUTES = 10;

    /** lastError the scraper's Cancel button writes on the cells it removes. */
    const CANCELLED_NOTE = 'Cancelled by user';

    /** lastError GridScrapeService::retireBatch() writes on cells closed by the lead limit. */
    const LEAD_LIMIT_NOTE = 'Lead limit reached';

    /** Status token a cell waiting on a spending cap carries in lastError. */
    const SPEND_CAP_TOKEN = 'SPEND_CAP';

    /**
     * Where each sweep's email hunt stands, read live from its leads.
     *
     * After the map search, every lead goes through the free website check and then,
     * with AI research on, the AI. A lead still counts as to-do while either has it:
     * the website check pending, the AI queued or running, or (AI research on) its
     * check came up empty and the AI has not been asked yet - it is queued within a
     * minute. With AI research paused, a lead the website check finished is done.
     *
     * @param  string[]  $batchIds
     * @param  bool      $aiOn      AI research can run for this account right now.
     * @return array<string, array{leads:int, withEmail:int, emailsByAi:int, checking:int, aiWaiting:int,
     *               aiRunning:int, aiToGo:int, notResearched:int, remaining:int, done:int, percent:int}>
     */
    public function emailStage(int $userId, array $batchIds, bool $aiOn): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('strval', $batchIds))));

        if (empty($batchIds)) {
            return [];
        }

        $maxAttempts = OutreachLead::MAX_ENRICHMENT_ATTEMPTS;

        $rows = OutreachLead::query()
            ->active()
            ->forUser($userId)
            ->whereIn('batchId', $batchIds)
            ->selectRaw('batchId')
            ->selectRaw('COUNT(*) as leads')
            ->selectRaw("SUM(CASE WHEN email IS NOT NULL AND email != '' THEN 1 ELSE 0 END) as withEmail")
            ->selectRaw("SUM(CASE WHEN emailSource = 'ai_search' AND email IS NOT NULL AND email != '' THEN 1 ELSE 0 END) as emailsByAi")
            ->selectRaw("SUM(CASE WHEN aiSearchStatus = 'queued' THEN 1 ELSE 0 END) as aiWaiting")
            ->selectRaw("SUM(CASE WHEN aiSearchStatus = 'processing' THEN 1 ELSE 0 END) as aiRunning")
            ->selectRaw("SUM(CASE WHEN (enrichmentStatus = 'processing' OR (enrichmentStatus = 'pending' AND enrichmentAttempts < ?))"
                . " AND (email IS NULL OR email = '')"
                . " AND (aiSearchStatus IS NULL OR aiSearchStatus NOT IN ('queued', 'processing')) THEN 1 ELSE 0 END) as checking", [$maxAttempts])
            ->selectRaw("SUM(CASE WHEN enrichmentStatus IN ('failed', 'skipped') AND aiSearchStatus IS NULL"
                . " AND (email IS NULL OR email = '') THEN 1 ELSE 0 END) as notResearched")
            ->groupBy('batchId')
            ->get();

        $out = [];

        foreach ($rows as $row) {
            $leads = (int) $row->leads;
            $aiWaiting = (int) $row->aiWaiting;
            $aiRunning = (int) $row->aiRunning;
            $notResearched = (int) $row->notResearched;
            $checking = (int) $row->checking;
            $aiToGo = $aiWaiting + $aiRunning + ($aiOn ? $notResearched : 0);
            $remaining = min($leads, $checking + $aiToGo);
            $done = $leads - $remaining;

            $out[(string) $row->batchId] = [
                'leads' => $leads,
                'withEmail' => (int) $row->withEmail,
                'emailsByAi' => (int) $row->emailsByAi,
                'checking' => $checking,
                'aiWaiting' => $aiWaiting,
                'aiRunning' => $aiRunning,
                'aiToGo' => $aiToGo,
                'notResearched' => $notResearched,
                'remaining' => $remaining,
                'done' => $done,
                'percent' => $leads > 0 ? (int) floor($done / $leads * 100) : 100,
            ];
        }

        return $out;
    }

    /**
     * What each sweep is doing right now, read live from its grid cells.
     *
     * The cached counters only move when a refresh runs, and the weighted progress
     * bar barely moves during a long sweep, so neither can tell "working" from
     * "stopped". The time of the newest searched cell can. One grouped query
     * covers every batch asked about, so a page of twenty rows costs two queries.
     *
     * @param  string[]                       $batchIds
     * @param  array<string, OutreachBatch>  $batches   The batch rows, keyed by batchId (status, stoppedReason, startedAt).
     * @return array<string, array{totalCells:int, pendingCells:int, failedCells:int, cancelledCells:int,
     *               retiredCells:int, lastActivityAt:?string, minutesSinceActivity:?int, state:string,
     *               text:string, reason:?string, canContinue:bool}>
     */
    public function activity(int $userId, array $batchIds, array $batches = []): array
    {
        $batchIds = array_values(array_unique(array_filter(array_map('strval', $batchIds))));

        if (empty($batchIds)) {
            return [];
        }

        $cancelledNote = self::CANCELLED_NOTE;
        $leadLimitNote = self::LEAD_LIMIT_NOTE;

        $rows = OutreachSearchGrid::query()
            ->forUser($userId)
            ->whereIn('batchId', $batchIds)
            ->select('batchId')
            ->selectRaw("SUM(CASE WHEN delete_status = 'active' THEN 1 ELSE 0 END) as totalCells")
            ->selectRaw("SUM(CASE WHEN delete_status = 'active' AND status IN ('pending','processing') THEN 1 ELSE 0 END) as pendingCells")
            ->selectRaw("SUM(CASE WHEN delete_status = 'active' AND status = 'failed' THEN 1 ELSE 0 END) as failedCells")
            ->selectRaw("SUM(CASE WHEN delete_status = 'deleted' AND lastError = ? THEN 1 ELSE 0 END) as cancelledCells", [$cancelledNote])
            ->selectRaw("SUM(CASE WHEN delete_status = 'active' AND status = 'completed' AND lastError = ? AND resultsCount = 0 THEN 1 ELSE 0 END) as retiredCells", [$leadLimitNote])
            ->selectRaw("MAX(CASE WHEN delete_status = 'active' THEN processedAt END) as lastActivityAt")
            ->selectRaw('MIN(created_at) as firstCellAt')
            ->groupBy('batchId')
            ->get()
            ->keyBy('batchId');

        // Why the waiting cells are waiting: a refused key, a quota stall, a spend cap.
        // Only pending cells carry a reason worth showing; few of them ever have one.
        $reasons = [];
        $waiting = OutreachSearchGrid::query()
            ->active()
            ->forUser($userId)
            ->whereIn('batchId', $batchIds)
            ->where('status', OutreachSearchGrid::STATUS_PENDING)
            ->whereNotNull('lastError')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get(['batchId', 'lastError']);

        foreach ($waiting as $cell) {
            if (!isset($reasons[$cell->batchId]) && trim((string) $cell->lastError) !== '') {
                $reasons[$cell->batchId] = trim((string) $cell->lastError);
            }
        }

        $now = Carbon::now('Asia/Manila');
        $out = [];

        foreach ($batchIds as $batchId) {
            $row = $rows->get($batchId);
            $batch = $batches[$batchId] ?? null;

            $info = [
                'totalCells' => (int) ($row->totalCells ?? 0),
                'pendingCells' => (int) ($row->pendingCells ?? 0),
                'failedCells' => (int) ($row->failedCells ?? 0),
                'cancelledCells' => (int) ($row->cancelledCells ?? 0),
                'retiredCells' => (int) ($row->retiredCells ?? 0),
                'lastActivityAt' => $row && $row->lastActivityAt ? substr((string) $row->lastActivityAt, 0, 19) : null,
                'minutesSinceActivity' => null,
                'reason' => $reasons[$batchId] ?? null,
            ];

            // A sweep nobody has touched yet is measured from when it was queued.
            $since = $info['lastActivityAt']
                ?? ($batch && $batch->startedAt ? $batch->startedAt->format('Y-m-d H:i:s') : null)
                ?? ($row && $row->firstCellAt ? substr((string) $row->firstCellAt, 0, 19) : null);

            if ($since !== null) {
                $info['minutesSinceActivity'] = max(0, (int) floor(
                    ($now->getTimestamp() - Carbon::parse($since, 'Asia/Manila')->getTimestamp()) / 60
                ));
            }

            $out[$batchId] = $info + $this->describe($info, $batch);
        }

        return $out;
    }

    /**
     * Turn the live numbers into a state, one plain sentence, and whether the
     * Continue button has anything to do.
     *
     * @return array{state:string, text:string, canContinue:bool}
     */
    protected function describe(array $info, ?OutreachBatch $batch): array
    {
        $pending = $info['pendingCells'];
        $minutes = $info['minutesSinceActivity'];
        $reason = $info['reason'];
        $status = $batch ? (string) $batch->status : '';
        $stopped = $batch ? (string) $batch->stoppedReason : '';
        $leftText = number_format($pending) . ($pending === 1 ? ' cell left' : ' cells left');

        $reopenable = $info['cancelledCells'] > 0
            || $info['failedCells'] > 0
            || $info['retiredCells'] > 0
            || $stopped === self::LEAD_LIMIT_NOTE
            || $status === OutreachBatch::STATUS_CANCELLED;

        if ($status === OutreachBatch::STATUS_CANCELLED) {
            return [
                'state' => 'cancelled',
                'text' => 'Cancelled' . ($pending + $info['cancelledCells'] > 0
                    ? ' · ' . number_format($pending + $info['cancelledCells']) . ' cells not searched'
                    : ''),
                'canContinue' => true,
            ];
        }

        if ($pending > 0) {
            if ($reason !== null && str_starts_with($reason, self::SPEND_CAP_TOKEN)) {
                $detail = trim((string) preg_replace('/^' . self::SPEND_CAP_TOKEN . ':?\s*/', '', $reason));

                return [
                    'state' => 'paused',
                    'text' => 'Paused: spending limit reached' . ($detail !== '' ? ' · ' . $detail : '') . ' · ' . $leftText,
                    'canContinue' => false,
                ];
            }

            if ($minutes !== null && $minutes >= self::STALL_MINUTES) {
                return [
                    'state' => 'stalled',
                    'text' => ($reason !== null ? Str::limit($reason, 220) : 'Nothing searched for ' . $this->duration($minutes))
                        . ' · ' . $leftText,
                    'canContinue' => true,
                ];
            }

            return [
                'state' => 'searching',
                'text' => ($info['lastActivityAt'] === null
                        ? 'Searching · waiting for the first cell'
                        : 'Searching · last cell ' . $this->ago($minutes))
                    . ' · ' . $leftText,
                'canContinue' => $reopenable,
            ];
        }

        if ($info['cancelledCells'] > 0) {
            return [
                'state' => 'stopped',
                'text' => 'Paused by you · ' . number_format($info['cancelledCells']) . ' cells waiting for Continue',
                'canContinue' => true,
            ];
        }

        if ($info['retiredCells'] > 0 || $stopped === self::LEAD_LIMIT_NOTE) {
            return [
                'state' => 'stopped',
                'text' => 'Stopped at the lead limit' . ($info['retiredCells'] > 0
                    ? ' · ' . number_format($info['retiredCells']) . ' cells not searched'
                    : ''),
                'canContinue' => true,
            ];
        }

        if ($info['failedCells'] > 0) {
            return [
                'state' => 'stopped',
                'text' => 'Every cell was tried · ' . number_format($info['failedCells'])
                    . ($info['failedCells'] === 1 ? ' cell failed' : ' cells failed'),
                'canContinue' => true,
            ];
        }

        return [
            'state' => 'done',
            'text' => $info['totalCells'] > 0 ? 'Every cell searched' : 'No cells queued',
            'canContinue' => false,
        ];
    }

    /**
     * Put a stopped sweep back to work: everything that stopped it is undone and
     * its cells go back on the queue for the scheduler.
     *
     *  - cells the scraper's Cancel button removed come back;
     *  - failed cells get a fresh set of attempts;
     *  - cells the lead limit closed unsearched reopen, and the limit is lifted -
     *    otherwise the first cell would hit it again and close them all;
     *  - a batch marked cancelled goes back to scraping.
     *
     * @return array{restored:int, retried:int, reopened:int, pending:int}
     */
    public function reopen(OutreachBatch $batch, bool $verificationEnabled = true): array
    {
        $userId = (int) $batch->usersId;
        $batchId = (string) $batch->batchId;

        $cells = function () use ($userId, $batchId) {
            return OutreachSearchGrid::query()->forUser($userId)->forBatch($batchId);
        };

        $restored = $cells()
            ->where('delete_status', 'deleted')
            ->where('lastError', self::CANCELLED_NOTE)
            ->update([
                'delete_status' => 'active',
                'status' => OutreachSearchGrid::STATUS_PENDING,
                'lastError' => null,
            ]);

        $retried = $cells()
            ->active()
            ->where('status', OutreachSearchGrid::STATUS_FAILED)
            ->update([
                'status' => OutreachSearchGrid::STATUS_PENDING,
                'attempts' => 0,
                'lastError' => null,
                'processedAt' => null,
            ]);

        $reopened = $cells()
            ->active()
            ->where('status', OutreachSearchGrid::STATUS_COMPLETED)
            ->where('lastError', self::LEAD_LIMIT_NOTE)
            ->where('resultsCount', 0)
            ->update([
                'status' => OutreachSearchGrid::STATUS_PENDING,
                'lastError' => null,
                'processedAt' => null,
            ]);

        if ($reopened > 0 || (string) $batch->stoppedReason === self::LEAD_LIMIT_NOTE) {
            $batch->maxLeads = null;
        }

        $batch->stoppedReason = null;

        if ($batch->status === OutreachBatch::STATUS_CANCELLED) {
            // refresh() leaves a cancelled batch alone, so the decision is undone here
            // and the refresh below works out the real stage from the cells.
            $batch->status = OutreachBatch::STATUS_SCRAPING;
            $batch->completedAt = null;
        }

        $batch->save();
        $this->refresh($batch, $verificationEnabled);

        return [
            'restored' => $restored,
            'retried' => $retried,
            'reopened' => $reopened,
            'pending' => $cells()
                ->active()
                ->whereIn('status', [OutreachSearchGrid::STATUS_PENDING, OutreachSearchGrid::STATUS_PROCESSING])
                ->count(),
        ];
    }

    /** "just now", "4 min ago", "2 h 5 min ago". */
    protected function ago(?int $minutes): string
    {
        if ($minutes === null) {
            return 'a while ago';
        }

        return $minutes < 1 ? 'just now' : $this->duration($minutes) . ' ago';
    }

    /** "4 min", "2 h 5 min", "3 days". */
    protected function duration(int $minutes): string
    {
        if ($minutes < 60) {
            return max(1, $minutes) . ' min';
        }

        if ($minutes < 60 * 48) {
            $hours = intdiv($minutes, 60);
            $rest = $minutes % 60;

            return $hours . ' h' . ($rest > 0 ? ' ' . $rest . ' min' : '');
        }

        return intdiv($minutes, 60 * 24) . ' days';
    }

    /**
     * Recompute one batch from its grids and leads.
     *
     * @param  bool  $verificationEnabled  When the account runs no verifier, the
     *                                     verification stage cannot gate completion.
     */
    public function refresh(OutreachBatch $batch, bool $verificationEnabled = true): OutreachBatch
    {
        try {
            $batchId = (string) $batch->batchId;
            $userId = (int) $batch->usersId;

            $cells = OutreachSearchGrid::query()
                ->active()
                ->forUser($userId)
                ->where('batchId', $batchId)
                ->selectRaw('COUNT(*) as total')
                ->selectRaw("SUM(CASE WHEN status IN ('pending','processing') THEN 1 ELSE 0 END) as pending")
                ->first();

            $leads = OutreachLead::query()
                ->active()
                ->forUser($userId)
                ->where('batchId', $batchId)
                ->selectRaw('COUNT(*) as total')
                ->selectRaw("SUM(CASE WHEN email IS NOT NULL AND email != '' THEN 1 ELSE 0 END) as withEmail")
                // The website check still running, or the AI research holding the lead.
                ->selectRaw("SUM(CASE WHEN enrichmentStatus IN ('pending','processing') OR aiSearchStatus IN ('queued','processing') THEN 1 ELSE 0 END) as enrichPending")
                ->selectRaw("SUM(CASE WHEN email IS NOT NULL AND email != '' AND verificationStatus = 'verified' THEN 1 ELSE 0 END) as verified")
                ->selectRaw('SUM(CASE WHEN isEmailValid = 1 THEN 1 ELSE 0 END) as valid')
                ->selectRaw("SUM(CASE WHEN email IS NOT NULL AND email != '' AND verificationStatus IN ('pending','processing') AND verificationAttempts < " . OutreachLead::MAX_VERIFICATION_ATTEMPTS . " THEN 1 ELSE 0 END) as verifyPending")
                ->first();

            $totalCells = (int) ($cells->total ?? 0);
            $pendingCells = (int) ($cells->pending ?? 0);
            $totalLeads = (int) ($leads->total ?? 0);
            $withEmail = (int) ($leads->withEmail ?? 0);
            $enrichPending = (int) ($leads->enrichPending ?? 0);
            $verified = (int) ($leads->verified ?? 0);
            $valid = (int) ($leads->valid ?? 0);
            $verifyPending = (int) ($leads->verifyPending ?? 0);

            $batch->totalCells = $totalCells;
            $batch->pendingCells = $pendingCells;
            $batch->totalLeads = $totalLeads;
            $batch->leadsWithEmail = $withEmail;
            $batch->leadsVerified = $verified;
            $batch->leadsValid = $valid;
            $batch->countsRefreshedAt = now('Asia/Manila');

            // Cancelled is a decision, not a measurement - never overwrite it.
            if ($batch->status !== OutreachBatch::STATUS_CANCELLED) {
                $batch->status = $this->stageFor(
                    $pendingCells,
                    $enrichPending,
                    $verificationEnabled ? $verifyPending : 0
                );

                if ($batch->status === OutreachBatch::STATUS_COMPLETE && $batch->completedAt === null) {
                    $batch->completedAt = now('Asia/Manila');
                } elseif ($batch->status !== OutreachBatch::STATUS_COMPLETE) {
                    // Work arrived after the fact (a re-scrape, a retry) - the
                    // sweep is running again and the old finish time is wrong.
                    $batch->completedAt = null;
                }
            }

            $batch->save();
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Batch refresh failed: ' . $e->getMessage(), [
                'batchId' => $batch->batchId ?? null,
            ]);
        }

        return $batch;
    }

    /**
     * Refresh every batch belonging to one account that is not already settled.
     *
     * @return int  How many batches were touched.
     */
    public function refreshForUser(int $userId, bool $verificationEnabled = true): int
    {
        $batches = OutreachBatch::query()
            ->active()
            ->forUser($userId)
            ->whereNotIn('status', [OutreachBatch::STATUS_CANCELLED])
            ->get();

        foreach ($batches as $batch) {
            $this->refresh($batch, $verificationEnabled);
        }

        return $batches->count();
    }

    /**
     * Which stage a batch is in, given what is still outstanding.
     *
     * Ordered by the pipeline itself: cells first, then addresses, then
     * verification. The earliest unfinished stage is the one being reported,
     * which is what an admin watching the bar expects to see.
     */
    protected function stageFor(int $pendingCells, int $enrichPending, int $verifyPending): string
    {
        if ($pendingCells > 0) {
            return OutreachBatch::STATUS_SCRAPING;
        }

        if ($enrichPending > 0) {
            return OutreachBatch::STATUS_ENRICHING;
        }

        if ($verifyPending > 0) {
            return OutreachBatch::STATUS_VERIFYING;
        }

        return OutreachBatch::STATUS_COMPLETE;
    }
}
