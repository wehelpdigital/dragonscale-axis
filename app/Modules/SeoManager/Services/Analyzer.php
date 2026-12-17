<?php

namespace App\Modules\SeoManager\Services;

use App\Models\User;
use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Modules\SeoManager\Support\SeoBadge;

/**
 * One check of a site ("Analyze"). In order: read the pages (sitemap + the pages Google
 * shows most), Search Console (queries, pages, click rate, position, 28 days against the 28
 * before, the daily totals), Google Analytics 4 (daily visits and engagement, landing pages,
 * channels), the tracked keywords' positions, the site's Ubersuggest data, then the rules
 * that turn all of it into issues, then Claude: plain-English findings, a ranked "what to do"
 * list, the keyword <-> visitor behaviour notes, and the new titles / descriptions the
 * Approve button applies (only where a fixer can change the page).
 *
 * A step that cannot run (no Google key, no property, no AI key) is marked skipped with the
 * reason and the rest goes on. Issues are kept across checks (one per code + page + subject):
 * one the next check no longer finds is marked "gone"; a fixed one that comes back reopens.
 */
final class Analyzer
{
    const STALE_MINUTES = 25;

    /** Expected click rate by position (rounded industry averages), for "low click rate". */
    const CTR_CURVE = [1 => 0.28, 2 => 0.15, 3 => 0.11, 4 => 0.08, 5 => 0.07, 6 => 0.05, 7 => 0.04, 8 => 0.035, 9 => 0.03, 10 => 0.025];

    /** The rule-based fix for each code: what to do by hand. */
    const HOW = [
        'http_error' => 'Make the page load again, or send its address to the right page with a 301 redirect and take it out of the sitemap.',
        'noindex' => 'Remove the "noindex" robots tag if Google should show this page; if it should stay hidden, take it out of the sitemap.',
        'title_missing' => 'Give the page a title of 50-60 characters that starts with its main search phrase.',
        'title_long' => 'Shorten the title to about 60 characters so Google shows all of it.',
        'title_short' => 'Lengthen the title to 50-60 characters: the main search phrase and what the visitor gets.',
        'title_duplicate' => 'Give each page its own title; two pages with one title compete with each other.',
        'desc_missing' => 'Write a meta description of 140-155 characters that answers the search and invites the click.',
        'desc_long' => 'Shorten the meta description to about 155 characters so it is not cut off.',
        'desc_short' => 'Lengthen the meta description to 140-155 characters with the main search phrase.',
        'h1_missing' => 'Add one H1 heading at the top that says what the page is about, with its main search phrase.',
        'h1_multiple' => 'Keep one H1 heading; make the others H2.',
        'thin_content' => 'Add useful content (aim for 600+ words): answers, steps, prices, pictures with alt text, FAQs.',
        'images_alt' => 'Describe each picture in its alt text (what it shows, with the place or product name).',
        'slow_page' => 'Make the page faster: smaller pictures (WebP, lazy-loaded), fewer scripts, caching.',
        'broken_links' => 'Fix or remove the links that go to pages that no longer work.',
        'canonical_elsewhere' => 'Check the canonical tag: it tells Google another address is the real page.',
        'low_ctr' => 'Rewrite the title (and description) so more of the people who see the page on Google click it.',
        'striking_distance' => 'This page is close to the first page of Google for this search: add a section that answers it, use the phrase in a heading, and link to the page from related pages.',
        'losing_clicks' => 'Find out why this page lost clicks: compare its searches with last month, refresh the content, check it still loads fast.',
        'high_leave' => 'Most visitors leave this page without doing anything: put the answer at the top, add clear next steps and links, check it on a phone.',
        'keyword_leave' => 'People who search this leave quickly: the page does not match what they want. Answer that search at the top of the page, or point it to a better page.',
        'keyword_not_ranking' => 'Google does not show the site for this keyword yet: give it a page of its own (or a section of the best page) and link to it.',
        'keyword_wrong_page' => 'Google shows a different page for this keyword than the one you chose: link to the chosen page with the phrase, or make the other page the target.',
        'keyword_dropped' => 'This keyword fell in Google: check the page against the pages now above it and refresh it.',
        'link_opportunities' => 'Ask these sites for a link: they link to competitors but not to you (Ubersuggest\'s link-building opportunities).',
    ];

    /** Which step's success means an issue of that code can be marked "gone" when not found again. */
    const SOURCE = [
        'http_error' => 'crawl', 'noindex' => 'crawl', 'title_missing' => 'crawl', 'title_long' => 'crawl', 'title_short' => 'crawl',
        'title_duplicate' => 'crawl', 'desc_missing' => 'crawl', 'desc_long' => 'crawl', 'desc_short' => 'crawl', 'h1_missing' => 'crawl',
        'h1_multiple' => 'crawl', 'thin_content' => 'crawl', 'images_alt' => 'crawl', 'slow_page' => 'crawl', 'broken_links' => 'crawl',
        'canonical_elsewhere' => 'crawl', 'low_ctr' => 'gsc', 'striking_distance' => 'gsc', 'losing_clicks' => 'gsc',
        'high_leave' => 'ga', 'keyword_leave' => 'ga', 'keyword_not_ranking' => 'keywords', 'keyword_wrong_page' => 'keywords',
        'keyword_dropped' => 'keywords', 'link_opportunities' => 'ubersuggest',
    ];

    const FIXABLE = ['title_missing' => 'title', 'title_long' => 'title', 'title_short' => 'title', 'title_duplicate' => 'title', 'low_ctr' => 'title',
        'desc_missing' => 'description', 'desc_long' => 'description', 'desc_short' => 'description'];

    private SeoRun $run;
    private SeoSite $site;
    private SeoSetting $settings;
    private ?Google $google = null;

    private array $pages = [];       // url => crawl result
    private array $crawled = [];     // url => true, the pages read this time
    private array $gsc = [];
    private array $ga = [];
    private array $relations = [];
    private array $found = [];       // fingerprint => issue fields
    private array $ok = [];          // step => true when it ran

    public function __construct(SeoRun $run)
    {
        $this->run = $run;
    }

    // ------------------------------------------------------------------ queue

