<?php

namespace App\Http\Controllers\Studio;

use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Models\StudioBrand;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioInsights;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Studio > Page growth (2026-12-09: "see the history of performance of each
 * page, its engagement, likes, followers"): each connected account's
 * followers, likes and daily views / reach / engagements over time, a row a
 * day read by studio:run (StudioAccountStats), next to how many Studio posts
 * went out on it each day.
 *
 * Filters (2026-12-17: "an option to specify the date filter, and to multi level filter like what company
 * and what social media, or social media type only"): a period (7 / 30 / 90 / 365 days, or any from–to
 * up to two years), companies, networks (Facebook = Page + profile, LinkedIn = profile + Page, ...),
 * the kind of account (company pages and channels / personal profiles) and single pages; each narrows
 * the next. GET ?days= | ?from=&to=, brands[]= (or the old brand=), networks[]=, kinds[]=, accounts[]=.
 */
class StudioGrowthController extends StudioBaseController
{
    public const RANGES = [7, 30, 90, 365];

    /** The longest from–to period. */
    public const MAX_DAYS = 730;

    /** platform => network ("social media type"). */
    public const NETWORKS = [
        'facebook' => 'facebook', 'fbprofile' => 'facebook', 'instagram' => 'instagram', 'youtube' => 'youtube',
        'tiktok' => 'tiktok', 'linkedin' => 'linkedin', 'linkedin_page' => 'linkedin', 'pinterest' => 'pinterest', 'reddit' => 'reddit',
    ];

    public const NETWORK_INFO = [
        'facebook' => ['label' => 'Facebook', 'icon' => 'bxl-facebook-circle', 'color' => '#1877f2'],
        'instagram' => ['label' => 'Instagram', 'icon' => 'bxl-instagram', 'color' => '#e1306c'],
        'youtube' => ['label' => 'YouTube', 'icon' => 'bxl-youtube', 'color' => '#ff0000'],
        'tiktok' => ['label' => 'TikTok', 'icon' => 'bxl-tiktok', 'color' => '#111111'],
        'linkedin' => ['label' => 'LinkedIn', 'icon' => 'bxl-linkedin-square', 'color' => '#0a66c2'],
        'pinterest' => ['label' => 'Pinterest', 'icon' => 'bxl-pinterest', 'color' => '#e60023'],
        'reddit' => ['label' => 'Reddit', 'icon' => 'bxl-reddit', 'color' => '#ff4500'],
    ];

    /** Platforms that are always a person's own profile. */
    private const PROFILE_PLATFORMS = ['fbprofile', 'linkedin'];

    public function index()
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }

        return view('studio.growth', [
            'brands' => StudioBrand::active()->visibleTo($this->uid())->ordered()->get(),
            'platforms' => \App\Services\Studio\Platforms\StudioPlatforms::offered(),
            'networks' => self::NETWORK_INFO,
            'ranges' => self::RANGES,
            'maxDays' => self::MAX_DAYS,
            'today' => StudioAccountStats::now()->toDateString(),
            'installed' => StudioAccountStats::installed(),
            'metaInsights' => StudioInsights::metaInsightsOn(),
            'readAfter' => StudioAccountStats::READ_AFTER,
            'routes' => $this->routes() + [
                'data' => route('studio-growth.data'),
                'refresh' => route('studio-growth.refresh'),
            ],
        ]);
    }

    /** ?days= | ?from=&to=, brands[], networks[], kinds[], accounts[] (see the class comment) */
    public function data(Request $request)
    {
        return $this->ok($this->build($request));
    }

    /** "Read now": every account (of the chosen company) read again. */
    public function refresh(Request $request)
    {
        if (! StudioAccountStats::installed()) {
            return $this->fail('Page growth is not installed on this server yet (php artisan migrate).');
        }
        @set_time_limit(300);
        $brands = $this->ints($request->input('brands', $request->input('brand')));
        $n = 0;
        foreach ($brands ?: [null] as $brand) {
            $n += StudioAccountStats::readNow($brand);
        }

        return $this->ok(['read' => $n], $n > 0
            ? 'Read the numbers of ' . $n . ' account' . ($n === 1 ? '' : 's') . ' again.'
            : 'No account to read: connect each company\'s accounts in Studio > Settings first.');
    }

    private function build(Request $request): array
    {
        [$from, $today, $days] = $this->period($request);
        $dates = [];
        for ($d = $from->copy(); $d->lte($today); $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $brandIds = $this->ints($request->input('brands', $request->input('brand')));
        $networks = array_values(array_intersect($this->strings($request->input('networks')), array_keys(self::NETWORK_INFO)));
        $kinds = array_values(array_intersect($this->strings($request->input('kinds')), ['page', 'profile']));
        $accountIds = $this->ints($request->input('accounts'));

        $all = StudioAccountStats::installed() ? StudioAccountStats::accounts()->load('brand') : collect();
        // (2026-12-31) the companies' pages and the admin's own personal account and LinkedIn, never another admin's
        $all = $all->filter(fn (StudioAccount $a) => (! $a->brand || $a->brand->visibleTo($this->uid())) && $a->usableBy($this->uid()))->values();
        // each level narrows the next: the pages to pick from are the ones the company / network / kind leave
        $choices = $all->filter(fn (StudioAccount $a) => (! $brandIds || in_array((int) $a->brandId, $brandIds, true))
            && (! $networks || in_array($this->network($a), $networks, true))
            && (! $kinds || in_array($this->kind($a), $kinds, true)))->values();
        $accounts = $accountIds ? $choices->filter(fn (StudioAccount $a) => in_array((int) $a->id, $accountIds, true))->values() : $choices;
        $ids = $accounts->pluck('id')->all();
        $rows = $ids ? StudioAccountStat::active()->whereIn('accountId', $ids)->where('statDate', '>=', $from->toDateString())
            ->where('statDate', '<', $today->copy()->addDay()->toDateString())->orderBy('statDate')->get()->groupBy('accountId') : collect();
        // the last day read before the period: where its change is counted from
        $before = [];
        foreach ($ids as $id) {
            $before[$id] = StudioAccountStat::active()->where('accountId', $id)->where('statDate', '<', $from->toDateString())
                ->whereNotNull('followers')->orderByDesc('statDate')->first();
        }
        $posts = $ids ? StudioPostTarget::active()->whereIn('accountId', $ids)->where('status', 'published')
            ->where('publishedAt', '>=', $from)->where('publishedAt', '<', $today->copy()->addDay())->get(['accountId', 'publishedAt'])->groupBy('accountId') : collect();

        $out = [];
        $totals = ['accounts' => 0, 'withNumbers' => 0, 'followers' => 0, 'gained' => 0, 'views' => null, 'engagements' => null, 'studioPosts' => 0, 'readAt' => null];
        // 2026-12-30: one profile connected for several companies (John Tugare's LinkedIn for every
        // company) is one audience: its followers, gain, views and engagements count once in the totals
        $counted = [];
        foreach ($accounts as $a) {
            $list = $rows->get($a->id, collect());
            $out[] = $one = $this->account($a, $list, $before[$a->id] ?? null, $posts->get($a->id, collect()), $dates);
            $totals['studioPosts'] += $one['sums']['studioPosts'];
            $read = $list->whereNotNull('readAt')->max('readAt');
            if ($read && (! $totals['readAt'] || $read->gt($totals['readAt']))) {
                $totals['readAt'] = $read;
            }
            if (isset($counted[$one['same']])) {
                continue;
            }
            $counted[$one['same']] = true;
            $totals['accounts']++;
            if ($one['latest']['followers'] !== null) {
                $totals['withNumbers']++;
                $totals['followers'] += $one['latest']['followers'];
            }
            $totals['gained'] += (int) $one['gained'];
            foreach (['views' => 'views', 'engagements' => 'engagements'] as $k => $col) {
                if ($one['sums'][$col] !== null) {
                    $totals[$k] = (int) $totals[$k] + $one['sums'][$col];
                }
            }
        }
        $totals['readAt'] = $totals['readAt'] ? $totals['readAt']->format('M j, g:i A') : null;

        return [
            'days' => $days, 'from' => $from->toDateString(), 'to' => $today->toDateString(), 'dates' => $dates,
            'accounts' => $out, 'totals' => $totals,
            'filters' => ['brands' => $brandIds, 'networks' => $networks, 'kinds' => $kinds, 'accounts' => $accounts->pluck('id')->all()],
            // what each filter can be set to, from every page connected (the page list as the levels above leave it)
            'options' => [
                'brands' => $all->filter(fn ($a) => $a->brand)->map(fn ($a) => ['id' => (int) $a->brandId, 'name' => $a->brand->name])->unique('id')->values(),
                'networks' => $all->map(fn ($a) => $this->network($a))->unique()->values(),
                'kinds' => $all->map(fn ($a) => $this->kind($a))->unique()->values(),
                'accounts' => $choices->map(fn (StudioAccount $a) => ['id' => (int) $a->id, 'name' => $a->name ?: ($a->username ?: $a->platform),
                    'brand' => $a->brand?->name, 'network' => $this->network($a), 'platformLabel' => $a->platformInfo()['label'] ?? $a->platform])->values(),
            ],
        ];
    }

    /** [from, to, days]: ?from=&to= (at most MAX_DAYS, never after today), else ?days= (RANGES), else 30. */
    private function period(Request $request): array
    {
        $today = StudioAccountStats::now()->startOfDay();
        $parse = function ($v) {
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('Y-m-d', $v, 'Asia/Manila')->startOfDay();
            } catch (\Throwable $e) {
                return null;
            }
        };
        $from = $parse($request->input('from'));
        $to = $parse($request->input('to'));
        if ($from || $to) {
            $to = $to && $to->lte($today) ? $to : $today->copy();
            $from = $from && $from->lte($to) ? $from : $to->copy()->subDays(29);
            if ($from->diffInDays($to) >= self::MAX_DAYS) {
                $from = $to->copy()->subDays(self::MAX_DAYS - 1);
            }

            return [$from, $to, (int) $from->diffInDays($to) + 1];
        }
        $days = in_array((int) $request->input('days'), self::RANGES, true) ? (int) $request->input('days') : 30;

        return [$today->copy()->subDays($days - 1), $today, $days];
    }

    private function network(StudioAccount $a): string
    {
        return self::NETWORKS[(string) $a->platform] ?? (string) $a->platform;
    }

    /** "profile" for a person's own account (the Facebook / LinkedIn profile, a personal brand's accounts), else "page". */
    private function kind(StudioAccount $a): string
    {
        return in_array((string) $a->platform, self::PROFILE_PLATFORMS, true) || ($a->brand && $a->brand->isPersonal()) ? 'profile' : 'page';
    }

    /** @return list<int> */
    private function ints($v): array
    {
        $v = is_array($v) ? $v : (($v === null || $v === '') ? [] : explode(',', (string) $v));

        return array_values(array_unique(array_filter(array_map('intval', $v), fn ($n) => $n > 0)));
    }

    /** @return list<string> */
    private function strings($v): array
    {
        $v = is_array($v) ? $v : (($v === null || $v === '') ? [] : explode(',', (string) $v));

        return array_values(array_unique(array_filter(array_map(fn ($x) => strtolower(trim((string) $x)), $v))));
    }

    /** One account: its days in the period, where it is now, and how much it moved. */
    private function account(StudioAccount $a, $list, ?StudioAccountStat $before, $posts, array $dates): array
    {
        $info = $a->platformInfo();
        $byDate = $list->keyBy(fn ($r) => $r->statDate->toDateString());
        $byInsight = $list->filter(fn ($r) => $r->insightsDate !== null)->keyBy(fn ($r) => $r->insightsDate->toDateString());
        $postsByDate = $posts->groupBy(fn ($t) => Carbon::parse($t->publishedAt, 'Asia/Manila')->toDateString())->map->count();

        $days = [];
        $sums = ['views' => null, 'reach' => null, 'engagements' => null, 'studioPosts' => 0];
        foreach ($dates as $date) {
            $r = $byDate->get($date);
            $i = $byInsight->get($date);
            $day = [
                'date' => $date,
                'followers' => $r?->followers,
                'pageLikes' => $r?->pageLikes,
                'following' => $r?->following,
                'posts' => $r?->posts,
                'totalViews' => $r?->totalViews,
                'views' => $i?->dayViews,
                'reach' => $i?->dayReach,
                'engagements' => $i?->dayEngagements,
                'studioPosts' => (int) ($postsByDate[$date] ?? 0),
            ];
            foreach (['views', 'reach', 'engagements'] as $k) {
                if ($day[$k] !== null) {
                    $sums[$k] = (int) $sums[$k] + $day[$k];
                }
            }
            $sums['studioPosts'] += $day['studioPosts'];
            $days[] = $day;
        }

        $read = $list->filter(fn ($r) => $r->hasNumbers());
        $latest = $read->last();
        $first = $before ?? $read->first(fn ($r) => $r->followers !== null);
        $gained = ($latest && $first && $latest->followers !== null && $first->followers !== null && $latest->id !== $first->id)
            ? $latest->followers - $first->followers : null;
        $likesFrom = $before ?? $read->first(fn ($r) => $r->pageLikes !== null);
        $last = $list->last();

        return [
            'id' => $a->id,
            // the same page or profile when it is connected for more than one company
            // (2026-12-31: a Facebook profile is "me" for everyone: it is the same one only for the same admin)
            'same' => $a->platform . ':' . ($a->platform === 'fbprofile' ? 'u' . (int) $a->usersId
                : (trim((string) $a->externalId) !== '' ? mb_strtolower(trim((string) $a->externalId)) : '#' . $a->id)),
            'name' => $a->name ?: ($a->username ?: $info['label']),
            'username' => $a->username,
            'platform' => $a->platform,
            'platformLabel' => $info['label'] ?? $a->platform,
            'network' => $this->network($a),
            'kind' => $this->kind($a),
            'brandId' => (int) $a->brandId,
            'color' => $info['color'] ?? '#74788d',
            'icon' => $info['icon'] ?? 'bx-globe',
            'brand' => $a->brand?->name,
            'avatarUrl' => $a->avatarUrl,
            'profileUrl' => $a->profileUrl,
            'expired' => $a->status === 'expired',
            'latest' => [
                'date' => $latest?->statDate?->format('M j'),
                'followers' => $latest?->followers,
                'pageLikes' => $latest?->pageLikes,
                'following' => $latest?->following,
                'posts' => $latest?->posts,
                'totalViews' => $latest?->totalViews,
            ],
            'gained' => $gained,
            'gainedPct' => $gained !== null && $first->followers > 0 ? round($gained / $first->followers * 100, 1) : null,
            'likesGained' => ($latest && $likesFrom && $latest->pageLikes !== null && $likesFrom->pageLikes !== null && $latest->id !== $likesFrom->id)
                ? $latest->pageLikes - $likesFrom->pageLikes : null,
            'since' => $first?->statDate?->format('M j, Y'),
            'sums' => $sums,
            'days' => $days,
            'note' => $last?->note,
            'readAt' => $last?->readAt?->format('M j, g:i A'),
        ];
    }
}
