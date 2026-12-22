<?php

namespace App\Modules\SeoManager\Services\Behavior;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor behaviour reports of one site over the seo_bh_* tables (what public/seo-app/dsbh.js
 * recorded). A port of TouristGuide.ph's App\Services\BehaviorReports (its /bh/api/{report}) with
 * the SAME output shapes and snake_case keys, so SEO Manager > Visitor behavior draws both sources
 * with the same views (SiteBehavior::get picks the source). Dates are Philippine days
 * (Asia/Manila); the tables hold UTC. Every query is scoped by the site's id. Runs on MySQL and on
 * SQLite (the tests): date and text functions go through the small helpers below, and every share
 * is computed with 1.0 / 100.0 so SQLite never divides whole numbers.
 *
 * Words used in the reports:
 *   engaged time   seconds the tab was in front and someone scrolled, moved, typed or tapped in the
 *                  last 30 seconds (a video playing in the page counts too)
 *   bounce         a visit of one page with under 10 engaged seconds
 *   read           a page view with 30+ engaged seconds and 50%+ of the page scrolled
 *   interest       0 to 100: engaged time (45%, full marks at 60 s), scroll depth (35%), read rate (20%)
 */
class BehaviorReports
{
    public const TZ = 'Asia/Manila';

    public const TABLES = ['seo_bh_visits', 'seo_bh_views', 'seo_bh_clicks', 'seo_bh_events'];

    /** Generic actions shown as "Sign-ups, contacts and forms, by page". */
    public const CTA = ['sign_up_click', 'sign_in_click', 'contact_click', 'sign_up_submit', 'sign_in_submit', 'contact_submit', 'subscribe_submit', 'form_submit', 'download'];

    private int $siteId;
    private Carbon $from;   // UTC
    private Carbon $to;     // UTC
    private string $fromDate;
    private string $toDate;
    private bool $lite;

    public function __construct(int $siteId, ?string $from = null, ?string $to = null)
    {
        $this->siteId = $siteId;
        $this->lite = DB::connection()->getDriverName() === 'sqlite';
        $today = Carbon::now(self::TZ)->startOfDay();
        $f = $this->date($from) ?? $today->copy()->subDays(27);
        $t = $this->date($to) ?? $today->copy();
        if ($f->gt($t)) {
            [$f, $t] = [$t, $f];
        }
        if ($f->diffInDays($t) > 731) {
            $f = $t->copy()->subDays(731);
        }
        $this->fromDate = $f->toDateString();
        $this->toDate = $t->toDateString();
        $this->from = $f->copy()->startOfDay()->utc();
        $this->to = $t->copy()->endOfDay()->utc();
    }

