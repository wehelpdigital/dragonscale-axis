<?php

namespace App\Http\Controllers\Facebook;

use App\Http\Controllers\Controller;
use App\Models\FbfIndustry;
use App\Models\FbfPerson;
use App\Models\StudioFbGroup;
use App\Services\FbFriends\FbFriendPace;
use App\Services\FbFriends\FbFriendReports;
use App\Services\FbFriends\FbFriends;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Facebook > Friend finder (2026-12-17): the moving flow with its live numbers, the
 * people found, the Reports tab and the Settings (pace, hours, the AI score needed,
 * when unanswered requests are cancelled, the industries and their groups). The
 * extension's side is FbFriends (through /api/studio-share/v1/*).
 */
class FbFriendsController extends Controller
{
    private function uid(): int
    {
        return (int) Auth::id();
    }

    private function ok($data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }

    private function routes(): array
    {
        return [
            'index' => route('fb-friends.index'), 'data' => route('fb-friends.data'), 'switch' => route('fb-friends.switch'),
            'people' => route('fb-friends.people'), 'peopleData' => route('fb-friends.people-data'), 'peopleAction' => route('fb-friends.people-action'),
            'reports' => route('fb-friends.reports'), 'reportsData' => route('fb-friends.reports-data'),
            'settings' => route('fb-friends.settings'), 'settingsSave' => route('fb-friends.settings-save'), 'industrySave' => route('fb-friends.industry-save'),
            'groups' => route('studio-groups.index'), 'studioSettings' => route('studio-settings.index'), 'download' => route('studio-share.download'),
        ];
    }

