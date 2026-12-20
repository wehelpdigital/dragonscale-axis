<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Support\GoogleAuth;
use Carbon\Carbon;

/**
 * The numbers behind SEO Manager's charts (Reports, a site's page) and the dashboard's
 * pipeline (GA4 / Search Console / keywords / Ubersuggest / pages -> AI -> problems -> fixes).
 * Everything is read from what the checks saved (seo_daily, seo_keyword_positions, seo_runs,
 * seo_issues, seo_fix_log), so the pages never wait on Google.
 */
final class Reports
{
    /** The site ids of the admin, or just $siteId when it is theirs. */
    public static function siteIds(int $userId, ?int $siteId = null): array
    {
        $q = SeoSite::active()->forUser($userId);
        if ($siteId) {
            $q->where('id', $siteId);
        }

        return $q->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    /** [from, to] as dates; a range the page names (7, 28, 90, 180, 365 days) or from / to. */
    public static function range(?string $range, ?string $from = null, ?string $to = null): array
    {
        $today = Carbon::now('Asia/Manila')->startOfDay();
        if ($range === 'custom' && $from && $to) {
            try {
                $f = Carbon::parse($from, 'Asia/Manila')->startOfDay();
                $t = Carbon::parse($to, 'Asia/Manila')->startOfDay();
                if ($f->gt($t)) {
                    [$f, $t] = [$t, $f];
                }
                if ($f->diffInDays($t) > 731) {
                    $f = $t->copy()->subDays(731);
                }

                return [$f, $t];
            } catch (\Throwable $e) {
            }
        }
        $days = in_array((int) $range, [7, 28, 90, 180, 365], true) ? (int) $range : 28;

        return [$today->copy()->subDays($days), $today->copy()->subDay()];
    }

    public static function data(int $userId, ?int $siteId, Carbon $from, Carbon $to): array
    {
        $ids = self::siteIds($userId, $siteId);
        $days = (int) $from->diffInDays($to) + 1;
        $pFrom = $from->copy()->subDays($days);
        $pTo = $from->copy()->subDay();

        $cur = self::daily($ids, $from, $to);
        $prev = self::daily($ids, $pFrom, $pTo);

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days,
                'prevFrom' => $pFrom->toDateString(), 'prevTo' => $pTo->toDateString()],
            'kpis' => ['now' => self::totals($cur), 'before' => self::totals($prev)],
            'daily' => array_values($cur),
            'keywords' => self::keywordSeries($ids, $from, $to),
            'issues' => self::issueSeries($ids, $from, $to),
            'behaviour' => self::behaviour($ids),
            'channels' => self::channels($ids),
            'landing' => self::landing($ids),
            'queries' => self::queries($ids),
        ];
    }

    /** Day by day, every day of the range (empty days as nulls, so lines show the gap). */
    public static function daily(array $ids, Carbon $from, Carbon $to): array
    {
        $out = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $out[$d->toDateString()] = ['day' => $d->toDateString(), 'clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null,
                'sessions' => null, 'users' => null, 'engaged' => null, 'engagementRate' => null, 'avgSeconds' => null, 'keyEvents' => null];
        }
        if (!$ids) {
            return $out;
        }
        $rows = SeoDaily::whereIn('siteId', $ids)->whereBetween('day', [$from->toDateString(), $to->toDateString()])->get();
        $acc = [];
        foreach ($rows as $r) {
            $day = substr((string) $r->day, 0, 10);
            if (!isset($out[$day])) {
                continue;
            }
            $a = $acc[$day] ?? ['c' => 0, 'i' => 0, 'pw' => 0.0, 's' => 0, 'u' => 0, 'e' => 0, 'sec' => 0.0, 'k' => null, 'g' => false, 'a' => false];
            if ($r->gscImpressions !== null) {
                $a['g'] = true;
                $a['c'] += (int) $r->gscClicks;
                $a['i'] += (int) $r->gscImpressions;
                $a['pw'] += (float) $r->gscPosition * (int) $r->gscImpressions;
            }
            if ($r->gaSessions !== null) {
                $a['a'] = true;
                $a['s'] += (int) $r->gaSessions;
                $a['u'] += (int) $r->gaUsers;
                $a['e'] += (int) $r->gaEngagedSessions;
                $a['sec'] += (float) $r->gaAvgEngagementSec * (int) $r->gaSessions;
                if ($r->gaKeyEvents !== null) {
                    $a['k'] = (int) $a['k'] + (int) $r->gaKeyEvents;
                }
            }
            $acc[$day] = $a;
        }
        foreach ($acc as $day => $a) {
            if ($a['g']) {
                $out[$day]['clicks'] = $a['c'];
                $out[$day]['impressions'] = $a['i'];
                $out[$day]['ctr'] = $a['i'] > 0 ? round($a['c'] / $a['i'], 4) : 0;
                $out[$day]['position'] = $a['i'] > 0 ? round($a['pw'] / $a['i'], 1) : null;
            }
            if ($a['a']) {
                $out[$day]['sessions'] = $a['s'];
                $out[$day]['users'] = $a['u'];
                $out[$day]['engaged'] = $a['e'];
                $out[$day]['engagementRate'] = $a['s'] > 0 ? round($a['e'] / $a['s'], 4) : null;
                $out[$day]['avgSeconds'] = $a['s'] > 0 ? round($a['sec'] / $a['s'], 1) : null;
                $out[$day]['keyEvents'] = $a['k'];
            }
        }

        return $out;
    }

    private static function totals(array $daily): array
    {
        $c = $i = $s = $e = 0;
        $pw = $sec = 0.0;
        $k = null;
        $hasG = $hasA = false;
        foreach ($daily as $d) {
            if ($d['impressions'] !== null) {
                $hasG = true;
                $c += $d['clicks'];
                $i += $d['impressions'];
                $pw += (float) $d['position'] * $d['impressions'];
            }
            if ($d['sessions'] !== null) {
                $hasA = true;
                $s += $d['sessions'];
                $e += $d['engaged'];
                $sec += (float) $d['avgSeconds'] * $d['sessions'];
                if ($d['keyEvents'] !== null) {
                    $k = (int) $k + $d['keyEvents'];
                }
            }
        }

        return [
            'clicks' => $hasG ? $c : null,
            'impressions' => $hasG ? $i : null,
            'ctr' => $hasG && $i > 0 ? round($c / $i, 4) : null,
            'position' => $hasG && $i > 0 ? round($pw / $i, 1) : null,
            'sessions' => $hasA ? $s : null,
            'engagementRate' => $hasA && $s > 0 ? round($e / $s, 4) : null,
            'avgSeconds' => $hasA && $s > 0 ? round($sec / $s, 1) : null,
            'keyEvents' => $k,
        ];
    }

    /** The 8 tracked keywords with the most searches, their position each day of the range. */
    private static function keywordSeries(array $ids, Carbon $from, Carbon $to): array
    {
        if (!$ids) {
            return ['series' => [], 'days' => []];
        }
        $kws = SeoKeyword::active()->whereIn('siteId', $ids)->whereNotNull('position')
            ->orderByRaw('COALESCE(volume, 0) DESC')->orderByDesc('impressions')->limit(8)->get();
        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $days[] = $d->toDateString();
        }
        $rows = $kws->isEmpty() ? collect() : SeoKeywordPosition::whereIn('keywordId', $kws->pluck('id'))
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])->get()->groupBy('keywordId');
        $series = [];
        foreach ($kws as $kw) {
            $byDay = [];
            foreach ($rows[$kw->id] ?? [] as $r) {
                $byDay[substr((string) $r->day, 0, 10)] = $r->position !== null ? round((float) $r->position, 1) : null;
            }
            $series[] = ['keyword' => $kw->keyword, 'volume' => $kw->volume, 'position' => $kw->position, 'data' => array_map(fn ($d) => $byDay[$d] ?? null, $days)];
        }

        return ['series' => $series, 'days' => $days];
    }

    /** Problems found vs fixed, week by week (fixed = applied here + done by hand). */
    private static function issueSeries(array $ids, Carbon $from, Carbon $to): array
    {
        $weeks = [];
        for ($w = $from->copy()->startOfWeek(); $w->lte($to); $w->addWeek()) {
            $weeks[$w->toDateString()] = ['week' => $w->toDateString(), 'found' => 0, 'applied' => 0, 'byHand' => 0, 'gone' => 0];
        }
        if ($ids && $weeks) {
            $start = array_key_first($weeks);
            $end = $to->copy()->endOfDay();
            $wk = fn ($dt) => Carbon::parse($dt)->timezone('Asia/Manila')->startOfWeek()->toDateString();
            foreach (SeoIssue::whereIn('siteId', $ids)->where('created_at', '>=', $start)->where('created_at', '<=', $end)->get(['created_at']) as $i) {
                $k = $wk($i->created_at);
                isset($weeks[$k]) && $weeks[$k]['found']++;
            }
            foreach (SeoFixLog::whereIn('siteId', $ids)->whereNull('undoneAt')->whereBetween('appliedAt', [$start, $end])->get(['appliedAt']) as $l) {
                $k = $wk($l->appliedAt);
                isset($weeks[$k]) && $weeks[$k]['applied']++;
            }
            foreach (SeoIssue::whereIn('siteId', $ids)->whereIn('status', [SeoIssue::DONE, SeoIssue::GONE])->whereBetween('doneAt', [$start, $end])->get(['doneAt', 'status']) as $i) {
                $k = $wk($i->doneAt);
                if (isset($weeks[$k])) {
                    $weeks[$k][$i->status === SeoIssue::DONE ? 'byHand' : 'gone']++;
                }
            }
        }
        $open = $ids ? SeoIssue::active()->whereIn('siteId', $ids)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get(['severity', 'category', 'fixType']) : collect();

        return [
            'weeks' => array_values($weeks),
            'open' => $open->count(),
            'bySeverity' => $open->countBy('severity')->all(),
            'byCategory' => $open->countBy('category')->all(),
            'auto' => $open->where('fixType', 'auto')->count(),
        ];
    }

    /** The newest finished check of each site. */
    private static function lastRuns(array $ids)
    {
        if (!$ids) {
            return collect();
        }
        $lastIds = SeoRun::whereIn('siteId', $ids)->where('status', SeoRun::DONE)->selectRaw('MAX(id) as id')->groupBy('siteId')->pluck('id');

        return SeoRun::whereIn('id', $lastIds)->get();
    }

    /** Searches -> the page they land on -> what visitors do there (the newest check of each site). */
    public static function behaviour(array $ids): array
    {
        $rows = [];
        foreach (self::lastRuns($ids) as $run) {
            foreach ((array) (($run->stats ?: [])['relations'] ?? []) as $r) {
                $rows[] = $r + ['siteId' => $run->siteId];
            }
        }
        usort($rows, fn ($a, $b) => ($b['clicks'] ?? 0) <=> ($a['clicks'] ?? 0));

        return array_slice($rows, 0, 40);
    }

    private static function channels(array $ids): array
    {
        $acc = [];
        foreach (self::lastRuns($ids) as $run) {
            foreach ((array) ((($run->stats ?: [])['ga'] ?? [])['channels'] ?? []) as $c) {
                $k = (string) ($c['channel'] ?? 'Other');
                $acc[$k] ??= ['channel' => $k, 'sessions' => 0, 'engaged' => 0.0];
                $acc[$k]['sessions'] += (int) ($c['sessions'] ?? 0);
                $acc[$k]['engaged'] += (int) ($c['sessions'] ?? 0) * (float) ($c['engagementRate'] ?? 0);
            }
        }
        $out = array_map(fn ($c) => ['channel' => $c['channel'], 'sessions' => $c['sessions'], 'engagementRate' => $c['sessions'] > 0 ? round($c['engaged'] / $c['sessions'], 4) : null], array_values($acc));
        usort($out, fn ($a, $b) => $b['sessions'] <=> $a['sessions']);

        return $out;
    }

    private static function landing(array $ids): array
    {
        $rows = [];
        foreach (self::lastRuns($ids) as $run) {
            foreach ((array) ((($run->stats ?: [])['ga'] ?? [])['landing'] ?? []) as $r) {
                $rows[] = $r + ['siteId' => $run->siteId];
            }
        }
        usort($rows, fn ($a, $b) => ($b['sessions'] ?? 0) <=> ($a['sessions'] ?? 0));

        return array_slice($rows, 0, 25);
    }

    private static function queries(array $ids): array
    {
        $rows = [];
        foreach (self::lastRuns($ids) as $run) {
            foreach ((array) ((($run->stats ?: [])['gsc'] ?? [])['topQueries'] ?? []) as $r) {
                $rows[] = $r + ['siteId' => $run->siteId];
            }
        }
        usort($rows, fn ($a, $b) => ($b['clicks'] ?? 0) <=> ($a['clicks'] ?? 0));

        return array_slice($rows, 0, 25);
    }

    // ------------------------------------------------------------------ the dashboard pipeline

    /** Live counts for the pipeline presentation (one admin, all sites or one). */
    public static function pipeline(int $userId, ?int $siteId = null): array
    {
        $ids = self::siteIds($userId, $siteId);
        $sites = SeoSite::whereIn('id', $ids ?: [0])->get();
        $settings = SeoSetting::for($userId);
        $since = Carbon::now()->subDays(30);

        $issues = $ids ? SeoIssue::active()->whereIn('siteId', $ids) : null;
        $count = fn ($status) => $issues ? (clone $issues)->whereIn('status', (array) $status)->count() : 0;
        $openish = $issues ? (clone $issues)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL]) : null;
        $openAuto = $openish ? (clone $openish)->where('fixType', 'auto')->count() : 0;
        $plan = $ids && Plans::installed() ? SeoPlanItem::active()->whereIn('siteId', $ids) : null;
        $ai = new SeoAi($settings);

        return [
            'sites' => count($ids),
            'ga' => ['connected' => $sites->where('gaStatus', 'ok')->count(), 'set' => $sites->filter(fn ($s) => (bool) $s->ga4PropertyId)->count()],
            'gsc' => ['connected' => $sites->where('gscStatus', 'ok')->count()],
            'googleKey' => GoogleAuth::credentials($settings)[1],
            'keywords' => $ids ? SeoKeyword::active()->whereIn('siteId', $ids)->count() : 0,
            'keywordsRanked' => $ids ? SeoKeyword::active()->whereIn('siteId', $ids)->whereNotNull('position')->count() : 0,
            'ubersuggest' => $ids ? SeoUbItem::whereIn('siteId', $ids)->count() : 0,
            'ubJobsWaiting' => SeoExtJob::forUser($userId)->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->count(),
            'ubConnected' => $settings->ub() !== null,
            'pages' => $ids ? SeoPage::whereIn('siteId', $ids)->count() : 0,
            'runs' => $ids ? SeoRun::whereIn('siteId', $ids)->where('status', SeoRun::DONE)->where('finishedAt', '>=', $since)->count() : 0,
            'running' => $ids ? SeoRun::whereIn('siteId', $ids)->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->count() : 0,
            'ai' => ['ready' => $ai->ready(), 'source' => $ai->source(), 'model' => $ai->model()],
            'open' => $openish ? (clone $openish)->count() : 0,
            'openAuto' => $openAuto,
            'openManual' => $openish ? (clone $openish)->count() - $openAuto : 0,
            'planTodo' => $plan ? (clone $plan)->where('status', SeoPlanItem::TODO)->whereIn('batchId', SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->select('id'))->count() : 0,
            'planNotSeen' => $plan ? (clone $plan)->where('status', SeoPlanItem::DONE)->whereIn('checkState', [SeoPlanItem::MISSING, SeoPlanItem::BACK])->whereIn('batchId', SeoPlanBatch::active()->select('id'))->count() : 0,
            'applied' => $ids ? SeoFixLog::whereIn('siteId', $ids)->whereNull('undoneAt')->count() : 0,
            'done' => $count([SeoIssue::DONE]),
            'gone' => $count([SeoIssue::GONE]),
        ];
    }
}
