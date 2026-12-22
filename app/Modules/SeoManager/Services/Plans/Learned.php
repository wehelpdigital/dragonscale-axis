<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoIndexCheck;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\FixImpact;
use App\Modules\SeoManager\Services\Google;
use App\Modules\SeoManager\Services\IndexWatch;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What the work done before did (2026-12-23, the autopilot: "seo is improved overtime"), for the AI that plans
 * the next work: each changed page's clicks and place on Google before and after (FixImpact, the same verdicts as
 * Reports > Fix impact), each earlier batch's numbers (PlanResults, Reports > Batches), and how the articles the
 * content growth wrote are doing on Google. The analysis does more of what helped and tries another way where a
 * change did not; the article planner writes more next to the topics that are read.
 */
final class Learned
{
    const FIX_DAYS = 150;     // changes this far back are read
    const MAX_PAGES = 25;
    const MAX_BATCHES = 5;
    const MAX_ARTICLES = 30;
    const ARTICLE_DAYS = 14;  // an article this young has no numbers worth reading yet
    const CACHE_HOURS = 6;

    /** For PlanMaker: [pages => [...], batches => [...]], or null when nothing was done before. */
    public static function forPlan(SeoSite $site): ?array
    {
        $out = array_filter(['pagesChanged' => self::pages($site), 'earlierBatches' => self::batches($site)]);

        return $out ?: null;
    }

    /** Each page changed before: what was done, and what Google did with it after. Best and worst first. */
    public static function pages(SeoSite $site): array
    {
        try {
            $fixes = FixImpact::fixes([$site->id], Carbon::now()->subDays(self::FIX_DAYS), Carbon::now()->subDays(FixImpact::MIN_AFTER));
            if (!$fixes) {
                return [];
            }
            $r = FixImpact::pages((int) $site->usersId, collect([$site->id => $site]), $fixes);
        } catch (\Throwable $e) {
            Log::info('SEO learned: fix results not read', ['site' => $site->id, 'error' => $e->getMessage()]);

            return [];
        }
        $rank = ['better' => 0, 'worse' => 1, 'same' => 2, 'little' => 3];
        $rows = array_filter((array) ($r['rows'] ?? []), fn ($x) => isset($rank[$x['verdict'] ?? '']));
        usort($rows, fn ($a, $b) => [$rank[$a['verdict']], $b['day']] <=> [$rank[$b['verdict']], $a['day']]);

        return array_map(fn ($x) => array_filter([
            'page' => $x['path'], 'changedOn' => $x['day'],
            'whatWasDone' => array_values(array_unique(array_map(fn ($f) => (string) $f['title'], array_slice((array) $x['fixes'], 0, 3)))),
            'result' => ['better' => 'more clicks or a better place on Google', 'worse' => 'fewer clicks or a worse place', 'same' => 'no real change', 'little' => 'too few searches to tell'][$x['verdict']],
            'clicksChange' => isset($x['changes']['clicks']) ? $x['changes']['clicks'] . '%' : null,
            'placesUp' => $x['changes']['position'] ?? null,
        ], fn ($v) => $v !== null && $v !== []), array_slice($rows, 0, self::MAX_PAGES));
    }

    /** The company's last batches marked done: how many things this site had in each, and the numbers since. */
    public static function batches(SeoSite $site): array
    {
        if (!Plans::installed()) {
            return [];
        }
        $out = [];
        foreach (SeoPlanBatch::active()->where('usersId', $site->usersId)->where('businessKey', $site->businessKey)->where('status', SeoPlanBatch::DONE)
            ->whereNotNull('doneAt')->orderByDesc('doneAt')->limit(self::MAX_BATCHES)->get() as $b) {
            $done = SeoPlanItem::active()->where('batchId', $b->id)->where('siteId', $site->id)->where('status', SeoPlanItem::DONE)->orderBy('itemOrder')->get(['title', 'taskGroup']);
            if ($done->isEmpty()) {
                continue;
            }
            $last = collect((array) $b->records)->sortByDesc('day')->first();
            $mine = $last ? ($last['sites'][$site->id] ?? $last['sites'][(string) $site->id] ?? null) : null;
            $out[] = array_filter([
                'batch' => $b->number, 'doneOn' => $b->doneAt->timezone('Asia/Manila')->toDateString(), 'thingsDone' => $done->count(),
                'some' => $done->take(6)->pluck('title')->all(),
                'after' => $mine ? array_filter([
                    'days' => $last['day'] ?? null,
                    'result' => ['better' => 'better', 'worse' => 'worse', 'same' => 'about the same', 'little' => 'too little to tell', 'early' => 'too early to tell', 'nodata' => 'no numbers'][$mine['verdict'] ?? ''] ?? null,
                    'clicksChange' => isset($mine['changes']['clicks']) ? $mine['changes']['clicks'] . '%' : null,
                    'visitsChange' => isset($mine['changes']['sessions']) ? $mine['changes']['sessions'] . '%' : null,
                    'goalsChange' => isset($mine['changes']['keyEvents']) ? $mine['changes']['keyEvents'] . '%' : null,
                ], fn ($v) => $v !== null) : 'not measured yet',
            ], fn ($v) => $v !== null && $v !== []);
        }

        return $out;
    }

