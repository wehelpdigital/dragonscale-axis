<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Reports > Fix impact: did fixing the problems change how the site does on Google and with
 * visitors?
 *
 * The fixes are the changes DS AXIS made on pages (seo_fix_log, not undone) and the problems
 * marked "done by hand" (seo_issues.doneAt), on the days the Reports page's dates cover.
 *
 * Whole site (seo_daily, no call to Google): the days after the first fix of the range against
 * as many days before it (at least 7, at most 28), each as a per-day average, so windows of
 * different lengths compare fairly. Days without numbers are left out of the averages.
 *
 * Each fixed page (Search Console, one query per site: dimensions page + date, filtered to the
 * fixed pages, cached for a few hours): the 28 days before its first fix against the days after
 * it (up to 28). Search Console is about 3 days behind, so a page needs 7 days of numbers after
 * its fix before it gets a verdict.
 *
 * Other things move clicks too (season, news, Google's updates): the page says so.
 */
final class FixImpact
{
    const WINDOW = 28;          // days compared on each side, at most
    const MIN_AFTER = 7;        // days of numbers after a fix before a verdict
    const GSC_LAG = 3;          // Search Console's delay, in days
    const MAX_PAGES = 40;       // fixed pages read from Search Console per site
    const CACHE_HOURS = 6;

    public static function data(int $userId, ?int $siteId, Carbon $from, Carbon $to): array
    {
        $ids = Reports::siteIds($userId, $siteId);
        $sites = SeoSite::whereIn('id', $ids ?: [0])->get()->keyBy('id');
        $fixes = self::fixes($ids, $from->copy()->startOfDay(), $to->copy()->endOfDay());

        $perDay = [];
        foreach ($fixes as $f) {
            $perDay[$f['day']] ??= ['day' => $f['day'], 'applied' => 0, 'done' => 0];
            $perDay[$f['day']][$f['how']]++;
        }
        ksort($perDay);
        $first = $fixes ? min(array_column($fixes, 'day')) : null;
        $last = $fixes ? max(array_column($fixes, 'day')) : null;

        $site = $first ? self::siteImpact($ids, Carbon::parse($first, 'Asia/Manila'), $to) : null;
        $chartFrom = $site ? Carbon::parse(min($from->toDateString(), $site['before']['from']), 'Asia/Manila') : $from->copy();
        $daily = array_values(Reports::daily($ids, $chartFrom, $to->copy()));

        $applied = count(array_filter($fixes, fn ($f) => $f['how'] === 'applied'));
        $out = [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'chartFrom' => $chartFrom->toDateString()],
            'fixes' => [
                'total' => count($fixes), 'applied' => $applied, 'done' => count($fixes) - $applied,
                'first' => $first, 'last' => $last, 'pages' => count(array_unique(array_filter(array_map(fn ($f) => $f['url'] ? $f['siteId'] . '|' . self::pathOf($f['url']) : null, $fixes)))),
                'days' => array_values($perDay),
            ],
            'site' => $site,
            'daily' => array_map(fn ($d) => [
                'day' => $d['day'], 'clicks' => $d['clicks'], 'impressions' => $d['impressions'], 'ctr' => $d['ctr'], 'position' => $d['position'],
                'sessions' => $d['sessions'], 'engagementRate' => $d['engagementRate'],
            ], $daily),
            'lastFixEver' => $first ? null : self::lastFixEver($ids),
            'pages' => self::pages($userId, $sites, $fixes),
        ];
        $out['summary'] = self::summary($out);

        return $out;
    }

    // ------------------------------------------------------------------ the fixes

    /** Every fix in [from, to]: [issueId, siteId, url, title, how (applied | done), day]. */
    public static function fixes(array $ids, Carbon $from, Carbon $to): array
    {
        if (!$ids) {
            return [];
        }
        $out = [];
        $logs = SeoFixLog::whereIn('siteId', $ids)->whereNull('undoneAt')->whereBetween('appliedAt', [$from, $to])->orderBy('appliedAt')->get();
        $issues = SeoIssue::whereIn('id', $logs->pluck('issueId')->unique())->get()->keyBy('id');
        $seen = [];
        foreach ($logs as $l) {
            $i = $issues[$l->issueId] ?? null;
            $key = 'a' . $l->issueId;
            if (isset($seen[$key])) {
                continue;   // one problem changed twice: its first change counts
            }
            $seen[$key] = true;
            $target = (array) $l->target;
            $out[] = [
                'issueId' => (int) $l->issueId, 'siteId' => (int) $l->siteId, 'url' => ($target['url'] ?? null) ?: ($i->url ?? null),
                'title' => $i->title ?? 'Page changed', 'how' => 'applied',
                'day' => Carbon::parse($l->appliedAt)->timezone('Asia/Manila')->toDateString(),
            ];
        }
        foreach (SeoIssue::active()->whereIn('siteId', $ids)->where('status', SeoIssue::DONE)->whereBetween('doneAt', [$from, $to])->orderBy('doneAt')->get() as $i) {
            $out[] = [
                'issueId' => (int) $i->id, 'siteId' => (int) $i->siteId, 'url' => $i->url, 'title' => $i->title, 'how' => 'done',
                'day' => Carbon::parse($i->doneAt)->timezone('Asia/Manila')->toDateString(),
            ];
        }
        usort($out, fn ($a, $b) => [$a['day'], $a['issueId']] <=> [$b['day'], $b['issueId']]);

        return $out;
    }

    /** The newest fix before now, when the range holds none (so the page can offer a longer range). */
    private static function lastFixEver(array $ids): ?string
    {
        if (!$ids) {
            return null;
        }
        $a = SeoFixLog::whereIn('siteId', $ids)->whereNull('undoneAt')->max('appliedAt');
        $d = SeoIssue::active()->whereIn('siteId', $ids)->where('status', SeoIssue::DONE)->max('doneAt');
        $last = max((string) $a, (string) $d);

        return $last !== '' ? Carbon::parse($last)->timezone('Asia/Manila')->toDateString() : null;
    }

    // ------------------------------------------------------------------ the whole site

    /** Before / after the first fix, from seo_daily, as per-day averages. */
    private static function siteImpact(array $ids, Carbon $pivot, Carbon $to): array
    {
        $today = Carbon::now('Asia/Manila')->startOfDay();
        $end = $to->copy()->min($today->copy()->subDay());
        $afterFrom = $pivot->copy()->addDay();
        $afterRows = $afterFrom->lte($end) ? Reports::daily($ids, $afterFrom, $end) : [];
        // the last day Search Console has numbers for (it is days behind; the newest days are empty)
        $lastData = null;
        foreach ($afterRows as $day => $d) {
            if ($d['impressions'] !== null) {
                $lastData = $day;
            }
        }
        $afterTo = $lastData ? Carbon::parse($lastData, 'Asia/Manila') : null;
        $afterDays = $afterTo ? (int) $afterFrom->diffInDays($afterTo) + 1 : 0;
        $len = max(self::MIN_AFTER, min(self::WINDOW, $afterDays));
        $beforeFrom = $pivot->copy()->subDays($len);
        $beforeTo = $pivot->copy()->subDay();
        $before = self::window(Reports::daily($ids, $beforeFrom, $beforeTo));
        $after = $afterTo ? self::window(array_filter($afterRows, fn ($d) => $d['day'] <= $afterTo->toDateString())) : self::window([]);

        $site = [
            'pivot' => $pivot->toDateString(),
            'before' => ['from' => $beforeFrom->toDateString(), 'to' => $beforeTo->toDateString(), 'days' => $len] + $before,
            'after' => ['from' => $afterFrom->toDateString(), 'to' => $afterTo ? $afterTo->toDateString() : null, 'days' => $afterDays] + $after,
        ];
        $site['changes'] = self::changes($site['before'], $site['after']);
        $site['verdict'] = self::verdict($site['before'], $site['after'], $afterDays);
        $site['waitDays'] = $afterDays < self::MIN_AFTER ? self::MIN_AFTER - $afterDays : 0;
        // the day the numbers should be in: the 7th day after the fix, plus Search Console's delay
        $site['readyOn'] = $site['waitDays']
            ? $afterFrom->copy()->addDays(self::MIN_AFTER - 1 + self::GSC_LAG)->max($today->copy()->addDay())->toDateString()
            : null;

        return $site;
    }

    /** Per-day averages of a run of days (from Reports::daily). */
    public static function window(array $days): array
    {
        $g = $a = 0;
        $c = $i = $s = $e = 0;
        $pw = 0.0;
        foreach ($days as $d) {
            if ($d['impressions'] !== null) {
                $g++;
                $c += (int) $d['clicks'];
                $i += (int) $d['impressions'];
                $pw += (float) $d['position'] * (int) $d['impressions'];
            }
            if ($d['sessions'] !== null) {
                $a++;
                $s += (int) $d['sessions'];
                $e += (int) $d['engaged'];
            }
        }

        return [
            'gscDays' => $g,
            'gaDays' => $a,
            'clicks' => $g ? round($c / $g, 2) : null,
            'impressions' => $g ? round($i / $g, 2) : null,
            'ctr' => $g && $i > 0 ? round($c / $i, 4) : null,
            'position' => $g && $i > 0 ? round($pw / $i, 1) : null,
            'sessions' => $a ? round($s / $a, 2) : null,
            'engagementRate' => $a && $s > 0 ? round($e / $s, 4) : null,
        ];
    }

    /** How each measure moved: % for counts, points for rates, places for position (+ = better). */
    public static function changes(array $b, array $a): array
    {
        $pct = fn ($x, $y) => $x !== null && $y !== null && $x > 0 ? round(($y - $x) / $x * 100, 1) : null;
        $pts = fn ($x, $y) => $x !== null && $y !== null ? round(($y - $x) * 100, 2) : null;

        return [
            'clicks' => $pct($b['clicks'], $a['clicks']),
            'impressions' => $pct($b['impressions'], $a['impressions']),
            'ctr' => $pts($b['ctr'], $a['ctr']),
            'position' => $b['position'] !== null && $a['position'] !== null ? round($b['position'] - $a['position'], 1) : null,
            'sessions' => $pct($b['sessions'], $a['sessions']),
            'engagementRate' => $pts($b['engagementRate'], $a['engagementRate']),
        ];
    }

    /**
     * better | worse | same | early | little | nodata. Clicks a day move by 10% or more, or
     * (when clicks barely move) the average position moves by a place or more.
     */
    public static function verdict(array $b, array $a, int $afterDays): string
    {
        if ($b['impressions'] === null && $a['impressions'] === null) {
            return 'nodata';    // no Search Console numbers on either side: waiting would not help
        }
        if ($afterDays < self::MIN_AFTER) {
            return 'early';
        }
        if ($b['impressions'] === null || $a['impressions'] === null) {
            return 'nodata';
        }
        if (($b['impressions'] * max(1, $b['gscDays'] ?? 1)) < 20 && ($a['impressions'] * max(1, $a['gscDays'] ?? 1)) < 20) {
            return 'little';
        }
        $clicks = $b['clicks'] > 0 ? ($a['clicks'] - $b['clicks']) / $b['clicks'] : ($a['clicks'] > 0 ? 1 : 0);
        $places = $b['position'] !== null && $a['position'] !== null ? $b['position'] - $a['position'] : 0;
        if ($clicks >= 0.1 || ($clicks > -0.1 && $places >= 1)) {
            return 'better';
        }
        if ($clicks <= -0.1 || ($clicks < 0.1 && $places <= -1)) {
            return 'worse';
        }

        return 'same';
    }

    // ------------------------------------------------------------------ each fixed page

    /** Search Console, page by page: before / after each page's first fix of the range (Reports > Batches asks for a batch's pages). */
    public static function pages(int $userId, $sites, array $fixes): array
    {
        $withUrl = array_values(array_filter($fixes, fn ($f) => !empty($f['url'])));
        if (!$withUrl) {
            return ['status' => 'none', 'note' => 'None of the fixes in these dates is about one page.', 'rows' => []];
        }
        $google = Google::for(SeoSetting::for($userId));
        if (!$google) {
            return ['status' => 'no-google', 'note' => 'Add the Google service account key in SEO Manager > Settings to see each fixed page\'s Search Console numbers.', 'rows' => []];
        }

        // one group per page: its fixes, the first one's day
        $groups = [];
        foreach ($withUrl as $f) {
            $k = $f['siteId'] . '|' . self::pathOf($f['url']);
            $groups[$k] ??= ['siteId' => $f['siteId'], 'url' => $f['url'], 'path' => self::pathOf($f['url']), 'day' => $f['day'], 'fixes' => []];
            $groups[$k]['fixes'][] = ['title' => $f['title'], 'how' => $f['how'], 'day' => $f['day']];
        }

        $today = Carbon::now('Asia/Manila')->startOfDay();
        $gscEnd = $today->copy()->subDays(self::GSC_LAG);
        $rows = [];
        $notes = [];
        foreach (collect($groups)->groupBy('siteId') as $sid => $pages) {
            $site = $sites[$sid] ?? null;
            if (!$site) {
                continue;
            }
            if (!$site->gscProperty) {
                $notes[] = $site->name . ': run a check first, so DS AXIS finds its Search Console property.';
                continue;
            }
            // the newest pages first when a site has more than one query can take
            $pages = $pages->sortByDesc('day')->take(self::MAX_PAGES)->values();
            $qFrom = Carbon::parse($pages->min('day'), 'Asia/Manila')->subDays(self::WINDOW);
            $qTo = Carbon::parse($pages->max('day'), 'Asia/Manila')->addDays(self::WINDOW)->min($gscEnd);
            if ($qTo->lt($qFrom)) {
                $qTo = $qFrom->copy();
            }
            try {
                $series = self::gscPages($google, $site, $pages->pluck('path')->all(), $qFrom, $qTo);
            } catch (\Throwable $e) {
                $notes[] = $site->name . ': Search Console did not answer (' . mb_substr($e->getMessage(), 0, 160) . ').';
                continue;
            }
            // the newest day Search Console has any of these pages for: later days are not in yet,
            // so they are left out rather than counted as days nobody saw the page
            $newest = null;
            foreach ($series as $days) {
                foreach (array_keys($days) as $d) {
                    $newest = $newest === null || $d > $newest ? (string) $d : $newest;
                }
            }
            $end = $newest && $newest < $qTo->toDateString() ? Carbon::parse($newest, 'Asia/Manila') : $qTo->copy();
            foreach ($pages as $p) {
                $rows[] = self::pageRow($p, $site, $series[$p['path']] ?? [], $qFrom, $end, $end);
            }
        }
        usort($rows, fn ($a, $b) => [$b['day'], $a['path']] <=> [$a['day'], $b['path']]);

        if (!$rows && $notes) {
            return ['status' => 'error', 'note' => implode(' ', $notes), 'rows' => []];
        }

        return ['status' => 'ok', 'note' => implode(' ', $notes), 'rows' => $rows];
    }

    /**
     * One Search Console query for a site: clicks, times seen and position of the given pages,
     * day by day. Returns path => [day => [clicks, impressions, position]]. Cached.
     */
    private static function gscPages(Google $google, SeoSite $site, array $paths, Carbon $from, Carbon $to): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths);
        $key = 'seo:impact:' . $site->id . ':' . $site->gscProperty . ':' . $from->toDateString() . ':' . $to->toDateString() . ':' . md5(implode('|', $paths));

        return Cache::remember($key, now()->addHours(self::CACHE_HOURS), function () use ($google, $site, $paths, $from, $to) {
            // RE2: the pages' paths, with or without the slash at the end, any host of the property
            $alts = array_map(fn ($p) => $p === '/' ? '' : self::re2(rtrim($p, '/')), $paths);
            $regex = '^https?://[^/]+(' . implode('|', $alts) . ')/?([?#].*)?$';
            $rows = $google->gscQuery((string) $site->gscProperty, $from->toDateString(), $to->toDateString(), ['page', 'date'], 25000,
                [['dimension' => 'page', 'operator' => 'includingRegex', 'expression' => $regex]]);
            $out = [];
            foreach ($rows as $r) {
                $p = self::pathOf((string) $r['page']);
                $day = substr((string) $r['date'], 0, 10);
                $cur = $out[$p][$day] ?? [0, 0, 0.0];
                // the same path under two addresses (www or not, a query): added up, position weighted
                $out[$p][$day] = [$cur[0] + $r['clicks'], $cur[1] + $r['impressions'], $cur[2] + $r['position'] * $r['impressions']];
            }
            foreach ($out as $p => $days) {
                foreach ($days as $d => $v) {
                    $out[$p][$d] = [$v[0], $v[1], $v[1] > 0 ? round($v[2] / $v[1], 1) : null];
                }
            }

            return $out;
        });
    }

    private static function pageRow(array $p, SeoSite $site, array $byDay, Carbon $qFrom, Carbon $qTo, Carbon $gscEnd): array
    {
        $fix = Carbon::parse($p['day'], 'Asia/Manila');
        $series = [];
        for ($d = $qFrom->copy(); $d->lte($qTo); $d->addDay()) {
            $k = $d->toDateString();
            $v = $byDay[$k] ?? null;
            // a day Search Console has no row for: nobody saw the page that day
            $series[] = ['day' => $k, 'clicks' => $v ? $v[0] : 0, 'impressions' => $v ? $v[1] : 0, 'position' => $v ? $v[2] : null];
        }
        $afterTo = $fix->copy()->addDays(self::WINDOW)->min($gscEnd);
        $afterDays = $afterTo->gte($fix->copy()->addDay()) ? (int) $fix->copy()->addDay()->diffInDays($afterTo) + 1 : 0;
        $beforeFrom = $fix->copy()->subDays(self::WINDOW)->toDateString();
        $beforeTo = $fix->copy()->subDay()->toDateString();
        $afterFrom = $fix->copy()->addDay()->toDateString();
        $b = self::pageWindow(array_filter($series, fn ($s) => $s['day'] >= $beforeFrom && $s['day'] <= $beforeTo), self::WINDOW);
        $a = self::pageWindow(array_filter($series, fn ($s) => $s['day'] >= $afterFrom && $s['day'] <= $afterTo->toDateString()), $afterDays);

        return [
            'siteId' => $site->id, 'site' => $site->name, 'url' => $p['url'], 'path' => $p['path'], 'day' => $p['day'], 'fixes' => $p['fixes'],
            'before' => $b + ['from' => $beforeFrom, 'to' => $beforeTo, 'days' => self::WINDOW],
            'after' => $a + ['from' => $afterFrom, 'to' => $afterDays ? $afterTo->toDateString() : null, 'days' => $afterDays],
            'changes' => self::changes($b + ['sessions' => null, 'engagementRate' => null], $a + ['sessions' => null, 'engagementRate' => null]),
            'verdict' => self::verdict($b + ['gscDays' => self::WINDOW], $a + ['gscDays' => max(1, $afterDays)], $afterDays),
            'waitDays' => $afterDays < self::MIN_AFTER ? self::MIN_AFTER - $afterDays : 0,
            'series' => $series,
        ];
    }

    /** Per-day averages over $days days (a day without a row counts as 0 clicks, 0 seen). */
    private static function pageWindow(array $days, int $n): array
    {
        $c = $i = 0;
        $pw = 0.0;
        foreach ($days as $d) {
            $c += $d['clicks'];
            $i += $d['impressions'];
            $pw += (float) $d['position'] * $d['impressions'];
        }

        return [
            'clicks' => $n > 0 ? round($c / $n, 2) : null,
            'impressions' => $n > 0 ? round($i / $n, 2) : null,
            'ctr' => $n > 0 && $i > 0 ? round($c / $i, 4) : null,
            'position' => $i > 0 ? round($pw / $i, 1) : null,
            'totalClicks' => $c,
            'totalImpressions' => $i,
        ];
    }

    // ------------------------------------------------------------------ words

    /** One or two plain sentences on top of the tab, by rules. */
    private static function summary(array $d): string
    {
        $f = $d['fixes'];
        $fmt = fn (?string $day) => $day ? Carbon::parse($day, 'Asia/Manila')->format('j M') : '';
        if (!$f['total']) {
            return 'No problems were fixed between ' . $fmt($d['range']['from']) . ' and ' . $fmt($d['range']['to']) . '.'
                . ($d['lastFixEver'] ? ' The last fix was on ' . Carbon::parse($d['lastFixEver'], 'Asia/Manila')->format('j M Y') . ': pick a longer range to see what it did.' : ' Fix problems on the Problems page; this tab then shows whether Google and visitors noticed.');
        }
        $what = $f['total'] . ' problem' . ($f['total'] === 1 ? '' : 's')
            . ' (' . implode(', ', array_filter([$f['applied'] ? $f['applied'] . ' changed by DS AXIS' : null, $f['done'] ? $f['done'] . ' by hand' : null])) . ')';
        $since = 'Since you fixed ' . $what . ($f['first'] === $f['last'] ? ' on ' . $fmt($f['first']) : ' from ' . $fmt($f['first']) . ' to ' . $fmt($f['last']));
        $s = $d['site'];
        if ($s['verdict'] === 'early') {
            return $since . ', Google has not had time to show the effect yet: Search Console is about 3 days behind and a fair comparison needs '
                . self::MIN_AFTER . ' days. Look again around ' . Carbon::parse($s['readyOn'], 'Asia/Manila')->format('j M') . '.';
        }
        if ($s['verdict'] === 'nodata') {
            return $since . '. There are no Search Console numbers for these days yet: connect Search Console on Sites and run a check.';
        }
        $c = $s['changes'];
        $parts = [];
        if ($c['clicks'] !== null) {
            $parts[] = 'Google clicks are ' . self::moved($c['clicks'], '%') . ' a day (' . self::n($s['before']['clicks']) . ' → ' . self::n($s['after']['clicks']) . ')';
        }
        if ($c['impressions'] !== null) {
            $parts[] = 'the site is seen ' . ($c['impressions'] >= 0 ? self::n(abs($c['impressions'])) . '% more' : self::n(abs($c['impressions'])) . '% less') . ' often';
        }
        if ($c['position'] !== null && abs($c['position']) >= 0.1) {
            $parts[] = 'its average position ' . ($c['position'] > 0 ? 'improved' : 'slipped') . ' by ' . self::n(abs($c['position'])) . ' place' . (abs($c['position']) == 1 ? '' : 's');
        }
        $txt = $since . ', ' . ($parts ? self::listing($parts) : 'Google\'s numbers barely moved') . '.';
        if ($c['sessions'] !== null) {
            $txt .= ' Visits are ' . self::moved($c['sessions'], '%') . ' a day.';
        }
        $txt .= ' (' . $s['before']['days'] . ' days before against ' . $s['after']['days'] . ' days after, per day.)';

        return $txt;
    }

    private static function moved(float $v, string $unit): string
    {
        if (abs($v) < 0.5) {
            return 'about the same';
        }

        return ($v > 0 ? 'up ' : 'down ') . self::n(abs($v)) . $unit;
    }

    private static function n(?float $v): string
    {
        if ($v === null) {
            return '—';
        }

        return rtrim(rtrim(number_format($v, abs($v) >= 100 ? 0 : 1), '0'), '.');
    }

    private static function listing(array $parts): string
    {
        if (count($parts) === 1) {
            return $parts[0];
        }
        $last = array_pop($parts);

        return implode(', ', $parts) . ' and ' . $last;
    }

    /** Text as a literal in an RE2 expression (Search Console's includingRegex). */
    public static function re2(string $text): string
    {
        return preg_replace('/[.\\\\+*?\[\]^$(){}|]/', '\\\\$0', $text);
    }

    /** "https://x.ph/a/b/?q=1" -> "/a/b"; "/" for the home page. */
    public static function pathOf(string $url): string
    {
        $p = preg_match('#^https?://#i', $url) ? (string) parse_url($url, PHP_URL_PATH) : preg_replace('/[?#].*$/', '', $url);
        $p = trim((string) $p, '/');

        return $p === '' ? '/' : '/' . $p;
    }
}