    /** Queue a check of the site (the same one still waiting or running is returned instead). */
    public static function queue(SeoSite $site, string $trigger = 'manual'): SeoRun
    {
        $open = SeoRun::where('siteId', $site->id)->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->orderByDesc('id')->first();
        if ($open) {
            return $open;
        }

        return SeoRun::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'status' => SeoRun::QUEUED, 'trigger' => $trigger, 'steps' => []]);
    }

    /** Run what is queued (the scheduler, every minute). Returns how many ran. */
    public static function work(int $max = 2, int $seconds = 240): int
    {
        SeoRun::where('status', SeoRun::RUNNING)->where('startedAt', '<', Carbon::now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => SeoRun::FAILED, 'error' => 'The check stopped before it finished (the server cut it off). Run it again.', 'finishedAt' => Carbon::now()]);

        $start = microtime(true);
        $n = 0;
        while ($n < $max && microtime(true) - $start < $seconds) {
            $run = SeoRun::where('status', SeoRun::QUEUED)->orderBy('id')->first();
            if (!$run) {
                break;
            }
            (new self($run))->handle();
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------------ the check

    public function handle(): void
    {
        // take it (only one worker gets a queued run)
        $took = SeoRun::where('id', $this->run->id)->where('status', SeoRun::QUEUED)
            ->update(['status' => SeoRun::RUNNING, 'startedAt' => Carbon::now(), 'updated_at' => Carbon::now()]);
        if (!$took) {
            return;
        }
        $this->run->refresh();
        $site = SeoSite::active()->find($this->run->siteId);
        if (!$site) {
            $this->run->update(['status' => SeoRun::FAILED, 'error' => 'The site was removed.', 'finishedAt' => Carbon::now()]);

            return;
        }
        $this->site = $site;
        $this->settings = SeoSetting::for((int) $site->usersId);
        $this->google = Google::for($this->settings);

        try {
            $this->stepCrawl();
            $this->stepGsc();
            $this->stepGa();
            $this->stepKeywords();
            $this->stepUbersuggest();
            $this->stepIssues();
            $this->stepAi();
            $this->finish();
        } catch (\Throwable $e) {
            Log::error('SEO Manager check failed', ['run' => $this->run->id, 'site' => $site->id, 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            $this->run->update(['status' => SeoRun::FAILED, 'error' => mb_substr('The check stopped: ' . $e->getMessage(), 0, 500), 'finishedAt' => Carbon::now()]);
        }
    }

    private function stepCrawl(): void
    {
        $this->run->step('crawl', 'running');
        $limit = max(5, min(200, (int) ($this->settings->crawlLimit ?: 30)));
        $crawler = new Crawler();
        $urls = $crawler->urls($this->site, $limit, $this->topGscPages());
        $good = [];
        foreach ($urls as $u) {
            $p = $crawler->page($u);
            $this->pages[$u] = $p;
            $this->crawled[$u] = true;
            if (($p['httpStatus'] ?? 0) >= 200 && ($p['httpStatus'] ?? 0) < 400) {
                $good[$u] = true;
            }
        }
        foreach ($this->pages as $u => &$p) {
            $p['brokenLinks'] = $p['internalLinks'] ? $crawler->brokenLinks($p['internalLinks'], $good) : [];
        }
        unset($p);

        $now = Carbon::now();
        foreach ($this->pages as $u => $p) {
            SeoPage::updateOrCreate(['siteId' => $this->site->id, 'urlHash' => sha1($u)], [
                'runId' => $this->run->id, 'url' => mb_substr($u, 0, 500), 'httpStatus' => $p['httpStatus'],
                'title' => $p['title'], 'metaDescription' => $p['metaDescription'], 'h1' => $p['h1'], 'h1Count' => $p['h1Count'],
                'canonical' => $p['canonical'] ? mb_substr($p['canonical'], 0, 500) : null, 'noindex' => (bool) $p['noindex'],
                'words' => $p['words'], 'imagesNoAlt' => $p['imagesNoAlt'], 'brokenLinks' => $p['brokenLinks'],
                'loadMs' => $p['loadMs'], 'bytes' => $p['bytes'], 'codes' => [], 'checkedAt' => $now,
            ]);
        }
        $this->ok['crawl'] = count($this->pages) > 0;
        $this->run->step('crawl', 'done', count($this->pages) . ' page(s) read');
    }

    /** The pages Search Console showed most last time (so the busiest pages are always read). */
    private function topGscPages(): array
    {
        if (!$this->google || !$this->site->gscProperty) {
            return [];
        }
        try {
            [$from, $to] = self::gscRange(0);
            $rows = $this->google->gscQuery($this->site->gscProperty, $from, $to, ['page'], 15);

            return array_column($rows, 'page');
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** [from, to] of Search Console's last 28 days (its data is ~3 days behind); $back = 1 for the 28 before. */
    public static function gscRange(int $back): array
    {
        $to = Carbon::now('Asia/Manila')->subDays(3 + 28 * $back);

        return [$to->copy()->subDays(27)->toDateString(), $to->toDateString()];
    }

    private function stepGsc(): void
    {
        if (!$this->google) {
            $this->run->step('gsc', 'skipped', 'No Google service account key yet (SEO Manager > Settings).');

            return;
        }
        $this->run->step('gsc', 'running');
        try {
            $property = $this->google->gscProperty($this->site);
            if (!$property) {
                $this->site->update(['gscStatus' => 'error', 'gscError' => 'No Search Console property for ' . $this->site->host . ' that ' . $this->google->email() . ' can read.', 'gscCheckedAt' => Carbon::now()]);
                $this->run->step('gsc', 'skipped', 'No Search Console property this account can read. Add ' . $this->google->email() . ' as a user of the property.');

                return;
            }
            [$from, $to] = self::gscRange(0);
            [$pFrom, $pTo] = self::gscRange(1);
            $dailyFrom = Carbon::parse($to)->subDays(89)->toDateString();
            $this->gsc = [
                'property' => $property,
                'daily' => $this->google->gscQuery($property, $dailyFrom, $to, ['date'], 120),
                'pages' => $this->google->gscQuery($property, $from, $to, ['page'], 500),
                'pagesPrev' => $this->google->gscQuery($property, $pFrom, $pTo, ['page'], 500),
                'queries' => $this->google->gscQuery($property, $from, $to, ['query'], 1000),
                'queriesPrev' => $this->google->gscQuery($property, $pFrom, $pTo, ['query'], 1000),
                'queryPages' => $this->google->gscQuery($property, $from, $to, ['query', 'page'], 1000),
                'range' => [$from, $to],
            ];
            foreach ($this->gsc['daily'] as $d) {
                SeoDaily::updateOrCreate(['siteId' => $this->site->id, 'day' => $d['date']], [
                    'gscClicks' => $d['clicks'], 'gscImpressions' => $d['impressions'], 'gscCtr' => round($d['ctr'], 4), 'gscPosition' => $d['position'],
                ]);
            }
            $this->site->update(['gscProperty' => $property, 'gscStatus' => 'ok', 'gscError' => null, 'gscCheckedAt' => Carbon::now()]);
            $this->ok['gsc'] = true;
            $c = array_sum(array_column($this->gsc['pages'], 'clicks'));
            $this->run->step('gsc', 'done', number_format($c) . ' clicks, ' . count($this->gsc['queries']) . ' searches in 28 days');
        } catch (\Throwable $e) {
            $this->site->update(['gscStatus' => 'error', 'gscError' => mb_substr($e->getMessage(), 0, 300), 'gscCheckedAt' => Carbon::now()]);
            $this->run->step('gsc', 'failed', $e->getMessage());
        }
    }

    private function stepGa(): void
    {
        if (!$this->google) {
            $this->run->step('ga', 'skipped', 'No Google service account key yet (SEO Manager > Settings).');

            return;
        }
        if (!$this->site->ga4PropertyId) {
            $this->run->step('ga', 'skipped', 'No GA4 property id on this site yet (Edit the site).');

            return;
        }
        $this->run->step('ga', 'running');
        try {
            $to = Carbon::now('Asia/Manila')->subDay()->toDateString();
            $from = Carbon::now('Asia/Manila')->subDays(28)->toDateString();
            $dFrom = Carbon::now('Asia/Manila')->subDays(90)->toDateString();
            $pid = (string) $this->site->ga4PropertyId;
            $metrics = ['sessions', 'totalUsers', 'engagedSessions', 'engagementRate', 'userEngagementDuration', 'screenPageViews'];
            $daily = $this->google->gaReportWithKeyEvents($pid, $dFrom, $to, ['date'], $metrics, 200);
            $landing = $this->google->gaReportWithKeyEvents($pid, $from, $to, ['landingPage'], ['sessions', 'engagementRate', 'userEngagementDuration', 'bounceRate'], 300,
                ['metric' => ['metricName' => 'sessions'], 'desc' => true]);
            $channels = $this->google->gaReport($pid, $from, $to, ['sessionDefaultChannelGroup'], ['sessions', 'engagementRate'], 20,
                ['metric' => ['metricName' => 'sessions'], 'desc' => true]);
            $this->ga = ['daily' => $daily, 'landing' => $landing, 'channels' => $channels, 'range' => [$from, $to]];
            foreach ($daily as $d) {
                $s = (int) $d['sessions'];
                SeoDaily::updateOrCreate(['siteId' => $this->site->id, 'day' => Google::gaDate($d['date'])], [
                    'gaSessions' => $s, 'gaUsers' => (int) $d['totalUsers'], 'gaEngagedSessions' => (int) $d['engagedSessions'],
                    'gaEngagementRate' => round((float) $d['engagementRate'], 4),
                    'gaAvgEngagementSec' => $s > 0 ? round((float) $d['userEngagementDuration'] / $s, 1) : 0,
                    'gaViews' => (int) $d['screenPageViews'], 'gaKeyEvents' => isset($d['keyEvents']) ? (int) $d['keyEvents'] : null,
                ]);
            }
            $this->site->update(['gaStatus' => 'ok', 'gaError' => null, 'gaCheckedAt' => Carbon::now()]);
            $this->ok['ga'] = true;
            $sessions = (int) array_sum(array_map(fn ($r) => (int) $r['sessions'], $landing));
            $this->run->step('ga', 'done', number_format($sessions) . ' visits in 28 days');
        } catch (\Throwable $e) {
            $this->site->update(['gaStatus' => 'error', 'gaError' => mb_substr($e->getMessage(), 0, 300), 'gaCheckedAt' => Carbon::now()]);
            $this->run->step('ga', 'failed', $e->getMessage());
        }
    }

    private function stepKeywords(): void
    {
        $kws = SeoKeyword::active()->where('siteId', $this->site->id)->get();
        if ($kws->isEmpty()) {
            $this->run->step('keywords', 'skipped', 'No tracked keywords yet (SEO Manager > Keywords).');

            return;
        }
        if (empty($this->ok['gsc'])) {
            $this->run->step('keywords', 'skipped', 'Positions come from Search Console, which did not answer.');

            return;
        }
        $this->run->step('keywords', 'running');
        $cur = [];
        foreach ($this->gsc['queries'] as $q) {
            $cur[mb_strtolower($q['query'])] = $q;
        }
        $prev = [];
        foreach ($this->gsc['queriesPrev'] as $q) {
            $prev[mb_strtolower($q['query'])] = $q;
        }
        $pageFor = [];
        foreach ($this->gsc['queryPages'] as $r) {
            $k = mb_strtolower($r['query']);
            if (!isset($pageFor[$k]) || $r['impressions'] > $pageFor[$k]['impressions']) {
                $pageFor[$k] = $r;
            }
        }
        $today = Carbon::now('Asia/Manila')->toDateString();
        $ranked = 0;
        foreach ($kws as $kw) {
            $k = SeoKeyword::clean($kw->keyword);
            $c = $cur[$k] ?? null;
            $p = $prev[$k] ?? null;
            $kw->update([
                'position' => $c ? $c['position'] : null,
                'previousPosition' => $p ? $p['position'] : null,
                'clicks' => $c ? $c['clicks'] : 0,
                'impressions' => $c ? $c['impressions'] : 0,
                'rankingUrl' => isset($pageFor[$k]) ? mb_substr($pageFor[$k]['page'], 0, 500) : null,
                'positionAt' => $today,
            ]);
            SeoKeywordPosition::updateOrCreate(['keywordId' => $kw->id, 'day' => $today], [
                'siteId' => $this->site->id, 'position' => $c ? $c['position'] : null, 'clicks' => $c ? $c['clicks'] : 0, 'impressions' => $c ? $c['impressions'] : 0,
            ]);
            if ($c) {
                $ranked++;
            }
        }
        $this->ok['keywords'] = true;
        $this->run->step('keywords', 'done', $ranked . ' of ' . $kws->count() . ' tracked keywords seen on Google');
    }

    private function stepUbersuggest(): void
    {
        $n = SeoUbItem::where('siteId', $this->site->id)->count();
        if (!$n) {
            $this->run->step('ubersuggest', 'skipped', 'No Ubersuggest data for this site yet (the SEO Helper extension).');

            return;
        }
        $this->ok['ubersuggest'] = true;
        $this->run->step('ubersuggest', 'done', $n . ' Ubersuggest rows');
    }

    // ------------------------------------------------------------------ issues

    private function add(string $code, string $category, string $severity, string $title, string $detail, ?string $url = null, ?string $subject = null, array $evidence = []): void
    {
        $fp = sha1($code . '|' . ($url ?? '') . '|' . mb_strtolower((string) $subject));
        $this->found[$fp] = compact('code', 'category', 'severity', 'title', 'detail', 'url', 'subject', 'evidence') + ['fingerprint' => $fp];
    }

    private function stepIssues(): void
    {
        $this->run->step('issues', 'running');
        $this->crawlIssues();
        $this->gscIssues();
        $this->gaIssues();
        $this->keywordIssues();
        $this->ubersuggestIssues();
        $this->syncIssues();
        $open = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->count();
        $this->run->step('issues', 'done', count($this->found) . ' found this time, ' . $open . ' open');
    }

    private function crawlIssues(): void
    {
        $titles = [];
        $thin = (int) config('seo.crawl.thin_words', 300);
        $slow = (int) config('seo.crawl.slow_ms', 3000);
        foreach ($this->pages as $u => $p) {
            $codes = [];
            $s = $p['httpStatus'];
            if ($s === null || $s >= 400) {
                $this->add('http_error', 'technical', 'critical', $s ? "Page answers $s" : 'Page could not be opened', $p['error'] ?? ('The page answered HTTP ' . $s . ' when it was read.'), $u, null, ['status' => $s]);
                $codes[] = 'http_error';
                $this->setCodes($u, $codes);
                continue;
            }
            if ($s >= 300) {
                continue;
            }
            if ($p['noindex']) {
                $this->add('noindex', 'technical', 'high', 'Hidden from Google (noindex)', 'The page tells search engines not to show it, but it is in the sitemap or gets searches.', $u);
                $codes[] = 'noindex';
            }
            $t = trim((string) $p['title']);
            $len = mb_strlen($t);
            if ($t === '') {
                $this->add('title_missing', 'content', 'high', 'No page title', 'Google has no title to show for this page.', $u);
                $codes[] = 'title_missing';
            } elseif ($len > 60) {
                $this->add('title_long', 'content', 'low', 'Title too long (' . $len . ' characters)', 'Google cuts titles at about 60 characters: "' . mb_substr($t, 0, 90) . '"', $u, null, ['length' => $len]);
                $codes[] = 'title_long';
            } elseif ($len < 25) {
                $this->add('title_short', 'content', 'low', 'Title too short (' . $len . ' characters)', '"' . $t . '" says little about the page.', $u, null, ['length' => $len]);
                $codes[] = 'title_short';
            }
            if ($t !== '') {
                $titles[mb_strtolower($t)][] = $u;
            }
            $d = trim((string) $p['metaDescription']);
            $dl = mb_strlen($d);
            if ($d === '') {
                $this->add('desc_missing', 'content', 'medium', 'No meta description', 'Google writes its own snippet, often a poor one.', $u);
                $codes[] = 'desc_missing';
            } elseif ($dl > 160) {
                $this->add('desc_long', 'content', 'low', 'Description too long (' . $dl . ' characters)', 'Google cuts it at about 155-160 characters.', $u, null, ['length' => $dl]);
                $codes[] = 'desc_long';
            } elseif ($dl < 70) {
                $this->add('desc_short', 'content', 'low', 'Description too short (' . $dl . ' characters)', '"' . $d . '"', $u, null, ['length' => $dl]);
                $codes[] = 'desc_short';
            }
            if ((int) $p['h1Count'] === 0) {
                $this->add('h1_missing', 'content', 'medium', 'No H1 heading', 'The page has no main heading.', $u);
                $codes[] = 'h1_missing';
            } elseif ((int) $p['h1Count'] > 1) {
                $this->add('h1_multiple', 'content', 'low', $p['h1Count'] . ' H1 headings', 'A page should have one main heading.', $u, null, ['count' => $p['h1Count']]);
                $codes[] = 'h1_multiple';
            }
            if (!$p['noindex'] && (int) $p['words'] < $thin) {
                $this->add('thin_content', 'content', 'medium', 'Thin content (' . (int) $p['words'] . ' words)', 'Pages with little text rarely rank.', $u, null, ['words' => (int) $p['words']]);
                $codes[] = 'thin_content';
            }
            if ((int) $p['imagesNoAlt'] > 0) {
                $this->add('images_alt', 'content', 'low', $p['imagesNoAlt'] . ' picture(s) without alt text', 'Search engines and screen readers cannot tell what they show.', $u, null, ['count' => (int) $p['imagesNoAlt']]);
                $codes[] = 'images_alt';
            }
            if ((int) $p['loadMs'] > $slow) {
                $this->add('slow_page', 'technical', 'medium', 'Slow page (' . round($p['loadMs'] / 1000, 1) . ' s)', 'The page took ' . round($p['loadMs'] / 1000, 1) . ' seconds to answer.', $u, null, ['ms' => (int) $p['loadMs']]);
                $codes[] = 'slow_page';
            }
            if (!empty($p['brokenLinks'])) {
                $this->add('broken_links', 'links', 'high', count($p['brokenLinks']) . ' broken link(s)', 'Links on this page go to pages that do not work.', $u, null, ['links' => $p['brokenLinks']]);
                $codes[] = 'broken_links';
            }
            if ($p['canonical'] && SeoSite::hostOf($p['canonical']) === $this->site->host
                && rtrim((string) parse_url($p['canonical'], PHP_URL_PATH), '/') !== rtrim((string) parse_url($u, PHP_URL_PATH), '/')) {
                $this->add('canonical_elsewhere', 'technical', 'medium', 'Canonical points to another page', 'Its canonical tag says ' . $p['canonical'] . ' is the real page.', $u, null, ['canonical' => $p['canonical']]);
                $codes[] = 'canonical_elsewhere';
            }
            $this->setCodes($u, $codes);
        }
        foreach ($titles as $t => $urls) {
            if (count($urls) < 2) {
                continue;
            }
            foreach ($urls as $u) {
                $this->add('title_duplicate', 'content', 'medium', 'Same title as ' . (count($urls) - 1) . ' other page(s)', 'Pages sharing a title compete for the same search.', $u, null, ['pages' => array_slice($urls, 0, 10)]);
            }
        }
    }

    private function setCodes(string $u, array $codes): void
    {
        SeoPage::where('siteId', $this->site->id)->where('urlHash', sha1($u))->update(['codes' => json_encode($codes)]);
    }

    private function gscIssues(): void
    {
        if (empty($this->ok['gsc'])) {
            return;
        }
        $prev = [];
        foreach ($this->gsc['pagesPrev'] as $r) {
            $prev[$r['page']] = $r;
        }
        foreach ($this->gsc['pages'] as $r) {
            if ($this->site->owns($r['page']) && $r['impressions'] >= 100 && $r['position'] > 0 && $r['position'] <= 15) {
                $expected = self::CTR_CURVE[max(1, (int) round($r['position']))] ?? 0.015;
                if ($r['ctr'] < $expected * 0.5) {
                    $this->add('low_ctr', 'search', 'medium', 'Few clicks for its place on Google (' . round($r['ctr'] * 100, 1) . '% click rate)',
                        number_format($r['impressions']) . ' people saw it at position ' . $r['position'] . ' but only ' . $r['clicks'] . ' clicked (about ' . round($expected * 100) . '% is usual there).',
                        $r['page'], null, ['impressions' => $r['impressions'], 'clicks' => $r['clicks'], 'ctr' => $r['ctr'], 'position' => $r['position']]);
                }
            }
            $p = $prev[$r['page']] ?? null;
            if ($p && $p['clicks'] >= 20 && $r['clicks'] < $p['clicks'] * 0.7) {
                $this->add('losing_clicks', 'search', 'high', 'Losing clicks (' . $p['clicks'] . ' → ' . $r['clicks'] . ')',
                    'This page got ' . round((1 - $r['clicks'] / max(1, $p['clicks'])) * 100) . '% fewer clicks from Google than the 28 days before.',
                    $r['page'], null, ['before' => $p['clicks'], 'now' => $r['clicks']]);
            }
        }
        // searches close to page one: one issue per search, on the page Google shows most for it
        $best = [];
        foreach ($this->gsc['queryPages'] as $r) {
            if ($r['position'] >= 4 && $r['position'] <= 20 && $r['impressions'] >= 50) {
                $k = mb_strtolower($r['query']);
                if (!isset($best[$k]) || $r['impressions'] > $best[$k]['impressions']) {
                    $best[$k] = $r;
                }
            }
        }
        uasort($best, fn ($a, $b) => $b['impressions'] <=> $a['impressions']);
        foreach (array_slice($best, 0, 15) as $r) {
            $this->add('striking_distance', 'search', $r['position'] <= 10 ? 'high' : 'medium', 'Close to the top for "' . $r['query'] . '" (position ' . $r['position'] . ')',
                number_format($r['impressions']) . ' searches a month see it; a few places higher would bring many more clicks.',
                $r['page'], $r['query'], ['impressions' => $r['impressions'], 'clicks' => $r['clicks'], 'position' => $r['position']]);
        }
    }

    private function gaIssues(): void
    {
        if (empty($this->ok['ga'])) {
            return;
        }
        $byPath = [];
        foreach ($this->ga['landing'] as $r) {
            $path = self::pathOf($r['landingPage']);
            $byPath[$path] = $r;
            $s = (int) $r['sessions'];
            if ($s >= 30 && (float) $r['engagementRate'] < 0.35 && !in_array(trim((string) $r['landingPage']), ['(not set)', '(other)', ''], true)) {
                $this->add('high_leave', 'visitors', 'medium', 'Visitors leave quickly (' . round($r['engagementRate'] * 100) . '% stay)',
                    number_format($s) . ' visits landed here; only ' . round($r['engagementRate'] * 100) . '% did anything (scrolled, clicked or stayed 10 s).',
                    rtrim($this->site->url, '/') . $path, null, ['sessions' => $s, 'engagementRate' => (float) $r['engagementRate']]);
            }
        }
        // keyword <-> behaviour: the searches that bring people, and what those people do on the page
        if (!empty($this->ok['gsc'])) {
            $rows = $this->gsc['queryPages'];
            usort($rows, fn ($a, $b) => $b['clicks'] <=> $a['clicks']);
            foreach (array_slice($rows, 0, 80) as $r) {
                if ($r['clicks'] < 1) {
                    continue;
                }
                $g = $byPath[self::pathOf($r['page'])] ?? null;
                $sessions = $g ? (int) $g['sessions'] : 0;
                $rate = $g ? (float) $g['engagementRate'] : null;
                $avg = $g && $sessions > 0 ? round((float) $g['userEngagementDuration'] / $sessions, 1) : null;
                $verdict = $sessions < 5 || $rate === null ? 'few' : ($rate >= 0.55 ? 'stay' : ($rate < 0.35 ? 'leave' : 'mixed'));
                $this->relations[] = [
                    'query' => $r['query'], 'page' => $r['page'], 'clicks' => $r['clicks'], 'impressions' => $r['impressions'], 'position' => $r['position'],
                    'sessions' => $sessions, 'engagementRate' => $rate, 'avgSeconds' => $avg,
                    'keyEvents' => $g && isset($g['keyEvents']) ? (int) $g['keyEvents'] : null, 'verdict' => $verdict,
                ];
                if ($verdict === 'leave' && $r['clicks'] >= 10) {
                    $this->add('keyword_leave', 'visitors', 'medium', 'People who search "' . $r['query'] . '" leave quickly',
                        $r['clicks'] . ' clicks from this search land on the page, where ' . round($rate * 100) . '% of visits stay.',
                        $r['page'], $r['query'], ['clicks' => $r['clicks'], 'engagementRate' => $rate]);
                }
            }
            $this->relations = array_slice($this->relations, 0, 60);
        }
    }

    private function keywordIssues(): void
    {
        if (empty($this->ok['keywords'])) {
            return;
        }
        $kws = SeoKeyword::active()->where('siteId', $this->site->id)->orderByDesc('volume')->get();
        $notRanking = 0;
        foreach ($kws as $kw) {
            if ($kw->position === null) {
                if ($notRanking++ < 20) {
                    $this->add('keyword_not_ranking', 'keywords', ($kw->volume ?? 0) >= 500 ? 'medium' : 'low', 'Not on Google yet: "' . $kw->keyword . '"',
                        'It is not among the searches Search Console shows for the site in the last 28 days' . ($kw->volume ? ' (' . number_format($kw->volume) . ' searches a month)' : '') . '.',
                        $kw->targetUrl, $kw->keyword, ['volume' => $kw->volume]);
                }
                continue;
            }
            if ($kw->targetUrl && $kw->rankingUrl && rtrim((string) parse_url($kw->targetUrl, PHP_URL_PATH), '/') !== rtrim((string) parse_url($kw->rankingUrl, PHP_URL_PATH), '/')) {
                $this->add('keyword_wrong_page', 'keywords', 'low', 'Google shows another page for "' . $kw->keyword . '"',
                    'You chose ' . $kw->targetUrl . ' but Google shows ' . $kw->rankingUrl . '.', $kw->targetUrl, $kw->keyword, ['ranking' => $kw->rankingUrl]);
            }
            if ($kw->previousPosition !== null && $kw->position - $kw->previousPosition >= 5) {
                $this->add('keyword_dropped', 'keywords', 'medium', '"' . $kw->keyword . '" fell from ' . round($kw->previousPosition, 1) . ' to ' . round($kw->position, 1),
                    'Its average position on Google dropped over the last 28 days.', $kw->rankingUrl, $kw->keyword, ['before' => $kw->previousPosition, 'now' => $kw->position]);
            }
        }
    }

    private function ubersuggestIssues(): void
    {
        if (empty($this->ok['ubersuggest'])) {
            return;
        }
        $opps = SeoUbItem::where('siteId', $this->site->id)->where('kind', 'opportunity')->orderByDesc('authority')->limit(10)->get();
        if ($opps->isNotEmpty()) {
            $domains = $opps->pluck('domain')->filter()->unique()->values()->all();
            $this->add('link_opportunities', 'links', 'low', count($domains) . ' link-building opportunities',
                'Sites that link to your competitors but not to you: ' . implode(', ', array_slice($domains, 0, 6)) . (count($domains) > 6 ? '…' : '') . '.',
                null, 'ubersuggest-opportunities', ['domains' => $domains]);
        }
    }

    /** Keep the found issues: new ones open, known ones refreshed, ones not found again gone. */
    private function syncIssues(): void
    {
        $fixer = Fixer::for($this->site);
        $existing = SeoIssue::where('siteId', $this->site->id)->get()->keyBy('fingerprint');
        $now = Carbon::now();
        foreach ($this->found as $fp => $f) {
            $fixField = self::FIXABLE[$f['code']] ?? null;
            $target = $fixField && $fixer && $f['url'] ? $fixer->locate($f['url'], $fixField) : null;
            $current = null;
            if ($target) {
                try {
                    $current = $fixer->read($target);
                } catch (\Throwable $e) {
                    $target = null;
                }
            }
            if ($fixField && $current === null && $f['url'] && isset($this->pages[$f['url']])) {
                $current = $fixField === 'title' ? $this->pages[$f['url']]['title'] : $this->pages[$f['url']]['metaDescription'];
            }
            $fields = [
                'code' => $f['code'], 'category' => $f['category'], 'severity' => $f['severity'], 'title' => mb_substr($f['title'], 0, 255),
                'detail' => $f['detail'], 'url' => $f['url'] ? mb_substr($f['url'], 0, 500) : null, 'subject' => $f['subject'] ? mb_substr($f['subject'], 0, 255) : null,
                'evidence' => $f['evidence'], 'fixType' => $target ? 'auto' : 'manual', 'fixer' => $target ? $target['fixer'] : null,
                'fixField' => $fixField, 'currentValue' => $current, 'lastSeenRunId' => $this->run->id,
            ];
            $issue = $existing[$fp] ?? null;
            if (!$issue) {
                $fields['instructions'] = self::HOW[$f['code']] ?? null;
                $rule = $this->ruleProposal($f['code'], (string) $current, $fixer, $fixField);
                SeoIssue::create($fields + [
                    'usersId' => $this->site->usersId, 'siteId' => $this->site->id, 'runId' => $this->run->id, 'fingerprint' => $fp,
                    'status' => SeoIssue::OPEN, 'proposedValue' => $rule, 'proposedBy' => $rule !== null ? 'rule' : null, 'delete_status' => 'active',
                ]);
                continue;
            }
            if (in_array($issue->status, [SeoIssue::APPLIED, SeoIssue::DONE, SeoIssue::GONE], true)) {
                $fields['status'] = SeoIssue::OPEN;   // it came back
                $fields['detail'] = $f['detail'] . ' (It came back after it was marked fixed.)';
                $fields['proposedValue'] = null;
                $fields['proposedBy'] = null;
            }
            if ($issue->delete_status !== 'active') {
                $fields['delete_status'] = 'active';
            }
            $issue->update($fields);
        }

        // not found this time: gone, if the step that finds it ran (and, for a page's own issues, the page was read)
        foreach ($existing as $fp => $issue) {
            if (isset($this->found[$fp]) || !in_array($issue->status, [SeoIssue::OPEN, SeoIssue::MANUAL], true)) {
                continue;
            }
            $src = self::SOURCE[$issue->code] ?? null;
            if (!$src || empty($this->ok[$src])) {
                continue;
            }
            if ($src === 'crawl' && $issue->url && !isset($this->crawled[$issue->url])) {
                continue;
            }
            $issue->update(['status' => SeoIssue::GONE, 'doneAt' => $now]);
        }
    }

    /** Without AI: a long title / description cut at a word, or nothing. */
    private function ruleProposal(string $code, string $current, ?Fixer $fixer, ?string $field): ?string
    {
        $max = ['title_long' => 60, 'desc_long' => 155][$code] ?? null;
        if (!$max || trim($current) === '') {
            return null;
        }
        $cut = mb_substr(trim($current), 0, $max + 1);
        $cut = preg_replace('/\s+\S*$/u', '', $cut);

        $cut = preg_replace('/[\s,;:|\-–—]+$/u', '', $cut);   // multibyte-safe (rtrim works on bytes)

        return $cut !== '' ? $cut : null;
    }

    // ------------------------------------------------------------------ AI

    private function stepAi(): void
    {
        $ai = new SeoAi($this->settings);
        if (!$ai->ready()) {
            $this->run->update(['summary' => $this->plainSummary(), 'actions' => $this->plainActions()]);
            $this->run->step('ai', 'skipped', 'No Claude key yet (SEO Manager > Settings): the list below is from the rules only.');

            return;
        }
        $this->run->step('ai', 'running');
        $issues = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get()
            ->sortBy(fn ($i) => [SeoIssue::SEVERITY_ORDER[$i->severity] ?? 9, $i->fixType === 'auto' ? 0 : 1])->take(60)->values();

        $topQueriesByPage = [];
        foreach ($this->gsc['queryPages'] ?? [] as $r) {
            $topQueriesByPage[$r['page']][] = $r['query'] . ' (' . $r['impressions'] . ' seen, pos ' . $r['position'] . ')';
        }
        $issueRows = $issues->map(function (SeoIssue $i) use ($topQueriesByPage) {
            $p = $i->url ? ($this->pages[$i->url] ?? null) : null;

            return array_filter([
                'id' => $i->id, 'code' => $i->code, 'severity' => $i->severity, 'problem' => $i->title, 'detail' => $i->detail, 'url' => $i->url,
                'search' => $i->subject, 'canChangeItself' => $i->fixType === 'auto' ? $i->fixField : null,
                'currentValue' => $i->fixField ? $i->currentValue : null,
                'pageTitle' => $p['title'] ?? null, 'pageH1' => $p['h1'] ?? null, 'pageDescription' => $p['metaDescription'] ?? null,
                'pageSearches' => $i->url ? array_slice($topQueriesByPage[$i->url] ?? [], 0, 5) : null,
            ], fn ($v) => $v !== null && $v !== []);
        })->all();

        $b = $this->site->business();
        $input = [
            'site' => ['name' => $this->site->name, 'url' => $this->site->url, 'business' => $b['name'] ?? $this->site->businessKey, 'country' => 'Philippines'],
            'searchConsole28Days' => !empty($this->ok['gsc']) ? [
                'clicks' => array_sum(array_column($this->gsc['pages'], 'clicks')),
                'clicksBefore' => array_sum(array_column($this->gsc['pagesPrev'], 'clicks')),
                'impressions' => array_sum(array_column($this->gsc['pages'], 'impressions')),
                'topSearches' => array_slice(array_map(fn ($q) => [$q['query'], $q['clicks'], $q['impressions'], $q['position']], $this->gsc['queries']), 0, 25),
                'topPages' => array_slice(array_map(fn ($q) => [$q['page'], $q['clicks'], $q['impressions'], round($q['ctr'] * 100, 1) . '%', $q['position']], $this->gsc['pages']), 0, 20),
            ] : 'not connected',
            'analytics28Days' => !empty($this->ok['ga']) ? [
                'landingPages' => array_slice(array_map(fn ($r) => [$r['landingPage'], (int) $r['sessions'], round((float) $r['engagementRate'] * 100) . '% engaged'], $this->ga['landing']), 0, 20),
                'channels' => array_map(fn ($r) => [$r['sessionDefaultChannelGroup'], (int) $r['sessions']], $this->ga['channels']),
            ] : 'not connected',
            'searchToBehaviour' => array_slice(array_map(fn ($r) => [$r['query'], $r['page'], $r['clicks'], $r['engagementRate'] !== null ? round($r['engagementRate'] * 100) . '%' : 'n/a', $r['verdict']], $this->relations), 0, 30),
            'trackedKeywords' => SeoKeyword::active()->where('siteId', $this->site->id)->orderByDesc('volume')->limit(30)->get()
                ->map(fn ($k) => [$k->keyword, $k->volume, $k->position])->all(),
            'ubersuggestKeywordIdeas' => SeoUbItem::where('siteId', $this->site->id)->where('kind', 'keyword')->orderByDesc('volume')->limit(20)->get()
                ->map(fn ($k) => [$k->keyword, $k->volume, $k->difficulty])->all(),
            'issues' => $issueRows,
        ];

        $system = 'You are the SEO analyst for ' . ($b['name'] ?? $this->site->name) . ', a business in the Philippines. You read the data of one website check and write for the owner: '
            . 'plain, simple English, short sentences, no jargon (say "click rate", not "CTR"; "page title", not "title tag"). Never invent numbers or facts: use only what the data shows. '
            . 'summary: 3-6 sentences on how the site is doing on Google and with visitors, the biggest problem and the biggest chance. '
            . 'actions: the 3-8 most valuable things to do, best first, each with why (with the numbers), impact, effort and the ids of the issues it covers. '
            . 'keywords: for the searches in searchToBehaviour, say whether the people they bring stay, leave or it is mixed, with a short note on why and what to change. '
            . 'issues: for every issue with canChangeItself, write proposedValue - the new page title (50-60 characters, main search phrase first, the brand at the end only if it fits) or meta description (140-155 characters, answers the search, invites the click) - in the language of the page. '
            . 'For other issues worth it, write instructions: the exact change to make by hand (which heading or section to add, with suggested words). Leave a field empty when you have nothing better than the rule.';

        $schema = [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'actions' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string'], 'why' => ['type' => 'string'],
                        'impact' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
                        'effort' => ['type' => 'string', 'enum' => ['small', 'medium', 'large']],
                        'issueIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ],
                    'required' => ['title', 'why', 'impact', 'effort', 'issueIds'], 'additionalProperties' => false,
                ]],
                'keywords' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['keyword' => ['type' => 'string'], 'verdict' => ['type' => 'string', 'enum' => ['stay', 'leave', 'mixed']], 'note' => ['type' => 'string']],
                    'required' => ['keyword', 'verdict', 'note'], 'additionalProperties' => false,
                ]],
                'issues' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['id' => ['type' => 'integer'], 'proposedValue' => ['type' => 'string'], 'instructions' => ['type' => 'string']],
                    'required' => ['id', 'proposedValue', 'instructions'], 'additionalProperties' => false,
                ]],
            ],
            'required' => ['summary', 'actions', 'keywords', 'issues'],
            'additionalProperties' => false,
        ];

        try {
            $out = $ai->json($system, json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $schema, 24000);
        } catch (\Throwable $e) {
            $this->run->update(['summary' => $this->plainSummary(), 'actions' => $this->plainActions()]);
            $this->run->step('ai', 'failed', $e->getMessage());

            return;
        }

        $byId = $issues->keyBy('id');
        $fixer = Fixer::for($this->site);
        $proposed = 0;
        foreach ((array) ($out['issues'] ?? []) as $row) {
            $issue = $byId[(int) ($row['id'] ?? 0)] ?? null;
            if (!$issue) {
                continue;
            }
            $set = [];
            $val = trim((string) ($row['proposedValue'] ?? ''));
            if ($val !== '' && $issue->fixField && $issue->proposedBy !== 'you') {
                $max = $fixer ? $fixer->maxLength($issue->fixField) : ($issue->fixField === 'title' ? 120 : 320);
                $set['proposedValue'] = mb_substr($val, 0, $max);
                $set['proposedBy'] = 'ai';
                $proposed++;
            }
            $how = trim((string) ($row['instructions'] ?? ''));
            if ($how !== '') {
                $set['instructions'] = mb_substr($how, 0, 2000);
            }
            if ($set) {
                $issue->update($set);
            }
        }
        $notes = [];
        foreach ((array) ($out['keywords'] ?? []) as $k) {
            if (!empty($k['keyword'])) {
                $notes[mb_strtolower((string) $k['keyword'])] = ['verdict' => $k['verdict'] ?? null, 'note' => mb_substr((string) ($k['note'] ?? ''), 0, 400)];
            }
        }
        foreach ($this->relations as &$r) {
            $n = $notes[mb_strtolower($r['query'])] ?? null;
            if ($n) {
                $r['note'] = $n['note'];
                if ($r['verdict'] === 'few' && in_array($n['verdict'], ['stay', 'leave', 'mixed'], true)) {
                    $r['aiVerdict'] = $n['verdict'];
                }
            }
        }
        unset($r);

        $actions = array_map(fn ($a) => [
            'title' => mb_substr((string) ($a['title'] ?? ''), 0, 200), 'why' => mb_substr((string) ($a['why'] ?? ''), 0, 800),
            'impact' => in_array($a['impact'] ?? '', ['high', 'medium', 'low'], true) ? $a['impact'] : 'medium',
            'effort' => in_array($a['effort'] ?? '', ['small', 'medium', 'large'], true) ? $a['effort'] : 'medium',
            'issueIds' => array_values(array_filter(array_map('intval', (array) ($a['issueIds'] ?? [])), fn ($id) => isset($byId[$id]))),
        ], array_slice((array) ($out['actions'] ?? []), 0, 10));

        $this->run->update(['summary' => mb_substr(trim((string) ($out['summary'] ?? '')), 0, 4000) ?: $this->plainSummary(), 'actions' => $actions ?: $this->plainActions(), 'aiSource' => $ai->source() . ' · ' . $ai->model()]);
        $this->run->step('ai', 'done', count($actions) . ' things to do, ' . $proposed . ' new titles / descriptions written');
    }

    private function plainSummary(): string
    {
        $open = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL]);
        $counts = (clone $open)->selectRaw('severity, count(*) n')->groupBy('severity')->pluck('n', 'severity');
        $parts = [];
        foreach (['critical', 'high', 'medium', 'low'] as $s) {
            if (!empty($counts[$s])) {
                $parts[] = $counts[$s] . ' ' . $s;
            }
        }
        $txt = count($this->pages) . ' page(s) were read. ' . ($parts ? 'Open problems: ' . implode(', ', $parts) . '.' : 'No open problems.');
        if (!empty($this->ok['gsc'])) {
            $txt .= ' Google sent ' . number_format(array_sum(array_column($this->gsc['pages'], 'clicks'))) . ' clicks in 28 days (' . number_format(array_sum(array_column($this->gsc['pagesPrev'], 'clicks'))) . ' the 28 days before).';
        }

        return $txt;
    }

    private function plainActions(): array
    {
        return SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get()
            ->sortBy(fn ($i) => SeoIssue::SEVERITY_ORDER[$i->severity] ?? 9)->take(6)
            ->map(fn (SeoIssue $i) => [
                'title' => $i->title . ($i->url ? ' — ' . self::pathOf($i->url) : ''), 'why' => (string) ($i->instructions ?: $i->detail),
                'impact' => in_array($i->severity, ['critical', 'high'], true) ? 'high' : ($i->severity === 'medium' ? 'medium' : 'low'),
                'effort' => $i->fixType === 'auto' ? 'small' : 'medium', 'issueIds' => [$i->id],
            ])->values()->all();
    }

    // ------------------------------------------------------------------ done

    private function finish(): void
    {
        $open = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get();
        $weight = 0;
        foreach ($open as $i) {
            $weight += SeoIssue::SEVERITY_WEIGHT[$i->severity] ?? 1;
        }
        $score = (int) max(0, min(100, round(100 - $weight)));
        $stats = [
            'pages' => count($this->pages),
            'found' => count($this->found),
            'open' => $open->count(),
            'auto' => $open->where('fixType', 'auto')->count(),
            'bySeverity' => $open->countBy('severity')->all(),
            'byCategory' => $open->countBy('category')->all(),
            'gsc' => !empty($this->ok['gsc']) ? [
                'clicks' => array_sum(array_column($this->gsc['pages'], 'clicks')),
                'clicksBefore' => array_sum(array_column($this->gsc['pagesPrev'], 'clicks')),
                'impressions' => array_sum(array_column($this->gsc['pages'], 'impressions')),
                'impressionsBefore' => array_sum(array_column($this->gsc['pagesPrev'], 'impressions')),
                'topQueries' => array_slice($this->gsc['queries'], 0, 50),
                'topPages' => array_slice($this->gsc['pages'], 0, 50),
                'range' => $this->gsc['range'],
            ] : null,
            'ga' => !empty($this->ok['ga']) ? [
                'sessions' => (int) array_sum(array_map(fn ($r) => (int) $r['sessions'], $this->ga['landing'])),
                'landing' => array_slice(array_map(fn ($r) => [
                    'page' => $r['landingPage'], 'sessions' => (int) $r['sessions'], 'engagementRate' => round((float) $r['engagementRate'], 4),
                    'avgSeconds' => (int) $r['sessions'] > 0 ? round((float) $r['userEngagementDuration'] / (int) $r['sessions'], 1) : 0,
                    'keyEvents' => isset($r['keyEvents']) ? (int) $r['keyEvents'] : null,
                ], $this->ga['landing']), 0, 50),
                'channels' => array_map(fn ($r) => ['channel' => $r['sessionDefaultChannelGroup'], 'sessions' => (int) $r['sessions'], 'engagementRate' => round((float) $r['engagementRate'], 4)], $this->ga['channels']),
                'range' => $this->ga['range'],
            ] : null,
            'relations' => $this->relations,
            'ran' => array_keys(array_filter($this->ok)),
        ];
        $this->run->update(['status' => SeoRun::DONE, 'finishedAt' => Carbon::now(), 'score' => $score, 'stats' => $stats]);
        $this->site->update(['score' => $score, 'lastRunId' => $this->run->id, 'lastAnalyzedAt' => Carbon::now()]);
        SeoBadge::forget((int) $this->site->usersId);
    }

    /** "https://x.ph/blog/a/?q=1" and "/blog/a" -> "/blog/a" (so Search Console pages meet GA4 landing pages). */
    public static function pathOf(string $url): string
    {
        $p = preg_match('#^https?://#i', $url) ? (string) parse_url($url, PHP_URL_PATH) : preg_replace('/[?#].*$/', '', $url);
        $p = trim((string) $p, '/');

        return $p === '' ? '/' : '/' . $p;
    }

    /** Who to write in a fix log: the admin's name. */
    public static function who(?int $userId): string
    {
        $u = $userId ? User::find($userId) : null;

        return $u ? (string) $u->name : 'SEO Manager';
    }
}
