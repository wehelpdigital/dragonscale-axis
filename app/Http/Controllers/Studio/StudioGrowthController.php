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
 */
class StudioGrowthController extends StudioBaseController
{
    public const RANGES = [30, 90, 365];

    public function index()
    {
        if (! $this->installed()) {
            return view('studio.not-installed');
        }

        return view('studio.growth', [
            'brands' => StudioBrand::active()->ordered()->get(),
            'platforms' => config('studio.platforms'),
            'installed' => StudioAccountStats::installed(),
            'metaInsights' => StudioInsights::metaInsightsOn(),
            'readAfter' => StudioAccountStats::READ_AFTER,
            'routes' => $this->routes() + [
                'data' => route('studio-growth.data'),
                'refresh' => route('studio-growth.refresh'),
            ],
        ]);
    }

    /** ?days=30|90|365&brand= */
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
        $brand = (int) $request->input('brand') ?: null;
        $n = StudioAccountStats::readNow($brand);

        return $this->ok(['read' => $n], $n > 0
            ? 'Read the numbers of ' . $n . ' account' . ($n === 1 ? '' : 's') . ' again.'
            : 'No account to read (X accounts are read at most every ' . StudioAccountStats::X_MIN_HOURS . ' hours: each read costs X credits).');
    }

    private function build(Request $request): array
    {
        $days = in_array((int) $request->input('days'), self::RANGES, true) ? (int) $request->input('days') : 30;
        $brandId = (int) $request->input('brand') ?: null;
        $today = StudioAccountStats::now()->startOfDay();
        $from = $today->copy()->subDays($days - 1);
        $dates = [];
        for ($d = $from->copy(); $d->lte($today); $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $accounts = StudioAccountStats::installed() ? StudioAccountStats::accounts($brandId)->load('brand') : collect();
        $ids = $accounts->pluck('id')->all();
        $rows = $ids ? StudioAccountStat::active()->whereIn('accountId', $ids)->where('statDate', '>=', $from->toDateString())
            ->orderBy('statDate')->get()->groupBy('accountId') : collect();
        // the last day read before the period: where its change is counted from
        $before = [];
        foreach ($ids as $id) {
            $before[$id] = StudioAccountStat::active()->where('accountId', $id)->where('statDate', '<', $from->toDateString())
                ->whereNotNull('followers')->orderByDesc('statDate')->first();
        }
        $posts = $ids ? StudioPostTarget::active()->whereIn('accountId', $ids)->where('status', 'published')
            ->where('publishedAt', '>=', $from)->get(['accountId', 'publishedAt'])->groupBy('accountId') : collect();

        $out = [];
        $totals = ['accounts' => 0, 'withNumbers' => 0, 'followers' => 0, 'gained' => 0, 'views' => null, 'engagements' => null, 'studioPosts' => 0, 'readAt' => null];
        foreach ($accounts as $a) {
            $list = $rows->get($a->id, collect());
            $out[] = $one = $this->account($a, $list, $before[$a->id] ?? null, $posts->get($a->id, collect()), $dates);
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
            $totals['studioPosts'] += $one['sums']['studioPosts'];
            $read = $list->whereNotNull('readAt')->max('readAt');
            if ($read && (! $totals['readAt'] || $read->gt($totals['readAt']))) {
                $totals['readAt'] = $read;
            }
        }
        $totals['readAt'] = $totals['readAt'] ? $totals['readAt']->format('M j, g:i A') : null;

        return ['days' => $days, 'dates' => $dates, 'accounts' => $out, 'totals' => $totals];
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
            'name' => $a->name ?: ($a->username ?: $info['label']),
            'username' => $a->username,
            'platform' => $a->platform,
            'platformLabel' => $info['label'] ?? $a->platform,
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
