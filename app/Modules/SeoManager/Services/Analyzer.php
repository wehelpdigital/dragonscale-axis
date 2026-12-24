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
use App\Modules\SeoManager\Services\Accounts\LeaveOut;
use App\Modules\SeoManager\Services\Checks\DeepChecks;
use App\Modules\SeoManager\Services\Checks\PageFiles;
use App\Modules\SeoManager\Services\Checks\SiteProbe;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use App\Modules\SeoManager\Services\Plans\PlanIntake;
use App\Modules\SeoManager\Services\Plans\PlanNotes;
use App\Modules\SeoManager\Services\Plans\Plans;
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
        'ub_keyword_gap' => 'Make one page the answer to this search: put the exact words in its title, first heading and first paragraph, cover what people searching it want to know (prices, places, how-to, photos), and link to it from two or three related pages. Use the page named, or write a new one when none fits. Then track the keyword and watch its position over the next weeks.',
        'ub_content_idea' => 'Write (or improve) the page as outlined: aim it at the keyword named, cover the topic more usefully than the competitor pages that rank for it, add photos and a clear next step (inquire, book, sign up), then link to it from your related pages and share it.',
        'ub_link_target' => 'Look at the site and the page named, find where they mention or list businesses like yours, and send a short, friendly email: who you are, the page of yours that would help their readers, and why. Offer something useful (a photo, a quote, an update to their list). One follow-up after a week at most.',
        'ub_quick_win' => 'A small change that should help soon: do it as written, then mark it done here.',
        // deeper checks
        'schema_invalid' => 'Fix the JSON-LD block so it is valid JSON (a missing comma or quote breaks all of it), then test the page in Google\'s Rich Results Test (search.google.com/test/rich-results).',
        'schema_errors' => 'Add the missing required fields to the structured data listed in the evidence, then test the page in Google\'s Rich Results Test.',
        'schema_warnings' => 'Add the recommended fields listed for each page (pictures, dates, authors, prices...) so Google can show a fuller rich result.',
        'schema_missing' => 'Add schema.org structured data (JSON-LD) that fits each page: Article for posts, Product or Offer for things you sell, LocalBusiness / Hotel / TouristAttraction for places, FAQPage for questions, BreadcrumbList everywhere.',
        'schema_identity' => 'Add Organization (or LocalBusiness) and WebSite JSON-LD to the home page with the name, logo, address, phone and social profiles (sameAs).',
        'og_missing' => 'Add og:title, og:description, og:image (1200×630) and twitter:card="summary_large_image" to every page (usually once, in the site\'s layout template).',
        'lang_missing' => 'Add the language to the <html> tag of the layout, for example <html lang="en"> (or "fil" for Filipino pages).',
        'viewport_missing' => 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to the <head> of the layout, then check the pages on a phone.',
        'canonical_missing' => 'Add <link rel="canonical" href="(the page\'s own full https:// address)"> to every page, usually in the layout.',
        'canonical_multiple' => 'Keep one canonical tag on the page (a theme and a plugin often both add one) and remove the others.',
        'canonical_broken' => 'Point the canonical tag at the page\'s own working address (or at a working, indexable page that really is the same).',
        'hreflang_invalid' => 'Use real language codes (en, fil, en-PH, x-default) in hreflang, and have each page list itself as well as its other languages.',
        'headings_order' => 'Put the headings in order (H1, then H2, then H3 under it) without skipping levels, and give every heading words.',
        'images_size' => 'Give each picture its width and height (attributes, or CSS aspect-ratio) so the page does not jump while it loads.',
        'render_blocking' => 'Add defer (or async) to the scripts in <head>, or move them to the end of the page, so the page shows before they load.',
        'mixed_content' => 'Change the http:// addresses of these pictures, scripts and styles to https:// (or upload them to the site).',
        'html_heavy' => 'Make the HTML lighter: no inline pictures (base64), fewer repeated blocks, long lists split into pages.',
        'internal_nofollow' => 'Remove rel="nofollow" from links to your own pages.',
        'generic_anchors' => 'Change "click here" / "read more" links to words that say where they go ("see Batangas beach resorts").',
        'no_internal_links' => 'Add links from these pages to related pages of the site (and back), with words that say what they are about.',
        'orphan_pages' => 'Link to these pages from related pages and from menus or category pages, so visitors and Google find them.',
        'desc_duplicate' => 'Write a meta description for each page that says what that page (not the site) offers.',
        'url_format' => 'Use short lowercase addresses with hyphens (/beach-resorts-batangas). When you change one, redirect the old address to the new one with a 301.',
        'sitemap_missing' => 'Make a sitemap.xml with every page that should be on Google (most site builders and CMS plugins do it), name it in robots.txt and submit it in Search Console.',
        'sitemap_bad_urls' => 'Take these addresses out of the sitemap, or list the final working address of each instead.',
        'redirect_chain' => 'Point links and the sitemap straight at the final address, and make the old address redirect there in one step.',
        'robots_missing' => 'Add /robots.txt with "User-agent: *", "Allow: /" and "Sitemap: https://(the site)/sitemap.xml".',
        'robots_blocks_all' => 'Remove "Disallow: /" from robots.txt (keep it only on a test or staging site).',
        'robots_blocked_pages' => 'Change robots.txt so the Disallow rules do not match these pages, or take the pages out of the sitemap if they should stay hidden.',
        'robots_no_sitemap' => 'Add the line "Sitemap: https://(the site)/sitemap.xml" to robots.txt.',
        'https_missing' => 'Put the site on https:// (a free certificate from the host or Let\'s Encrypt), then redirect every http:// address to it with a 301.',
        'http_no_redirect' => 'Make http:// addresses redirect to the same https:// address with a permanent 301 redirect (at the host, the web server or Cloudflare).',
        'http_temp_redirect' => 'Change the http:// to https:// redirect from temporary (302/307) to permanent (301/308).',
        'host_duplicate' => 'Pick one address (with www. or without) and redirect the other to it with a 301, keeping the rest of the address.',
        'soft_404' => 'Make addresses that do not exist answer with the 404 status (a friendly "not found" page is fine, but its status must be 404).',
        'favicon_missing' => 'Add a square site icon (48×48 or larger) with <link rel="icon" href="/favicon.png"> in the layout.',
        'core_web_vitals' => 'Make the page faster on phones: start with the biggest savings listed (smaller pictures in WebP, fewer and deferred scripts, fixed sizes for pictures and ads), then test again in PageSpeed Insights.',
        'keyword_not_in_title' => 'Put the keyword (or very close words) at the start of this page\'s title, written naturally.',
        'keyword_not_in_h1' => 'Put the keyword (or very close words) in the page\'s main heading (H1).',
        'broken_images' => 'Make each picture listed load again. Moved or renamed: point the page (or the layout, when it is on many pages) at its new address. Deleted or never uploaded: put the file back (from a backup or the site\'s git history) or choose another picture. From another website (hotlinked, often from Facebook or Google, whose links expire): save a copy on the site and use that. Not needed any more: take it off the page. Then open the page and check that every picture shows.',
        'broken_files' => 'Make each file listed load again: point the page or the layout at the file\'s right address, put the file back (it may have been deleted, or not uploaded with the last change), or remove the line that loads it when the site no longer uses it. A file from another website that is gone (an old CDN version, a removed font): load a current version, or a copy kept on the site. Then open the page and check that it looks and works right.',
        'not_indexed' => 'Open the page in Search Console\'s URL inspection (the link below) and press Request indexing. Link to it from two or three related pages of the site and keep it in the sitemap, so Google finds it sooner. When Google says "Crawled - currently not indexed", make the page more useful than the pages Google shows for its search (answers, pictures, a clear next step).',
    ];

    /** Which step's success means an issue of that code can be marked "gone" when not found again. */
    const SOURCE = [
        'http_error' => 'crawl', 'noindex' => 'crawl', 'title_missing' => 'crawl', 'title_long' => 'crawl', 'title_short' => 'crawl',
        'title_duplicate' => 'crawl', 'desc_missing' => 'crawl', 'desc_long' => 'crawl', 'desc_short' => 'crawl', 'h1_missing' => 'crawl',
        'h1_multiple' => 'crawl', 'thin_content' => 'crawl', 'images_alt' => 'crawl', 'slow_page' => 'crawl', 'broken_links' => 'crawl',
        'canonical_elsewhere' => 'crawl', 'low_ctr' => 'gsc', 'striking_distance' => 'gsc', 'losing_clicks' => 'gsc',
        'high_leave' => 'ga', 'keyword_leave' => 'ga', 'keyword_not_ranking' => 'keywords', 'keyword_wrong_page' => 'keywords',
        'keyword_dropped' => 'keywords', 'link_opportunities' => 'ubersuggest',
        'schema_invalid' => 'crawl', 'schema_errors' => 'crawl', 'schema_warnings' => 'crawl', 'schema_missing' => 'crawl', 'schema_identity' => 'crawl',
        'og_missing' => 'crawl', 'lang_missing' => 'crawl', 'viewport_missing' => 'crawl', 'canonical_missing' => 'crawl', 'canonical_multiple' => 'crawl',
        'canonical_broken' => 'crawl', 'hreflang_invalid' => 'crawl', 'headings_order' => 'crawl', 'images_size' => 'crawl', 'render_blocking' => 'crawl',
        'mixed_content' => 'crawl', 'html_heavy' => 'crawl', 'internal_nofollow' => 'crawl', 'generic_anchors' => 'crawl', 'no_internal_links' => 'crawl',
        'orphan_pages' => 'crawl', 'desc_duplicate' => 'crawl', 'url_format' => 'crawl', 'sitemap_missing' => 'crawl', 'sitemap_bad_urls' => 'crawl',
        'redirect_chain' => 'crawl', 'keyword_not_in_title' => 'crawl', 'keyword_not_in_h1' => 'crawl',
        'robots_missing' => 'site', 'robots_blocks_all' => 'site', 'robots_blocked_pages' => 'site', 'robots_no_sitemap' => 'site',
        'https_missing' => 'site', 'http_no_redirect' => 'site', 'http_temp_redirect' => 'site', 'host_duplicate' => 'site', 'soft_404' => 'site',
        'favicon_missing' => 'site', 'core_web_vitals' => 'speed', 'not_indexed' => 'index',
        'broken_images' => 'files', 'broken_files' => 'files',
    ];

    const FIXABLE = ['title_missing' => 'title', 'title_long' => 'title', 'title_short' => 'title', 'title_duplicate' => 'title', 'low_ctr' => 'title', 'keyword_not_in_title' => 'title',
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
    private array $sitemap = [];     // what the sitemap gave (Crawler::$sitemap)
    private array $fromSitemap = []; // url => true, the addresses the sitemap lists
    private array $topPages = [];    // the pages Search Console showed most
    private array $probe = [];       // the site-wide checks (SiteProbe)
    private array $speed = [];       // url => PageSpeed numbers
    private array $pageCodes = [];   // url => the problem codes the Pages tab shows
    private array $health = [];      // the deeper checks, each pass / warn / fail / unknown
    private array $filesAll = [];    // url => true: every picture and file of the page was asked for (Checks\PageFiles)
    private array $filesUsed = [];   // file => true: a page read loads it
    private array $filesAsked = [];  // file => true: asked for this time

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
        $this->google = Google::for($this->settings)?->leavingOut(LeaveOut::groups($site));   // robot visits DS AXIS was told to leave out

        try {
            $this->stepCrawl();
            $this->stepFiles();
            $this->savePages();
            $this->stepSite();
            $this->stepSpeed();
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
        $this->topPages = $this->topGscPages();
        $urls = $crawler->urls($this->site, $limit, $this->topPages);
        $this->sitemap = $crawler->sitemap;
        $this->fromSitemap = $crawler->fromSitemap;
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
        $this->ok['crawl'] = count($this->pages) > 0;
        $this->run->step('crawl', 'done', count($this->pages) . ' page(s) read');
    }

    /** Every picture, style file, script, font and share picture of the pages read: does it load? (Checks\PageFiles) */
    private function stepFiles(): void
    {
        if (empty($this->ok['crawl'])) {
            $this->run->step('files', 'skipped', 'No page could be read.');

            return;
        }
        $this->run->step('files', 'running');
        // the ones broken last time are asked for first, so the most a check asks never hides whether they were mended
        $before = [];
        foreach (SeoIssue::active()->where('siteId', $this->site->id)->whereIn('code', ['broken_images', 'broken_files'])->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get(['evidence']) as $i) {
            foreach ((array) ($i->evidence['files'] ?? []) as $f) {
                if (!empty($f['url'])) {
                    $before[] = (string) $f['url'];
                }
            }
        }
        try {
            $r = PageFiles::check($this->site, $this->pages, array_values(array_unique($before)));
        } catch (\Throwable $e) {
            $this->run->step('files', 'failed', $e->getMessage());

            return;
        }
        foreach ($r['pages'] as $u => $x) {
            $this->pages[$u]['facts']['broken'] = $x['broken'];
            $this->pages[$u]['facts']['files'] = $x['files'];
            if ($x['all']) {
                $this->filesAll[$u] = true;
            } else {
                $this->pages[$u]['facts']['filesPartial'] = true;
            }
        }
        $this->filesUsed = $r['used'];
        $this->filesAsked = $r['asked'];
        $this->ok['files'] = true;
        $this->run->step('files', 'done', number_format($r['count']) . ' picture(s) and file(s) asked for' . ($r['broken'] ? ', ' . $r['broken'] . ' do not load' : ', all load')
            . (count($r['asked']) < count($r['used']) ? ' (' . (count($r['used']) - count($r['asked'])) . ' more not asked this time)' : ''));
    }

    /** The pages read, for the Pages tab (their list of files is not kept: only the ones that do not load). */
    private function savePages(): void
    {
        $now = Carbon::now();
        foreach ($this->pages as $u => $p) {
            $facts = $p['facts'] ?? null;
            unset($facts['resources']);
            SeoPage::updateOrCreate(['siteId' => $this->site->id, 'urlHash' => sha1($u)], [
                'runId' => $this->run->id, 'url' => mb_substr($u, 0, 500), 'httpStatus' => $p['httpStatus'],
                'title' => $p['title'], 'metaDescription' => $p['metaDescription'], 'h1' => $p['h1'], 'h1Count' => $p['h1Count'],
                'canonical' => $p['canonical'] ? mb_substr($p['canonical'], 0, 500) : null, 'noindex' => (bool) $p['noindex'],
                'words' => $p['words'], 'imagesNoAlt' => $p['imagesNoAlt'], 'brokenLinks' => $p['brokenLinks'],
                'loadMs' => $p['loadMs'], 'bytes' => $p['bytes'], 'codes' => [], 'facts' => $facts, 'checkedAt' => $now,
            ]);
        }
    }

    /** robots.txt, https, one address, 404s, the icon. */
    private function stepSite(): void
    {
        if (empty($this->ok['crawl'])) {
            $this->run->step('site', 'skipped', 'No page could be read.');

            return;
        }
        $this->run->step('site', 'running');
        $home = rtrim(SeoSite::normalUrl($this->site->url), '/');
        $homeHasIcon = false;
        foreach ($this->pages as $u => $p) {
            if (rtrim(SeoSite::normalUrl($u), '/') === $home && !empty($p['facts']['favicon'])) {
                $homeHasIcon = true;
            }
        }
        try {
            $this->probe = SiteProbe::run($this->site, $homeHasIcon);
            $this->ok['site'] = true;
            $this->run->step('site', 'done', 'robots.txt, https://, one address, missing pages, site icon');
        } catch (\Throwable $e) {
            $this->run->step('site', 'failed', $e->getMessage());
        }
    }

    /** PageSpeed Insights on a phone for the home page, the busiest pages and the next ones read (signed in with the key or the service account in Settings). */
    private function stepSpeed(): void
    {
        $psi = PageSpeed::for($this->settings);
        if (!$psi) {
            $this->run->step('speed', 'skipped', 'Not turned on: SEO Manager > Settings > Speed on phones has the steps.');

            return;
        }
        $home = rtrim(SeoSite::normalUrl($this->site->url), '/');
        $opens = fn ($u) => ($this->pages[$u]['httpStatus'] ?? 0) >= 200 && ($this->pages[$u]['httpStatus'] ?? 0) < 300;
        $read = array_keys($this->pages);
        $urls = array_filter(array_unique(array_merge(
            array_filter($read, fn ($u) => rtrim(SeoSite::normalUrl($u), '/') === $home),
            array_filter($this->topPages, fn ($u) => isset($this->pages[$u])),
            $read,
        )), $opens);
        $urls = array_slice(array_values($urls), 0, max(1, (int) config('seo.speed.pages', 5)));
        if (!$urls) {
            $this->run->step('speed', 'skipped', 'No page could be read.');

            return;
        }
        $this->run->step('speed', 'running');
        $error = null;
        try {
            foreach ($psi->tests($urls) as $u => $m) {
                if ($m instanceof PageSpeedError) {
                    $error = $error && $error->aboutKey() ? $error : $m;   // what is wrong with the key says more than one page's trouble
                    continue;
                }
                $this->speed[$u] = $m;
                $facts = ($this->pages[$u]['facts'] ?? []) + [];
                $facts['speed'] = $m;
                $this->pages[$u]['facts'] = $facts;
                SeoPage::where('siteId', $this->site->id)->where('urlHash', sha1($u))->update(['facts' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
        } catch (\Throwable $e) {
            Log::error('SEO speed test failed', ['site' => $this->site->id, 'error' => $e->getMessage()]);
        }
        $uid = (int) $this->site->usersId;
        if (!$this->speed) {
            $why = $error ? $error->getMessage() : 'no answer';
            if ($error && $error->aboutKey()) {
                PageSpeed::remember($uid, $psi->report($error));
            }
            // only the service account, and the API was never turned on for it: not set up, not a failure
            $this->run->step('speed', $error && $error->kind === 'off' && !$this->settings->psiKey() ? 'skipped' : 'failed', 'PageSpeed Insights: ' . $why . ' (SEO Manager > Settings > Speed on phones)');

            return;
        }
        PageSpeed::remember($uid, $psi->report('It works: the last check tested ' . count($this->speed) . ' page' . (count($this->speed) === 1 ? '' : 's') . ' of ' . $this->site->name . ' on a phone.'));
        Plans::speedIsOn($uid, 'DS AXIS');
        $this->ok['speed'] = true;
        $slow = count(array_filter($this->speed, fn ($m) => $m['verdict'] !== 'good'));
        $this->run->step('speed', 'done', count($this->speed) . ' page(s) tested on a phone, ' . $slow . ' slow');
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
            $this->run->step('ga', 'done', number_format($sessions) . ' visits in 28 days' . ($this->google->leavesOut() ? ', robot visits left out' : ''));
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
            $this->run->step('ubersuggest', 'skipped', 'No Ubersuggest data for this site yet (press Research this site on the Ubersuggest research page).');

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
        $this->deepIssues();
        $this->gscIssues();
        $this->gaIssues();
        $this->keywordIssues();
        $this->ubersuggestIssues();
        $this->indexIssues();
        $this->syncIssues();
        $open = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->count();
        $this->run->step('issues', 'done', count($this->found) . ' found this time, ' . $open . ' open');
    }

    private function crawlIssues(): void
    {
        $titles = [];
        foreach ($this->pages as $u => $p) {
            $s = $p['httpStatus'];
            $broken = $s === null || $s >= 400;
            if (!$broken && $s >= 300) {
                continue;
            }
            if (!$broken && $this->sameAsRead($u, $p)) {
                continue;   // a redirect to a page read under its own address: that one has its problems
            }
            $codes = [];
            foreach (self::pageFindings($this->site, $u, $p) as $f) {
                $this->add($f['code'], $f['category'], $f['severity'], $f['title'], $f['detail'], $u, null, $f['evidence']);
                $codes[] = $f['code'];
            }
            $this->setCodes($u, $codes);
            $t = trim((string) $p['title']);
            if (!$broken && $t !== '') {
                // keyed by the page, so "https://x.ph" and "https://x.ph/" count once (they are one page)
                $titles[mb_strtolower($t)][rtrim($u, '/')] = $u;
            }
        }
        foreach ($titles as $t => $urls) {
            $urls = array_values($urls);
            if (count($urls) < 2) {
                continue;
            }
            foreach ($urls as $u) {
                $this->add('title_duplicate', 'content', 'medium', 'Same title as ' . (count($urls) - 1) . ' other page(s)', 'Pages sharing a title compete for the same search.', $u, null, ['pages' => array_slice($urls, 0, 10)]);
            }
        }
    }

    /**
     * What is wrong with one page as Crawler::page() read it: [code, category, severity, title,
     * detail, evidence] each. The check uses it for every page, and the action plan to look at
     * one page again (Plans\PlanChecks), so both judge a page the same way. What needs other
     * pages too (shared titles, links in) is not here.
     */
    public static function pageFindings(SeoSite $site, string $u, array $p): array
    {
        $out = [];
        $add = function (string $code, string $category, string $severity, string $title, string $detail, array $evidence = []) use (&$out) {
            $out[] = compact('code', 'category', 'severity', 'title', 'detail', 'evidence');
        };
        $s = $p['httpStatus'];
        if ($s === null || $s >= 400) {
            $add('http_error', 'technical', 'critical', $s ? "Page answers $s" : 'Page could not be opened', $p['error'] ?? ('The page answered HTTP ' . $s . ' when it was read.'), ['status' => $s]);

            return $out;
        }
        if ($p['noindex']) {
            $add('noindex', 'technical', 'high', 'Hidden from Google (noindex)', 'The page tells search engines not to show it, but it is in the sitemap or gets searches.');
        }
        $t = trim((string) $p['title']);
        $len = mb_strlen($t);
        if ($t === '') {
            $add('title_missing', 'content', 'high', 'No page title', 'Google has no title to show for this page.');
        } elseif ($len > 60) {
            $add('title_long', 'content', 'low', 'Title too long (' . $len . ' characters)', 'Google cuts titles at about 60 characters: "' . mb_substr($t, 0, 90) . '"', ['length' => $len]);
        } elseif ($len < 25) {
            $add('title_short', 'content', 'low', 'Title too short (' . $len . ' characters)', '"' . $t . '" says little about the page.', ['length' => $len]);
        }
        $d = trim((string) $p['metaDescription']);
        $dl = mb_strlen($d);
        if ($d === '') {
            $add('desc_missing', 'content', 'medium', 'No meta description', 'Google writes its own snippet, often a poor one.');
        } elseif ($dl > 160) {
            $add('desc_long', 'content', 'low', 'Description too long (' . $dl . ' characters)', 'Google cuts it at about 155-160 characters.', ['length' => $dl]);
        } elseif ($dl < 70) {
            $add('desc_short', 'content', 'low', 'Description too short (' . $dl . ' characters)', '"' . $d . '"', ['length' => $dl]);
        }
        if ((int) $p['h1Count'] === 0) {
            $add('h1_missing', 'content', 'medium', 'No H1 heading', 'The page has no main heading.');
        } elseif ((int) $p['h1Count'] > 1) {
            $add('h1_multiple', 'content', 'low', $p['h1Count'] . ' H1 headings', 'A page should have one main heading.', ['count' => $p['h1Count']]);
        }
        if (!$p['noindex'] && (int) $p['words'] < (int) config('seo.crawl.thin_words', 300)) {
            $add('thin_content', 'content', 'medium', 'Thin content (' . (int) $p['words'] . ' words)', 'Pages with little text rarely rank.', ['words' => (int) $p['words']]);
        }
        if ((int) $p['imagesNoAlt'] > 0) {
            $add('images_alt', 'content', 'low', $p['imagesNoAlt'] . ' picture(s) without alt text', 'Search engines and screen readers cannot tell what they show.', ['count' => (int) $p['imagesNoAlt']]);
        }
        if ((int) $p['loadMs'] > (int) config('seo.crawl.slow_ms', 3000)) {
            $add('slow_page', 'technical', 'medium', 'Slow page (' . round($p['loadMs'] / 1000, 1) . ' s)', 'The page took ' . round($p['loadMs'] / 1000, 1) . ' seconds to answer.', ['ms' => (int) $p['loadMs']]);
        }
        if (!empty($p['brokenLinks'])) {
            $add('broken_links', 'links', 'high', count($p['brokenLinks']) . ' broken link(s)', 'Links on this page go to pages that do not work.', ['links' => $p['brokenLinks']]);
        }
        if ($p['canonical'] && SeoSite::hostOf($p['canonical']) === $site->host
            && rtrim((string) parse_url($p['canonical'], PHP_URL_PATH), '/') !== rtrim((string) parse_url($u, PHP_URL_PATH), '/')) {
            $add('canonical_elsewhere', 'technical', 'medium', 'Canonical points to another page', 'Its canonical tag says ' . $p['canonical'] . ' is the real page.', ['canonical' => $p['canonical']]);
        }

        return $out;
    }

    /** The deeper checks (Checks\DeepChecks): structured data, technical, links, the site as a whole, speed, keywords on their pages. */
    private function deepIssues(): void
    {
        if (empty($this->ok['crawl'])) {
            return;
        }
        $kws = SeoKeyword::active()->where('siteId', $this->site->id)->whereNotNull('targetUrl')->get();
        $r = DeepChecks::run($this->site, $this->pages, $this->fromSitemap, $this->sitemap, !empty($this->ok['site']) ? $this->probe : [], $this->speed, $kws);
        $more = [];
        foreach ($r['issues'] as $i) {
            $this->add($i['code'], $i['category'], $i['severity'], $i['title'], $i['detail'], $i['url'], $i['subject'], $i['evidence']);
            // the Pages tab lists each page's problems, the ones counted once for many pages too
            foreach ($i['url'] ? [$i['url']] : array_column($i['evidence']['affected'] ?? [], 'url') as $u) {
                if (isset($this->pages[$u])) {
                    $more[$u][] = $i['code'];
                }
            }
        }
        foreach ($more as $u => $codes) {
            $this->setCodes($u, array_values(array_unique(array_merge($this->pageCodes[$u] ?? [], $codes))));
        }
        $this->health = $r['health'];
    }

    /** A page reached through a redirect whose final address was read too (the same page twice). */
    private function sameAsRead(string $u, array $p): bool
    {
        $final = (string) ($p['facts']['finalUrl'] ?? '');
        if (empty($p['facts']['redirects']) || $final === '') {
            return false;
        }
        $norm = fn (string $x) => rtrim(strtolower((string) preg_replace('#^https?://(www\.)?#i', '', strtok($x, '#'))), '/');
        foreach ($this->pages as $v => $q) {
            if ($v !== $u && empty($q['facts']['redirects']) && $norm($v) === $norm($final)) {
                return true;
            }
        }

        return false;
    }

    private function setCodes(string $u, array $codes): void
    {
        $this->pageCodes[$u] = $codes;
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

    /** Pages Google does not have (IndexWatch asks its URL Inspection): a new one after some days, a busy one at once. */
    private function indexIssues(): void
    {
        if (!IndexWatch::ready()) {
            return;
        }
        IndexWatch::watchTop($this->site, $this->topPages);
        $this->ok['index'] = true;
        foreach (IndexWatch::problems($this->site) as $c) {
            $busy = $c->source === 'top';
            $days = $c->firstAt ? (int) $c->firstAt->diffInDays(Carbon::now()) : null;
            $this->add('not_indexed', 'technical', $busy ? 'critical' : 'high', $busy ? 'Google dropped one of the busiest pages' : 'Not on Google yet' . ($days ? ' (' . $days . ' days after it went up)' : ''),
                ($busy ? 'This page brought searches before, but Google does not show it now' : 'DS AXIS put this page on the website, but Google has not taken it in yet')
                . ($c->coverage ? ': Google says "' . $c->coverage . '".' : '.'),
                $c->url, null, array_filter(['coverage' => $c->coverage, 'lastCrawl' => $c->lastCrawlAt?->timezone('Asia/Manila')->format('Y-m-d'),
                    'upSince' => $c->firstAt?->timezone('Asia/Manila')->format('Y-m-d'), 'inspection' => $c->link]));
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
                if (PlanIntake::ready()) {
                    $fields['plannedAt'] = null;   // new to the action plan, unless one of its batches still has it
                }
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
            if ($src === 'speed' && $issue->url && !isset($this->speed[$issue->url])) {
                continue;   // not tested this time
            }
            if ($src === 'files') {
                $file = (string) ($issue->evidence['files'][0]['url'] ?? $issue->subject);
                if ($issue->url ? !isset($this->filesAll[$issue->url]) : (isset($this->filesUsed[$file]) && !isset($this->filesAsked[$file]))) {
                    continue;   // its page's files (or the file) were not all asked for this time
                }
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
            $this->run->update(['summary' => $this->plainSummary()]);
            $this->run->step('ai', 'skipped', 'No Claude key yet (SEO Manager > Settings): the problems are from the rules only.');

            return;
        }
        $this->run->step('ai', 'running');
        $issues = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get()
            ->sortBy(fn ($i) => [SeoIssue::SEVERITY_ORDER[$i->severity] ?? 9, $i->fixType === 'auto' ? 0 : 1])->take(60)->values();

        $topQueriesByPage = [];
        foreach ($this->gsc['queryPages'] ?? [] as $r) {
            $topQueriesByPage[$r['page']][] = $r['query'] . ' (' . $r['impressions'] . ' seen, pos ' . $r['position'] . ')';
        }
        $ownerNotes = PlanNotes::forIssues($issues);
        $issueRows = $issues->map(function (SeoIssue $i) use ($topQueriesByPage, $ownerNotes) {
            $p = $i->url ? ($this->pages[$i->url] ?? null) : null;

            return array_filter([
                'id' => $i->id, 'code' => $i->code, 'severity' => $i->severity, 'problem' => $i->title, 'detail' => $i->detail, 'url' => $i->url,
                'search' => $i->subject, 'canChangeItself' => $i->fixType === 'auto' ? $i->fixField : null,
                'currentValue' => $i->fixField ? $i->currentValue : null,
                'pageTitle' => $p['title'] ?? null, 'pageH1' => $p['h1'] ?? null, 'pageDescription' => $p['metaDescription'] ?? null,
                'pageSearches' => $i->url ? array_slice($topQueriesByPage[$i->url] ?? [], 0, 5) : null,
                'ownerNote' => $ownerNotes[$i->id] ?? null,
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
            'ubersuggestKeywordIdeas' => SeoUbItem::where('siteId', $this->site->id)->where('kind', 'keyword')->where(fn ($q) => $q->whereNull('query')->orWhere('query', '!=', $this->site->host))
                ->orderByDesc('volume')->limit(20)->get()
                ->map(fn ($k) => [$k->keyword, $k->volume, $k->difficulty])->all(),
            // the last automatic Ubersuggest research's findings (competitors, keyword gaps), in its own words
            'ubersuggestResearch' => \Illuminate\Support\Facades\Schema::hasTable('seo_research')
                ? \App\Modules\SeoManager\Models\SeoResearch::active()->where('siteId', $this->site->id)->where('status', 'done')->orderByDesc('id')->value('summary') : null,
            'issues' => $issueRows,
        ];

        $system = 'You are the SEO analyst for ' . ($b['name'] ?? $this->site->name) . ', a business in the Philippines. You read the data of one website check and write for the owner: '
            . 'plain, simple English, short sentences, no jargon (say "click rate", not "CTR"; "page title", not "title tag"). Never invent numbers or facts: use only what the data shows. '
            . 'summary: 3-6 sentences on how the site is doing on Google and with visitors, the biggest problem and the biggest chance. '
            . 'keywords: for the searches in searchToBehaviour, say whether the people they bring stay, leave or it is mixed, with a short note on why and what to change. '
            . 'issues: for every issue with canChangeItself, write proposedValue - the new page title (50-60 characters, main search phrase first, the brand at the end only if it fits) or meta description (140-155 characters, answers the search, invites the click) - in the language of the page. '
            . 'For other issues worth it, write instructions: the exact change to make by hand (which heading or section to add, with suggested words). Leave a field empty when you have nothing better than the rule.'
            . ($ownerNotes ? ' ' . PlanNotes::RULE : '');

        $schema = [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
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
            'required' => ['summary', 'keywords', 'issues'],
            'additionalProperties' => false,
        ];

        try {
            $out = $ai->json($system, json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $schema, 24000);
        } catch (\Throwable $e) {
            $this->run->update(['summary' => $this->plainSummary()]);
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

        $this->run->update(['summary' => mb_substr(trim((string) ($out['summary'] ?? '')), 0, 4000) ?: $this->plainSummary(), 'aiSource' => $ai->source() . ' · ' . $ai->model()]);
        $this->run->step('ai', 'done', $proposed . ' new titles / descriptions written');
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

    // ------------------------------------------------------------------ done

    private function finish(): void
    {
        $open = SeoIssue::active()->where('siteId', $this->site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get();
        $weight = 0;
        foreach ($open as $i) {
            if ($i->category === SeoIssue::GROWTH) {
                continue;   // ideas to grow, not faults: they do not lower the score
            }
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
            'health' => $this->health,
            'speed' => $this->speed,
            'sitemap' => $this->sitemap ? ['url' => $this->sitemap['url'], 'status' => $this->sitemap['status'], 'ok' => $this->sitemap['ok'], 'count' => $this->sitemap['count']] : null,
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
