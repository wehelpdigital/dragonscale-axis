<?php

namespace App\Services\Studio;

use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The Scheduler calendar's items and each day's state (2026-12-15, the user:
 * "in the scheduler, grey out already posted or done days with all of the days
 * done in it so that you know what is still in process. also change colors
 * based on the platform and the company").
 *
 * An item is one place a post goes, on the day it goes there (Philippine time):
 *   target   one studio_post_targets row (one account), at its own time
 *            (scheduledAt; else the post's), so it has one platform
 *   post     a post with no account yet (a draft), at the post's time
 *   group    a company Facebook Page post's shares to Facebook groups, one item
 *            per post and day (sharedAt, else dueAt, else when it was planned)
 *   profile  its share to the admin's own Facebook profile
 *   campaign a group campaign's day (2026-12-16, the user: "in the group campaign,
 *            make sure that it also appears in the scheduler, then the scheduled
 *            group shares will be removed to avoid cluttering"): its shares of
 *            that day as one item (they are not group items of their posts), and
 *            while it runs one "up to N shares" item for each day still to come
 *            (it plans a day's shares on that day); a paused one, one item today.
 *            Shares a campaign took back (skipped, HELD: planned again later) are
 *            not on the calendar at all.
 * Each item has a state:
 *   done     finished: posted / shared / in the group, or deliberately not:
 *            canceled, skipped, declined by the group admins (nothing is left
 *            to do or wait for)
 *   todo     still going: scheduled, posting, being written, planned, waiting
 *            for the group admins
 *   needs    waits for the admin: a draft, "waiting for your OK", "not sure it
 *            went out"
 *   failed   failed
 * A day is "done" when it has items and every one is done, "attention" when
 * any failed or needs the admin, else "open". Only the admin's own posts and
 * shares count, and only those of the company asked for (the page's filter).
 *
 * A done item also says whether it went out (posted: posted, shared, in the
 * group) or was stopped (canceled, skipped, declined): the page's "Show" menu
 * hides done, greyed-out and failed items by default (2026-12-16, the user:
 * "have filters by default to hide failed or greyed out or done").
 */
final class StudioCalendar
{
    public const DONE = 'done';

    public const TODO = 'todo';

    public const NEEDS = 'needs';

    public const FAILED = 'failed';

    /** A post target's status → its state. */
    public const TARGET = [
        'draft' => self::NEEDS, 'scheduled' => self::TODO, 'publishing' => self::TODO, 'processing' => self::TODO,
        'published' => self::DONE, 'failed' => self::FAILED, 'canceled' => self::DONE,
    ];

    /** A group share's status → its state. */
    public const GROUP = [
        'writing' => self::TODO, 'review' => self::NEEDS, 'ready' => self::TODO, 'sharing' => self::TODO,
        'pending' => self::TODO, 'published' => self::DONE, 'declined' => self::DONE, 'failed' => self::FAILED,
        'unsure' => self::NEEDS, 'skipped' => self::DONE,
    ];

    /** A profile share's status → its state. */
    public const PROFILE = [
        'writing' => self::TODO, 'review' => self::NEEDS, 'ready' => self::TODO, 'sharing' => self::TODO,
        'shared' => self::DONE, 'failed' => self::FAILED, 'unsure' => self::NEEDS, 'skipped' => self::DONE,
    ];

    /** Worst first: an item of several shares takes its worst state; the month view lists the worst first. */
    public const RANK = [self::FAILED => 0, self::NEEDS => 1, self::TODO => 2, self::DONE => 3];

    /** Words for a state where a status has none of its own. */
    private const WORDS = [self::DONE => 'Done', self::TODO => 'To go', self::NEEDS => 'Needs you', self::FAILED => 'Failed'];

    /**
     * Every item from $start up to (not including) $end, for FullCalendar:
     * [{id, title, start, extendedProps: {postId, kind, place, brandId, company, status, state, label, rank, ...}}].
     */
    public static function items(int $uid, Carbon $start, Carbon $end, ?int $brandId = null): array
    {
        $start = $start->copy()->timezone('Asia/Manila');
        $end = $end->copy()->timezone('Asia/Manila');
        $items = array_merge(
            self::targetItems($uid, $start, $end, $brandId),
            self::groupItems($uid, $start, $end, $brandId),
            self::profileItems($uid, $start, $end, $brandId),
            self::campaignItems($uid, $start, $end, $brandId),
        );
        usort($items, fn ($a, $b) => [$a['start'], $a['extendedProps']['rank'], $a['id']] <=> [$b['start'], $b['extendedProps']['rank'], $b['id']]);

        return $items;
    }

    /**
     * Each day that has items: {date: {state: done|attention|open, total, done, todo, needs, failed}}.
     */
    public static function days(array $items): array
    {
        $days = [];
        foreach ($items as $item) {
            $key = substr((string) $item['start'], 0, 10);
            $days[$key] = $days[$key] ?? ['total' => 0, self::DONE => 0, self::TODO => 0, self::NEEDS => 0, self::FAILED => 0];
            $days[$key]['total']++;
            $days[$key][$item['extendedProps']['state']]++;
        }
        foreach ($days as $key => $d) {
            $days[$key]['state'] = $d[self::FAILED] + $d[self::NEEDS] > 0 ? 'attention' : ($d[self::DONE] === $d['total'] ? 'done' : 'open');
        }
        ksort($days);

        return $days;
    }

    // ------------------------------------------------------------------

    private static function targetItems(int $uid, Carbon $start, Carbon $end, ?int $brandId): array
    {
        $from = $start->format('Y-m-d H:i:s');
        $to = $end->format('Y-m-d H:i:s');
        $posts = StudioPost::active()->forUser($uid)->with(['brand', 'targets.account'])
            ->when($brandId, fn ($q) => $q->where('brandId', $brandId))
            ->where(function ($q) use ($from, $to) {
                $q->whereBetween('scheduledAt', [$from, $to])
                    ->orWhereHas('targets', fn ($t) => $t->whereBetween('scheduledAt', [$from, $to]));
            })
            ->get();
        $groups = self::groupSizes($uid, $posts);

        $out = [];
        foreach ($posts as $p) {
            $base = [
                'postId' => (int) $p->id,
                'brandId' => (int) $p->brandId,
                'company' => $p->brand ? (string) $p->brand->name : '',
                'group' => $p->groupKey && isset($groups[$p->groupKey]) && $groups[$p->groupKey] > 1 ? $groups[$p->groupKey] : 0,
                'files' => count($p->mediaIdList()),
                'text' => $p->excerpt(50),
            ];
            $title = ($p->brand ? $p->brand->name . ': ' : '') . $p->excerpt(50);
            if ($p->targets->isEmpty()) {
                $at = $p->scheduledAt;
                if (! $at || $at->lt($start) || $at->gte($end)) {
                    continue;
                }
                $state = self::TARGET[$p->status] ?? self::TODO;
                $out[] = self::item('p' . $p->id, $title, $at, $base + [
                    'kind' => 'post', 'place' => 'none', 'status' => (string) $p->status, 'state' => $state, 'posted' => $p->status === 'published',
                    'label' => StudioPost::STATUSES[$p->status][0] ?? self::WORDS[$state], 'account' => '', 'auto' => (bool) $p->autoTime,
                    'priority' => (bool) $p->priority,
                ]);

                continue;
            }
            foreach ($p->targets as $t) {
                $at = $t->scheduledAt ?: $p->scheduledAt;
                if (! $at || $at->lt($start) || $at->gte($end)) {
                    continue;
                }
                [$status, $state, $label] = self::targetState($p, $t);
                $out[] = self::item('t' . $t->id, $title, $at, $base + [
                    'kind' => 'target', 'place' => (string) $t->platform, 'status' => $status, 'state' => $state, 'label' => $label, 'posted' => $status === 'published',
                    'account' => $t->account ? $t->account->displayName() : '(account removed)',
                    'auto' => (bool) ($t->autoTime || $p->autoTime),
                    'priority' => (bool) $t->priority,
                ]);
            }
        }

        return $out;
    }

    /** [status, state, words] of a target, with its post's draft / canceled status over it. */
    private static function targetState(StudioPost $p, StudioPostTarget $t): array
    {
        $status = (string) $t->status;
        if ($p->status === 'draft' && $status !== 'published') {
            $status = 'draft';
        } elseif ($p->status === 'canceled' && ! in_array($status, ['published', 'failed'], true)) {
            $status = 'canceled';
        }
        $state = self::TARGET[$status] ?? self::TODO;
        $label = StudioPostTarget::STATUSES[$status][0] ?? self::WORDS[$state];
        if ($status === 'published') {
            $label = 'Posted';
        } elseif ($status === 'draft') {
            $label = 'Draft: not scheduled';
        } elseif ($status === 'processing' && in_array((string) $t->platform, StudioExtensionPosts::PLATFORMS, true)) {
            $step = (string) (((array) $t->processing)['step'] ?? 'waiting');
            $label = $step === 'leased' ? 'The Sharer extension is posting it' : 'Waiting for the Sharer extension';
        } elseif (in_array($status, ['publishing', 'processing'], true)) {
            $label = 'Posting';
        }

        return [$status, $state, $label];
    }

    /** groupKey → how many of the admin's posts were made together. */
    private static function groupSizes(int $uid, Collection $posts): array
    {
        $keys = $posts->pluck('groupKey')->filter()->unique()->values();
        if ($keys->isEmpty()) {
            return [];
        }

        return StudioPost::active()->forUser($uid)->whereIn('groupKey', $keys)
            ->selectRaw('groupKey, count(*) as n')->groupBy('groupKey')->pluck('n', 'groupKey')->map(fn ($n) => (int) $n)->all();
    }

    /** One item per post and day for its group shares (the regular ones: not a campaign's); the worst state of them. */
    private static function groupItems(int $uid, Carbon $start, Carbon $end, ?int $brandId): array
    {
        if (! self::has('studio_group_shares')) {
            return [];
        }
        $rows = self::shareRows($uid, $brandId)
            ->when(self::campaigns(), fn ($q) => $q->whereNull('gs.campaignId'))
            ->get();

        $bucket = [];
        foreach ($rows as $r) {
            $at = self::shareTime($r);
            if (! $at || $at->lt($start) || $at->gte($end)) {
                continue;
            }
            $key = $r->postId . '-' . $at->format('Y-m-d');
            $bucket[$key][] = [$r, $at, self::GROUP[$r->status] ?? self::TODO];
        }

        $out = [];
        foreach ($bucket as $key => $list) {
            usort($list, fn ($a, $b) => $a[1] <=> $b[1]);
            [$first, $at] = $list[0];
            $n = count($list);
            $out[] = self::item('g' . $key, self::shareTitle($first), $at, self::sharesProps($list) + [
                'postId' => (int) $first->postId, 'brandId' => (int) $first->brandId, 'company' => (string) ($first->company ?? ''),
                'kind' => 'group', 'place' => 'group',
                'account' => $n === 1 ? (string) ($first->groupName ?? '') : $n . ' groups',
                'detail' => collect($list)->map(fn ($x) => trim(($x[0]->groupName ?? 'A group') . ': ' . (StudioGroupShare::STATUSES[$x[0]->status] ?? $x[0]->status)))->implode("\n"),
                'auto' => false, 'group' => 0, 'files' => 0, 'text' => self::excerpt($first),
            ]);
        }

        return $out;
    }

    /**
     * A group campaign's days: its shares of a day as one item, and while it runs one item for each day
     * still to come (it plans a day's shares on that day, so they are not rows yet): "up to N shares".
     * A paused campaign: one item today. Clicking one opens the Group campaign page.
     */
    private static function campaignItems(int $uid, Carbon $start, Carbon $end, ?int $brandId): array
    {
        if (! self::campaigns()) {
            return [];
        }
        $camps = StudioGroupCampaign::active()->forUser($uid)->with('brand')->where('status', '!=', 'draft')
            ->when($brandId, fn ($q) => $q->where('brandId', $brandId))->get()->keyBy('id');
        if ($camps->isEmpty()) {
            return [];
        }
        $url = route('studio-group-campaign.index');
        // "Campaign: …" (short, so a month's day box still shows the word)
        $words = fn (StudioGroupCampaign $c) => 'Campaign: ' . $c->name;
        $title = fn (StudioGroupCampaign $c) => ($c->brand ? $c->brand->name . ': ' : '') . $words($c);
        $base = fn (StudioGroupCampaign $c) => [
            'postId' => 0, 'campaignId' => (int) $c->id, 'url' => $url, 'brandId' => (int) $c->brandId,
            'company' => $c->brand ? (string) $c->brand->name : '', 'kind' => 'campaign', 'place' => 'group',
            'auto' => false, 'group' => 0, 'files' => 0, 'text' => $words($c),
        ];

        // the shares it made, one item per campaign and day
        $bucket = [];
        foreach (self::shareRows($uid, null)->whereIn('gs.campaignId', $camps->keys()->all())->addSelect('gs.campaignId')->get() as $r) {
            $at = self::shareTime($r);
            if (! $at || $at->lt($start) || $at->gte($end)) {
                continue;
            }
            $bucket[$r->campaignId . '-' . $at->format('Y-m-d')][] = [$r, $at, self::GROUP[$r->status] ?? self::TODO];
        }
        $out = [];
        $hasDay = [];
        foreach ($bucket as $key => $list) {
            usort($list, fn ($a, $b) => $a[1] <=> $b[1]);
            [$first, $at] = $list[0];
            $c = $camps->get((int) $first->campaignId);
            $n = count($list);
            $hasDay[$key] = true;
            $out[] = self::item('c' . $key, $title($c), $at, self::sharesProps($list) + $base($c) + [
                'account' => $n === 1 ? (string) ($first->groupName ?? '') : $n . ' groups',
                'detail' => collect($list)->map(fn ($x) => trim(($x[0]->groupName ?? 'A group') . ': ' . (StudioGroupShare::STATUSES[$x[0]->status] ?? $x[0]->status)
                    . ' (' . self::excerpt($x[0]) . ')'))->implode("\n"),
            ]);
        }

        // the days still to come
        $s = StudioShareSetting::active()->forUser($uid)->first();
        $today = Carbon::now('Asia/Manila')->startOfDay();
        foreach ($camps as $c) {
            if (! $c->isOn()) {
                continue;
            }
            if ($c->status === 'paused') {
                if ($today->gte($start) && $today->lt($end) && ! isset($hasDay[$c->id . '-' . $today->format('Y-m-d')])) {
                    $at = $s ? $s->window($today)[0] : $today->copy()->setTime(8, 0);
                    $out[] = self::item('c' . $c->id . '-' . $today->format('Y-m-d'), $title($c), $at, $base($c) + [
                        'status' => 'paused', 'state' => self::TODO, 'label' => 'Paused: no group shares until you resume it', 'account' => 'Paused',
                        'posted' => false, 'count' => 0, 'detail' => 'The regular group sharing stays off while it is paused.',
                    ]);
                }

                continue;
            }
            $last = $c->endsAt ? $c->endsAt->copy()->timezone('Asia/Manila')->startOfDay() : null;
            $day = $today->copy()->addDay()->max($start->copy()->startOfDay());
            for ($i = 0; $i < 130 && $day->lt($end) && (! $last || $day->lte($last)); $i++, $day = $day->copy()->addDay()) {
                if (isset($hasDay[$c->id . '-' . $day->format('Y-m-d')])) {
                    continue;
                }
                $at = $s ? $s->window($day)[0] : $day->copy()->setTime(8, 0);
                $n = max(1, (int) $c->dailyMax);
                $out[] = self::item('c' . $c->id . '-' . $day->format('Y-m-d'), $title($c), $at, $base($c) + [
                    'status' => 'planned', 'state' => self::TODO, 'label' => 'Up to ' . $n . ' group ' . ($n === 1 ? 'share' : 'shares'),
                    'account' => 'Its groups', 'posted' => false, 'count' => 0,
                    'detail' => 'It picks the day\'s groups and posts on the day, in the sharing hours.',
                ]);
            }
        }

        return $out;
    }

    /** A day's group shares (worst state first): status, state, words, count, posted. */
    private static function sharesProps(array $list): array
    {
        [$first] = $list[0];
        $state = collect($list)->sortBy(fn ($x) => self::RANK[$x[2]])->first()[2];
        $n = count($list);
        $counts = collect($list)->countBy(fn ($x) => StudioGroupShare::STATUSES[$x[0]->status] ?? $x[0]->status);

        return [
            'status' => $n === 1 ? (string) $first->status : 'mixed', 'state' => $state,
            'label' => $n === 1 ? (StudioGroupShare::STATUSES[$first->status] ?? self::WORDS[$state])
                : $n . ' groups: ' . $counts->map(fn ($c, $w) => $c . ' ' . lcfirst($w))->implode(', '),
            'count' => $n, 'posted' => collect($list)->contains(fn ($x) => $x[0]->status === 'published'),
        ];
    }

    /** The admin's group shares with their post, company and group; never those a campaign took back (planned again later). */
    private static function shareRows(int $uid, ?int $brandId)
    {
        return DB::table('studio_group_shares as gs')
            ->join('studio_posts as p', 'p.id', '=', 'gs.postId')
            ->leftJoin('studio_brands as b', 'b.id', '=', 'p.brandId')
            ->when(self::has('studio_fb_groups'), fn ($q) => $q->leftJoin('studio_fb_groups as g', 'g.id', '=', 'gs.groupId')
                ->where(fn ($q) => $q->whereNull('g.id')->orWhere('g.delete_status', 'active'))
                ->addSelect('g.name as groupName'))
            ->where('gs.usersId', $uid)->where('gs.delete_status', 'active')
            ->where('p.usersId', $uid)->where('p.delete_status', 'active')
            ->when($brandId, fn ($q) => $q->where('p.brandId', $brandId))
            ->when(self::campaigns(), fn ($q) => $q->where(fn ($q) => $q->where('gs.status', '!=', 'skipped')->orWhereNull('gs.errorCode')
                ->orWhere('gs.errorCode', '!=', StudioGroupCampaigns::HELD)))
            ->addSelect('gs.id', 'gs.postId', 'gs.status', 'gs.dueAt', 'gs.sharedAt', 'gs.created_at', 'p.brandId', 'p.title', 'p.caption', 'p.groupKey', 'b.name as company');
    }

    /** When a share went (or goes, or was planned): Manila. */
    private static function shareTime(object $r): ?Carbon
    {
        return self::time($r->sharedAt ?? null) ?? self::time($r->dueAt ?? null) ?? self::time($r->created_at ?? null);
    }

    /** Group campaigns are installed (the campaign tables and studio_group_shares.campaignId). */
    private static function campaigns(): bool
    {
        return StudioGroupCampaigns::installed();
    }

    private static function profileItems(int $uid, Carbon $start, Carbon $end, ?int $brandId): array
    {
        if (! self::has('studio_profile_shares')) {
            return [];
        }
        $rows = DB::table('studio_profile_shares as ps')
            ->join('studio_posts as p', 'p.id', '=', 'ps.postId')
            ->leftJoin('studio_brands as b', 'b.id', '=', 'p.brandId')
            ->where('ps.usersId', $uid)->where('ps.delete_status', 'active')
            ->where('p.usersId', $uid)->where('p.delete_status', 'active')
            ->when($brandId, fn ($q) => $q->where('p.brandId', $brandId))
            ->select('ps.id', 'ps.postId', 'ps.status', 'ps.dueAt', 'ps.sharedAt', 'ps.created_at', 'p.brandId', 'p.title', 'p.caption', 'b.name as company')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $at = self::time($r->sharedAt) ?? self::time($r->dueAt) ?? self::time($r->created_at);
            if (! $at || $at->lt($start) || $at->gte($end)) {
                continue;
            }
            $state = self::PROFILE[$r->status] ?? self::TODO;
            $out[] = self::item('s' . $r->id, self::shareTitle($r), $at, [
                'postId' => (int) $r->postId, 'brandId' => (int) $r->brandId, 'company' => (string) ($r->company ?? ''),
                'kind' => 'profile', 'place' => 'profile', 'status' => (string) $r->status, 'state' => $state,
                'label' => StudioProfileShare::STATUSES[$r->status][0] ?? self::WORDS[$state], 'account' => 'Your Facebook profile', 'posted' => $r->status === 'shared',
                'auto' => false, 'group' => 0, 'files' => 0, 'text' => self::excerpt($r),
            ]);
        }

        return $out;
    }

    private static function item(string $id, string $title, Carbon $at, array $props): array
    {
        $props['rank'] = self::RANK[$props['state']];

        return ['id' => $id, 'title' => $title, 'start' => $at->copy()->timezone('Asia/Manila')->format('Y-m-d\TH:i:s'), 'extendedProps' => $props];
    }

    /** The post's name or caption, short (StudioPost::excerpt() for a joined row). */
    private static function excerpt(object $r): string
    {
        $text = trim((string) (($r->title ?? '') ?: ($r->caption ?? '')));

        return $text === '' ? '(no caption)' : Str::limit(preg_replace('/\s+/u', ' ', $text), 50);
    }

    private static function shareTitle(object $r): string
    {
        return (($r->company ?? '') !== '' ? $r->company . ': ' : '') . self::excerpt($r);
    }

    /** A stored time (Manila) as Carbon, or null. */
    private static function time($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return $value instanceof Carbon ? $value->copy()->timezone('Asia/Manila') : Carbon::parse((string) $value, 'Asia/Manila');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function has(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
