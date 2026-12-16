<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupSearch;
use App\Models\StudioGroupShare;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioErrors;
use App\Services\Studio\StudioGroupCampaigns;
use App\Services\Studio\StudioGroupFinder;
use App\Services\Studio\StudioGroupRank;
use App\Services\Studio\StudioGroupShares;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Facebook Groups (2026-12-04): the groups each company targets (the admin's
 * personal Facebook must be a member of each), the settings for sharing the
 * companies' Page posts into them, and the queue of group shares with their
 * words (approve, share now, skip, write again). The "DS AXIS Facebook
 * Sharer" extension does the sharing and checking (StudioGroupShares).
 * Groups and shares are the admin's own; companies are shared.
 */
class StudioGroupsController extends StudioBaseController
{
    private function settings(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->uid());

        // a row made just now has none of the database defaults loaded
        return $s->wasRecentlyCreated ? $s->fresh() : $s;
    }

    private function ownGroup($id): ?StudioFbGroup
    {
        return $id ? StudioFbGroup::active()->forUser($this->uid())->find((int) $id) : null;
    }

    public function index(Request $request)
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }
        $ready = StudioGroupShares::installed();
        $brands = $this->brands();
        $picked = (int) $request->query('brand');
        if (! $brands->contains('id', $picked)) {
            $picked = (int) optional($brands->first())->id;
        }
        $s = $ready ? $this->settings() : null;

        return view('studio.groups', [
            'installed' => $ready,
            'brands' => $brands,
            'brand' => $picked,
            'share' => $s,
            'cfg' => $s ? StudioGroupShares::cfg($s) : null,
            'finder' => $s && StudioGroupFinder::installed(),
            'join' => $s && StudioGroupFinder::installed() ? StudioGroupFinder::cfg($s) : null,
            'ranking' => $s && StudioGroupRank::installed(),
            // 2026-12-16: a group campaign that is on turns the regular group sharing off
            'campaign' => $s ? StudioGroupCampaigns::on($this->uid()) : null,
            'campaigns' => StudioGroupCampaigns::installed(),
            'routes' => [
                'terms' => route('studio-groups.terms'),
                'joinSettings' => route('studio-groups.join-settings'),
                'data' => route('studio-groups.data'),
                'save' => route('studio-groups.save'),
                'action' => route('studio-groups.action'),
                'settings' => route('studio-groups.settings'),
                'share' => route('studio-groups.share'),
                'shareSettings' => route('studio-settings.index') . '#share',
                'scheduler' => route('studio-scheduler.index'),
                'campaign' => route('studio-group-campaign.index'),
            ],
        ]);
    }

    /** Everything the page shows: the groups (all companies), the queue, the extension, today's count. */
    public function data()
    {
        if (! StudioGroupShares::installed()) {
            return $this->fail('Facebook Groups are not installed on this server yet (php artisan migrate).');
        }
        $uid = $this->uid();
        $s = $this->settings();
        $cfg = StudioGroupShares::cfg($s);
        $live = StudioGroupShares::live($s);
        $now = StudioGroupShares::now();
        // 2026-12-15: each group's rank, score and standing (worked out within the hour; StudioGroupRank)
        $ranked = StudioGroupRank::installed();
        if ($ranked) {
            try {
                StudioGroupRank::ensureFresh($uid, $now);
            } catch (\Throwable $e) {
                report($e); // the page still shows the last scores
            }
        }

        $groups = StudioFbGroup::active()->forUser($uid)->orderBy('sortOrder')->orderBy('id')->get();
        $shares = StudioGroupShare::active()->forUser($uid)->whereIn('groupId', $groups->pluck('id'))->get(['id', 'groupId', 'status', 'metrics']);
        $clicks = [];
        if ($shares->isNotEmpty()) {
            $byShare = $shares->pluck('groupId', 'id');
            foreach (StudioShortLink::whereIn('groupShareId', $shares->pluck('id'))->get(['groupShareId', 'clicks', 'uniqueClicks']) as $l) {
                $gid = $byShare[$l->groupShareId] ?? null;
                if ($gid) {
                    $clicks[$gid] = [($clicks[$gid][0] ?? 0) + (int) $l->clicks, ($clicks[$gid][1] ?? 0) + (int) $l->uniqueClicks];
                }
            }
        }
        $byGroup = $shares->groupBy('groupId');
        $finder = StudioGroupFinder::installed();
        $terms = $finder ? StudioGroupSearch::forUser($uid)->pluck('term', 'id') : collect();
        $rows = $groups->map(function (StudioFbGroup $g) use ($byGroup, $clicks, $finder, $terms, $ranked, $now) {
            $mine = $byGroup->get($g->id, collect());
            $measured = $mine->filter(fn ($x) => is_array($x->metrics) && (isset($x->metrics['reactions']) || isset($x->metrics['comments'])));
            $avg = fn (string $k) => $measured->isEmpty() ? null : round($measured->avg(fn ($x) => (int) ($x->metrics[$k] ?? 0)), 1);

            return [
                'id' => $g->id,
                'brandId' => (int) $g->brandId,
                'name' => (string) $g->name,
                'title' => $g->name ?: 'Group ' . ($g->fbGroupId ?: $g->id),
                'url' => StudioGroupShares::groupUrl($g),
                'notes' => (string) $g->notes,
                'status' => $g->status,
                'membership' => $g->membership,
                'membershipLabel' => StudioFbGroup::MEMBERSHIP[$g->membership] ?? $g->membership,
                'needsApproval' => $g->needsApproval,
                'privacy' => $g->privacy,
                'memberCount' => $g->memberCount,
                'checkedAt' => optional($g->checkedAt)->diffForHumans(),
                'checkWaiting' => $g->checkedAt === null,
                'checkError' => $g->checkError,
                'lastSharedAt' => optional($g->lastSharedAt)->format('M j, Y'),
                'shares' => $mine->whereIn('status', ['pending', 'published', 'declined', 'unsure'])->count(),
                'published' => $mine->where('status', 'published')->count(),
                'pending' => $mine->where('status', 'pending')->count(),
                'declined' => $mine->where('status', 'declined')->count(),
                'planned' => $mine->whereIn('status', ['writing', 'review', 'ready', 'sharing'])->count(),
                'avgReactions' => $avg('reactions'),
                'avgComments' => $avg('comments'),
                'measured' => $measured->count(),
                'clicks' => $clicks[$g->id][0] ?? 0,
                'uniqueClicks' => $clicks[$g->id][1] ?? 0,
                // found and joined by the extension (2026-12-08)
                'source' => $finder ? (string) $g->source : 'manual',
                'searchTerm' => $finder && $g->searchId ? $terms->get($g->searchId) : null,
                'postsWeek' => $finder ? $g->postsWeek : null,
                'joinStatus' => $finder ? $g->joinStatus : null,
                'joinLabel' => $finder && $g->joinStatus ? (StudioFbGroup::JOIN[$g->joinStatus] ?? $g->joinStatus) : null,
                'joinClass' => $finder && $g->joinStatus ? (StudioGroupFinder::JOIN_CLASS[$g->joinStatus] ?? 'bg-secondary') : null,
                'joinError' => $finder ? $g->joinError : null,
                'joinRequestedAt' => $finder ? optional($g->joinRequestedAt)->diffForHumans() : null,
                'joinAnswers' => $finder && is_array($g->joinAnswers) ? $g->joinAnswers : [],
                // 2026-12-15: rank, standing, approval, interactions, the admin's override
                'rank' => $ranked ? StudioGroupRank::view($g, $now) : null,
            ];
        })->values();

        $order = ['review' => 0, 'unsure' => 1, 'failed' => 2, 'writing' => 3, 'ready' => 4, 'sharing' => 5, 'pending' => 6, 'published' => 7, 'declined' => 8, 'skipped' => 9];
        $queue = StudioGroupShare::active()->forUser($uid)->with(StudioGroupCampaigns::installed() ? ['group', 'post', 'campaign'] : ['group', 'post'])
            ->where(fn ($q) => $q->whereIn('status', ['writing', 'review', 'ready', 'sharing', 'unsure', 'failed'])
                ->orWhere('updated_at', '>=', $now->copy()->subDays(14)))
            ->orderByDesc('id')->limit(150)->get()
            ->sortBy(fn ($x) => sprintf('%02d-%s', $order[$x->status] ?? 99, in_array($x->status, ['writing', 'review', 'ready', 'sharing'], true) ? optional($x->dueAt)->format('YmdHis') : (99999999999999 - (int) optional($x->sharedAt ?: $x->updated_at)->format('YmdHis'))))
            ->map(fn ($x) => StudioGroupShares::row($x))->values();

        $dayStart = $now->copy()->startOfDay();
        $camp = $live['campaignId'] ? StudioGroupCampaign::find($live['campaignId']) : null;

        return $this->ok([
            'groups' => $rows,
            // 2026-12-16: the group campaign that is on (the regular group sharing is off meanwhile)
            'campaign' => $camp ? ['id' => $camp->id, 'name' => $camp->name, 'status' => $camp->status, 'brandId' => (int) $camp->brandId,
                'statusLabel' => StudioGroupCampaign::STATUSES[$camp->status] ?? $camp->status, 'dailyMax' => (int) $camp->dailyMax, 'gapDays' => (int) $camp->gapDays] : null,
            'queue' => $queue,
            'settings' => $cfg + ['dayStart' => $s->dayStart ?: '08:00', 'dayEnd' => $s->dayEnd ?: '21:00'],
            'agent' => [
                'paired' => $s->paired(),
                'online' => $s->agentOnline(),
                'seen' => optional($s->agentSeenAt)->diffForHumans(),
                'version' => $s->agentVersion,
                'state' => $s->agentState,
                'stateMessage' => $s->agentMessage,
            ],
            'join' => $finder ? StudioGroupFinder::status($s) : null,
            'today' => [
                'shared' => StudioGroupShares::sharedToday($uid, $now),
                'planned' => StudioGroupShare::active()->forUser($uid)->whereIn('status', ['writing', 'review', 'ready'])->whereBetween('dueAt', [$dayStart, $dayStart->copy()->addDay()])->count(),
                'max' => $live['dailyMax'],
            ],
        ]);
    }

    /** Add a group ({brandId, url, name?, notes?}) or edit one ({id, name?, notes?}). */
    public function save(Request $request)
    {
        if (! StudioGroupShares::installed()) {
            return $this->fail('Facebook Groups are not installed on this server yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'brandId' => 'nullable|integer',
            'url' => 'nullable|string|max:500',
            'name' => 'nullable|string|max:190',
            'notes' => 'nullable|string|max:2000',
        ], [
            'url.max' => 'That address is too long. Copy the group\'s address from Facebook (https://www.facebook.com/groups/...).',
            'name.max' => 'Keep the name under 190 characters.',
            'notes.max' => 'Keep the notes under 2,000 characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $name = trim((string) $request->input('name')) ?: null;
        $notes = trim((string) $request->input('notes')) ?: null;

        if ($request->filled('id')) {
            $g = $this->ownGroup($request->input('id'));
            if (! $g) {
                return $this->fail('That group was not found.', 404);
            }
            $g->update(['name' => $name, 'notes' => $notes]);

            return $this->ok(['id' => $g->id], 'Saved.');
        }

        $brand = StudioBrand::active()->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company this group is for.');
        }
        $url = StudioFbGroup::cleanUrl((string) $request->input('url'));
        $fbId = $url ? StudioFbGroup::idFromUrl($url) : null;
        if (! $url || ! $fbId || in_array(mb_strtolower($fbId), StudioGroupShares::NOT_GROUPS, true)) {
            return $this->fail('That is not a Facebook group\'s address. Open the group in Facebook and copy its address, like https://www.facebook.com/groups/123456789/.');
        }
        $dupe = StudioFbGroup::active()->forUser($this->uid())->where('brandId', $brand->id)->get(['fbGroupId', 'url'])
            ->contains(fn ($g) => StudioGroupShares::fbKey($g) === mb_strtolower($fbId));
        if ($dupe) {
            return $this->fail('This group is already on ' . $brand->name . '\'s list.');
        }
        $g = StudioFbGroup::create([
            'usersId' => $this->uid(),
            'brandId' => $brand->id,
            'name' => $name,
            'url' => $url,
            'fbGroupId' => $fbId,
            'notes' => $notes,
            'status' => 'active',
            'membership' => 'unknown',
            'sortOrder' => (int) StudioFbGroup::active()->forUser($this->uid())->where('brandId', $brand->id)->max('sortOrder') + 1,
            'delete_status' => 'active',
        ]);

        return $this->ok(['id' => $g->id], 'Added. The extension checks you are a member at its next turn (inside your sharing hours).');
    }

    /** {id, action: pause | resume | delete | check} */
    public function action(Request $request)
    {
        if (! StudioGroupShares::installed()) {
            return $this->fail('Facebook Groups are not installed on this server yet (php artisan migrate).');
        }
        $g = $this->ownGroup($request->input('id'));
        if (! $g) {
            return $this->fail('That group was not found.', 404);
        }
        switch ((string) $request->input('action')) {
            case 'pause':
                $g->update(['status' => 'paused']);
                $n = StudioGroupShares::skipPlanned($g, 'The group was paused.');

                return $this->ok(null, 'Paused. Nothing is shared to it' . ($n ? '; its ' . $n . ' planned share(s) were skipped.' : '.'));
            case 'resume':
                // checked again first: it may have been paused because Facebook showed no post box
                $g->update(['status' => 'active', 'checkError' => null, 'checkedAt' => null]);

                return $this->ok(null, 'Resumed. The extension checks the group again first.');
            case 'delete':
                $g->update(['delete_status' => 'deleted']);
                StudioGroupShares::skipPlanned($g, 'The group was removed from the list.');

                return $this->ok(null, 'Removed from the list.');
            case 'join':
                if (! StudioGroupFinder::installed() || ! in_array($g->joinStatus, ['skipped', 'failed', 'queued'], true) && ! ($g->joinStatus === null && $g->membership === 'not_member')) {
                    return $this->fail('This group cannot be joined from here.');
                }
                $g->update(['joinStatus' => 'queued', 'joinAttempts' => 0, 'joinError' => null, 'status' => 'active', 'membership' => 'not_member', 'checkedAt' => StudioGroupFinder::now()]);

                return $this->ok(null, 'Queued: the extension joins it at its next join turn (inside your hours and today\'s join limit).');
            case 'nojoin':
                if (! StudioGroupFinder::installed() || $g->joinStatus !== 'queued') {
                    return $this->fail('This group is not waiting to be joined.');
                }
                $g->update(['joinStatus' => 'skipped', 'joinError' => 'You chose not to join it.']);

                return $this->ok(null, 'It will not be joined. It stays on the list, so it is not found again.');
            case 'rank_always':
            case 'rank_never':
            case 'rank_auto':
            case 'rank_reset':
                // 2026-12-15: the admin's say over the ranking (StudioGroupRank)
                if (! StudioGroupRank::installed()) {
                    return $this->fail('Group ranking is not installed on this server yet (php artisan migrate).');
                }
                try {
                    $message = StudioGroupRank::override($g, substr((string) $request->input('action'), 5));
                } catch (\Throwable $e) {
                    return $this->fail(StudioErrors::say($e, 'The ranking could not be changed. Try again.'));
                }

                return $this->ok(StudioGroupRank::view($g->fresh()), $message);
            case 'check':
                $g->update(['checkedAt' => null, 'checkError' => null]);
                $s = $this->settings();
                if (! $s->paired()) {
                    return $this->ok(null, 'Queued, but the extension is not set up yet: set it up in Studio > Settings > Share to my Facebook profile.');
                }
                if (! StudioGroupShares::live($s)['enabled']) {
                    return $this->ok(null, 'Queued, but Facebook Groups are switched off below: switch them on for the extension to check it.');
                }

                return $this->ok(null, $s->agentOnline()
                    ? 'The extension checks it at its next turn (inside your sharing hours).'
                    : 'Queued. The extension has not checked in lately: open Chrome (signed in to Facebook) and it checks it at its next turn.');
        }

        return $this->fail('Unknown action.');
    }

    public function settingsSave(Request $request)
    {
        if (! StudioGroupShares::installed()) {
            return $this->fail('Facebook Groups are not installed on this server yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'groupsEnabled' => 'nullable|boolean',
            'groupsDailyMax' => 'required|integer|min:1|max:10',
            'groupsGapDays' => 'required|integer|min:1|max:90',
            'groupsReviewFirst' => 'nullable|boolean',
            'groupsLink' => 'nullable|boolean',
            'groupsMinGapMinutes' => 'required|integer|min:15|max:720',
            'metricsDays' => ['nullable', 'string', 'max:20', 'regex:/^\s*(\d{1,2}\s*(,\s*\d{1,2}\s*){0,4})?$/'],
            'groupsExplorePct' => 'nullable|integer|min:0|max:' . StudioGroupRank::EXPLORE_MAX,
        ], [
            'groupsExplorePct.integer' => 'Write the part for groups being tested as a whole number, like 20.',
            'groupsExplorePct.min' => 'The part for groups being tested cannot be below 0 %.',
            'groupsExplorePct.max' => 'At most ' . StudioGroupRank::EXPLORE_MAX . ' % of the shares go to groups being tested.',
            'groupsDailyMax.max' => 'Ten group shares a day is the most (3 or fewer is safer).',
            'groupsDailyMax.min' => 'At least one group share a day.',
            'groupsGapDays.min' => 'Wait at least a day before the same group again.',
            'groupsGapDays.max' => 'At most 90 days between shares to the same group.',
            'groupsMinGapMinutes.min' => 'Leave at least 15 minutes between any two shares.',
            'groupsMinGapMinutes.max' => 'At most 720 minutes (12 hours) between shares.',
            'metricsDays.regex' => 'Write the days as numbers with commas, like 1,3,7.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $days = StudioGroupShares::metricsDays((string) $request->input('metricsDays'));
        if (trim((string) $request->input('metricsDays')) !== '' && ! $days) {
            return $this->fail('Read the numbers after 1 to 60 days, like 1,3,7.');
        }
        $s = $this->settings();
        $asked = (bool) $s->groupsReviewFirst;
        $s->update([
            'groupsEnabled' => $request->boolean('groupsEnabled'),
            'groupsDailyMax' => (int) $request->input('groupsDailyMax'),
            'groupsGapDays' => (int) $request->input('groupsGapDays'),
            'groupsReviewFirst' => $request->boolean('groupsReviewFirst'),
            'groupsLink' => $request->boolean('groupsLink'),
            'groupsMinGapMinutes' => (int) $request->input('groupsMinGapMinutes'),
            'metricsDays' => implode(',', $days),
        ] + ($request->filled('groupsExplorePct') && StudioGroupRank::installed() ? ['groupsExplorePct' => (int) $request->input('groupsExplorePct')] : []));

        // no more asking: what waits for an OK goes out as if approved
        $released = $asked && ! $request->boolean('groupsReviewFirst') ? StudioGroupShares::approveWaiting($s->fresh()) : 0;

        $camp = StudioGroupCampaigns::on($this->uid());

        return $this->ok(StudioGroupShares::cfg($s->fresh()), ($camp
            ? 'Saved. The group campaign "' . $camp->name . '" is on, so the regular group sharing waits for it to end; then these settings hold.'
            : ($request->boolean('groupsEnabled')
                ? 'Saved. Page posts are shared into the groups within these limits.'
                : 'Saved. Facebook Groups are off: nothing is shared to or checked in them.'))
            . ($released ? ' The ' . $released . ' share' . ($released === 1 ? '' : 's') . ' waiting for your OK will go out on their own.' : ''));
    }

    /** Search words: {brandId, term} adds one; {id, action: delete | pause | resume} changes one. */
    public function terms(Request $request)
    {
        if (! StudioGroupFinder::installed()) {
            return $this->fail('Finding and joining groups is not installed on this server yet (php artisan migrate).');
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
            'brandId' => 'required|integer',
            'term' => 'required|string|min:2|max:120',
        ], [
            'term.required' => 'Type the words to search Facebook groups for.',
            'term.min' => 'Use at least 2 letters.',
            'term.max' => 'Keep the search words under 120 characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $brand = StudioBrand::active()->find((int) $request->input('brandId'));
        if (! $brand) {
            return $this->fail('Pick the company these words are for.');
        }
        $term = trim(preg_replace('/\s+/u', ' ', (string) $request->input('term')));
        $mine = StudioGroupSearch::active()->forUser($uid)->where('brandId', $brand->id)->get(['term']);
        if ($mine->contains(fn ($t) => mb_strtolower($t->term) === mb_strtolower($term))) {
            return $this->fail('"' . $term . '" is already on ' . $brand->name . '\'s search words.');
        }
        if ($mine->count() >= StudioGroupFinder::TERMS_MAX) {
            return $this->fail('At most ' . StudioGroupFinder::TERMS_MAX . ' search words per company. Remove one first.');
        }
        $t = StudioGroupSearch::create(['usersId' => $uid, 'brandId' => $brand->id, 'term' => $term, 'status' => 'active', 'delete_status' => 'active']);
        $s = $this->settings();

        return $this->ok(['id' => $t->id], 'Added. ' . (StudioGroupFinder::cfg($s)['enabled']
            ? 'Facebook is searched for it at the extension\'s next search turn (inside your sharing hours).'
            : 'Finding and joining groups is switched off below: switch it on to start.'));
    }

    public function joinSettingsSave(Request $request)
    {
        if (! StudioGroupFinder::installed()) {
            return $this->fail('Finding and joining groups is not installed on this server yet (php artisan migrate).');
        }
        $v = Validator::make($request->all(), [
            'joinEnabled' => 'nullable|boolean',
            'joinDailyMax' => 'required|integer|min:1|max:10',
            'joinSearchesPerDay' => 'required|integer|min:1|max:6',
            'joinGapMin' => 'required|integer|min:20|max:600',
            'joinGapMax' => 'required|integer|min:20|max:720',
            'joinMinMembers' => 'required|integer|min:0|max:100000000',
            'joinMaxMembers' => 'nullable|integer|min:1|max:2000000000',
            'joinPrivacy' => 'required|in:any,public,private',
            'joinMinPostsWeek' => 'required|integer|min:0|max:1000',
            'joinSkipWords' => 'nullable|string|max:500',
            'joinAnswer' => 'nullable|boolean',
            'joinAbout' => 'nullable|string|max:2000',
        ], [
            'joinDailyMax.max' => 'Ten joins a day is the most (3 or fewer is safer).',
            'joinDailyMax.min' => 'At least one join a day.',
            'joinSearchesPerDay.max' => 'Six searches a day is the most.',
            'joinSearchesPerDay.min' => 'At least one search a day.',
            'joinGapMin.min' => 'Wait at least 20 minutes between joins.',
            'joinGapMin.max' => 'At most 600 minutes for the shortest wait.',
            'joinGapMax.min' => 'Wait at least 20 minutes between joins.',
            'joinGapMax.max' => 'At most 720 minutes (12 hours) between joins.',
            'joinMinMembers.max' => 'That member count is too big.',
            'joinMaxMembers.min' => 'Leave "at most" empty for no upper limit.',
            'joinPrivacy.in' => 'Pick any, public or private groups.',
            'joinSkipWords.max' => 'Keep the words to skip under 500 characters.',
            'joinAbout.max' => 'Keep "About me" under 2,000 characters.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ((int) $request->input('joinGapMax') < (int) $request->input('joinGapMin')) {
            return $this->fail('The longest wait between joins must be at least the shortest.');
        }
        if ($request->filled('joinMaxMembers') && (int) $request->input('joinMaxMembers') <= (int) $request->input('joinMinMembers')) {
            return $this->fail('"At most" members must be more than "at least".');
        }
        $s = $this->settings();
        $s->update([
            'joinEnabled' => $request->boolean('joinEnabled'),
            'joinDailyMax' => (int) $request->input('joinDailyMax'),
            'joinSearchesPerDay' => (int) $request->input('joinSearchesPerDay'),
            'joinGapMin' => (int) $request->input('joinGapMin'),
            'joinGapMax' => (int) $request->input('joinGapMax'),
            'joinMinMembers' => (int) $request->input('joinMinMembers'),
            'joinMaxMembers' => $request->filled('joinMaxMembers') ? (int) $request->input('joinMaxMembers') : null,
            'joinPrivacy' => (string) $request->input('joinPrivacy'),
            'joinMinPostsWeek' => (int) $request->input('joinMinPostsWeek'),
            'joinSkipWords' => implode(', ', StudioGroupFinder::skipWords((string) $request->input('joinSkipWords'))) ?: null,
            'joinAnswer' => $request->boolean('joinAnswer'),
            'joinAbout' => trim((string) $request->input('joinAbout')) ?: null,
        ]);

        return $this->ok(StudioGroupFinder::cfg($s->fresh()), $request->boolean('joinEnabled')
            ? 'Saved. Groups are found and joined within these limits, inside your sharing hours.'
            : 'Saved. Finding and joining groups is off.');
    }

    /** {id, action: approve | now | save | skip | rewrite | done, text?} on one group share. */
    public function share(Request $request)
    {
        if (! StudioGroupShares::installed()) {
            return $this->fail('Facebook Groups are not installed on this server yet (php artisan migrate).');
        }
        $share = StudioGroupShare::active()->forUser($this->uid())->find((int) $request->input('id'));
        if (! $share) {
            return $this->fail('That group share was not found.', 404);
        }
        $text = $request->has('text') ? (string) $request->input('text') : null;
        try {
            $message = StudioGroupShares::act($share, $this->settings(), (string) $request->input('action'), $text);
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'Something went wrong. Try again.'));
        }

        return $this->ok(StudioGroupShares::row($share->fresh(['group', 'post'])), $message);
    }
}
