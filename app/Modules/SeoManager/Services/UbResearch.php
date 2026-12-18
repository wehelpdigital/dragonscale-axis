<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Support\SeoBadge;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic Ubersuggest research of a site, nothing to pick: start() queues every look-up the
 * site needs for the SEO Helper extension (its overview, competitors, top pages, backlinks,
 * link-building opportunities, keyword ideas for its main searches), tick() adds the top
 * competitors' top pages once the competitors are in, and when every look-up has answered,
 * analyze() gives all of it at once (with Search Console's numbers and the tracked keywords)
 * to Claude, which writes one report: where the site stands, the keywords it is missing, what
 * to write, who to ask for links, quick wins. The report's items become to-dos in Problems
 * (growth ideas: they never lower the score) and the keywords it recommends are tracked.
 * Without a Claude key the rules write a shorter report from the same data.
 *
 * seo:work runs work() every minute: it moves the researches on, analyzes the finished ones,
 * and starts the next automatic one (Settings > Automatic research, every N days, one site
 * at a time, only while the extension is on).
 */
final class UbResearch
{
    /** The look-ups of the site's own domain. */
    const DOMAIN_LOOKUPS = ['domain_overview', 'competitors', 'top_pages', 'backlinks', 'backlink_opportunities'];

    /** Big sites that show up as "competitors" of everyone: never looked up as one. */
    const NOT_COMPETITORS = [
        'facebook.com', 'youtube.com', 'instagram.com', 'twitter.com', 'x.com', 'tiktok.com', 'pinterest.com', 'reddit.com',
        'linkedin.com', 'wikipedia.org', 'google.com', 'quora.com', 'amazon.com', 'medium.com', 'blogspot.com', 'wordpress.com',
    ];

    /** The to-dos a research adds to Problems (category growth). */
    const CODES = ['ub_keyword_gap', 'ub_content_idea', 'ub_link_target', 'ub_quick_win'];

    const SEEDS = 2;              // keyword ideas looked up for this many of the site's main searches
    const CHAINED = 2;            // top pages looked up for this many competitors
    const REUSE_HOURS = 20;       // a look-up answered this recently is used again, not spent again
    const MAX_HOURS = 6;          // a research still waiting after this long is analyzed with what came in
    const TRACK = 15;             // at most this many keywords tracked per research

    // ------------------------------------------------------------------ start / move on

    /** Start a research of $site (or return the one already running). */
    public static function start(SeoSite $site, string $trigger = 'manual'): SeoResearch
    {
        $open = SeoResearch::active()->where('siteId', $site->id)->whereIn('status', [SeoResearch::COLLECTING, SeoResearch::ANALYZING])->orderByDesc('id')->first();
        if ($open) {
            return $open;
        }
        $seeds = self::seeds($site);
        $r = SeoResearch::create([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'trigger' => $trigger === 'auto' ? 'auto' : 'manual',
            'status' => SeoResearch::COLLECTING, 'plan' => ['seeds' => $seeds, 'competitors' => [], 'chained' => false], 'delete_status' => 'active',
        ]);
        foreach (self::DOMAIN_LOOKUPS as $kind) {
            Ubersuggest::queue((int) $site->usersId, $site, $kind, $site->host, $r->id, self::REUSE_HOURS);
        }
        foreach ($seeds as $seed) {
            Ubersuggest::queue((int) $site->usersId, $site, 'keyword_ideas', $seed, $r->id, self::REUSE_HOURS);
        }

        return self::tick($r);   // look-ups reused from earlier may already be all it needs
    }

    /**
     * The site's main searches, for keyword ideas: its tracked keywords with the most searches,
     * else Search Console's top searches from the last check, else its name.
     */
    public static function seeds(SeoSite $site): array
    {
        $seeds = SeoKeyword::active()->where('siteId', $site->id)->orderByRaw('volume IS NULL')->orderByDesc('volume')->orderByDesc('impressions')
            ->limit(10)->pluck('keyword')->all();
        if (count($seeds) < self::SEEDS) {
            $run = SeoRun::where('siteId', $site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
            foreach ((array) data_get($run?->stats, 'gsc.topQueries', []) as $q) {
                $seeds[] = (string) ($q['query'] ?? '');
            }
        }
        if (count($seeds) < self::SEEDS) {
            $seeds[] = trim(preg_replace('/\.[a-z.]+$/i', '', (string) $site->name));   // "TouristGuide.ph" -> "TouristGuide"
        }
        $out = [];
        foreach ($seeds as $s) {
            $s = mb_strtolower(trim(preg_replace('/\s+/', ' ', $s)));
            if ($s !== '' && mb_strlen($s) <= 80 && !in_array($s, $out, true)) {
                $out[] = $s;
            }
            if (count($out) >= self::SEEDS) {
                break;
            }
        }

        return $out;
    }

    /** Move a research on: chain the competitors' top pages, then hand it to the analysis when all is in. */
    public static function tick(SeoResearch $r): SeoResearch
    {
        if ($r->status !== SeoResearch::COLLECTING) {
            return $r;
        }
        $jobs = SeoExtJob::where('researchId', $r->id)->get();
        $plan = $r->plan ?: [];
        $comp = $jobs->firstWhere('kind', 'competitors');
        if (empty($plan['chained']) && $comp && in_array($comp->status, [SeoExtJob::DONE, SeoExtJob::FAILED], true)) {
            $site = SeoSite::find($r->siteId);
            $doms = $comp->status === SeoExtJob::DONE && $site ? self::topCompetitors($site, $comp) : [];
            foreach ($doms as $d) {
                Ubersuggest::queue((int) $r->usersId, $site, 'top_pages', $d, $r->id, self::REUSE_HOURS);
            }
            $plan['competitors'] = $doms;
            $plan['chained'] = true;
            $r->update(['plan' => $plan]);
            $jobs = SeoExtJob::where('researchId', $r->id)->get();
        }

        $waiting = $jobs->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT]);
        $late = $r->created_at && $r->created_at->lt(Carbon::now()->subHours(self::MAX_HOURS));
        if ($waiting->isNotEmpty() && !$late) {
            return $r;
        }
        foreach ($waiting as $j) {
            $j->update(['status' => SeoExtJob::FAILED, 'error' => 'The research ran out of time (is the SEO Helper extension on?).']);
        }
        if ($jobs->where('status', SeoExtJob::DONE)->isEmpty()) {
            $r->update(['status' => SeoResearch::FAILED, 'collectedAt' => Carbon::now(),
                'error' => 'Ubersuggest answered none of the look-ups: is Chrome open with the SEO Helper on and signed in to Ubersuggest, with searches left today?']);

            return $r;
        }
        $r->update(['status' => SeoResearch::ANALYZING, 'collectedAt' => Carbon::now()]);

        return $r;
    }

    /** Stop waiting for the look-ups still out and analyze what came in. */
    public static function finishNow(SeoResearch $r): SeoResearch
    {
        if ($r->status !== SeoResearch::COLLECTING) {
            return $r;
        }
        SeoExtJob::where('researchId', $r->id)->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])
            ->update(['status' => SeoExtJob::FAILED, 'error' => 'Stopped: the research was analyzed without it.', 'updated_at' => Carbon::now()]);
        $plan = $r->plan ?: [];
        $plan['chained'] = true;
        $r->update(['plan' => $plan]);

        return self::tick($r);
    }

    /** The competitors to look at closer: the biggest real ones, not the site itself or the giants. */
    private static function topCompetitors(SeoSite $site, SeoExtJob $comp): array
    {
        $items = SeoUbItem::whereIn('captureId', SeoUbCapture::where('jobId', $comp->id)->pluck('id'))->where('kind', 'competitor')
            ->orderByRaw('traffic IS NULL')->orderByDesc('traffic')->get(['domain']);
        $own = $site->host;
        $out = [];
        foreach ($items as $i) {
            $d = SeoSite::hostOf((string) $i->domain);
            if ($d === '' || !str_contains($d, '.') || $d === $own || str_ends_with($d, '.' . $own) || str_ends_with($own, '.' . $d) || in_array($d, $out, true)) {
                continue;
            }
            foreach (self::NOT_COMPETITORS as $big) {
                if ($d === $big || str_ends_with($d, '.' . $big)) {
                    continue 2;
                }
            }
            $out[] = $d;
            if (count($out) >= self::CHAINED) {
                break;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ the worker

    /** seo:work: move every research on, analyze the finished ones, start the next automatic one. */
    public static function work(int $maxAnalyses = 2): int
    {
        if (!Schema::hasTable('seo_research')) {
            return 0;
        }
        foreach (SeoResearch::active()->where('status', SeoResearch::COLLECTING)->orderBy('id')->get() as $r) {
            self::tick($r);
        }
        $n = 0;
        foreach (SeoResearch::active()->where('status', SeoResearch::ANALYZING)->orderBy('id')->limit($maxAnalyses)->get() as $r) {
            if (self::analyze($r)) {
                $n++;
            }
        }
        self::autoStart();

        return $n;
    }

    /** For each admin with automatic research on and the extension on: the site whose research is oldest, when it is due. */
    public static function autoStart(): ?SeoResearch
    {
        $started = null;
        foreach (SeoSetting::where('autoResearch', true)->get() as $s) {
            if (!$s->extJobsOn || !$s->extStatus()['online']) {
                continue;
            }
            if (SeoResearch::active()->forUser($s->usersId)->whereIn('status', [SeoResearch::COLLECTING, SeoResearch::ANALYZING])->exists()) {
                continue;   // one at a time
            }
            $due = null;
            $dueAt = null;
            foreach (SeoSite::active()->forUser($s->usersId)->orderBy('id')->get() as $site) {
                $last = SeoResearch::active()->where('siteId', $site->id)->orderByDesc('id')->first();
                if ($last && $last->status === SeoResearch::FAILED && $last->created_at->gt(Carbon::now()->subDay())) {
                    continue;   // it failed today: not again every minute
                }
                if ($last && $last->status !== SeoResearch::FAILED && $last->created_at->gt(Carbon::now()->subDays($s->researchEvery()))) {
                    continue;
                }
                $at = $last ? $last->created_at : null;
                if (!$due || ($dueAt !== null && ($at === null || $at->lt($dueAt)))) {
                    $due = $site;
                    $dueAt = $at;
                }
            }
            if ($due) {
                $started = self::start($due, 'auto');
            }
        }

        return $started;
    }

    // ------------------------------------------------------------------ the analysis

    /** Analyze a research whose look-ups are in. Only one worker gets it. Returns whether it ran. */
    public static function analyze(SeoResearch $r): bool
    {
        $lock = Cache::lock('seo-research-analyze-' . $r->id, 600);
        if (!$lock->get()) {
            return false;
        }
        try {
            $r->refresh();
            if ($r->status !== SeoResearch::ANALYZING) {
                return false;
            }
            $site = SeoSite::active()->find($r->siteId);
            if (!$site) {
                $r->update(['status' => SeoResearch::FAILED, 'error' => 'The site was removed.']);

                return true;
            }
            @set_time_limit(0);
            $data = self::collect($r, $site);
            $settings = SeoSetting::for((int) $site->usersId);
            $ai = new SeoAi($settings);
            $report = null;
            $aiError = null;
            if ($ai->ready()) {
                try {
                    $report = self::normalize($ai->json(self::SYSTEM, self::prompt($site, $data), self::schema(), 16000));
                } catch (\Throwable $e) {
                    $aiError = $e->getMessage();
                    Log::warning('SEO research AI failed', ['research' => $r->id, 'error' => $e->getMessage()]);
                }
            }
            $source = $report ? $ai->source() . ' · ' . $ai->model() : null;
            $report = $report ?: self::rules($site, $data);
            $report = self::withNumbers($report, $data);

            $added = self::todos($r, $site, $report);
            $tracked = self::track($site, $report, $data);
            $stats = $data['counts'] + ['todos' => $added, 'tracked' => $tracked['added'], 'aiError' => $aiError];
            $r->update([
                'status' => SeoResearch::DONE, 'analyzedAt' => Carbon::now(), 'summary' => $report['summary'],
                'report' => $report, 'stats' => $stats, 'aiSource' => $source, 'error' => null,
            ]);
            SeoBadge::forget((int) $site->usersId);

            return true;
        } catch (\Throwable $e) {
            Log::error('SEO research analysis failed', ['research' => $r->id, 'error' => $e->getMessage()]);
            $r->update(['status' => SeoResearch::FAILED, 'error' => mb_substr('The analysis failed: ' . $e->getMessage(), 0, 500)]);

            return true;
        } finally {
            $lock->release();
        }
    }

    /** Everything the research brought in, with the site's own numbers, ready for the AI and the rules. */
    public static function collect(SeoResearch $r, SeoSite $site): array
    {
        $jobs = SeoExtJob::where('researchId', $r->id)->get();
        $caps = SeoUbCapture::whereIn('jobId', $jobs->pluck('id'))->get(['id', 'jobId', 'kind', 'query', 'payload']);
        $items = SeoUbItem::whereIn('captureId', $caps->pluck('id'))->get();
        $host = $site->host;
        $isOwn = fn ($q) => $q !== null && (SeoSite::hostOf((string) $q) === $host);

        $overview = [];
        foreach ($caps->whereIn('kind', ['domain_overview']) as $c) {
            $json = json_decode((string) $c->payload, true);
            if (is_array($json)) {
                $overview += Ubersuggest::numbers($json, 40);
            }
        }

        $tracked = SeoKeyword::active()->where('siteId', $site->id)->orderByRaw('position IS NULL')->orderBy('position')->limit(60)
            ->get(['keyword', 'position', 'volume', 'clicks', 'impressions', 'targetUrl']);
        $trackedSet = $tracked->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        $allTracked = SeoKeyword::active()->where('siteId', $site->id)->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();

        $kw = $items->where('kind', 'keyword');
        $ideas = $kw->filter(fn ($i) => !$isOwn($i->query) && !in_array(SeoSite::hostOf((string) $i->query), $r->plan['competitors'] ?? [], true))
            ->unique(fn ($i) => mb_strtolower($i->keyword))->sortByDesc('volume')->take(80)->values();
        $ranking = $kw->filter(fn ($i) => $isOwn($i->query))->unique(fn ($i) => mb_strtolower($i->keyword))->sortByDesc('volume')->take(40)->values();
        $compKw = $kw->filter(fn ($i) => in_array(SeoSite::hostOf((string) $i->query), $r->plan['competitors'] ?? [], true))
            ->unique(fn ($i) => mb_strtolower($i->keyword))->sortByDesc('volume')->take(40)->values();

        $topPages = $items->where('kind', 'top_page');
        $ownPages = $topPages->filter(fn ($i) => $isOwn($i->query) || SeoSite::hostOf((string) $i->url) === $host)->sortByDesc('traffic')->take(25)->values();
        $compPages = $topPages->reject(fn ($i) => $isOwn($i->query) || SeoSite::hostOf((string) $i->url) === $host)
            ->groupBy(fn ($i) => SeoSite::hostOf((string) ($i->query ?: $i->url)))
            ->map(fn (Collection $g) => $g->sortByDesc('traffic')->take(15)->values());

        $competitors = $items->where('kind', 'competitor')->filter(fn ($i) => SeoSite::hostOf((string) $i->domain) !== $host)
            ->unique('domain')->sortByDesc('traffic')->take(15)->values();
        $backlinks = $items->where('kind', 'backlink');
        $opps = $items->where('kind', 'opportunity')->unique(fn ($i) => $i->domain ?: $i->url)->sortByDesc('authority')->take(40)->values();

        $run = SeoRun::where('siteId', $site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
        $gsc = data_get($run?->stats, 'gsc');
        $open = SeoIssue::active()->where('siteId', $site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])
            ->where('category', '!=', SeoIssue::GROWTH)->get(['title', 'category', 'severity']);

        $pick = fn ($i, array $keys) => array_filter($i->only($keys), fn ($v) => $v !== null && $v !== '');

        return [
            'overview' => $overview,
            'gsc' => $gsc ? [
                'clicks28d' => $gsc['clicks'] ?? null, 'impressions28d' => $gsc['impressions'] ?? null,
                'topSearches' => array_map(fn ($q) => array_intersect_key($q, array_flip(['query', 'clicks', 'impressions', 'position'])), array_slice((array) ($gsc['topQueries'] ?? []), 0, 20)),
            ] : null,
            'tracked' => $tracked->map(fn ($k) => array_filter($k->only(['keyword', 'position', 'volume', 'clicks', 'targetUrl']), fn ($v) => $v !== null))->all(),
            'trackedSet' => $allTracked,
            'ideas' => $ideas->map(fn ($i) => $pick($i, ['id', 'keyword', 'volume', 'difficulty', 'cpc', 'query']))->all(),
            'ranking' => $ranking->map(fn ($i) => $pick($i, ['keyword', 'volume', 'difficulty', 'url']))->all(),
            'competitorKeywords' => $compKw->map(fn ($i) => $pick($i, ['keyword', 'volume', 'difficulty', 'query']))->all(),
            'ownPages' => $ownPages->map(fn ($i) => $pick($i, ['url', 'traffic']))->all(),
            'competitorPages' => $compPages->map(fn ($g) => $g->map(fn ($i) => $pick($i, ['url', 'traffic']))->all())->all(),
            'competitors' => $competitors->map(fn ($i) => $pick($i, ['domain', 'traffic', 'authority']))->all(),
            'backlinks' => [
                'rows' => $backlinks->count(),
                'domains' => $backlinks->pluck('domain')->filter()->unique()->count(),
                'top' => $backlinks->unique('domain')->sortByDesc('authority')->take(15)->map(fn ($i) => $pick($i, ['domain', 'authority']))->values()->all(),
            ],
            'opportunities' => $opps->map(fn ($i) => $pick($i, ['domain', 'url', 'authority', 'traffic']))->all(),
            'openProblems' => ['count' => $open->count(), 'byCategory' => $open->countBy('category')->all(), 'top' => $open->sortBy(fn ($i) => SeoIssue::SEVERITY_ORDER[$i->severity] ?? 9)->take(12)->pluck('title')->values()->all()],
            'counts' => [
                'lookups' => $jobs->count(), 'answered' => $jobs->where('status', SeoExtJob::DONE)->count(), 'rows' => $items->count(),
                'ideas' => $ideas->count(), 'competitors' => $competitors->count(), 'opportunities' => $opps->count(), 'backlinks' => $backlinks->count(),
                'overview' => count($overview) > 0,
            ],
            'keywordData' => $kw->keyBy(fn ($i) => mb_strtolower($i->keyword))->map(fn ($i) => ['volume' => $i->volume, 'difficulty' => $i->difficulty, 'cpc' => $i->cpc])->all(),
        ];
    }

    const SYSTEM = <<<'TXT'
You are a senior SEO consultant working for a small Philippine business. You are given everything an Ubersuggest research of one of its websites found (the site's overview numbers, its competitors and their best pages, keyword ideas, the keywords it already ranks for, its backlinks and link-building opportunities), with Google Search Console's numbers and the keywords it already tracks. Analyze all of it together, as a whole, and write one practical plan.

Rules:
- Write in plain, easy English for a business owner. No jargon; when an SEO word is needed, say what it means in a few words.
- Be specific: name the keywords, pages, competitors and sites. Every item must come from the data given; never invent numbers, pages or sites.
- Prefer keywords the site can win: real searches, difficulty under about 45, close to what the site is about, not already tracked.
- Content ideas say what to write and for which keyword, as a short outline. Say "update" with the page's address when an existing page should be improved instead.
- Link-building items name the site (and page when given) and say in one or two sentences what to ask for and why they would say yes.
- Quick wins are changes that take under an hour or two and help soon.
- Keep it short: at most 12 keyword gaps, 8 content ideas, 10 link targets, 6 quick wins, 15 keywords to track.
TXT;

    private static function prompt(SeoSite $site, array $d): string
    {
        $b = $site->business();
        $in = $d;
        unset($in['trackedSet'], $in['keywordData'], $in['counts']);
        foreach ($in['ideas'] as &$i) {
            unset($i['id']);
        }

        return 'Website: ' . $site->name . ' (' . $site->url . ')' . ($b ? ', a site of ' . ($b['name'] ?? '') : '') . ".\n"
            . "Everything the research found, as JSON:\n" . json_encode($in, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function schema(): array
    {
        $str = ['type' => 'string'];
        $prio = ['type' => 'string', 'enum' => ['high', 'medium', 'low']];
        $obj = fn (array $props) => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
        $list = fn (array $item) => ['type' => 'array', 'items' => $item];

        return $obj([
            'summary' => $str,
            'strengths' => $list($str),
            'weaknesses' => $list($str),
            'competitors' => $list($obj(['domain' => $str, 'takeaway' => $str])),
            'keywordGaps' => $list($obj(['keyword' => $str, 'why' => $str, 'page' => $str])),
            'contentPlan' => $list($obj(['title' => $str, 'keyword' => $str, 'action' => ['type' => 'string', 'enum' => ['new', 'update']], 'url' => $str, 'outline' => $str, 'priority' => $prio])),
            'linkBuilding' => $list($obj(['domain' => $str, 'url' => $str, 'pitch' => $str, 'priority' => $prio])),
            'quickWins' => $list($obj(['title' => $str, 'how' => $str, 'priority' => $prio])),
            'trackKeywords' => $list($str),
        ]);
    }

    /** The AI's answer, trimmed and capped, every field present. */
    private static function normalize(array $a): array
    {
        $s = fn ($v, int $max = 600) => mb_substr(trim((string) $v), 0, $max);
        $p = fn ($v) => in_array($v, ['high', 'medium', 'low'], true) ? $v : 'medium';
        $rows = fn ($v, int $max) => array_slice(array_values(array_filter((array) $v, 'is_array')), 0, $max);

        return [
            'summary' => $s($a['summary'] ?? '', 3000),
            'strengths' => array_slice(array_values(array_filter(array_map(fn ($x) => $s($x, 400), (array) ($a['strengths'] ?? [])))), 0, 8),
            'weaknesses' => array_slice(array_values(array_filter(array_map(fn ($x) => $s($x, 400), (array) ($a['weaknesses'] ?? [])))), 0, 8),
            'competitors' => array_map(fn ($c) => ['domain' => $s($c['domain'] ?? '', 190), 'takeaway' => $s($c['takeaway'] ?? '')], $rows($a['competitors'] ?? [], 8)),
            'keywordGaps' => array_values(array_filter(array_map(fn ($g) => ['keyword' => mb_strtolower($s($g['keyword'] ?? '', 190)), 'why' => $s($g['why'] ?? ''), 'page' => $s($g['page'] ?? '', 500)], $rows($a['keywordGaps'] ?? [], 12)), fn ($g) => $g['keyword'] !== '')),
            'contentPlan' => array_values(array_filter(array_map(fn ($c) => [
                'title' => $s($c['title'] ?? '', 200), 'keyword' => mb_strtolower($s($c['keyword'] ?? '', 190)), 'action' => ($c['action'] ?? '') === 'update' ? 'update' : 'new',
                'url' => $s($c['url'] ?? '', 500), 'outline' => $s($c['outline'] ?? '', 1500), 'priority' => $p($c['priority'] ?? null),
            ], $rows($a['contentPlan'] ?? [], 8)), fn ($c) => $c['title'] !== '')),
            'linkBuilding' => array_values(array_filter(array_map(fn ($l) => [
                'domain' => SeoSite::hostOf($s($l['domain'] ?? '', 190)) ?: $s($l['domain'] ?? '', 190), 'url' => $s($l['url'] ?? '', 500), 'pitch' => $s($l['pitch'] ?? ''), 'priority' => $p($l['priority'] ?? null),
            ], $rows($a['linkBuilding'] ?? [], 10)), fn ($l) => $l['domain'] !== '')),
            'quickWins' => array_values(array_filter(array_map(fn ($q) => ['title' => $s($q['title'] ?? '', 200), 'how' => $s($q['how'] ?? '', 1000), 'priority' => $p($q['priority'] ?? null)], $rows($a['quickWins'] ?? [], 6)), fn ($q) => $q['title'] !== '')),
            'trackKeywords' => array_slice(array_values(array_unique(array_filter(array_map(fn ($k) => mb_strtolower($s($k, 190)), (array) ($a['trackKeywords'] ?? []))))), 0, self::TRACK),
        ];
    }

    /** Without Claude: the same report from the numbers alone. */
    public static function rules(SeoSite $site, array $d): array
    {
        $tracked = $d['trackedSet'];
        $gaps = collect($d['ideas'])
            ->filter(fn ($i) => !isset($tracked[mb_strtolower($i['keyword'])]) && ($i['volume'] ?? 0) >= 30 && ($i['difficulty'] ?? 50) <= 45)
            ->sortByDesc(fn ($i) => ($i['volume'] ?? 0) / max(5, ($i['difficulty'] ?? 30)))->take(10)->values();
        $ownUrls = collect($d['ownPages'])->pluck('url')->map(fn ($u) => mb_strtolower((string) $u))->all();
        $ideas = [];
        foreach ($d['competitorPages'] as $dom => $pages) {
            foreach (array_slice($pages, 0, 3) as $p) {
                $slug = trim(str_replace(['-', '_', '/'], ' ', (string) parse_url((string) $p['url'], PHP_URL_PATH)));
                if ($slug === '' || in_array(mb_strtolower((string) $p['url']), $ownUrls, true)) {
                    continue;
                }
                $ideas[] = ['title' => 'Write your own page on "' . mb_substr($slug, 0, 80) . '"', 'keyword' => mb_strtolower(mb_substr($slug, 0, 80)), 'action' => 'new', 'url' => '',
                    'outline' => $dom . ' gets about ' . number_format((int) ($p['traffic'] ?? 0)) . ' visits a month from ' . $p['url'] . '. Cover the same topic better: more useful detail, photos, prices and a clear next step.', 'priority' => 'medium'];
            }
        }
        $close = collect($d['tracked'])->filter(fn ($k) => isset($k['position']) && $k['position'] > 3 && $k['position'] <= 20)->take(4);
        $wins = $close->map(fn ($k) => ['title' => 'Push "' . $k['keyword'] . '" from position ' . round($k['position'], 1) . ' to the top 3',
            'how' => 'Put the exact words in the page\'s title and first heading, add a short section that answers the search, and link to the page from two related pages.', 'priority' => $k['position'] <= 10 ? 'high' : 'medium'])->values()->all();

        $c = $d['counts'];
        $summary = 'Ubersuggest answered ' . $c['answered'] . ' of ' . $c['lookups'] . ' look-ups for ' . $site->name . ': ' . $c['competitors'] . ' competitors, '
            . $c['ideas'] . ' keyword ideas, ' . $c['opportunities'] . ' link-building opportunities and ' . $c['backlinks'] . ' backlinks. '
            . ($gaps->count() ? 'The best keywords it does not track yet are ' . $gaps->take(3)->pluck('keyword')->map(fn ($k) => '"' . $k . '"')->implode(', ') . '. ' : '')
            . 'Add a Claude key in Settings for a full written analysis.';

        return [
            'summary' => $summary,
            'strengths' => [],
            'weaknesses' => [],
            'competitors' => array_map(fn ($x) => ['domain' => $x['domain'], 'takeaway' => 'About ' . number_format((int) ($x['traffic'] ?? 0)) . ' visits a month from Google.'], array_slice($d['competitors'], 0, 5)),
            'keywordGaps' => $gaps->map(fn ($i) => ['keyword' => mb_strtolower($i['keyword']), 'why' => number_format((int) ($i['volume'] ?? 0)) . ' searches a month, difficulty ' . (int) ($i['difficulty'] ?? 0) . '.', 'page' => 'new page'])->all(),
            'contentPlan' => array_slice($ideas, 0, 6),
            'linkBuilding' => array_map(fn ($o) => ['domain' => $o['domain'] ?? SeoSite::hostOf($o['url'] ?? ''), 'url' => $o['url'] ?? '', 'pitch' => 'It links to your competitors but not to you: ask to be added where they are mentioned.', 'priority' => ($o['authority'] ?? 0) >= 40 ? 'high' : 'medium'], array_slice($d['opportunities'], 0, 8)),
            'quickWins' => $wins,
            'trackKeywords' => $gaps->take(10)->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->all(),
        ];
    }

    /** Ubersuggest's own numbers on the keywords in the report (never the AI's). */
    private static function withNumbers(array $report, array $d): array
    {
        $kd = $d['keywordData'];
        foreach ($report['keywordGaps'] as &$g) {
            $n = $kd[mb_strtolower($g['keyword'])] ?? [];
            $g['volume'] = $n['volume'] ?? null;
            $g['difficulty'] = $n['difficulty'] ?? null;
            $g['cpc'] = $n['cpc'] ?? null;
            $g['tracked'] = isset($d['trackedSet'][mb_strtolower($g['keyword'])]);
        }
        unset($g);
        $opps = collect($d['opportunities'])->keyBy(fn ($o) => SeoSite::hostOf((string) ($o['domain'] ?? $o['url'] ?? '')));
        foreach ($report['linkBuilding'] as &$l) {
            $l['authority'] = $opps[$l['domain']]['authority'] ?? null;
        }
        unset($l);

        return $report;
    }

    /** The report's items as to-dos in Problems (growth ideas); the last research's ones not in this one are closed. */
    private static function todos(SeoResearch $r, SeoSite $site, array $rep): int
    {
        $sev = fn ($p) => ['high' => 'high', 'medium' => 'medium', 'low' => 'low'][$p] ?? 'medium';
        $own = fn ($u) => $u !== '' && preg_match('#^https?://#i', $u) && SeoSite::hostOf($u) === $site->host ? mb_substr($u, 0, 500) : null;
        $found = [];
        foreach ($rep['keywordGaps'] as $g) {
            $vol = $g['volume'] !== null ? ' (' . number_format((int) $g['volume']) . ' searches a month)' : '';
            $found[] = ['ub_keyword_gap', 'medium', 'Rank for "' . $g['keyword'] . '"' . $vol, $g['why'] . ($g['page'] !== '' ? ' Page: ' . $g['page'] . '.' : ''), $own($g['page']), $g['keyword'],
                array_filter(['keyword' => $g['keyword'], 'volume' => $g['volume'], 'difficulty' => $g['difficulty'], 'cpc' => $g['cpc'], 'page' => $g['page'] ?: null], fn ($v) => $v !== null)];
        }
        foreach ($rep['contentPlan'] as $c) {
            $found[] = ['ub_content_idea', $sev($c['priority']), ($c['action'] === 'update' ? 'Improve: ' : 'Write: ') . $c['title'], $c['outline'], $own($c['url']), $c['keyword'] ?: $c['title'],
                array_filter(['keyword' => $c['keyword'] ?: null, 'action' => $c['action'], 'page' => $c['url'] ?: null], fn ($v) => $v !== null)];
        }
        foreach ($rep['linkBuilding'] as $l) {
            $found[] = ['ub_link_target', $sev($l['priority']), 'Ask ' . $l['domain'] . ' for a link', $l['pitch'], null, $l['domain'],
                array_filter(['domain' => $l['domain'], 'page' => $l['url'] ?: null, 'authority' => $l['authority'] ?? null], fn ($v) => $v !== null)];
        }
        foreach ($rep['quickWins'] as $q) {
            $found[] = ['ub_quick_win', $sev($q['priority']), $q['title'], $q['how'], null, $q['title'], []];
        }

        $existing = SeoIssue::where('siteId', $site->id)->whereIn('code', self::CODES)->get()->keyBy('fingerprint');
        $seen = [];
        $added = 0;
        foreach ($found as [$code, $severity, $title, $detail, $url, $subject, $evidence]) {
            $fp = sha1($code . '|' . ($url ?? '') . '|' . mb_strtolower((string) $subject));
            if (isset($seen[$fp])) {
                continue;
            }
            $seen[$fp] = true;
            $fields = [
                'code' => $code, 'category' => SeoIssue::GROWTH, 'severity' => $severity, 'title' => mb_substr($title, 0, 255),
                'detail' => mb_substr((string) $detail, 0, 3000), 'url' => $url, 'subject' => mb_substr((string) $subject, 0, 255),
                'evidence' => $evidence + ['from' => 'Ubersuggest research #' . $r->id], 'fixType' => 'manual',
            ];
            $issue = $existing[$fp] ?? null;
            if (!$issue) {
                SeoIssue::create($fields + [
                    'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => $fp, 'status' => SeoIssue::OPEN,
                    'instructions' => Analyzer::HOW[$code] ?? null, 'delete_status' => 'active',
                ]);
                $added++;
                continue;
            }
            if ($issue->status === SeoIssue::GONE) {
                $fields['status'] = SeoIssue::OPEN;   // recommended again
                $fields['doneAt'] = null;
            }
            $issue->update($fields);   // done or dismissed ones stay as the admin left them
        }
        foreach ($existing as $fp => $issue) {
            if (!isset($seen[$fp]) && in_array($issue->status, [SeoIssue::OPEN, SeoIssue::MANUAL], true)) {
                $issue->update(['status' => SeoIssue::GONE, 'doneAt' => Carbon::now()]);   // the new research no longer recommends it
            }
        }

        return $added;
    }

    /** The keywords the report recommends, tracked for the site (Ubersuggest's numbers with them). */
    private static function track(SeoSite $site, array $rep, array $d): array
    {
        $rows = [];
        foreach (array_slice($rep['trackKeywords'], 0, self::TRACK) as $k) {
            $n = $d['keywordData'][$k] ?? [];
            $rows[] = ['keyword' => $k, 'volume' => $n['volume'] ?? null, 'difficulty' => $n['difficulty'] ?? null, 'cpc' => $n['cpc'] ?? null];
        }

        return $rows ? KeywordImport::save($site, $rows, 'ubersuggest') : ['added' => 0, 'updated' => 0, 'skipped' => 0];
    }
}