    private function page(string $view, string $tab, array $extra = [])
    {
        if (! FbFriends::installed()) {
            return view('facebook-friends.' . $view, ['installed' => false, 'tab' => $tab, 'pageData' => ['routes' => $this->routes()]]);
        }
        $uid = $this->uid();
        FbFriends::syncIndustries($uid);

        return view('facebook-friends.' . $view, array_merge([
            'installed' => true,
            'tab' => $tab,
            'pageData' => array_merge([
                'routes' => $this->routes(),
                'industries' => FbFriends::industries($uid)->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'status' => $i->status])->values(),
            ], $extra),
        ]));
    }

    private function industryFilter(Request $request): ?int
    {
        $id = (int) $request->input('industry');

        return $id > 0 && FbfIndustry::active()->forUser($this->uid())->whereKey($id)->exists() ? $id : null;
    }

    // ------------------------------------------------------------------
    // The flow
    // ------------------------------------------------------------------

    public function index()
    {
        return $this->page('index', 'flow');
    }

    public function data(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
        }
        $uid = $this->uid();
        $now = FbFriends::now();
        FbFriends::expireStale($uid, $now);
        $industry = $this->industryFilter($request);

        return $this->ok([
            'status' => FbFriendReports::status($uid, $now),
            'flow' => FbFriendReports::flow($uid, $industry),
            'industries' => FbFriendReports::industries($uid),
            'log' => FbFriendReports::log($uid),
            'at' => $now->format('g:i A'),
        ]);
    }

    /** On / off, pause / resume, and the industry worked on now. */
    public function switch(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'action' => 'required|in:on,off,pause,resume,industry',
            'days' => 'nullable|integer|min:1|max:30',
            'industryId' => 'nullable|integer',
        ], ['action.in' => 'Unknown action.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $now = FbFriends::now();
        $s = FbFriends::settings($uid);

        switch ($request->input('action')) {
            case 'on':
                if (! FbfIndustry::active()->forUser($uid)->where('status', 'active')->exists()) {
                    return $this->fail('No industry to work on yet: join Facebook groups for a company (Studio > Groups), then switch this on.');
                }
                $s->forceFill(['enabled' => true, 'startedAt' => $s->startedAt ?: $now])->save();
                FbFriends::log($uid, 'switch', 'Switched on.');

                return $this->ok(null, 'Switched on. It starts slowly: a few friend requests a day for the first ' . FbFriendPace::cfg($s)['warmupDays'] . ' days.');
            case 'off':
                $s->forceFill(['enabled' => false])->save();
                FbFriends::log($uid, 'switch', 'Switched off.');

                return $this->ok(null, 'Switched off. Nothing more is sent; the people found are kept.');
            case 'pause':
                $days = (int) ($request->input('days') ?: 3);
                $s->forceFill(['pausedUntil' => $now->copy()->addDays($days), 'pauseReason' => 'Paused by you for ' . $days . ' day(s).'])->save();
                FbFriends::log($uid, 'pause', 'Paused by you for ' . $days . ' day(s).');

                return $this->ok(null, 'Paused for ' . $days . ' day(s).');
            case 'resume':
                // after a Facebook limit the warm-up starts again from today (never from a later day)
                $fill = ['pausedUntil' => null, 'pauseReason' => null, 'nextRequestAt' => null];
                if ($s->startedAt && $s->startedAt->gt($now)) {
                    $fill['startedAt'] = $now;
                }
                $s->forceFill($fill)->save();
                FbFriends::log($uid, 'resume', 'Started again by you.');

                return $this->ok(null, $s->lastLimitAt && $s->lastLimitAt->gt($now->copy()->subDays(14))
                    ? 'Started again. Facebook showed a limit not long ago: the warm-up starts again, slowly.' : 'Started again.');
            case 'industry':
                $industry = FbfIndustry::active()->forUser($uid)->find((int) $request->input('industryId'));
                if (! $industry) {
                    return $this->fail('That industry was not found.', 404);
                }
                $industry->forceFill(['status' => 'active', 'poolDoneAt' => null, 'lastUsedAt' => $now])->save();
                $s->forceFill(['currentIndustryId' => $industry->id])->save();
                FbFriends::log($uid, 'rotate', 'You picked ' . $industry->name . ' to work on now.');

                return $this->ok(null, 'Working on ' . $industry->name . ' now.');
        }

        return $this->fail('Unknown action.');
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
            'statuses' => FbfPerson::STATUSES,
            'status' => (string) $request->input('status', ''),
        ]);
    }

    public function peopleData(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
        }
        $uid = $this->uid();
        $q = FbfPerson::active()->forUser($uid)->with(['industry:id,name', 'group:id,name']);
        if ($id = $this->industryFilter($request)) {
            $q->where('industryId', $id);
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
                'industry' => optional($p->industry)->name, 'group' => optional($p->group)->name,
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
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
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
        $done = 0;
        foreach (FbfPerson::active()->forUser($uid)->whereIn('id', $request->input('ids'))->get() as $p) {
            if ($action === 'skip' && in_array($p->status, ['found', 'looked', 'queued', 'failed'], true)) {
                $p->forceFill(['status' => 'skipped', 'skipReason' => 'Left out by you.', 'stepAt' => null])->save();
                $done++;
            } elseif ($action === 'send' && in_array($p->status, ['skipped', 'looked'], true) && $p->lookedAt
                && ! in_array($p->relation, ['friends', 'pending', 'incoming', 'self'], true)) {
                $p->forceFill(['status' => 'queued', 'skipReason' => null, 'attempts' => 0, 'lastError' => null,
                    'score' => $p->score ?? FbFriendPace::cfg(FbFriends::settings($uid))['scoreMin']])->save();
                $done++;
            } elseif ($action === 'reread' && in_array($p->status, ['failed', 'skipped'], true)) {
                $p->forceFill(['status' => 'found', 'skipReason' => null, 'attempts' => 0, 'lastError' => null, 'score' => null, 'scoredAt' => null, 'lookedAt' => null])->save();
                $done++;
            }
        }
        if (! $done) {
            return $this->fail('Nothing changed: that cannot be done for the people picked.');
        }

        return $this->ok(['changed' => $done], [
            'skip' => $done . ' left out: no friend request goes to them.',
            'send' => $done . ' in line for a friend request (within the day\'s count).',
            'reread' => $done . ' to be read again.',
        ][$action]);
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    public function reports()
    {
        return $this->page('reports', 'reports', ['ranges' => FbFriendReports::RANGES]);
    }

    public function reportsData(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
        }

        return $this->ok(FbFriendReports::reports($this->uid(), (int) $request->input('days', 30), $this->industryFilter($request), FbFriends::now()));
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
            'list' => FbFriendReports::industries($uid),
            'self' => $s->selfName ? ['name' => $s->selfName, 'url' => $s->selfKey ? FbFriends::profileUrl($s->selfKey) : null] : null,
        ]);
    }

    public function settingsSave(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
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
            'scansPerDay' => 'required|integer|min:1|max:6',
            'looksPerDay' => 'required|integer|min:5|max:60',
            'checksPerDay' => 'required|integer|min:5|max:60',
        ], [
            'dailyMax.max' => 'At most ' . $max . ' friend requests a day.',
            'dailyMin.max' => 'At most ' . $max . ' friend requests a day.',
            'dayStart.regex' => 'Pick a start time.', 'dayEnd.regex' => 'Pick an end time.',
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
        $s = FbFriends::settings($this->uid());
        $s->forceFill($d)->save();
        FbFriends::log($this->uid(), 'settings', 'Settings saved.');

        return $this->ok(['settings' => FbFriendPace::cfg($s->fresh())], 'Settings saved.');
    }

    /** An industry's words for the AI, its groups, on / paused, or the order they are worked on. */
    public function industrySave(Request $request): JsonResponse
    {
        if (! FbFriends::installed()) {
            return $this->fail('The friend finder is not installed on this server yet (php artisan migrate).');
        }
        $uid = $this->uid();
        if ($request->has('order')) {
            $ids = array_values(array_filter(array_map('intval', (array) $request->input('order'))));
            $own = FbfIndustry::active()->forUser($uid)->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();
            foreach ($ids as $i => $id) {
                if (in_array($id, $own, true)) {
                    FbfIndustry::whereKey($id)->update(['sortOrder' => $i + 1]);
                }
            }

            return $this->ok(null, 'Order saved.');
        }
        $v = Validator::make($request->all(), [
            'id' => 'required|integer',
            'name' => 'required|string|max:120',
            'lookFor' => 'nullable|string|max:1500',
            'status' => 'required|in:active,paused',
            'allGroups' => 'required|boolean',
            'groupIds' => 'nullable|array|max:500',
            'groupIds.*' => 'integer',
        ], ['name.required' => 'Give the industry a name.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $industry = FbfIndustry::active()->forUser($uid)->find((int) $request->input('id'));
        if (! $industry) {
            return $this->fail('That industry was not found.', 404);
        }
        $groupIds = null;
        if (! $request->boolean('allGroups')) {
            $groupIds = StudioFbGroup::active()->forUser($uid)->where('brandId', $industry->brandId)->whereIn('id', (array) $request->input('groupIds', []))
                ->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
            if (! $groupIds) {
                return $this->fail('Tick at least one group, or use all of the company\'s groups.');
            }
        }
        $industry->forceFill([
            'name' => trim((string) $request->input('name')),
            'lookFor' => trim((string) $request->input('lookFor')) ?: null,
            'status' => $request->input('status'),
            'groupIds' => $groupIds,
        ])->save();

        return $this->ok(null, 'Saved ' . $industry->name . '.');
    }
}
