<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupFinderBatch;
use App\Models\StudioGroupSearch;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupFinder;
use App\Services\Studio\StudioGroupShares;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Facebook > Group manager > Group finder (2026-12-27): finding and joining Facebook
 * groups in batches. Each batch is for one company, picked when it is made, with its
 * own search words and settings; the Sharer extension searches Facebook for its words
 * and joins the groups that fit, which go on that company's list on the Groups page
 * (StudioGroupFinder). It was a card on the Groups page with one set of settings for
 * all companies. Batches are the admin's own; companies are shared.
 */
class StudioGroupFinderController extends StudioBaseController
{
    private const NOT_INSTALLED = 'The Group finder is not installed on this server yet (php artisan migrate).';

    private function ready(): bool
    {
        return StudioGroupShares::installed() && StudioGroupFinder::installed();
    }

    private function settings(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->uid());

        // a row made just now has none of the database defaults loaded
        return $s->wasRecentlyCreated ? $s->fresh() : $s;
    }

    private function own($id): ?StudioGroupFinderBatch
    {
        return $id ? StudioGroupFinderBatch::active()->forUser($this->uid())->find((int) $id) : null;
    }

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $ready = $this->ready();
        $s = $ready ? $this->settings() : null;

        return view('studio.group-finder', [
            'installed' => $ready,
            'brands' => $this->brands(),
            'picked' => (int) $request->query('id'),
            'share' => $s,
            'defaults' => StudioGroupFinder::defaults(),
            'limits' => [
                'termsMax' => StudioGroupFinder::TERMS_MAX,
                'joinsMax' => StudioGroupFinder::ACCOUNT_JOINS_MAX,
                'searchesMax' => StudioGroupFinder::ACCOUNT_SEARCHES_MAX,
                'gapMinutes' => StudioGroupFinder::ACCOUNT_GAP_MINUTES,
                'shareDistance' => StudioGroupFinder::SHARE_DISTANCE,
                'unjoinableDays' => StudioGroupFinder::UNJOINABLE_DAYS,
                'pendingMax' => StudioGroupFinder::PENDING_MAX,
                'repeats' => StudioGroupFinderBatch::REPEATS,
            ],
            'routes' => [
                'data' => route('studio-group-finder.data'),
                'save' => route('studio-group-finder.save'),
                'action' => route('studio-group-finder.action'),
                'terms' => route('studio-group-finder.terms'),
                'groupAction' => route('studio-groups.action'),
                'groups' => route('studio-groups.index'),
                'shareSettings' => route('studio-settings.index') . '#share',
            ],
        ]);
    }

    /** The batches (the open one with its words and groups), the account's day and the extension. */
    public function data(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $uid = $this->uid();
        $s = $this->settings();
        // a batch that searches once and is through is marked finished before it is shown
        foreach (StudioGroupFinder::running($uid) as $b) {
            StudioGroupFinder::settle($b, StudioGroupFinder::now());
        }
        $brands = StudioBrand::all(['id', 'name', 'delete_status']);
        $rank = ['running' => 0, 'paused' => 1, 'draft' => 2, 'done' => 3];
        $batches = StudioGroupFinderBatch::active()->forUser($uid)->get()
            ->sort(fn ($a, $b) => [$rank[$a->status] ?? 9, -$a->id] <=> [$rank[$b->status] ?? 9, -$b->id])->values();
        $picked = (int) $request->query('id');
        $current = $batches->firstWhere('id', $picked) ?: $batches->first();

        return $this->ok([
            'batches' => $batches->map(fn (StudioGroupFinderBatch $b) => StudioGroupFinder::batchRow($b, $brands))->values(),
            'current' => $current ? StudioGroupFinder::batchDetail($current, $brands) : null,
            'account' => StudioGroupFinder::account($s),
            'agent' => [
                'paired' => $s->paired(),
                'online' => $s->agentOnline(),
                'seen' => optional($s->agentSeenAt)->diffForHumans(),
                'version' => $s->agentVersion,
            ],
            'hours' => ['start' => $s->dayStart ?: '08:00', 'end' => $s->dayEnd ?: '21:00'],
        ]);
    }

    /** "rice farming, palay\nagriculture" → the words, cleaned, each once. */
    private static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/[,\n]+/u', $text) as $w) {
            $w = trim(preg_replace('/\s+/u', ' ', $w));
            if ($w !== '' && ! isset($out[mb_strtolower($w)])) {
                $out[mb_strtolower($w)] = $w;
            }
        }

        return array_values($out);
    }

    /** A new batch ({brandId, name, words, settings, start?}) or a batch's name and settings ({id, ...}). */
    public function save(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $v = Validator::make($request->all(), [
            'name' => 'required|string|min:2|max:120',
            'brandId' => 'required|integer',
            'dailyMax' => 'required|integer|min:1|max:10',
            'searchesPerDay' => 'required|integer|min:1|max:6',
            'gapMin' => 'required|integer|min:20|max:600',
            'gapMax' => 'required|integer|min:20|max:720',
            'minMembers' => 'required|integer|min:0|max:100000000',
            'maxMembers' => 'nullable|integer|min:1|max:2000000000',
            'privacy' => 'required|in:any,public,private',
            'minPostsWeek' => 'required|integer|min:0|max:1000',
            'skipWords' => 'nullable|string|max:500',
            'answer' => 'nullable|boolean',
            'about' => 'nullable|string|max:2000',
            'repeatDays' => 'required|integer|in:' . implode(',', array_keys(StudioGroupFinderBatch::REPEATS)),
            'words' => 'nullable|string|max:3000',
            'start' => 'nullable|boolean',
        ], [
            'name.required' => 'Give the batch a name, e.g. "Rice farming groups".',
            'name.min' => 'Give the batch a name of at least 2 letters.',
            'name.max' => 'Keep the name under 120 characters.',
            'brandId.required' => 'Pick the company the batch is for.',
            'dailyMax.max' => 'Ten joins a day is the most (3 or fewer is safer).',
            'dailyMax.min' => 'At least one join a day.',
            'searchesPerDay.max' => 'Six searches a day is the most.',
            'searchesPerDay.min' => 'At least one search a day.',
            'gapMin.min' => 'Wait at least 20 minutes between joins.',
            'gapMin.max' => 'At most 600 minutes for the shortest wait.',
            'gapMax.min' => 'Wait at least 20 minutes between joins.',
            'gapMax.max' => 'At most 720 minutes (12 hours) between joins.',
            'minMembers.max' => 'That member count is too big.',
            'maxMembers.min' => 'Leave "at most" empty for no upper limit.',
            'privacy.in' => 'Pick any, public or private groups.',
            'skipWords.max' => 'Keep the words to skip under 500 characters.',
            'about.max' => 'Keep "About me" under 2,000 characters.',
            'repeatDays.in' => 'Pick how often the words are searched again.',
            'words.max' => 'That is too many search words at once.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ((int) $request->input('gapMax') < (int) $request->input('gapMin')) {
            return $this->fail('The longest wait between joins must be at least the shortest.');
        }
        if ($request->filled('maxMembers') && (int) $request->input('maxMembers') <= (int) $request->input('minMembers')) {
            return $this->fail('"At most" members must be more than "at least".');
        }
        $brand = StudioBrand::active()->visibleTo($this->uid())->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company the batch is for.');
        }
        $uid = $this->uid();
        $id = (int) $request->input('id');
        $b = $id ? $this->own($id) : null;
        if ($id && ! $b) {
            return $this->fail('That batch was not found.', 404);
        }
        if ($b && (int) $b->brandId !== (int) $brand->id && $b->status !== 'draft') {
            return $this->fail('The company stays once the batch has started. Make a new batch for ' . $brand->name . '.');
        }
        $words = $b ? [] : self::words((string) $request->input('words'));
        foreach ($words as $w) {
            if (mb_strlen($w) < 2 || mb_strlen($w) > 120) {
                return $this->fail('"' . mb_substr($w, 0, 40) . '": each search word needs 2 to 120 letters.');
            }
        }
        if (count($words) > StudioGroupFinder::TERMS_MAX) {
            return $this->fail('At most ' . StudioGroupFinder::TERMS_MAX . ' search words per batch.');
        }
        $start = $request->boolean('start') && (! $b || $b->status === 'draft');
        if ($start && ! $words && ! ($b && StudioGroupSearch::active()->where('batchId', $b->id)->where('status', 'active')->exists())) {
            return $this->fail('Add the search words first: what the groups are about, like "rice farming".');
        }
        if (! $b && StudioGroupFinderBatch::active()->forUser($uid)->count() >= StudioGroupFinder::BATCHES_MAX) {
            return $this->fail('At most ' . StudioGroupFinder::BATCHES_MAX . ' batches. Remove a finished one first.');
        }

        $now = StudioGroupFinder::now();
        $fill = [
            'name' => trim((string) $request->input('name')),
            'brandId' => $brand->id,
            'dailyMax' => (int) $request->input('dailyMax'),
            'searchesPerDay' => (int) $request->input('searchesPerDay'),
            'gapMin' => (int) $request->input('gapMin'),
            'gapMax' => (int) $request->input('gapMax'),
            'minMembers' => (int) $request->input('minMembers'),
            'maxMembers' => $request->filled('maxMembers') ? (int) $request->input('maxMembers') : null,
            'privacy' => (string) $request->input('privacy'),
            'minPostsWeek' => (int) $request->input('minPostsWeek'),
            'skipWords' => implode(', ', StudioGroupFinder::skipWords((string) $request->input('skipWords'))) ?: null,
            'answer' => $request->boolean('answer'),
            'about' => trim((string) $request->input('about')) ?: null,
            'repeatDays' => (int) $request->input('repeatDays'),
        ];
        $b = DB::transaction(function () use ($b, $fill, $words, $uid, $brand, $start, $now) {
            if ($b) {
                $b->update($fill);
                // a batch not started yet may change its company: its words go with it
                StudioGroupSearch::forUser($uid)->where('batchId', $b->id)->update(['brandId' => $brand->id]);
            } else {
                $b = StudioGroupFinderBatch::create($fill + ['usersId' => $uid, 'status' => 'draft', 'delete_status' => 'active']);
                foreach ($words as $w) {
                    StudioGroupSearch::create(['usersId' => $uid, 'brandId' => $brand->id, 'batchId' => $b->id, 'term' => $w, 'status' => 'active', 'delete_status' => 'active']);
                }
            }
            if ($start) {
                $b->update(['status' => 'running', 'startedAt' => $now, 'pausedAt' => null, 'nextAt' => null]);
            }

            return $b->fresh();
        });

        return $this->ok(['id' => $b->id], $start
            ? 'Started. The extension searches Facebook for its words at its next turn, inside your sharing hours (' . ($this->settings()->dayStart ?: '08:00') . '–' . ($this->settings()->dayEnd ?: '21:00') . ').'
            : ($id ? 'Saved.' : 'Saved. Start it when you are ready.'));
    }

    /** {id, action: start | pause | resume | again | delete} on one batch. */
    public function action(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $b = $this->own($request->input('id'));
        if (! $b) {
            return $this->fail('That batch was not found.', 404);
        }
        $now = StudioGroupFinder::now();
        $words = fn () => StudioGroupSearch::active()->where('batchId', $b->id)->where('status', 'active');
        $hasWork = fn () => $words()->exists() || StudioFbGroup::active()->where('finderBatchId', $b->id)->where('joinStatus', 'queued')->exists();
        $brandOk = fn () => StudioBrand::active()->whereKey($b->brandId)->exists();
        switch ((string) $request->input('action')) {
            case 'start':
            case 'resume':
                if (! in_array($b->status, ['draft', 'paused'], true)) {
                    return $this->fail('This batch is not waiting to start.');
                }
                if (! $brandOk()) {
                    return $this->fail('Its company was removed, so the batch cannot run.');
                }
                if (! $hasWork()) {
                    return $this->fail('Add the search words first: what the groups are about, like "rice farming".');
                }
                $b->update(['status' => 'running', 'startedAt' => $b->startedAt ?: $now, 'pausedAt' => null]);

                return $this->ok(null, $request->input('action') === 'start'
                    ? 'Started. The extension searches Facebook for its words at its next turn, inside your sharing hours.'
                    : 'Running again.');
            case 'pause':
                if ($b->status !== 'running') {
                    return $this->fail('This batch is not running.');
                }
                $b->update(['status' => 'paused', 'pausedAt' => $now]);

                return $this->ok(null, 'Paused: nothing is searched or joined for it. Join requests already sent are still followed.');
            case 'again':
                if ($b->status !== 'done') {
                    return $this->fail('Only a finished batch can run again.');
                }
                if (! $brandOk()) {
                    return $this->fail('Its company was removed, so the batch cannot run.');
                }
                if (! $words()->exists()) {
                    return $this->fail('Add the search words first: what the groups are about, like "rice farming".');
                }
                // its words are searched again from the start (the groups already found are never added twice)
                $words()->update(['lastSearchedAt' => null]);
                $b->update(['status' => 'running', 'finishedAt' => null, 'finishReason' => null, 'pausedAt' => null, 'nextAt' => null]);

                return $this->ok(null, 'Running again: its words are searched again, and the new groups that fit are joined.');
            case 'delete':
                DB::transaction(function () use ($b) {
                    StudioGroupSearch::active()->where('batchId', $b->id)->update(['delete_status' => 'deleted']);
                    // its groups stay on their lists; the ones still waiting are not joined
                    StudioFbGroup::active()->where('finderBatchId', $b->id)->where('joinStatus', 'queued')
                        ->update(['joinStatus' => 'skipped', 'joinError' => 'Not joined: its Group finder batch was removed.']);
                    $b->update(['delete_status' => 'deleted', 'status' => $b->status === 'running' ? 'paused' : $b->status]);
                });

                return $this->ok(null, 'Removed. The groups it found stay on the Groups page; the ones still waiting are not joined.');
        }

        return $this->fail('Unknown action.');
    }

    /** A batch's search words: {batchId, term} adds one; {id, action: delete | pause | resume} changes one. */
    public function terms(Request $request)
    {
        if (! $this->ready()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $uid = $this->uid();
        if ($request->filled('id')) {
            $t = StudioGroupSearch::active()->forUser($uid)->find((int) $request->input('id'));
            if (! $t) {
                return $this->fail('Those search words were not found.', 404);
            }
            switch ((string) $request->input('action')) {
                case 'delete':
                    $t->update(['delete_status' => 'deleted']);

                    return $this->ok(null, 'Removed. The groups it found stay on the list.');
                case 'pause':
                    $t->update(['status' => 'paused']);

                    return $this->ok(null, 'Paused: Facebook is not searched for these words.');
                case 'resume':
                    $t->update(['status' => 'active']);

                    return $this->ok(null, 'Resumed.');
            }

            return $this->fail('Unknown action.');
        }
        $v = Validator::make($request->all(), [
            'batchId' => 'required|integer',
            'term' => 'required|string|min:2|max:120',
        ], [
            'batchId.required' => 'Which batch are these words for?',
            'term.required' => 'Type the words to search Facebook groups for.',
            'term.min' => 'Use at least 2 letters.',
            'term.max' => 'Keep the search words under 120 characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $b = $this->own($request->input('batchId'));
        if (! $b) {
            return $this->fail('That batch was not found.', 404);
        }
        $term = trim(preg_replace('/\s+/u', ' ', (string) $request->input('term')));
        $mine = StudioGroupSearch::active()->forUser($uid)->where('batchId', $b->id)->get(['term']);
        if ($mine->contains(fn ($t) => mb_strtolower($t->term) === mb_strtolower($term))) {
            return $this->fail('"' . $term . '" is already in this batch.');
        }
        if ($mine->count() >= StudioGroupFinder::TERMS_MAX) {
            return $this->fail('At most ' . StudioGroupFinder::TERMS_MAX . ' search words per batch. Remove one first.');
        }
        $t = StudioGroupSearch::create(['usersId' => $uid, 'brandId' => $b->brandId, 'batchId' => $b->id, 'term' => $term, 'status' => 'active', 'delete_status' => 'active']);

        return $this->ok(['id' => $t->id], 'Added. ' . match ($b->status) {
            'running' => 'Facebook is searched for it at the extension\'s next search turn (inside your sharing hours).',
            'done' => 'The batch is finished: press "Run again" to search its words.',
            default => 'It is searched once the batch runs.',
        });
    }
}
