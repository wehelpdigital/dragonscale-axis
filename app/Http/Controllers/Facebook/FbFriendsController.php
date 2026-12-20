<?php

namespace App\Http\Controllers\Facebook;

use App\Http\Controllers\Controller;
use App\Models\FbfBatch;
use App\Models\FbfFriend;
use App\Models\FbfPerson;
use App\Models\FbfSetting;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Services\FbFriends\FbFriendPace;
use App\Services\FbFriends\FbFriendReports;
use App\Services\FbFriends\FbFriendRules;
use App\Services\FbFriends\FbFriends;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Facebook > Friend finder (2026-12-17; in batches since 2026-12-18): the batches (make
 * one, pick its groups by company, say who to look for and the goal, run it), each batch's
 * own page (its moving flow, goal, days, groups and log), the people found, the Reports tab
 * and the Settings (pace, hours, when unanswered requests are cancelled, who gets a
 * request). Since 2026-12-20 in two divisions, influencers in groups and friends of friends
 * (topics instead of groups): one batch of each runs at a time, sharing the day's number.
 * The extension's side is FbFriends (through /api/studio-share/v1/*).
 */
class FbFriendsController extends Controller
{
    private const NOT_INSTALLED = 'The friend finder is not installed on this server yet (php artisan migrate).';

    private function uid(): int
    {
        return (int) Auth::id();
    }

    private function ok($data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422, $data = null): JsonResponse
    {
        return response()->json(array_filter(['success' => false, 'message' => $message, 'data' => $data], fn ($v) => $v !== null), $status);
    }

    private function routes(): array
    {
        return [
            'index' => route('fb-friends.index'), 'data' => route('fb-friends.data'), 'switch' => route('fb-friends.switch'),
            'batch' => route('fb-friends.batch'), 'batchData' => route('fb-friends.batch-data'),
            'batchSave' => route('fb-friends.batch-save'), 'batchAction' => route('fb-friends.batch-action'),
            'people' => route('fb-friends.people'), 'peopleData' => route('fb-friends.people-data'), 'peopleAction' => route('fb-friends.people-action'),
            'reports' => route('fb-friends.reports'), 'reportsData' => route('fb-friends.reports-data'),
            'settings' => route('fb-friends.settings'), 'settingsSave' => route('fb-friends.settings-save'),
            'groups' => route('studio-groups.index'), 'studioSettings' => route('studio-settings.index'), 'download' => route('studio-share.download'),
        ];
    }