    /** For GrowthPlanner: the articles written before, with Google's numbers for the last 28 days. */
    public static function articles(SeoSite $site): array
    {
        if (!Schema::hasTable('seo_contents')) {
            return [];
        }
        $list = SeoContent::active()->where('siteId', $site->id)->whereIn('status', [SeoContent::PUBLISHED, SeoContent::PLACED])->whereNotNull('target')
            ->orderByDesc('publishedAt')->orderByDesc('id')->limit(self::MAX_ARTICLES)->get(['id', 'title', 'focusKeyword', 'target', 'publishedAt', 'updated_at']);
        if ($list->isEmpty()) {
            return [];
        }
        $numbers = self::numbers($site, $list->map(fn ($c) => Analyzer::pathOf((string) $c->target))->all());
        $young = Carbon::now()->subDays(self::ARTICLE_DAYS);

        return $list->map(function ($c) use ($numbers, $young, $site) {
            $path = Analyzer::pathOf((string) $c->target);
            $at = $c->publishedAt ?: $c->updated_at;
            $n = $numbers[$path] ?? null;
            $idx = IndexWatch::of((int) $site->id, (string) $c->target);

            return array_filter([
                'title' => $c->title, 'keyword' => $c->focusKeyword, 'page' => $path, 'published' => $at?->timezone('Asia/Manila')->toDateString(),
                'onGoogle' => $idx ? ($idx->state === SeoIndexCheck::INDEXED ? 'yes' : ($idx->state === SeoIndexCheck::NOT_INDEXED ? 'not yet' . ($idx->coverage ? ' (' . $idx->coverage . ')' : '') : null)) : null,
                'last28Days' => $at && $at->gt($young) ? 'too new to tell' : ($numbers === null ? null : ($n ? ['seen' => $n['impressions'], 'clicks' => $n['clicks'], 'place' => $n['position']] : ['seen' => 0, 'clicks' => 0])),
            ], fn ($v) => $v !== null && $v !== '');
        })->values()->all();
    }

    /** Search Console's last 28 days of these pages: path => [clicks, impressions, position]; null when it cannot be asked. */
    private static function numbers(SeoSite $site, array $paths): ?array
    {
        $g = $site->gscProperty ? Google::for(SeoSetting::for((int) $site->usersId)) : null;
        if (!$g || !$paths) {
            return null;
        }
        $paths = array_values(array_unique($paths));
        sort($paths);
        [$from, $to] = Analyzer::gscRange(0);
        $key = 'seo:learned:articles:' . $site->id . ':' . $from . ':' . md5(implode('|', $paths));
        try {
            return Cache::remember($key, now()->addHours(self::CACHE_HOURS), function () use ($g, $site, $paths, $from, $to) {
                $alts = array_map(fn ($p) => $p === '/' ? '' : FixImpact::re2(rtrim($p, '/')), $paths);
                $rows = $g->gscQuery((string) $site->gscProperty, $from, $to, ['page'], 1000,
                    [['dimension' => 'page', 'operator' => 'includingRegex', 'expression' => '^https?://[^/]+(' . implode('|', $alts) . ')/?([?#].*)?$']]);
                $out = [];
                foreach ($rows as $r) {
                    $p = Analyzer::pathOf((string) $r['page']);
                    $cur = $out[$p] ?? ['clicks' => 0, 'impressions' => 0, 'pw' => 0.0];
                    $out[$p] = ['clicks' => $cur['clicks'] + $r['clicks'], 'impressions' => $cur['impressions'] + $r['impressions'], 'pw' => $cur['pw'] + $r['position'] * $r['impressions']];
                }

                return array_map(fn ($x) => ['clicks' => $x['clicks'], 'impressions' => $x['impressions'], 'position' => $x['impressions'] ? round($x['pw'] / $x['impressions'], 1) : null], $out);
            });
        } catch (\Throwable $e) {
            Log::info('SEO learned: article numbers not read', ['site' => $site->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
