<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioPost;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioErrors;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Flows > Reports (2026-12-15, the user: "for the flows have another
 * tab to have better reporting with graphics to make it easier for the
 * results so far to see"). One JSON answer for the whole tab, every number
 * an aggregate (GROUP BY day / place / company) of the signed-in admin's own
 * posts, shares and link clicks, deleted rows left out. Followers, views and
 * engagements come from studio_account_stats: the accounts are the
 * companies' (shared by every admin), as on Studio > Page growth.
 *
 * Days are Manila days (the app's timezone, so the stored times already are).
 * 7 / 30 / 90 days end today; "All" (days=0) starts at the first result and
 * goes back at most ALL_CAP_DAYS. Past WEEKLY_PAST days the buckets are weeks.
 */
class StudioFlowsReportController extends StudioBaseController
{
    public const RANGES = [7, 30, 90, 0];

    public const ALL_CAP_DAYS = 365;

    public const WEEKLY_PAST = 90;

    /**
     * Where a post or share goes, in the FIXED order the tab colours them in
     * (AxisCharts.colorsFor): the first eight keep a colour slot on every
     * chart and filter, the rest fold into "Other" on the charts.
     */
    public const PLACES = ['facebook', 'group', 'profile', 'instagram', 'youtube', 'tiktok', 'linkedin', 'fbprofile', 'pinterest', 'reddit', 'linkedin_page', 'x', 'fbgroup'];

    /** The places that are not platforms: shares from a Facebook Page post. */
    private const SHARE_PLACES = ['group' => ['Facebook groups', 'bx-group'], 'profile' => ['Shared to my profile', 'bx-user-circle']];

    public const TYPES = ['video' => 'Video', 'photo' => 'Photo', 'carousel' => 'Several photos', 'words' => 'Words only'];

    /** ?days=7|30|90|0&brand=&platform= */
    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('Studio is not installed on this server yet (php artisan migrate).', 404);
        }
        $brands = StudioBrand::active()->visibleTo($this->uid())->ordered()->get();
        $brandId = $request->filled('brand') ? (int) $request->query('brand') : null;
        if ($brandId && ! $brands->contains('id', $brandId)) {
            return $this->fail('That company was not found. It may have been removed in Studio > Settings.', 404);
        }
        $platform = $request->filled('platform') ? (string) $request->query('platform') : null;
        if ($platform !== null && ! in_array($platform, self::PLACES, true)) {
            return $this->fail('Pick a platform from the list.', 422);
        }
        $days = in_array((int) $request->query('days', 30), self::RANGES, true) ? (int) $request->query('days', 30) : 30;

        try {
            return $this->ok($this->build($brands, $brandId, $platform, $days));
        } catch (\Throwable $e) {
            return $this->fail(StudioErrors::say($e, 'The report could not be read (the error is in the server log). Try again.'), 500);
        }
    }

    /** Every place in the fixed order, with its label and icon (`off`: turned off in Studio, offered only when it has results). */
    public static function places(): array
    {
        $out = [];
        foreach (self::PLACES as $key) {
            if (isset(self::SHARE_PLACES[$key])) {
                $out[] = ['key' => $key, 'label' => self::SHARE_PLACES[$key][0], 'icon' => self::SHARE_PLACES[$key][1], 'off' => false];

                continue;
            }
            $info = (array) config('studio.platforms.' . $key);
            $out[] = ['key' => $key, 'label' => $info['label'] ?? $key, 'icon' => $info['icon'] ?? 'bx-globe', 'off' => ! empty($info['off'])];
        }

        return $out;
    }

    // ------------------------------------------------------------------

    private function build(Collection $brands, ?int $brandId, ?string $platform, int $days): array
    {
        $uid = $this->uid();
        $ids = $brandId ? [$brandId] : ($brands->pluck('id')->map(fn ($id) => (int) $id)->all() ?: [0]);
        $q = [
            'targets' => fn () => $this->targets($uid, $ids, $platform),
            'groups' => fn () => $this->groupShares($uid, $ids, $platform),
            'profile' => fn () => $this->profileShares($uid, $ids, $platform),
            'clicks' => fn () => $this->clicks($uid, $ids, $platform),
        ];
        $accounts = $this->accounts($brandId, $ids, $platform);

        // ---------------- the range and its buckets ----------------
        $today = Carbon::now('Asia/Manila')->startOfDay();
        $capped = false;
        if ($days > 0) {
            $from = $today->copy()->subDays($days - 1);
        } else {
            $first = $this->firstResult($q, $accounts);
            $from = $first ? Carbon::parse(substr($first, 0, 10), 'Asia/Manila')->startOfDay() : $today->copy()->subDays(6);
            $floor = $today->copy()->subDays(self::ALL_CAP_DAYS - 1);
            if ($from->lt($floor)) {
                $from = $floor;
                $capped = true;
            }
            if ($from->gt($today->copy()->subDays(6))) {
                $from = $today->copy()->subDays(6); // at least a week, so a first day of results still has an axis around it
            }
        }
        $span = (int) round(abs($from->diffInDays($today))) + 1;
        $weekly = $span > self::WEEKLY_PAST;
        $buckets = [];
        $seen = [];  // bucket key => bucket
        $index = []; // Y-m-d => bucket
        for ($d = $from->copy(); $d->lte($today); $d->addDay()) {
            $key = $weekly ? $d->copy()->startOfWeek(Carbon::MONDAY)->toDateString() : $d->toDateString();
            if (! isset($seen[$key])) {
                $seen[$key] = count($buckets);
                $buckets[] = [
                    'key' => $key,
                    'date' => $d->toDateString(), // the bucket's first day in the range (a first week can start mid-week)
                    'label' => $d->format('M j'),
                    'title' => $weekly ? 'Week of ' . $d->format('M j, Y') : $d->format('D, M j, Y'),
                ];
            }
            $index[$d->toDateString()] = $seen[$key];
        }
        $n = count($buckets);
        $zeros = array_fill(0, $n, 0);
        $at = fn ($date) => $index[substr((string) $date, 0, 10)] ?? null;
        $a = $from->format('Y-m-d 00:00:00');
        $b = $today->format('Y-m-d 23:59:59');

        $out = [];        // place => per bucket (what went out)
        $byPlace = [];    // place => published / failed / clicks
        $byCompany = [];  // brandId => published / failed / clicks
        $series = ['published' => $zeros, 'groups' => $zeros, 'profile' => $zeros, 'failed' => $zeros, 'clicks' => $zeros, 'unique' => $zeros];
        $failed = ['posts' => 0, 'shares' => 0];
        $groupsWaiting = 0;
        $groupsDeclined = 0;
        $bump = function (array &$list, $key, string $what, int $by) {
            $list[$key] ??= ['published' => 0, 'failed' => 0, 'clicks' => 0];
            $list[$key][$what] += $by;
        };
        $add = function (string $place, ?int $i, int $by) use (&$out, $zeros) {
            if ($i !== null) {
                $out[$place] ??= $zeros;
                $out[$place][$i] += $by;
            }
        };

        // ---------------- posts: published (by when they went live) and failed (by when they failed) ----------------
        foreach ($q['targets']()->where('t.status', 'published')->whereBetween('t.publishedAt', [$a, $b])
            ->selectRaw('DATE(t.publishedAt) as d, t.platform as k, p.brandId as b, COUNT(*) as n')
            ->groupBy('d', 'k', 'b')->get() as $r) {
            $i = $at($r->d);
            if ($i === null) {
                continue;
            }
            $add((string) $r->k, $i, (int) $r->n);
            $series['published'][$i] += (int) $r->n;
            $bump($byPlace, (string) $r->k, 'published', (int) $r->n);
            $bump($byCompany, (int) $r->b, 'published', (int) $r->n);
        }
        foreach ($q['targets']()->where('t.status', 'failed')->whereBetween('t.updated_at', [$a, $b])
            ->selectRaw('DATE(t.updated_at) as d, t.platform as k, p.brandId as b, COUNT(*) as n')
            ->groupBy('d', 'k', 'b')->get() as $r) {
            $i = $at($r->d);
            if ($i === null) {
                continue;
            }
            $series['failed'][$i] += (int) $r->n;
            $failed['posts'] += (int) $r->n;
            $bump($byPlace, (string) $r->k, 'failed', (int) $r->n);
            $bump($byCompany, (int) $r->b, 'failed', (int) $r->n);
        }
        $publishedIds = $q['targets']()->where('t.status', 'published')->whereBetween('t.publishedAt', [$a, $b])->distinct()->pluck('t.postId')->map(fn ($id) => (int) $id)->all();

        // ---------------- group shares: in the group (published), waiting for its admins, declined, failed ----------------
        $gWhen = "CASE WHEN gs.status = 'published' THEN COALESCE(gs.publishedAt, gs.sharedAt) WHEN gs.status = 'failed' THEN gs.updated_at ELSE gs.sharedAt END";
        $groups = $q['groups']();
        if ($groups) {
            foreach ($groups->whereIn('gs.status', ['published', 'pending', 'declined', 'failed'])
                ->whereRaw("($gWhen) >= ? and ($gWhen) <= ?", [$a, $b])
                ->selectRaw("DATE($gWhen) as d, gs.status as s, COALESCE(gs.brandId, g.brandId) as b, COUNT(*) as n")
                ->groupBy('d', 's', 'b')->get() as $r) {
                $i = $at($r->d);
                if ($i === null) {
                    continue;
                }
                $c = (int) $r->n;
                if ($r->s === 'published') {
                    $add('group', $i, $c);
                    $series['groups'][$i] += $c;
                    $bump($byPlace, 'group', 'published', $c);
                    $bump($byCompany, (int) $r->b, 'published', $c);
                } elseif ($r->s === 'failed') {
                    $series['failed'][$i] += $c;
                    $failed['shares'] += $c;
                    $bump($byPlace, 'group', 'failed', $c);
                    $bump($byCompany, (int) $r->b, 'failed', $c);
                } elseif ($r->s === 'pending') {
                    $groupsWaiting += $c;
                } else {
                    $groupsDeclined += $c;
                }
            }
        }

        // ---------------- profile shares: shared (by when) and failed ----------------
        $pWhen = "CASE WHEN ps.status = 'failed' THEN ps.updated_at ELSE ps.sharedAt END";
        $profile = $q['profile']();
        if ($profile) {
            foreach ($profile->whereIn('ps.status', ['shared', 'failed'])
                ->whereRaw("($pWhen) >= ? and ($pWhen) <= ?", [$a, $b])
                ->selectRaw("DATE($pWhen) as d, ps.status as s, ps.brandId as b, COUNT(*) as n")
                ->groupBy('d', 's', 'b')->get() as $r) {
                $i = $at($r->d);
                if ($i === null) {
                    continue;
                }
                $c = (int) $r->n;
                if ($r->s === 'shared') {
                    $add('profile', $i, $c);
                    $series['profile'][$i] += $c;
                    $bump($byPlace, 'profile', 'published', $c);
                    $bump($byCompany, (int) $r->b, 'published', $c);
                } else {
                    $series['failed'][$i] += $c;
                    $failed['shares'] += $c;
                    $bump($byPlace, 'profile', 'failed', $c);
                    $bump($byCompany, (int) $r->b, 'failed', $c);
                }
            }
        }

        // ---------------- link clicks (people, not link previewers) ----------------
        $hours = array_fill(0, 24, 0);
        $perPost = collect();
        $perGroup = collect();
        $clicks = $q['clicks'];
        if ($clicks() !== null) {
            foreach ($clicks()->whereBetween('c.clickedAt', [$a, $b])
                ->selectRaw('DATE(c.clickedAt) as d, l.channel as k, COALESCE(l.brandId, p.brandId) as b, COUNT(*) as n, SUM(CASE WHEN c.isUnique = 1 THEN 1 ELSE 0 END) as u')
                ->groupBy('d', 'k', 'b')->get() as $r) {
                $i = $at($r->d);
                if ($i === null) {
                    continue;
                }
                $series['clicks'][$i] += (int) $r->n;
                $series['unique'][$i] += (int) $r->u;
                $bump($byPlace, (string) ($r->k ?: 'other'), 'clicks', (int) $r->n);
                $bump($byCompany, (int) $r->b, 'clicks', (int) $r->n);
            }
            foreach ($clicks()->whereBetween('c.clickedAt', [$a, $b])->selectRaw($this->hourOf('c.clickedAt') . ' as h, COUNT(*) as n')->groupBy('h')->get() as $r) {
                $h = (int) $r->h;
                if ($h >= 0 && $h < 24) {
                    $hours[$h] += (int) $r->n;
                }
            }
            $perPost = $clicks()->whereBetween('c.clickedAt', [$a, $b])->selectRaw('l.postId as pid, COUNT(*) as n')->groupBy('pid')->get()
                ->map(fn ($r) => ['id' => $r->pid ? (int) $r->pid : null, 'n' => (int) $r->n]);
            if ($this->has('studio_group_shares')) {
                $perGroup = $clicks()->whereBetween('c.clickedAt', [$a, $b])->join('studio_group_shares as gs', 'gs.id', '=', 'l.groupShareId')
                    ->where('gs.delete_status', 'active')->selectRaw('gs.groupId as gid, COUNT(*) as n')->groupBy('gid')->get()
                    ->map(fn ($r) => ['id' => (int) $r->gid, 'n' => (int) $r->n]);
            }
        }

        // ---------------- followers, views and engagements (the companies' connected pages) ----------------
        $growth = $this->growth($accounts, $brands, $brandId, $from, $today, $index, $n);

        // ---------------- lists ----------------
        $placeInfo = collect(self::places())->keyBy('key');
        $placeRows = [];
        foreach ($byPlace as $key => $x) {
            if ($x['published'] + $x['failed'] + $x['clicks'] === 0) {
                continue;
            }
            $placeRows[] = ['key' => (string) $key, 'label' => $placeInfo[$key]['label'] ?? ($key === 'other' ? 'Other links' : ucfirst((string) $key))] + $x;
        }
        usort($placeRows, fn ($x, $y) => $this->placeRank($x['key']) <=> $this->placeRank($y['key']));
        $companyRows = [];
        foreach ($brands as $brand) {
            $x = $byCompany[$brand->id] ?? null;
            if ($x && $x['published'] + $x['failed'] + $x['clicks'] > 0) {
                $companyRows[] = ['id' => (int) $brand->id, 'name' => $brand->name] + $x;
            }
        }

        return [
            'range' => [
                'days' => $days,
                'from' => $from->toDateString(),
                'to' => $today->toDateString(),
                'label' => $from->format('M j, Y') . ' – ' . $today->format('M j, Y'),
                'bucket' => $weekly ? 'week' : 'day',
                'capped' => $capped,
            ],
            'filters' => ['brand' => $brandId, 'platform' => $platform],
            'updated' => Carbon::now('Asia/Manila')->format('g:i A'),
            'buckets' => $buckets,
            'kpis' => [
                'published' => ['n' => array_sum($series['published']), 'posts' => count($publishedIds), 'spark' => $series['published']],
                'groups' => ['n' => array_sum($series['groups']), 'waiting' => $groupsWaiting, 'declined' => $groupsDeclined, 'spark' => $series['groups']],
                'profile' => ['n' => array_sum($series['profile']), 'spark' => $series['profile']],
                'clicks' => ['n' => array_sum($series['clicks']), 'unique' => array_sum($series['unique']), 'spark' => $series['clicks']],
                'failed' => ['n' => $failed['posts'] + $failed['shares'], 'posts' => $failed['posts'], 'shares' => $failed['shares'], 'spark' => $series['failed']],
                'followers' => $growth['kpi'],
                'views' => $growth['views'],
                'engagements' => $growth['engagements'],
            ],
            'out' => collect($out)->map(fn ($data, $key) => ['key' => (string) $key, 'data' => $data])
                ->sortBy(fn ($s) => $this->placeRank($s['key']))->values()->all(),
            'clicks' => ['n' => $series['clicks'], 'unique' => $series['unique']],
            'followers' => $growth['series'],
            'byPlace' => $placeRows,
            'byCompany' => $companyRows,
            'topPosts' => $this->topPosts($perPost, $brands),
            'topGroups' => $this->topGroups($perGroup),
            'hours' => $hours,
            'types' => $this->types($publishedIds, $perPost),
        ];
    }

    // ---------------- the scoped queries (the admin's own rows, active, of the companies asked for) ----------------

    private function targets(int $uid, array $ids, ?string $platform): Builder
    {
        return DB::table('studio_post_targets as t')
            ->join('studio_posts as p', 'p.id', '=', 't.postId')
            ->where('p.usersId', $uid)->where('p.delete_status', 'active')->where('t.delete_status', 'active')
            ->whereIn('p.brandId', $ids)
            ->when($platform, fn ($q) => $q->where('t.platform', $platform));
    }

    private function groupShares(int $uid, array $ids, ?string $platform): ?Builder
    {
        if (($platform && $platform !== 'group') || ! $this->has('studio_group_shares') || ! $this->has('studio_fb_groups')) {
            return null;
        }

        return DB::table('studio_group_shares as gs')
            ->leftJoin('studio_fb_groups as g', 'g.id', '=', 'gs.groupId')
            ->where('gs.usersId', $uid)->where('gs.delete_status', 'active')
            ->where(fn ($q) => $q->whereNull('g.id')->orWhere('g.delete_status', 'active'))
            ->whereIn(DB::raw('COALESCE(gs.brandId, g.brandId)'), $ids);
    }

    private function profileShares(int $uid, array $ids, ?string $platform): ?Builder
    {
        if (($platform && $platform !== 'profile') || ! $this->has('studio_profile_shares')) {
            return null;
        }

        return DB::table('studio_profile_shares as ps')
            ->where('ps.usersId', $uid)->where('ps.delete_status', 'active')
            ->whereIn('ps.brandId', $ids);
    }

    private function clicks(int $uid, array $ids, ?string $platform): ?Builder
    {
        if (! $this->has('studio_short_links') || ! $this->has('studio_link_clicks')) {
            return null;
        }

        return DB::table('studio_link_clicks as c')
            ->join('studio_short_links as l', 'l.id', '=', 'c.linkId')
            ->leftJoin('studio_posts as p', 'p.id', '=', 'l.postId')
            ->where('l.usersId', $uid)->where('l.delete_status', 'active')
            ->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.delete_status', 'active'))
            ->where('c.isBot', false)
            ->whereIn(DB::raw('COALESCE(l.brandId, p.brandId)'), $ids)
            ->when($platform, fn ($q) => $q->where('l.channel', $platform));
    }

    /** The companies' connected pages whose followers are read (as on Page growth), of the company and platform asked for. */
    private function accounts(?int $brandId, array $ids, ?string $platform): Collection
    {
        if (! StudioAccountStats::installed() || ($platform && ! in_array($platform, StudioAccountStats::PLATFORMS, true))) {
            return collect();
        }

        return StudioAccountStats::accounts($brandId)
            ->filter(fn (StudioAccount $a) => in_array((int) $a->brandId, $ids, true) && (! $platform || $a->platform === $platform) && $a->usableBy($this->uid()))
            ->values();
    }

    /** "All": the day of the first result (a post live, a share, a click, a follower read). */
    private function firstResult(array $q, Collection $accounts): ?string
    {
        $groups = $q['groups']();
        $profile = $q['profile']();
        $clicks = $q['clicks']();
        $firsts = [
            $q['targets']()->where('t.status', 'published')->min('t.publishedAt'),
            $q['targets']()->where('t.status', 'failed')->min('t.updated_at'),
            $groups ? $groups->whereNotNull('gs.sharedAt')->min('gs.sharedAt') : null,
            $profile ? $profile->whereNotNull('ps.sharedAt')->min('ps.sharedAt') : null,
            $clicks ? $clicks->min('c.clickedAt') : null,
            $accounts->isNotEmpty() ? DB::table('studio_account_stats')->where('delete_status', 'active')->whereIn('accountId', $accounts->pluck('id')->all())->min('statDate') : null,
        ];
        $firsts = array_filter(array_map(fn ($v) => $v ? substr((string) $v, 0, 10) : null, $firsts));

        return $firsts ? min($firsts) : null;
    }

    // ---------------- followers / views / engagements ----------------

    /**
     * Followers gained per company (all companies) or per page (one company):
     * each page counts from its last read before the range (else its first
     * read in it), a day without a read keeps the day before. Views and
     * engagements are the daily numbers Meta gives (insightsDate).
     */
    private function growth(Collection $accounts, Collection $brands, ?int $brandId, Carbon $from, Carbon $today, array $index, int $n): array
    {
        $none = ['kpi' => null, 'views' => null, 'engagements' => null, 'series' => ['by' => $brandId ? 'page' : 'company', 'list' => []]];
        if ($accounts->isEmpty()) {
            return $none;
        }
        $ids = $accounts->pluck('id')->all();
        $fromDate = $from->toDateString();
        $after = $today->copy()->addDay()->toDateString(); // statDate may be stored as "Y-m-d 00:00:00": compare with the next day
        $rows = DB::table('studio_account_stats')->where('delete_status', 'active')->whereIn('accountId', $ids)
            ->whereNotNull('followers')->where('statDate', '>=', $fromDate)->where('statDate', '<', $after)
            ->orderBy('statDate')->get(['accountId', 'statDate', 'followers']);
        $last = DB::table('studio_account_stats')->where('delete_status', 'active')->whereIn('accountId', $ids)
            ->whereNotNull('followers')->where('statDate', '<', $fromDate)
            ->selectRaw('accountId, MAX(statDate) as md')->groupBy('accountId');
        $before = DB::table('studio_account_stats as s')->joinSub($last, 'm', fn ($j) => $j->on('m.accountId', '=', 's.accountId')->on('m.md', '=', 's.statDate'))
            ->where('s.delete_status', 'active')->get(['s.accountId', 's.followers'])
            ->mapWithKeys(fn ($r) => [(int) $r->accountId => (int) $r->followers]);

        $per = [];
        foreach ($rows as $r) {
            $per[(int) $r->accountId][substr((string) $r->statDate, 0, 10)] = (int) $r->followers;
        }
        $dates = array_keys($index);
        $groups = [];
        $kpi = ['gained' => 0, 'now' => 0, 'pages' => 0];
        $platformCount = $accounts->countBy('platform');
        foreach ($accounts as $acc) {
            $mine = $per[$acc->id] ?? [];
            if ($mine === []) {
                continue; // not read in the range
            }
            $start = $before[$acc->id] ?? reset($mine);
            $cur = $before[$acc->id] ?? null;
            $vals = array_fill(0, $n, null);
            foreach ($dates as $d) {
                if (isset($mine[$d])) {
                    $cur = $mine[$d];
                }
                if ($cur !== null) {
                    $vals[$index[$d]] = $cur; // a week keeps its last day's number
                }
            }
            $kpi['gained'] += $cur - $start;
            $kpi['now'] += $cur;
            $kpi['pages']++;

            $info = $acc->platformInfo();
            $key = $brandId ? 'a' . $acc->id : 'b' . $acc->brandId;
            $groups[$key] ??= $brandId
                ? ['key' => $key, 'label' => ($acc->name ?: ($acc->username ?: ($info['label'] ?? $acc->platform))) . ' · ' . ($info['label'] ?? $acc->platform),
                    'colorKey' => $acc->platform, 'repeat' => ($platformCount[$acc->platform] ?? 0) > 1, 'gained' => array_fill(0, $n, null), 'total' => array_fill(0, $n, null)]
                : ['key' => $key, 'label' => optional($brands->firstWhere('id', $acc->brandId))->name ?? 'A company', 'colorKey' => 'b' . $acc->brandId,
                    'repeat' => false, 'gained' => array_fill(0, $n, null), 'total' => array_fill(0, $n, null)];
            foreach ($vals as $i => $v) {
                if ($v !== null) {
                    $groups[$key]['gained'][$i] = (int) $groups[$key]['gained'][$i] + ($v - $start);
                    $groups[$key]['total'][$i] = (int) $groups[$key]['total'][$i] + $v;
                }
            }
        }
        if ($brandId) {
            $list = array_values($groups);
        } else {
            $list = [];
            foreach ($brands as $brand) {
                if (isset($groups['b' . $brand->id])) {
                    $list[] = $groups['b' . $brand->id];
                }
            }
        }

        $views = ['n' => null, 'spark' => array_fill(0, $n, null)];
        $eng = ['n' => null, 'spark' => array_fill(0, $n, null)];
        foreach (DB::table('studio_account_stats')->where('delete_status', 'active')->whereIn('accountId', $ids)
            ->whereNotNull('insightsDate')->where('insightsDate', '>=', $fromDate)->where('insightsDate', '<', $after)
            ->selectRaw('DATE(insightsDate) as d, SUM(dayViews) as v, SUM(dayEngagements) as e, COUNT(dayViews) as hv, COUNT(dayEngagements) as he')
            ->groupBy('d')->get() as $r) {
            $i = $index[substr((string) $r->d, 0, 10)] ?? null;
            if ($i === null) {
                continue;
            }
            if ((int) $r->hv > 0) {
                $views['n'] = (int) $views['n'] + (int) $r->v;
                $views['spark'][$i] = (int) $views['spark'][$i] + (int) $r->v;
            }
            if ((int) $r->he > 0) {
                $eng['n'] = (int) $eng['n'] + (int) $r->e;
                $eng['spark'][$i] = (int) $eng['spark'][$i] + (int) $r->e;
            }
        }
        $fill = fn (array $x) => $x['n'] === null ? $x : ['n' => $x['n'], 'spark' => array_map(fn ($v) => (int) $v, $x['spark'])];

        return [
            'kpi' => $kpi['pages'] ? $kpi : null,
            'views' => $fill($views),
            'engagements' => $fill($eng),
            'series' => ['by' => $brandId ? 'page' : 'company', 'list' => $list],
        ];
    }

    // ---------------- ranked lists ----------------

    /** The 10 most-clicked posts, the rest (and clicks on links of no post) folded into "Other". */
    private function topPosts(Collection $perPost, Collection $brands): array
    {
        $ranked = $perPost->filter(fn ($x) => $x['id'] !== null)->sortByDesc(fn ($x) => [$x['n'], $x['id']])->values();
        $top = $ranked->take(10);
        $posts = $top->isEmpty() ? collect() : StudioPost::whereIn('id', $top->pluck('id')->all())->get(['id', 'brandId', 'title', 'caption', 'publishedAt'])->keyBy('id');
        $rows = $top->map(function ($x) use ($posts, $brands) {
            $p = $posts->get($x['id']);

            return [
                'id' => $x['id'],
                'label' => $p ? $p->excerpt(60) : 'A removed post',
                'company' => $p ? optional($brands->firstWhere('id', $p->brandId))->name : null,
                'at' => $p && $p->publishedAt ? $p->publishedAt->format('M j') : null,
                'clicks' => $x['n'],
            ];
        })->values()->all();
        $rest = $perPost->sum('n') - $top->sum('n');

        return ['list' => $rows, 'other' => ['clicks' => $rest, 'count' => max(0, $ranked->count() - $top->count()) + ($perPost->contains(fn ($x) => $x['id'] === null) ? 1 : 0)]];
    }

    /** The 10 Facebook groups whose shares got the most clicks, the rest folded into "Other". */
    private function topGroups(Collection $perGroup): array
    {
        $ranked = $perGroup->sortByDesc(fn ($x) => [$x['n'], $x['id']])->values();
        $top = $ranked->take(10);
        $names = $top->isEmpty() ? collect() : StudioFbGroup::whereIn('id', $top->pluck('id')->all())->get(['id', 'name', 'fbGroupId'])->keyBy('id');
        $rows = $top->map(function ($x) use ($names) {
            $g = $names->get($x['id']);

            return ['id' => $x['id'], 'label' => $g ? ($g->name ?: ($g->fbGroupId ? 'Group ' . $g->fbGroupId : 'Group #' . $g->id)) : 'A removed group', 'clicks' => $x['n']];
        })->values()->all();

        return ['list' => $rows, 'other' => ['clicks' => $ranked->sum('n') - $top->sum('n'), 'count' => $ranked->count() - $top->count()]];
    }

    /** Posts that went out in the range and clicks in the range, by kind of post (video, photo, several photos, words only). */
    private function types(array $publishedIds, Collection $perPost): array
    {
        $ids = array_values(array_unique(array_merge($publishedIds, $perPost->pluck('id')->filter()->all())));
        $typeOf = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (DB::table('studio_posts as p')->leftJoin('studio_media as m', 'm.id', '=', 'p.mediaId')
                ->whereIn('p.id', $chunk)->get(['p.id', 'p.mediaIds', 'm.kind']) as $r) {
                $many = count(array_filter((array) json_decode((string) $r->mediaIds, true))) > 1;
                $typeOf[(int) $r->id] = $many ? 'carousel' : ($r->kind === 'video' ? 'video' : ($r->kind ? 'photo' : 'words'));
            }
        }
        $out = [];
        foreach (self::TYPES as $key => $label) {
            $out[$key] = ['key' => $key, 'label' => $label, 'posts' => 0, 'clicks' => 0];
        }
        foreach ($publishedIds as $id) {
            if (isset($typeOf[$id])) {
                $out[$typeOf[$id]]['posts']++;
            }
        }
        foreach ($perPost as $x) {
            if ($x['id'] !== null && isset($typeOf[$x['id']])) {
                $out[$typeOf[$x['id']]]['clicks'] += $x['n'];
            }
        }

        return array_values(array_filter($out, fn ($x) => $x['posts'] + $x['clicks'] > 0));
    }

    // ---------------- small helpers ----------------

    private function placeRank(string $key): int
    {
        $i = array_search($key, self::PLACES, true);

        return $i === false ? 99 : $i;
    }

    /** The hour of a stored time (stored in Manila time, the app's timezone). */
    private function hourOf(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "CAST(strftime('%H', $column) AS INTEGER)" : "HOUR($column)";
    }

    private array $tables = [];

    private function has(string $table): bool
    {
        if (! array_key_exists($table, $this->tables)) {
            try {
                $this->tables[$table] = Schema::hasTable($table);
            } catch (\Throwable $e) {
                $this->tables[$table] = false;
            }
        }

        return $this->tables[$table];
    }
}