    private function page(string $view, string $tab, array $extra = [])
    {
        if (! FbFriends::installed()) {
            return view('facebook-friends.' . $view, ['installed' => false, 'tab' => $tab, 'pageData' => ['routes' => $this->routes()]]);
        }
        $uid = $this->uid();

        return view('facebook-friends.' . $view, [
            'installed' => true,
            'tab' => $tab,
            'pageData' => array_merge([
                'routes' => $this->routes(),
                'batches' => FbfBatch::active()->forUser($uid)->orderByDesc('id')->get(['id', 'name', 'status', 'source'])
                    ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'status' => $b->status, 'source' => $b->source])->values(),
                'sources' => FbfBatch::SOURCES,
            ], in_array($view, ['index', 'batch'], true) ? $this->formData($uid) : [], $extra),
        ]);
    }

    /** What the batch form needs: the groups by company, the topics, the goals, each division's numbers, the words for the AI by company. */
    private function formData(int $uid): array
    {
        $companies = FbFriendReports::companies($uid);
        $brands = StudioBrand::active()->whereIn('id', collect($companies)->pluck('id')->filter())->get()->keyBy('id');
        $c = FbFriendPace::cfg(FbFriends::settings($uid));

        return ['form' => [
            'companies' => $companies,
            'goals' => FbfBatch::GOALS,
            'defaults' => ['groups' => FbFriendRules::needs(null, $c), 'friends' => FbFriendRules::needs(new FbfBatch(['source' => 'friends']), $c)],
            'lookFor' => $brands->map(fn ($b) => FbFriends::lookForBrands([$b]))->all(),
            'topics' => array_keys(FbFriendRules::TOPICS),
            'friendsKnown' => FbfFriend::active()->forUser($uid)->count(),
        ]];
    }

    /** One division, when the request names one. */
    private function sourceFilter(Request $request): ?string
    {
        $source = (string) $request->input('source');

        return array_key_exists($source, FbfBatch::SOURCES) ? $source : null;
    }

    private function batchFilter(Request $request): ?int
    {
        $id = (int) $request->input('batch');

        return $id > 0 && FbfBatch::active()->forUser($this->uid())->whereKey($id)->exists() ? $id : null;
    }

    private function findBatch($id): ?FbfBatch
    {
        return FbfBatch::active()->forUser($this->uid())->find((int) $id);
    }

    // ------------------------------------------------------------------
    // Batches
    // ------------------------------------------------------------------

    public function index()
    {
        return $this->page('index', 'batches');
    }

    public function data(): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $uid = $this->uid();
        $now = FbFriends::now();
        FbFriends::expireStale($uid, $now);

        return $this->ok([
            'status' => FbFriendReports::status($uid, $now),
            'batches' => FbFriendReports::batches($uid, $now),
            'log' => FbFriendReports::log($uid),
            'at' => $now->format('g:i A'),
        ]);
    }

    /** One batch's own page: /fb-friends-batch?id=N */
    public function batch(Request $request)
    {
        if (FbFriends::installed() && ! $this->findBatch($request->input('id'))) {
            return redirect()->route('fb-friends.index')->with('error', 'That batch was not found.');
        }

        return $this->page('batch', 'batches', ['batchId' => (int) $request->input('id')]);
    }

    public function batchData(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $b = $this->findBatch($request->input('id'));
        if (! $b) {
            return $this->fail('That batch was not found.', 404);
        }
        $uid = $this->uid();
        $now = FbFriends::now();
        FbFriends::expireStale($uid, $now);

        return $this->ok(FbFriendReports::batch($uid, $b, $now) + [
            'status' => FbFriendReports::status($uid, $now),
            'at' => $now->format('g:i A'),
        ]);
    }

    /**
     * Make a batch or change one: its division (set when it is made), name, goal, groups
     * (from any company) or topics, who to look for, and its own numbers for who gets a
     * request. Run it too when asked. People already read are judged by the new numbers.
     */
    public function batchSave(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'source' => 'nullable|in:' . implode(',', array_keys(FbfBatch::SOURCES)),
            'name' => 'required|string|max:120',
            'goalKind' => 'required|in:' . implode(',', array_keys(FbfBatch::GOALS)),
            'goalTarget' => 'nullable|required_unless:goalKind,none|integer|min:1|max:100000000',
            'lookFor' => 'nullable|string|max:1500',
            'groupIds' => 'nullable|array|max:500',
            'groupIds.*' => 'integer',
            'topics' => 'nullable|array|max:12',
            'topics.*' => 'string|max:60',
            'scoreMin' => 'nullable|integer|min:0|max:100',
            'minFollowers' => 'nullable|integer|min:0|max:10000000',
            'minFriends' => 'nullable|integer|min:0|max:5000',
            'needPro' => 'nullable|boolean',
            'minPostsWeek' => 'nullable|numeric|min:0|max:50',
            'run' => 'nullable|boolean',
            'replace' => 'nullable|boolean',
        ], [
            'name.required' => 'Give the batch a name.',
            'goalTarget.required_unless' => 'Say how many: the goal needs a number.',
            'goalTarget.min' => 'The goal needs a number of at least 1.',
            'goalKind.in' => 'Pick a goal.',
            'source.in' => 'Pick where the people come from.',
            'topics.max' => 'At most 12 topics.',
            'topics.*.max' => 'A topic is a word or a few, at most 60 letters.',
            'minFriends.max' => 'Facebook allows at most 5,000 friends.',
            'minPostsWeek.max' => 'At most 50 posts a week.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $batch = null;
        if ($request->filled('id')) {
            $batch = $this->findBatch($request->input('id'));
            if (! $batch) {
                return $this->fail('That batch was not found.', 404);
            }
        }
        $name = trim((string) $request->input('name'));
        $twin = FbfBatch::active()->forUser($uid)->where('name', $name)->when($batch, fn ($q) => $q->where('id', '!=', $batch->id))->exists();
        if ($twin) {
            return $this->fail('You have a batch called ' . $name . ' already. Give this one another name.');
        }
        $source = $batch ? $batch->source : ($this->sourceFilter($request) ?? 'groups');
        $friends = $source === 'friends';
        $topics = [];
        foreach ((array) $request->input('topics') as $t) {
            $t = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $t)));
            if ($t !== '' && ! in_array(mb_strtolower($t), array_map('mb_strtolower', $topics), true)) {
                $topics[] = $t;
            }
        }
        $groups = $friends ? collect() : FbFriends::joinedGroups($uid)->whereIn('id', (array) $request->input('groupIds'))->get(['id', 'brandId']);
        if ($friends ? ! $topics : $groups->isEmpty()) {
            return $this->fail($friends ? 'Pick at least one topic, or type your own.'
                : ($request->input('groupIds') ? 'Tick at least one group you have joined.' : 'Tick at least one group to search.'));
        }
        $lookFor = trim((string) $request->input('lookFor'));
        if ($lookFor === '' && ! $friends) {
            $lookFor = FbFriends::lookForBrands(StudioBrand::active()->whereIn('id', $groups->pluck('brandId')->filter()->unique())->ordered()->get());
        }
        $kind = (string) $request->input('goalKind');
        $fill = [
            'name' => $name,
            'goalKind' => $kind,
            'goalTarget' => $kind === 'none' ? null : (int) $request->input('goalTarget'),
            'lookFor' => $lookFor !== '' ? mb_substr($lookFor, 0, 1500) : null,
            'groupIds' => $groups->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'topics' => $topics ?: null,
            'scoreMin' => $request->filled('scoreMin') ? (int) $request->input('scoreMin') : null,
            'minFollowers' => $request->filled('minFollowers') ? (int) $request->input('minFollowers') : null,
            'minFriends' => $friends && $request->filled('minFriends') ? (int) $request->input('minFriends') : null,
            'needPro' => $request->filled('needPro') ? $request->boolean('needPro') : null,
            'minPostsWeek' => $request->filled('minPostsWeek') ? round((float) $request->input('minPostsWeek'), 1) : null,
        ];
        if ($batch) {
            $batch->forceFill($fill)->save();
            FbFriends::log($uid, 'batch', 'Changed the batch ' . $batch->name . '.', null, (int) $batch->id);
            $message = 'Saved ' . $batch->name . '.' . FbFriendRules::changed(FbFriendRules::rejudge($uid, FbFriendPace::cfg(FbFriends::settings($uid)), $batch));
        } else {
            $batch = FbfBatch::create($fill + ['usersId' => $uid, 'source' => $source, 'status' => 'draft', 'delete_status' => 'active']);
            $n = count($fill['groupIds']);
            FbFriends::log($uid, 'batch', 'Made the batch ' . $batch->name . ' (' . ($friends ? 'friends of friends: ' . implode(', ', $topics) : $n . ' group' . ($n === 1 ? '' : 's')) . ').', null, (int) $batch->id);
            $message = 'Made ' . $batch->name . '.';
        }
        if ($request->boolean('run') && $batch->status !== 'running') {
            return $this->run($batch, $request->boolean('replace'), $message . ' ');
        }

        return $this->ok(['id' => $batch->id, 'url' => route('fb-friends.batch', ['id' => $batch->id])], $message);
    }

    /** Run, pause, end or delete a batch. */
    public function batchAction(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $v = Validator::make($request->all(), [
            'id' => 'required|integer',
            'action' => 'required|in:run,pause,end,delete',
            'replace' => 'nullable|boolean',
        ], ['action.in' => 'Unknown action.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $b = $this->findBatch($request->input('id'));
        if (! $b) {
            return $this->fail('That batch was not found.', 404);
        }
        $uid = $this->uid();
        $now = FbFriends::now();

        switch ($request->input('action')) {
            case 'run':
                if ($b->status === 'running') {
                    return $this->ok(['id' => $b->id], $b->name . ' is running already.');
                }

                return $this->run($b, $request->boolean('replace'));
            case 'pause':
                if ($b->status !== 'running') {
                    return $this->fail($b->name . ' is not running.');
                }
                $b->forceFill(['status' => 'paused', 'pausedAt' => $now, 'finishReason' => null])->save();
                FbFriends::log($uid, 'pause', $b->name . ' paused by you.', null, (int) $b->id);

                return $this->ok(['id' => $b->id], 'Paused ' . $b->name . '. Its requests already sent are still checked; nothing new goes out until a batch runs.');
            case 'end':
                if ($b->status === 'done') {
                    return $this->fail($b->name . ' is finished already.');
                }
                FbFriends::finish($b, $now, 'Ended by you.');

                return $this->ok(['id' => $b->id], 'Ended ' . $b->name . '. Its requests already sent are still checked and cancelled in time.');
            case 'delete':
                if ($b->status === 'running') {
                    return $this->fail('Pause or end ' . $b->name . ' before deleting it.');
                }
                $b->forceFill(['delete_status' => 'deleted'])->save();
                FbFriends::log($uid, 'batch', 'Deleted the batch ' . $b->name . '. The people it found are kept.', null, (int) $b->id);

                return $this->ok(null, 'Deleted ' . $b->name . '. The people it found are kept (People).');
        }

        return $this->fail('Unknown action.');
    }

    /**
     * Runs a batch: one of each division at a time, so another running one of the same
     * division is paused, but only when the admin said so ($replace); otherwise 409 with
     * the batch running, to ask first. The other division's batch keeps running beside it.
     */
    private function run(FbfBatch $b, bool $replace, string $before = ''): JsonResponse
    {
        $uid = $this->uid();
        $now = FbFriends::now();
        if ($b->fromFriends() ? ! $b->topicList() : ! FbFriends::batchGroups($b)->exists()) {
            return $this->fail($before . ($b->fromFriends() ? 'It has no topic: edit it and pick some.' : 'None of its groups is joined: edit it and tick the groups to search.'));
        }
        if (FbFriends::goal($b)['reached']) {
            return $this->fail($before . 'Its goal is reached already: raise the goal to run it again.');
        }

        return DB::transaction(function () use ($b, $replace, $uid, $now, $before) {
            $s = FbfSetting::for($uid);
            FbfSetting::whereKey($s->id)->lockForUpdate()->first(); // one run at a time, even from two tabs
            $others = FbfBatch::active()->forUser($uid)->where('status', 'running')->where('source', $b->source)->where('id', '!=', $b->id)->get();
            $division = FbfBatch::SOURCES[$b->source]['label'] ?? 'this division';
            if ($others->isNotEmpty() && ! $replace) {
                $o = $others->first();

                return $this->fail($before . $o->name . ' is running. One batch of ' . $division . ' runs at a time.', 409,
                    ['id' => $b->id, 'running' => ['id' => $o->id, 'name' => $o->name, 'division' => $division]]);
            }
            foreach ($others as $o) {
                $o->forceFill(['status' => 'paused', 'pausedAt' => $now, 'finishReason' => null])->save();
                FbFriends::log($uid, 'pause', $o->name . ' paused: ' . $b->name . ' runs now.', null, (int) $o->id);
            }
            $first = ! $b->startedAt;
            $b->forceFill(['status' => 'running', 'startedAt' => $b->startedAt ?: $now, 'lastRunAt' => $now, 'pausedAt' => null,
                'finishedAt' => null, 'finishReason' => null])->save();
            $s->forceFill(['enabled' => true, 'startedAt' => $s->startedAt ?: $now])->save();
            FbFriends::log($uid, 'run', ($first ? 'Started ' : 'Running again: ') . $b->name . '.', null, (int) $b->id);
            $c = FbFriendPace::cfg($s->fresh());
            $warm = FbFriendPace::warmup($s->fresh(), $c, $now) < 1;
            $beside = FbFriends::running($uid, $b->fromFriends() ? 'groups' : 'friends');

            return $this->ok(['id' => $b->id, 'url' => route('fb-friends.batch', ['id' => $b->id]), 'paused' => $others->pluck('name')->all()],
                $before . 'Running ' . $b->name . ($others->isNotEmpty() ? ' (' . $others->pluck('name')->implode(', ') . ' paused)' : '') . '.'
                . ($beside ? ' It runs beside ' . $beside->name . ': they share the day\'s friend requests.' : '')
                . ($warm ? ' It starts slowly: a few friend requests a day for the first ' . $c['warmupDays'] . ' days.' : ''));
        });
    }

    /** Pause everything for some days, or start again (after a pause or a Facebook limit). */
    public function switch(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $v = Validator::make($request->all(), [
            'action' => 'required|in:pause,resume',
            'days' => 'nullable|integer|min:1|max:30',
        ], ['action.in' => 'Unknown action.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $now = FbFriends::now();
        $s = FbFriends::settings($uid);

        if ($request->input('action') === 'pause') {
            $days = (int) ($request->input('days') ?: 3);
            $s->forceFill(['pausedUntil' => $now->copy()->addDays($days), 'pauseReason' => 'Paused by you for ' . $days . ' day(s).'])->save();
            FbFriends::log($uid, 'pause', 'Everything paused by you for ' . $days . ' day(s).');

            return $this->ok(null, 'Paused for ' . $days . ' day(s): nothing is read, sent or checked until then.');
        }
        // after a Facebook limit the warm-up starts again from today (never from a later day)
        $fill = ['pausedUntil' => null, 'pauseReason' => null, 'nextRequestAt' => null];
        if ($s->startedAt && $s->startedAt->gt($now)) {
            $fill['startedAt'] = $now;
        }
        $s->forceFill($fill)->save();
        FbFriends::log($uid, 'resume', 'Started again by you.');

        return $this->ok(null, $s->lastLimitAt && $s->lastLimitAt->gt($now->copy()->subDays(14))
            ? 'Started again. Facebook showed a limit not long ago: the warm-up starts again, slowly.' : 'Started again.');
    }

    // ------------------------------------------------------------------
    // People
    // ------------------------------------------------------------------

    public function people(Request $request)
    {
        $uid = $this->uid();
        $groups = FbFriends::installed()
            ? StudioFbGroup::forUser($uid)->whereIn('id', FbfPerson::active()->forUser($uid)->whereNotNull('groupId')->distinct()->pluck('groupId'))->orderBy('name')->get(['id', 'name'])
                ->map(fn ($g) => ['id' => $g->id, 'name' => $g->name ?: 'A Facebook group'])->values()
            : collect();

        return $this->page('people', 'people', [
            'groups' => $groups,
            'why' => FbfPerson::SKIP_CODES,
            'source' => (string) $this->sourceFilter($request),
            'statuses' => FbfPerson::STATUSES,
            'status' => (string) $request->input('status', ''),
            'batch' => (int) $request->input('batch', 0),
        ]);
    }

    public function peopleData(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $uid = $this->uid();
        $q = FbfPerson::active()->forUser($uid)->with(['batch:id,name,source', 'group:id,name', 'friend:id,name']);
        if ($id = $this->batchFilter($request)) {
            $q->where('batchId', $id);
        }
        if ($source = $this->sourceFilter($request)) {
            $q->whereIn('batchId', FbfBatch::forUser($uid)->where('source', $source)->select('id'));
        }
        if (array_key_exists((string) $request->input('why'), FbfPerson::SKIP_CODES)) {
            $q->where('status', 'skipped')->where('skipCode', (string) $request->input('why'));
        }
        if ($request->filled('group')) {
            $q->where('groupId', (int) $request->input('group'));
        }
        $status = (string) $request->input('status', '');
        $sets = [
            'waiting' => ['requested', 'unsure'], 'toRead' => ['found', 'looking'], 'toSend' => ['queued', 'requesting'],
            'ended' => ['cancelled', 'declined'],
        ];
        if (isset($sets[$status])) {
            $q->whereIn('status', $sets[$status]);
        } elseif (array_key_exists($status, FbfPerson::STATUSES)) {
            $q->where('status', $status);
        }
        if ($request->filled('score')) {
            $q->where('score', '>=', max(0, min(100, (int) $request->input('score'))));
        }
        if ($request->filled('q')) {
            $words = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr(trim((string) $request->input('q')), 0, 80)) . '%';
            $q->where(fn ($w) => $w->where('name', 'like', $words)->orWhere('bio', 'like', $words)->orWhere('work', 'like', $words)->orWhere('category', 'like', $words));
        }
        $sort = (string) $request->input('sort', 'recent');
        match ($sort) {
            'score' => $q->orderByRaw('score is null')->orderByDesc('score'),
            'followers' => $q->orderByRaw('followers is null')->orderByDesc('followers'),
            'posts' => $q->orderByRaw('postsWeek is null')->orderByDesc('postsWeek'),
            'active' => $q->orderByDesc('postsSeen')->orderByDesc('commentsSeen'),
            default => $q->orderByDesc('updated_at'),
        };
        $q->orderByDesc('id');
        $page = $q->paginate(50);
        $tz = 'Asia/Manila';
        $when = fn ($d) => $d ? $d->copy()->timezone($tz)->format('M j, g:i A') : null;

        return $this->ok([
            'rows' => collect($page->items())->map(fn (FbfPerson $p) => [
                'id' => $p->id, 'name' => $p->name ?: 'Someone on Facebook', 'url' => $p->profileUrl ?: FbFriends::profileUrl($p->fbKey),
                'batch' => optional($p->batch)->name, 'group' => optional($p->group)->name, 'friendOf' => optional($p->friend)->name,
                'mutual' => $p->mutualFriends, 'topics' => $p->topics ?: [], 'postsWeek' => $p->postsWeek, 'weeksPosted' => $p->weeksPosted,
                'lastPost' => $p->lastPostAt ? $p->lastPostAt->copy()->timezone($tz)->format('M j') : null, 'read' => $p->lookedAt !== null,
                'status' => $p->status, 'statusLabel' => FbfPerson::STATUSES[$p->status] ?? ucfirst($p->status), 'statusClass' => FbfPerson::STATUS_CLASS[$p->status] ?? 'bg-light text-dark',
                'followers' => $p->followers, 'friends' => $p->friendsCount, 'creator' => (bool) $p->creator, 'category' => $p->category,
                'bio' => $p->bio ? mb_substr($p->bio, 0, 160) : null, 'work' => $p->work, 'location' => $p->location,
                'posts' => (int) $p->postsSeen, 'comments' => (int) $p->commentsSeen, 'seenText' => $p->seenText ? mb_substr($p->seenText, 0, 200) : null,
                'engagement' => $p->avgEngagement !== null ? round((float) $p->avgEngagement, 1) : null,
                'score' => $p->score, 'influence' => $p->scoreInfluence, 'fit' => $p->scoreFit, 'reason' => $p->scoreReason,
                'skipReason' => $p->skipReason, 'lastError' => $p->lastError,
                'requestedAt' => $when($p->requestedAt), 'acceptedAt' => $when($p->acceptedAt), 'cancelledAt' => $when($p->cancelledAt),
                'nextCheckAt' => $when($p->nextCheckAt), 'seenAt' => $when($p->seenAt),
                'can' => [
                    'skip' => in_array($p->status, ['found', 'looked', 'queued', 'failed'], true),
                    'send' => in_array($p->status, ['skipped', 'looked'], true) && $p->lookedAt !== null && ! in_array($p->relation, ['friends', 'pending', 'incoming', 'self'], true),
                    'reread' => in_array($p->status, ['failed', 'skipped'], true),
                ],
            ])->values(),
            'total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage(),
        ]);
    }

    /** Leave someone out, send to them anyway, or read their profile again. */
    public function peopleAction(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $v = Validator::make($request->all(), [
            'action' => 'required|in:skip,send,reread',
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer',
        ], ['ids.required' => 'Pick someone first.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $action = (string) $request->input('action');
        $c = FbFriendPace::cfg(FbFriends::settings($uid));
        $done = 0;
        foreach (FbfPerson::active()->forUser($uid)->with('batch')->whereIn('id', $request->input('ids'))->get() as $p) {
            if ($action === 'skip' && in_array($p->status, ['found', 'looked', 'queued', 'failed'], true)) {
                $p->forceFill(['status' => 'skipped', 'skipCode' => 'admin', 'skipReason' => 'Left out by you.', 'stepAt' => null])->save();
                $done++;
            } elseif ($action === 'send' && in_array($p->status, ['skipped', 'looked'], true) && $p->lookedAt
                && ! in_array($p->relation, ['friends', 'pending', 'incoming', 'self'], true)) {
                // (forced: changing the numbers later does not take them out again)
                $p->forceFill(['status' => 'queued', 'skipCode' => FbFriendRules::FORCED, 'skipReason' => null, 'attempts' => 0, 'lastError' => null,
                    'score' => $p->score ?? FbFriendRules::needs($p->batch, $c)['scoreMin']])->save();
                $done++;
            } elseif ($action === 'reread' && in_array($p->status, ['failed', 'skipped'], true)) {
                $p->forceFill(['status' => 'found', 'skipCode' => null, 'skipReason' => null, 'attempts' => 0, 'lastError' => null, 'score' => null, 'scoredAt' => null, 'lookedAt' => null])->save();
                $done++;
            }
        }
        if (! $done) {
            return $this->fail('Nothing changed: that cannot be done for the people picked.');
        }

        return $this->ok(['changed' => $done], [
            'skip' => $done . ' left out: no friend request goes to them.',
            'send' => $done . ' in line for a friend request (within the day\'s count, while their batch runs).',
            'reread' => $done . ' to be read again (while their batch runs).',
        ][$action]);
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    public function reports(Request $request)
    {
        return $this->page('reports', 'reports', ['ranges' => FbFriendReports::RANGES, 'batch' => (int) $request->input('batch', 0), 'source' => (string) $this->sourceFilter($request)]);
    }

    public function reportsData(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }

        return $this->ok(FbFriendReports::reports($this->uid(), (int) $request->input('days', 30), $this->batchFilter($request), FbFriends::now(), $this->sourceFilter($request)));
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public function settings()
    {
        if (! FbFriends::installed()) {
            return $this->page('settings', 'settings');
        }
        $uid = $this->uid();
        $s = FbFriends::settings($uid);

        return $this->page('settings', 'settings', [
            'settings' => FbFriendPace::cfg($s),
            'hardMax' => FbFriendPace::HARD_MAX,
            'earliest' => FbFriendPace::EARLIEST, 'latest' => FbFriendPace::LATEST,
            'self' => $s->selfName ? ['name' => $s->selfName, 'url' => $s->selfKey ? FbFriends::profileUrl($s->selfKey) : null] : null,
        ]);
    }

    public function settingsSave(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail(self::NOT_INSTALLED);
        }
        $max = FbFriendPace::HARD_MAX;
        $v = Validator::make($request->all(), [
            'dailyMin' => 'required|integer|min:1|max:' . $max,
            'dailyMax' => 'required|integer|min:1|max:' . $max,
            'dayStart' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'dayEnd' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'gapMin' => 'required|integer|min:3|max:240',
            'gapMax' => 'required|integer|min:3|max:480',
            'restDays' => 'required|integer|min:0|max:3',
            'warmupDays' => 'required|integer|min:0|max:30',
            'cancelAfterDays' => 'required|integer|min:3|max:60',
            'pendingMax' => 'required|integer|min:10|max:200',
            'scoreMin' => 'required|integer|min:0|max:100',
            'minFollowers' => 'required|integer|min:0|max:10000000',
            'needPro' => 'nullable|boolean',
            'minPostsWeek' => 'required|numeric|min:0|max:50',
            'activeWeeks' => 'required|integer|min:1|max:12',
            'fofMinFollowers' => 'required|integer|min:0|max:10000000',
            'fofMinFriends' => 'required|integer|min:0|max:5000',
            'fofNeedPro' => 'nullable|boolean',
            'fofMinPostsWeek' => 'required|numeric|min:0|max:50',
            'fofScoreMin' => 'required|integer|min:0|max:100',
            'listsPerDay' => 'required|integer|min:1|max:6',
            'scansPerDay' => 'required|integer|min:1|max:6',
            'looksPerDay' => 'required|integer|min:5|max:60',
            'checksPerDay' => 'required|integer|min:5|max:60',
        ], [
            'dailyMax.max' => 'At most ' . $max . ' friend requests a day.',
            'dailyMin.max' => 'At most ' . $max . ' friend requests a day.',
            'dayStart.regex' => 'Pick a start time.', 'dayEnd.regex' => 'Pick an end time.',
            'fofMinFriends.max' => 'Facebook allows at most 5,000 friends.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $d = $v->validated();
        if ($d['dailyMax'] < $d['dailyMin']) {
            return $this->fail('The most a day cannot be less than the fewest a day.');
        }
        if ($d['gapMax'] < $d['gapMin']) {
            return $this->fail('The longest gap cannot be shorter than the shortest gap.');
        }
        [$start, $end] = FbFriendPace::hours($d['dayStart'], $d['dayEnd']);
        $d['dayStart'] = $start;
        $d['dayEnd'] = $end;
        $d['needPro'] = $request->boolean('needPro');
        $d['fofNeedPro'] = $request->boolean('fofNeedPro');
        $s = FbFriends::settings($this->uid());
        $s->forceFill($d)->save();
        $c = FbFriendPace::cfg($s->fresh());
        $changed = FbFriendRules::changed(FbFriendRules::rejudge($this->uid(), $c));
        FbFriends::log($this->uid(), 'settings', 'Settings saved.' . $changed);

        return $this->ok(['settings' => $c], 'Settings saved.' . $changed);
    }
}