    public static function ready(): bool
    {
        foreach (self::TABLES as $t) {
            if (!Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    private function date(?string $v): ?Carbon
    {
        if (!$v || !preg_match('~^\d{4}-\d{2}-\d{2}$~', $v)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $v, self::TZ)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function range(): array
    {
        return [$this->from->toDateTimeString(), $this->to->toDateTimeString()];
    }

    private static function utcNow(): Carbon
    {
        return Carbon::now('UTC');
    }

    /** The same number of days just before the range. */
    private function previous(): self
    {
        $days = (int) round(abs(Carbon::parse($this->fromDate)->diffInDays(Carbon::parse($this->toDate)))) + 1;
        $pt = Carbon::parse($this->fromDate, self::TZ)->subDay();

        return new self($this->siteId, $pt->copy()->subDays($days - 1)->toDateString(), $pt->toDateString());
    }

    // ------------------------------------------------------------------ SQL that differs between MySQL and SQLite

    /** The Philippine day of a UTC column. */
    private function localDate(string $col): string
    {
        return $this->lite ? "date($col, '+8 hours')" : "DATE(DATE_ADD($col, INTERVAL 8 HOUR))";
    }

    /** 0 (Sunday) to 6, in Philippine time. */
    private function localDow(string $col): string
    {
        return $this->lite ? "cast(strftime('%w', $col, '+8 hours') as integer)" : "(DAYOFWEEK(DATE_ADD($col, INTERVAL 8 HOUR)) - 1)";
    }

    private function localHour(string $col): string
    {
        return $this->lite ? "cast(strftime('%H', $col, '+8 hours') as integer)" : "HOUR(DATE_ADD($col, INTERVAL 8 HOUR))";
    }

    /** "Y-m-d H:i" of a UTC column. */
    private function minuteOf(string $col): string
    {
        return $this->lite ? "strftime('%Y-%m-%d %H:%M', $col)" : "DATE_FORMAT($col, '%Y-%m-%d %H:%i')";
    }

    private function concat(array $parts): string
    {
        return $this->lite ? '(' . implode(' || ', $parts) . ')' : 'concat(' . implode(', ', $parts) . ')';
    }

    /** Interest 0 to 100 in SQL (no least(): SQLite has none). */
    private static function interestSql(string $eng = 'avg(v.engagedS)', string $scroll = 'avg(v.scrollPct)', string $reads = '1.0 * sum(case when v.engagedS >= 30 and v.scrollPct >= 50 then 1 else 0 end) / count(*)'): string
    {
        $e = "coalesce($eng, 0) / 60.0";

        return "round(100 * (0.45 * (case when $e > 1 then 1 else $e end) + 0.35 * coalesce($scroll, 0) / 100.0 + 0.20 * coalesce($reads, 0)))";
    }

    private static function interest(float $avgS, float $avgScroll, float $readRate): int
    {
        return (int) round(100 * (0.45 * min($avgS / 60, 1) + 0.35 * $avgScroll / 100 + 0.20 * $readRate));
    }

    private function meta(): array
    {
        return ['from' => $this->fromDate, 'to' => $this->toDate, 'tz' => self::TZ];
    }

    private function views()
    {
        return DB::table('seo_bh_views')->where('siteId', $this->siteId)->whereBetween('created_at', $this->range());
    }

    private function visits()
    {
        return DB::table('seo_bh_visits')->where('siteId', $this->siteId)->whereBetween('startedAt', $this->range());
    }

    private function events()
    {
        return DB::table('seo_bh_events')->where('siteId', $this->siteId)->whereBetween('created_at', $this->range());
    }

    private function clicks()
    {
        return DB::table('seo_bh_clicks')->where('siteId', $this->siteId)->whereBetween('created_at', $this->range());
    }

    // ------------------------------------------------------------------ overview

    public function overview(): array
    {
        $k = $this->kpis();
        $p = $this->previous()->kpis();

        $days = [];
        foreach (CarbonPeriod::create($this->fromDate, $this->toDate) as $d) {
            $days[$d->toDateString()] = ['d' => $d->toDateString(), 'visitors' => 0, 'sessions' => 0, 'views' => 0, 'avg_s' => 0, 'avg_scroll' => 0];
        }
        $dayS = $this->localDate('startedAt');
        foreach ($this->visits()->selectRaw("$dayS d, count(*) sessions, count(distinct vid) visitors")->groupBy('d')->get() as $r) {
            if (isset($days[$r->d])) {
                $days[$r->d]['sessions'] = (int) $r->sessions;
                $days[$r->d]['visitors'] = (int) $r->visitors;
            }
        }
        $dayV = $this->localDate('created_at');
        foreach ($this->views()->selectRaw("$dayV d, count(*) views, avg(engagedS) avg_s, avg(scrollPct) avg_scroll")->groupBy('d')->get() as $r) {
            if (isset($days[$r->d])) {
                $days[$r->d]['views'] = (int) $r->views;
                $days[$r->d]['avg_s'] = round((float) $r->avg_s, 1);
                $days[$r->d]['avg_scroll'] = round((float) $r->avg_scroll, 1);
            }
        }

        $sessionsTotal = max(1, $k['sessions']);
        $bounce = 'sum(case when views <= 1 and engagedS < 10 then 1 else 0 end)';
        $sources = $this->visits()
            ->selectRaw("source, sourceName, count(*) sessions, avg(engagedS) avg_s, avg(views) pages, $bounce bounces")
            ->groupBy('source', 'sourceName')->orderByDesc('sessions')->limit(25)->get()
            ->map(fn ($r) => ['source' => $r->source, 'name' => $r->sourceName, 'sessions' => (int) $r->sessions, 'share' => round($r->sessions / $sessionsTotal * 100, 1),
                'avg_s' => round((float) $r->avg_s), 'pages' => round((float) $r->pages, 1), 'bounce' => round($r->bounces / max(1, $r->sessions) * 100, 1)]);
        $channels = $this->visits()->selectRaw('source, count(*) sessions')->groupBy('source')->orderByDesc('sessions')->get()
            ->map(fn ($r) => ['source' => $r->source, 'sessions' => (int) $r->sessions]);

        $group = fn (string $col, int $limit) => $this->visits()->selectRaw("$col k, count(*) sessions, avg(engagedS) avg_s")
            ->groupBy('k')->orderByDesc('sessions')->limit($limit)->get()
            ->map(fn ($r) => ['k' => $r->k, 'sessions' => (int) $r->sessions, 'share' => round($r->sessions / $sessionsTotal * 100, 1), 'avg_s' => round((float) $r->avg_s)]);

        $hours = array_fill(0, 7, array_fill(0, 24, 0));
        $dw = $this->localDow('created_at');
        $hr = $this->localHour('created_at');
        foreach ($this->views()->selectRaw("$dw dw, $hr h, count(*) n")->groupBy('dw', 'h')->get() as $r) {
            $hours[(int) $r->dw][(int) $r->h] = (int) $r->n;
        }

        return [
            'meta' => $this->meta(),
            'kpis' => $k,
            'previous' => $p,
            'days' => array_values($days),
            'channels' => $channels,
            'sources' => $sources,
            'devices' => $group('device', 5),
            'browsers' => $group('browser', 8),
            'os' => $group('os', 8),
            'countries' => $group('country', 12),
            'hours' => $hours,
            'top_pages' => $this->pageRows(['sort' => 'views', 'per' => 12])['rows'],
            'landing' => $this->landing(10),
            'page_types' => $this->pageTypes(),
            'events' => $this->eventTotals(16),
            'live' => $this->liveCount(),
        ];
    }

    private function kpis(): array
    {
        $s = $this->visits()->selectRaw('count(*) sessions, count(distinct vid) visitors, count(distinct case when isNew = 1 then vid end) new_visitors, avg(engagedS) avg_session_s, avg(views) pages, sum(case when views <= 1 and engagedS < 10 then 1 else 0 end) bounces, sum(case when member = 1 then 1 else 0 end) members')->first();
        $v = $this->views()->selectRaw('count(*) views, avg(engagedS) avg_view_s, avg(scrollPct) avg_scroll, sum(case when engagedS >= 30 and scrollPct >= 50 then 1 else 0 end) read_n, sum(engagedS) engaged_total, avg(loadMs) avg_load')->first();
        $sessions = (int) ($s->sessions ?? 0);
        $views = (int) ($v->views ?? 0);
        $readRate = $views ? $v->read_n / $views : 0;

        return [
            'visitors' => (int) ($s->visitors ?? 0),
            'new_visitors' => (int) ($s->new_visitors ?? 0),
            'returning_visitors' => max(0, (int) ($s->visitors ?? 0) - (int) ($s->new_visitors ?? 0)),
            'sessions' => $sessions,
            'views' => $views,
            'pages_per_session' => $sessions ? round($views / $sessions, 2) : 0,
            'avg_session_s' => round((float) ($s->avg_session_s ?? 0)),
            'avg_view_s' => round((float) ($v->avg_view_s ?? 0)),
            'engaged_hours' => round(((int) ($v->engaged_total ?? 0)) / 3600, 1),
            'bounce_rate' => $sessions ? round($s->bounces / $sessions * 100, 1) : 0,
            'avg_scroll' => round((float) ($v->avg_scroll ?? 0), 1),
            'read_rate' => round($readRate * 100, 1),
            'interest' => $views ? self::interest((float) $v->avg_view_s, (float) $v->avg_scroll, $readRate) : 0,
            'member_sessions' => (int) ($s->members ?? 0),
            'avg_load_ms' => $v->avg_load ? (int) round((float) $v->avg_load) : null,
        ];
    }

    private function landing(int $limit)
    {
        return $this->visits()
            ->selectRaw('landingPath path, count(*) sessions, sum(case when views <= 1 and engagedS < 10 then 1 else 0 end) bounces, avg(engagedS) avg_s, avg(views) pages')
            ->groupBy('landingPath')->orderByDesc('sessions')->limit($limit)->get()
            ->map(fn ($r) => ['path' => $r->path, 'sessions' => (int) $r->sessions, 'bounce' => round($r->bounces / max(1, $r->sessions) * 100, 1), 'avg_s' => round((float) $r->avg_s), 'pages' => round((float) $r->pages, 1)]);
    }

    private function pageTypes()
    {
        $i = self::interestSql('avg(engagedS)', 'avg(scrollPct)', '1.0 * sum(case when engagedS >= 30 and scrollPct >= 50 then 1 else 0 end) / count(*)');

        return $this->views()->selectRaw("coalesce(pageType, 'other') t, count(*) views, avg(engagedS) avg_s, avg(scrollPct) avg_scroll, $i interest")
            ->groupBy('t')->orderByDesc('views')->get()
            ->map(fn ($r) => ['type' => $r->t, 'views' => (int) $r->views, 'avg_s' => round((float) $r->avg_s), 'avg_scroll' => round((float) $r->avg_scroll, 1), 'interest' => (int) $r->interest]);
    }

    private function eventTotals(int $limit)
    {
        return $this->events()
            ->selectRaw('name, count(*) n, count(distinct visitId) sessions')
            ->groupBy('name')->orderByDesc('n')->limit($limit)->get()
            ->map(fn ($r) => ['name' => $r->name, 'n' => (int) $r->n, 'sessions' => (int) $r->sessions]);
    }

    private function liveCount(): int
    {
        return DB::table('seo_bh_visits')->where('siteId', $this->siteId)->where('lastAt', '>=', self::utcNow()->subMinutes(5)->toDateTimeString())->count();
    }

    // ------------------------------------------------------------------ pages

    public function pages(array $o): array
    {
        return ['meta' => $this->meta()] + $this->pageRows($o);
    }

    private function pageRows(array $o): array
    {
        $per = max(5, min(200, (int) ($o['per'] ?? 50)));
        $page = max(1, (int) ($o['page'] ?? 1));
        $sorts = ['views', 'visitors', 'avg_s', 'avg_scroll', 'read_rate', 'interest', 'exit_rate', 'entries', 'clicks_per_view'];
        $sort = in_array($o['sort'] ?? '', $sorts, true) ? $o['sort'] : 'views';
        $dir = ($o['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $min = max(1, (int) ($o['min'] ?? ($sort === 'views' || $sort === 'visitors' ? 1 : 5)));

        $exits = DB::table('seo_bh_views')->selectRaw('max(id) mid')->where('siteId', $this->siteId)->whereBetween('created_at', $this->range())->groupBy('visitId');
        $q = DB::table('seo_bh_views as v')
            ->join('seo_bh_visits as s', 's.id', '=', 'v.visitId')
            ->leftJoinSub($exits, 'x', 'x.mid', '=', 'v.id')
            ->where('v.siteId', $this->siteId)
            ->whereBetween('v.created_at', $this->range())
            ->when(!empty($o['type']), fn ($w) => $w->where('v.pageType', $o['type']))
            ->when(!empty($o['q']), fn ($w) => $w->where(fn ($x) => $x->where('v.path', 'like', '%' . $o['q'] . '%')->orWhere('v.title', 'like', '%' . $o['q'] . '%')))
            ->groupBy('v.path')
            ->havingRaw('count(*) >= ?', [$min])
            ->selectRaw('v.path, max(v.title) title, max(v.pageType) page_type, count(*) views, count(distinct s.vid) visitors,
                avg(v.engagedS) avg_s, avg(v.scrollPct) avg_scroll,
                100.0 * sum(case when v.engagedS >= 30 and v.scrollPct >= 50 then 1 else 0 end) / count(*) read_rate,
                sum(case when v.seq = 1 then 1 else 0 end) entries,
                100.0 * sum(case when x.mid is not null then 1 else 0 end) / count(*) exit_rate,
                1.0 * sum(v.clicks) / count(*) clicks_per_view, ' . self::interestSql() . ' interest');
        $total = DB::query()->fromSub($q, 't')->count();
        $rows = (clone $q)->orderBy($sort, $dir)->orderByDesc('views')->offset(($page - 1) * $per)->limit($per)->get()
            ->map(fn ($r) => [
                'path' => $r->path, 'title' => $r->title, 'type' => $r->page_type,
                'views' => (int) $r->views, 'visitors' => (int) $r->visitors,
                'avg_s' => round((float) $r->avg_s), 'avg_scroll' => round((float) $r->avg_scroll, 1),
                'read_rate' => round((float) $r->read_rate, 1), 'entries' => (int) $r->entries,
                'exit_rate' => round((float) $r->exit_rate, 1), 'clicks_per_view' => round((float) $r->clicks_per_view, 2),
                'interest' => (int) $r->interest,
            ]);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'sort' => $sort, 'dir' => $dir, 'types' => $this->typeList()];
    }

    private function typeList(): array
    {
        return $this->views()->whereNotNull('pageType')->distinct()->orderBy('pageType')->pluck('pageType')->all();
    }

    /** Paths for the heatmap picker: the most viewed, or those matching q. */
    public function paths(?string $q): array
    {
        $rows = $this->views()
            ->when($q, fn ($w) => $w->where(fn ($x) => $x->where('path', 'like', "%$q%")->orWhere('title', 'like', "%$q%")))
            ->selectRaw('path, max(title) title, count(*) views, sum(clicks) clicks')
            ->groupBy('path')->orderByDesc('views')->limit(40)->get();

        return ['meta' => $this->meta(), 'rows' => $rows->map(fn ($r) => ['path' => $r->path, 'title' => $r->title, 'views' => (int) $r->views, 'clicks' => (int) $r->clicks])];
    }

    // ------------------------------------------------------------------ one page

    public function page(string $path): array
    {
        $path = Parse::path($path);
        $v = $this->views()->where('path', $path);
        $k = (clone $v)->selectRaw('count(*) views, count(distinct visitId) sessions, avg(engagedS) avg_s, avg(scrollPct) avg_scroll,
            sum(case when engagedS >= 30 and scrollPct >= 50 then 1 else 0 end) read_n, sum(case when seq = 1 then 1 else 0 end) entries,
            sum(clicks) clicks, avg(loadMs) avg_load, max(title) title, max(pageType) page_type')->first();
        $views = (int) $k->views;
        $visitors = (int) DB::table('seo_bh_views as v')->join('seo_bh_visits as s', 's.id', '=', 'v.visitId')
            ->where('v.siteId', $this->siteId)->where('v.path', $path)->whereBetween('v.created_at', $this->range())->distinct()->count('s.vid');
        $exits = (int) DB::table('seo_bh_views as v')
            ->joinSub(DB::table('seo_bh_views')->selectRaw('max(id) mid')->where('siteId', $this->siteId)->whereBetween('created_at', $this->range())->groupBy('visitId'), 'x', 'x.mid', '=', 'v.id')
            ->where('v.path', $path)->count();
        $bounces = (int) $this->visits()->where('landingPath', $path)->where('views', '<=', 1)->where('engagedS', '<', 10)->count();
        $title = (clone $v)->whereNotNull('title')->orderByDesc('id')->value('title') ?: $k->title;
        $readRate = $views ? $k->read_n / $views : 0;

        $days = [];
        foreach (CarbonPeriod::create($this->fromDate, $this->toDate) as $d) {
            $days[$d->toDateString()] = ['d' => $d->toDateString(), 'views' => 0, 'avg_s' => 0, 'avg_scroll' => 0];
        }
        $dayV = $this->localDate('created_at');
        foreach ((clone $v)->selectRaw("$dayV d, count(*) views, avg(engagedS) avg_s, avg(scrollPct) avg_scroll")->groupBy('d')->get() as $r) {
            if (isset($days[$r->d])) {
                $days[$r->d] = ['d' => $r->d, 'views' => (int) $r->views, 'avg_s' => round((float) $r->avg_s, 1), 'avg_scroll' => round((float) $r->avg_scroll, 1)];
            }
        }

        $sources = $this->visits()->where('landingPath', $path)
            ->selectRaw('source, sourceName source_name, count(*) n')->groupBy('source', 'sourceName')->orderByDesc('n')->limit(12)->get();
        $prev = (clone $v)->selectRaw("coalesce(prevPath, '') p, count(*) n")->groupBy('p')->orderByDesc('n')->limit(12)->get()
            ->map(fn ($r) => ['path' => $r->p === '' ? null : $r->p, 'n' => (int) $r->n]);
        $next = DB::table('seo_bh_views as v')->join('seo_bh_views as nx', fn ($j) => $j->on('nx.visitId', '=', 'v.visitId')->whereRaw('nx.seq = v.seq + 1'))
            ->where('v.siteId', $this->siteId)->where('v.path', $path)->whereBetween('v.created_at', $this->range())
            ->selectRaw('nx.path path, count(*) n')->groupBy('nx.path')->orderByDesc('n')->limit(12)->get()
            ->map(fn ($r) => ['path' => $r->path, 'n' => (int) $r->n]);
        $devices = (clone $v)->selectRaw('device k, count(*) n, avg(engagedS) avg_s, avg(scrollPct) avg_scroll')->groupBy('k')->orderByDesc('n')->get()
            ->map(fn ($r) => ['k' => $r->k, 'n' => (int) $r->n, 'avg_s' => round((float) $r->avg_s), 'avg_scroll' => round((float) $r->avg_scroll, 1)]);
        $events = $this->events()->where('path', $path)
            ->selectRaw('name, label, count(*) n')->groupBy('name', 'label')->orderByDesc('n')->limit(30)->get();

        return [
            'meta' => $this->meta() + ['path' => $path],
            'title' => $title,
            'type' => $k->page_type,
            'kpis' => [
                'views' => $views, 'visitors' => $visitors, 'sessions' => (int) $k->sessions,
                'avg_s' => round((float) $k->avg_s), 'avg_scroll' => round((float) $k->avg_scroll, 1),
                'read_rate' => round($readRate * 100, 1), 'entries' => (int) $k->entries,
                'exit_rate' => $views ? round($exits / $views * 100, 1) : 0,
                'bounce_rate' => $k->entries ? round($bounces / $k->entries * 100, 1) : 0,
                'clicks_per_view' => $views ? round($k->clicks / $views, 2) : 0,
                'interest' => $views ? self::interest((float) $k->avg_s, (float) $k->avg_scroll, $readRate) : 0,
                'avg_load_ms' => $k->avg_load ? (int) round((float) $k->avg_load) : null,
            ],
            'days' => array_values($days),
            'scroll' => $this->reach($path, null),
            'sections' => $this->sectionStats($path, null),
            'elements' => $this->elements($path, null, 25),
            'events' => $events,
            'sources' => $sources,
            'prev' => $prev,
            'next' => $next,
            'devices' => $devices,
        ];
    }

    /** Share of views (%) that scrolled at least d% of the page, d = 0..100. */
    private function reach(string $path, ?string $device): array
    {
        $rows = $this->views()->where('path', $path)->when($device, fn ($w) => $w->where('device', $device))
            ->selectRaw('scrollPct p, count(*) n')->groupBy('p')->pluck('n', 'p')->all();
        $total = array_sum($rows);
        $out = [];
        $acc = 0;
        for ($d = 100; $d >= 0; $d--) {
            $acc += (int) ($rows[$d] ?? 0);
            $out[$d] = $total ? round($acc / $total * 100, 1) : 0;
        }
        ksort($out);

        return array_values($out);
    }

    /** Sections of the page (by their heading): average seconds read, share of views that reached them. */
    private function sectionStats(string $path, ?string $device): array
    {
        $rows = $this->views()->where('path', $path)->when($device, fn ($w) => $w->where('device', $device))
            ->whereNotNull('sections')->orderByDesc('id')->limit(3000)->pluck('sections');
        $n = $rows->count();
        if (!$n) {
            return ['views' => 0, 'rows' => []];
        }
        $agg = [];
        $order = 0;
        foreach ($rows as $json) {
            $list = json_decode((string) $json, true);
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $i => $s) {
                if (!is_array($s) || !isset($s[0])) {
                    continue;
                }
                $label = (string) $s[0];
                if (!isset($agg[$label])) {
                    $agg[$label] = ['label' => $label, 'sec' => 0, 'reached' => 0, 'pos' => 0, 'seen' => 0, 'first' => $order++];
                }
                $agg[$label]['sec'] += (int) ($s[1] ?? 0);
                $agg[$label]['reached'] += !empty($s[2]) ? 1 : 0;
                $agg[$label]['pos'] += $i;
                $agg[$label]['seen']++;
            }
        }
        $totalSec = max(1, array_sum(array_column($agg, 'sec')));
        $out = array_map(fn ($a) => [
            'label' => $a['label'],
            'avg_s' => round($a['sec'] / $n, 1),
            'share' => round($a['sec'] / $totalSec * 100, 1),
            'reach' => round($a['reached'] / $n * 100, 1),
            'pos' => $a['pos'] / max(1, $a['seen']),
        ], $agg);
        // sections that are on the page now (seen in many views) in page order; rare ones after
        usort($out, fn ($a, $b) => $a['pos'] <=> $b['pos']);

        return ['views' => $n, 'rows' => array_map(fn ($r) => array_diff_key($r, ['pos' => 1]), array_values($out))];
    }

    /** Most clicked elements (by element path, else by a 40 px spot). */
    private function elements(string $path, ?string $device, int $limit): array
    {
        $base = fn () => $this->clicks()->where('path', $path)->when($device, fn ($w) => $w->where('device', $device));
        $total = $base()->count();
        $key = 'coalesce(sel, ' . $this->concat(["'@'", 'round(x / 40.0)', "','", 'round(y / 40.0)']) . ')';
        $rows = $base()
            ->selectRaw("$key k, max(sel) sel, max(text) text, max(href) href, max(tag) tag, count(*) n, count(distinct viewId) views, sum(case when rage = 1 then 1 else 0 end) rage")
            ->groupBy('k')->orderByDesc('n')->limit($limit)->get()
            ->map(fn ($r) => ['sel' => $r->sel, 'text' => $r->text, 'href' => $r->href, 'tag' => $r->tag, 'n' => (int) $r->n, 'views' => (int) $r->views, 'rage' => (int) $r->rage, 'share' => $total ? round($r->n / $total * 100, 1) : 0]);

        return ['total' => $total, 'rows' => $rows];
    }

    // ------------------------------------------------------------------ heatmap

    public function heatmap(string $path, string $device): array
    {
        $path = Parse::path($path);
        $device = in_array($device, ['desktop', 'tablet', 'mobile'], true) ? $device : 'desktop';
        $points = $this->clicks()->where('path', $path)->where('device', $device)
            ->orderByDesc('id')->limit(8000)->get(['sel', 'rx', 'ry', 'x', 'y', 'vw', 'docH', 'rage'])
            ->map(fn ($c) => [$c->sel, $c->rx === null ? null : (int) $c->rx, $c->ry === null ? null : (int) $c->ry, (int) $c->x, (int) $c->y, (int) $c->vw, (int) $c->docH, (int) $c->rage])->all();
        $v = $this->views()->where('path', $path)->where('device', $device)
            ->selectRaw('count(*) views, avg(vh) vh, avg(docH) doc_h, avg(engagedS) avg_s, avg(scrollPct) avg_scroll')->first();
        $counts = $this->views()->where('path', $path)->selectRaw('device, count(*) n')->groupBy('device')->pluck('n', 'device');

        return [
            'meta' => $this->meta() + ['path' => $path, 'device' => $device],
            'views' => (int) $v->views,
            'by_device' => ['desktop' => (int) ($counts['desktop'] ?? 0), 'tablet' => (int) ($counts['tablet'] ?? 0), 'mobile' => (int) ($counts['mobile'] ?? 0)],
            'fold' => $v->vh ? (int) round((float) $v->vh) : null,
            'doc_h' => $v->doc_h ? (int) round((float) $v->doc_h) : null,
            'avg_s' => round((float) $v->avg_s),
            'avg_scroll' => round((float) $v->avg_scroll, 1),
            'points' => $points,
            'scroll' => $this->reach($path, $device),
            'sections' => $this->sectionStats($path, $device),
            'elements' => $this->elements($path, $device, 30),
        ];
    }

    // ------------------------------------------------------------------ visits

    public function sessionList(array $o): array
    {
        $per = 30;
        $page = max(1, (int) ($o['page'] ?? 1));
        $q = $this->visits()
            ->when(!empty($o['source']), fn ($w) => $w->where('source', $o['source']))
            ->when(!empty($o['device']), fn ($w) => $w->where('device', $o['device']))
            ->when(!empty($o['country']), fn ($w) => $w->where('country', strtoupper((string) $o['country'])))
            ->when(!empty($o['returning']), fn ($w) => $w->where('isNew', 0))
            ->when(!empty($o['min_views']), fn ($w) => $w->where('views', '>=', (int) $o['min_views']))
            ->when(!empty($o['path']), fn ($w) => $w->whereExists(fn ($x) => $x->from('seo_bh_views')->whereColumn('seo_bh_views.visitId', 'seo_bh_visits.id')->where('seo_bh_views.path', Parse::path((string) $o['path']))))
            ->when(!empty($o['event']), fn ($w) => $w->whereExists(fn ($x) => $x->from('seo_bh_events')->whereColumn('seo_bh_events.visitId', 'seo_bh_visits.id')->where('seo_bh_events.name', $o['event'])));
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('startedAt')->offset(($page - 1) * $per)->limit($per)
            ->get(['id', 'vid', 'isNew as is_new', 'startedAt as started_at', 'lastAt as last_at', 'landingPath as landing_path', 'source', 'sourceName as source_name',
                'referrerHost as referrer_host', 'utmCampaign as utm_campaign', 'device', 'os', 'browser', 'country', 'member', 'views', 'engagedS as engaged_s', 'events']);
        $paths = DB::table('seo_bh_views')->whereIn('visitId', $rows->pluck('id'))->orderBy('seq')->get(['visitId', 'path'])->groupBy('visitId');
        $rows = $rows->map(function ($r) use ($paths) {
            $a = (array) $r;
            $a['paths'] = ($paths[$r->id] ?? collect())->pluck('path')->take(8)->values()->all();
            $a['vid'] = substr((string) $r->vid, 0, 6);

            return $a;
        });

        return ['meta' => $this->meta(), 'rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per];
    }

    public function session(int $id): array
    {
        $s = DB::table('seo_bh_visits')->where('siteId', $this->siteId)->where('id', $id)
            ->first(['id', 'vid', 'isNew as is_new', 'startedAt as started_at', 'lastAt as last_at', 'landingPath as landing_path', 'referrerHost as referrer_host',
                'source', 'sourceName as source_name', 'utmSource as utm_source', 'utmMedium as utm_medium', 'utmCampaign as utm_campaign', 'device', 'os', 'browser',
                'country', 'lang', 'screenW as screen_w', 'member', 'views', 'engagedS as engaged_s', 'events']);
        if (!$s) {
            return ['missing' => true];
        }
        $views = DB::table('seo_bh_views')->where('visitId', $id)->orderBy('seq')
            ->get(['id', 'seq', 'path', 'title', 'pageType as page_type', 'created_at', 'updated_at', 'engagedS as engaged_s', 'scrollPct as scroll_pct', 'clicks', 'device', 'vw', 'loadMs as load_ms', 'sections']);
        $events = DB::table('seo_bh_events')->where('visitId', $id)->orderBy('id')->limit(400)->get(['viewId as view_id', 'name', 'label', 'value', 'created_at']);
        $clicks = DB::table('seo_bh_clicks')->whereIn('viewId', $views->pluck('id'))->orderBy('id')->limit(400)->get(['viewId as view_id', 'text', 'href', 'tag', 'rage', 'created_at']);
        $history = DB::table('seo_bh_visits')->where('siteId', $this->siteId)->where('vid', $s->vid)->orderByDesc('startedAt')->limit(20)
            ->get(['id', 'startedAt as started_at', 'landingPath as landing_path', 'source', 'sourceName as source_name', 'views', 'engagedS as engaged_s']);
        $s = (array) $s;
        $s['vid'] = substr((string) $s['vid'], 0, 6);

        return [
            'session' => $s,
            'views' => $views->map(function ($v) {
                $a = (array) $v;
                $a['sections'] = $v->sections ? json_decode($v->sections, true) : [];

                return $a;
            }),
            'events' => $events,
            'clicks' => $clicks,
            'history' => $history,
        ];
    }

    // ------------------------------------------------------------------ actions

    public function actions(): array
    {
        $top = fn (string $name, int $limit = 15) => $this->events()->where('name', $name)->selectRaw('label, count(*) n, count(distinct visitId) sessions')
            ->groupBy('label')->orderByDesc('n')->limit($limit)->get();

        $cta = $this->events()->whereIn('name', self::CTA)
            ->selectRaw('name, path, count(*) n')->groupBy('name', 'path')->orderByDesc('n')->limit(30)->get();
        $rage = $this->clicks()->where('rage', 1)
            ->selectRaw('path, max(text) text, max(sel) sel, count(*) n')->groupBy('path', 'sel')->orderByDesc('n')->limit(20)->get();

        return [
            'meta' => $this->meta(),
            'totals' => $this->eventTotals(60),
            'searches' => $top('search', 30),
            'no_results' => $top('search_no_results', 20),
            'search_picks' => $top('search_select', 20),
            'outbound' => $top('outbound', 20),
            'videos' => $top('video_play', 15),
            'downloads' => $top('download', 15),
            'forms' => $top('form_submit', 15),
            // TouristGuide.ph's trip planner, map and saved places: not on other sites
            'map' => [],
            'saved' => [],
            'destinations' => [],
            'funnel' => [],
            'cta' => $cta,
            'rage' => $rage,
        ];
    }

    // ------------------------------------------------------------------ flows

    public function flows(): array
    {
        $transitions = $this->views()->where('seq', '>', 1)->whereNotNull('prevPath')
            ->selectRaw('prevPath a, path b, count(*) n')->groupBy('prevPath', 'path')->orderByDesc('n')->limit(40)->get();
        $exitIds = DB::table('seo_bh_views')->selectRaw('max(id) mid')->where('siteId', $this->siteId)->whereBetween('created_at', $this->range())->groupBy('visitId');
        $exits = DB::table('seo_bh_views as v')->joinSub($exitIds, 'x', 'x.mid', '=', 'v.id')
            ->selectRaw('v.path path, count(*) n')->groupBy('v.path')->orderByDesc('n')->limit(20)->get();
        $viewsBy = $this->views()->whereIn('path', $exits->pluck('path'))->selectRaw('path, count(*) n')->groupBy('path')->pluck('n', 'path');
        $exits = $exits->map(fn ($r) => ['path' => $r->path, 'exits' => (int) $r->n, 'views' => (int) ($viewsBy[$r->path] ?? 0), 'rate' => ($viewsBy[$r->path] ?? 0) ? round($r->n / $viewsBy[$r->path] * 100, 1) : 0]);

        $journeys = [];
        DB::table('seo_bh_views as v')->join('seo_bh_visits as s', 's.id', '=', 'v.visitId')
            ->where('s.siteId', $this->siteId)->whereBetween('s.startedAt', $this->range())->where('v.seq', '<=', 4)
            ->orderBy('v.visitId')->orderBy('v.seq')->limit(60000)
            ->get(['v.visitId', 'v.path'])
            ->groupBy('visitId')
            ->each(function ($rows) use (&$journeys) {
                $k = implode(' › ', $rows->pluck('path')->all());
                $journeys[$k] = ($journeys[$k] ?? 0) + 1;
            });
        arsort($journeys);
        $journeys = array_slice($journeys, 0, 25, true);

        return [
            'meta' => $this->meta(),
            'transitions' => $transitions,
            'landing' => $this->landing(20),
            'exits' => $exits,
            'journeys' => collect($journeys)->map(fn ($n, $k) => ['steps' => explode(' › ', (string) $k), 'n' => $n])->values(),
        ];
    }

    // ------------------------------------------------------------------ live

    public function live(): array
    {
        $since = self::utcNow()->subMinutes(5)->toDateTimeString();
        $active = DB::table('seo_bh_visits')->where('siteId', $this->siteId)->where('lastAt', '>=', $since)->orderByDesc('lastAt')->limit(100)
            ->get(['id', 'startedAt as started_at', 'lastAt as last_at', 'landingPath as landing_path', 'source', 'sourceName as source_name', 'device', 'country', 'views', 'engagedS as engaged_s', 'isNew as is_new']);
        $last = DB::table('seo_bh_views')->whereIn('id', DB::table('seo_bh_views')->selectRaw('max(id)')->whereIn('visitId', $active->pluck('id'))->groupBy('visitId'))
            ->get(['visitId', 'path', 'title'])->keyBy('visitId');
        $minute = $this->minuteOf('created_at');
        $perMinute = DB::table('seo_bh_views')->where('siteId', $this->siteId)->where('created_at', '>=', self::utcNow()->subMinutes(30)->toDateTimeString())
            ->selectRaw("$minute m, count(*) n")->groupBy('m')->pluck('n', 'm');
        $minutes = [];
        for ($i = 29; $i >= 0; $i--) {
            $at = self::utcNow()->subMinutes($i);
            $minutes[] = ['m' => $at->copy()->setTimezone(self::TZ)->format('H:i'), 'n' => (int) ($perMinute[$at->format('Y-m-d H:i')] ?? 0)];
        }

        return [
            'now' => Carbon::now(self::TZ)->toDateTimeString(),
            'active' => $active->map(fn ($s) => (array) $s + ['path' => $last[$s->id]->path ?? $s->landing_path, 'title' => $last[$s->id]->title ?? null]),
            'minutes' => $minutes,
        ];
    }

    // ------------------------------------------------------------------ status

    /** Whether the site sends visits: the tables, the last page recorded, the last 24 hours. */
    public static function status(int $siteId): array
    {
        $tables = self::ready();
        $dayAgo = self::utcNow()->subDay()->toDateTimeString();

        return [
            'tables' => $tables,
            'last_view_at' => $tables ? DB::table('seo_bh_views')->where('siteId', $siteId)->max('created_at') : null,
            'views_24h' => $tables ? DB::table('seo_bh_views')->where('siteId', $siteId)->where('created_at', '>=', $dayAgo)->count() : 0,
            'sessions_24h' => $tables ? DB::table('seo_bh_visits')->where('siteId', $siteId)->where('startedAt', '>=', $dayAgo)->count() : 0,
        ];
    }
}
