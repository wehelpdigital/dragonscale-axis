<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use App\Services\Studio\StudioErrors;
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
            'routes' => [
                'data' => route('studio-groups.data'),
                'save' => route('studio-groups.save'),
                'action' => route('studio-groups.action'),
                'settings' => route('studio-groups.settings'),
                'share' => route('studio-groups.share'),
                'shareSettings' => route('studio-settings.index') . '#share',
                'scheduler' => route('studio-scheduler.index'),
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
        $now = StudioGroupShares::now();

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
        $rows = $groups->map(function (StudioFbGroup $g) use ($byGroup, $clicks) {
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
            ];
        })->values();

        $order = ['review' => 0, 'unsure' => 1, 'failed' => 2, 'writing' => 3, 'ready' => 4, 'sharing' => 5, 'pending' => 6, 'published' => 7, 'declined' => 8, 'skipped' => 9];
        $queue = StudioGroupShare::active()->forUser($uid)->with(['group', 'post'])
            ->where(fn ($q) => $q->whereIn('status', ['writing', 'review', 'ready', 'sharing', 'unsure', 'failed'])
                ->orWhere('updated_at', '>=', $now->copy()->subDays(14)))
            ->orderByDesc('id')->limit(150)->get()
            ->sortBy(fn ($x) => sprintf('%02d-%s', $order[$x->status] ?? 99, in_array($x->status, ['writing', 'review', 'ready', 'sharing'], true) ? optional($x->dueAt)->format('YmdHis') : (99999999999999 - (int) optional($x->sharedAt ?: $x->updated_at)->format('YmdHis'))))
            ->map(fn ($x) => StudioGroupShares::row($x))->values();

        $dayStart = $now->copy()->startOfDay();

        return $this->ok([
            'groups' => $rows,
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
            'today' => [
                'shared' => StudioGroupShares::sharedToday($uid, $now),
                'planned' => StudioGroupShare::active()->forUser($uid)->whereIn('status', ['writing', 'review', 'ready'])->whereBetween('dueAt', [$dayStart, $dayStart->copy()->addDay()])->count(),
                'max' => $cfg['dailyMax'],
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
            case 'check':
                $g->update(['checkedAt' => null, 'checkError' => null]);
                $s = $this->settings();
                if (! $s->paired()) {
                    return $this->ok(null, 'Queued, but the extension is not set up yet: set it up in Studio > Settings > Share to my Facebook profile.');
                }
                if (! StudioGroupShares::cfg($s)['enabled']) {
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
        ], [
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
        ]);

        // no more asking: what waits for an OK goes out as if approved
        $released = $asked && ! $request->boolean('groupsReviewFirst') ? StudioGroupShares::approveWaiting($s->fresh()) : 0;

        return $this->ok(StudioGroupShares::cfg($s->fresh()), ($request->boolean('groupsEnabled')
            ? 'Saved. Page posts are shared into the groups within these limits.'
            : 'Saved. Facebook Groups are off: nothing is shared to or checked in them.')
            . ($released ? ' The ' . $released . ' share' . ($released === 1 ? '' : 's') . ' waiting for your OK will go out on their own.' : ''));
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
