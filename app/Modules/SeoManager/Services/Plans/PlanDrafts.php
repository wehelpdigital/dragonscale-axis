<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use App\Modules\SeoManager\Services\GoalAdvisor;
use App\Modules\SeoManager\Services\PageSpeed;
use App\Modules\SeoManager\Support\SeoExport;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Action plan, step one: everything SEO Manager knows about a website in one place (data()),
 * and from it the complete list of things to do, written by rules (drafts()): every open
 * problem (the same problem on many pages is one job, ten pages at a time), the ideas from the
 * Ubersuggest research and from Goals, and what is not connected yet. PlanMaker lets Claude
 * merge, reword and order the list; a draft Claude does not mention stays in as written here,
 * so nothing that has to be done gets lost. Without a Claude key the drafts are the plan.
 */
final class PlanDrafts
{
    /** A job covers at most this many pages; more of the same go in a next job. */
    const PAGES_PER_JOB = 10;

    /** The same problem on several pages (or keywords) is one job. {on} = "/about" or "8 pages". */
    const GROUPS = [
        'http_error' => 'Make {on} open again, or redirect the address',
        'noindex' => 'Let Google show {on} (now hidden)',
        'title_missing' => 'Give {on} a page title',
        'title_long' => 'Shorten the page title of {on}',
        'title_short' => 'Write a fuller page title for {on}',
        'title_duplicate' => 'Give {on} a page title of its own',
        'desc_missing' => 'Write a meta description for {on}',
        'desc_long' => 'Shorten the meta description of {on}',
        'desc_short' => 'Write a fuller meta description for {on}',
        'h1_missing' => 'Add a main heading (H1) to {on}',
        'h1_multiple' => 'Keep one main heading (H1) on {on}',
        'thin_content' => 'Add useful text to {on}',
        'images_alt' => 'Describe the pictures (alt text) on {on}',
        'slow_page' => 'Make {on} open faster',
        'broken_links' => 'Fix the broken links on {on}',
        'broken_images' => 'Make the pictures on {on} load again',
        'broken_files' => 'Make the files of {on} load again',
        'canonical_elsewhere' => 'Check the canonical tag of {on}',
        'canonical_multiple' => 'Keep one canonical tag on {on}',
        'canonical_broken' => 'Correct the canonical tag of {on}',
        'schema_invalid' => 'Repair the structured data of {on}',
        'schema_errors' => 'Complete the structured data of {on}',
        'core_web_vitals' => 'Make {on} faster on phones',
        'low_ctr' => 'Write a title people click for {on}',
        'high_leave' => 'Keep the visitors who land on {on}',
        'keyword_not_in_title' => 'Put the tracked keyword in the page title of {on}',
        'keyword_not_in_h1' => 'Put the tracked keyword in the main heading of {on}',
        'keyword_not_ranking' => 'Get the site on Google for {on}',
        'not_indexed' => 'Get {on} on Google',
    ];

    const SMALL = ['title_missing', 'title_long', 'title_short', 'title_duplicate', 'desc_missing', 'desc_long', 'desc_short', 'h1_missing', 'h1_multiple',
        'noindex', 'canonical_elsewhere', 'canonical_multiple', 'canonical_broken', 'canonical_missing', 'low_ctr', 'keyword_not_in_title', 'keyword_not_in_h1',
        'robots_missing', 'robots_blocks_all', 'robots_blocked_pages', 'robots_no_sitemap', 'favicon_missing', 'lang_missing', 'viewport_missing', 'og_missing',
        'sitemap_missing', 'http_no_redirect', 'http_temp_redirect', 'host_duplicate', 'internal_nofollow', 'ub_quick_win', 'ub_link_target', 'schema_identity'];
    const LARGE = ['thin_content', 'ub_content_idea', 'core_web_vitals', 'https_missing', 'orphan_pages', 'url_format'];

    const AREA = [
        'ub_keyword_gap' => 'keywords', 'ub_content_idea' => 'content', 'ub_link_target' => 'links', 'ub_quick_win' => 'search', 'goal_idea' => 'goals',
        'high_leave' => 'visitors', 'keyword_leave' => 'visitors',
    ];

    const SOURCE_LABEL = [
        'pages' => 'Page checks', 'site' => 'Site-wide checks', 'gsc' => 'Search Console', 'ga' => 'Google Analytics', 'goals' => 'Goals',
        'behaviour' => 'Visitor behaviour', 'keywords' => 'Tracked keywords', 'ubersuggest' => 'Ubersuggest', 'speed' => 'Speed on phones',
    ];

    // ------------------------------------------------------------------ the data

    /** Everything stored about a site (Goals asks Google when its hour-old copy is gone). Nothing here throws. */
    public static function data(SeoSite $site, SeoSetting $settings): array
    {
        $run = SeoRun::where('siteId', $site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
        $stats = (array) ($run ? $run->stats : []);
        $ran = array_flip((array) ($stats['ran'] ?? []));
        $issues = SeoIssue::active()->where('siteId', $site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->orderBy('id')->get();
        $keywords = SeoKeyword::active()->where('siteId', $site->id)->orderByRaw('COALESCE(volume, 0) DESC')->orderByDesc('impressions')->limit(80)->get();
        $research = Schema::hasTable('seo_research')
            ? SeoResearch::active()->where('siteId', $site->id)->where('status', SeoResearch::DONE)->orderByDesc('id')->first() : null;
        $goals = null;
        $goalAi = null;
        try {
            $goals = (new GoalAdvisor($site, $settings))->data();
            $goalAi = GoalAdvisor::cachedAi($site->id);
        } catch (\Throwable $e) {
            // the plan goes on without the Goals numbers; its source line says so
        }

        $day = fn ($d) => $d ? Carbon::parse($d)->timezone('Asia/Manila')->format('j M') : null;
        $src = [];
        $add = function (string $key, bool $ok, string $note) use (&$src) {
            $src[] = ['key' => $key, 'label' => self::SOURCE_LABEL[$key], 'ok' => $ok, 'note' => $note];
        };
        $add('pages', isset($ran['crawl']), $run ? ((int) ($stats['pages'] ?? 0)) . ' pages read on ' . $day($run->finishedAt) : 'the site was not checked yet');
        $add('site', isset($ran['site']), isset($ran['site']) ? 'robots.txt, https, sitemap, missing pages' : 'not checked');
        $gsc = isset($ran['gsc']) ? (array) ($stats['gsc'] ?? []) : null;
        $add('gsc', (bool) $gsc, $gsc ? number_format((int) ($gsc['clicks'] ?? 0)) . ' clicks in 28 days' : 'not connected, or it did not answer');
        $ga = isset($ran['ga']) ? (array) ($stats['ga'] ?? []) : null;
        $add('ga', (bool) $ga, $ga ? number_format((int) ($ga['sessions'] ?? 0)) . ' visits in 28 days' : 'not connected, or it did not answer');
        $hasGoals = $goals && ($goals['ga']['status'] ?? '') === 'ok';
        $add('goals', $hasGoals, $hasGoals ? count($goals['ga']['goals'] ?? []) . ' goals counted in GA4' : 'no GA4 goals to read');
        if (!empty($goals['behaviour']['applies'])) {
            $add('behaviour', !empty($goals['behaviour']['available']), !empty($goals['behaviour']['available']) ? 'clicks, scrolling, trip planner, searches' : 'its reports did not answer');
        }
        $add('keywords', $keywords->isNotEmpty(), $keywords->isNotEmpty() ? $keywords->count() . ' followed, ' . $keywords->whereNotNull('position')->count() . ' on Google' : 'none tracked yet');
        $add('ubersuggest', (bool) $research, $research ? 'researched on ' . $day($research->analyzedAt) : 'no research yet');
        $add('speed', isset($ran['speed']), isset($ran['speed']) ? count((array) ($stats['speed'] ?? [])) . ' pages tested' : 'needs a PageSpeed Insights key');

        return [
            'run' => $run, 'stats' => $stats, 'gsc' => $gsc, 'ga' => $ga, 'relations' => (array) ($stats['relations'] ?? []),
            'issues' => $issues, 'keywords' => $keywords, 'research' => $research, 'goals' => $goals, 'goalAi' => $goalAi,
            'settings' => $settings, 'sources' => $src,
        ];
    }

    // ------------------------------------------------------------------ the list, by rules

    /**
     * Every thing to do for the site, best first: [ref, key, title, area, what, why, url, keyword,
     * impact, effort, issueIds, sources, check {type, value}, taskGroup]. key names a draft that comes
     * from no problem (a Goals idea, a connection to make), so a later plan knows it was given before.
     *
     * @param array $skip what is in a batch already, or the admin skipped: [issues => ids, keys => keys]
     */
    public static function drafts(SeoSite $site, array $d, array $skip = [], bool $accountJobs = true): array
    {
        $skipIds = array_flip($skip['issues'] ?? []);
        $skipKeys = array_flip($skip['keys'] ?? []);
        $issues = $d['issues']->reject(fn (SeoIssue $i) => isset($skipIds[$i->id]) || ($i->code === 'goal_idea' && isset($skipKeys['g:' . $i->fingerprint])));
        $out = self::jobs($issues, self::seenOnGoogle($d));
        foreach (array_merge(self::goalIdeas($site, $d), self::setup($site, $d, $accountJobs)) as $g) {
            if (!isset($skipKeys[$g['key']])) {
                $out[] = $g;
            }
        }

        return self::ranked($out);
    }

    /** The things to do for these problems of one site, best first (problems found between two analyses: PlanIntake). */
    public static function fromIssues(Collection $issues): array
    {
        return self::ranked(self::jobs($issues, []));
    }

    /** Best first, each with the name Claude calls it by. */
    private static function ranked(array $out): array
    {
        usort($out, fn ($a, $b) => $b['weight'] <=> $a['weight']);
        foreach ($out as $n => &$o) {
            $o['ref'] = 'D' . ($n + 1);
        }

        return $out;
    }

    /**
     * The same problem on many pages: one job, ten pages at a time, the pages people see most
     * first ($seen: path => times seen on Google). Every other problem is a job of its own.
     */
    private static function jobs(Collection $issues, array $seen): array
    {
        $out = [];
        foreach ($issues->filter(fn ($i) => self::grouped($i))->groupBy('code') as $code => $rows) {
            $rows = $rows->sortByDesc(fn ($i) => $seen[Analyzer::pathOf((string) $i->url)] ?? (int) ($i->evidence['volume'] ?? 0))->values();
            foreach ($rows->chunk(self::PAGES_PER_JOB) as $chunk) {
                $out[] = self::fromGroup((string) $code, $chunk->values());
            }
        }
        foreach ($issues->reject(fn ($i) => self::grouped($i)) as $i) {
            $out[] = self::fromIssue($i);
        }

        return $out;
    }

    /** Done together with the same problem of other pages. A picture or file on many pages (the layout's) is a job of its own. */
    private static function grouped(SeoIssue $i): bool
    {
        return isset(self::GROUPS[$i->code]) && !(in_array($i->code, ['broken_images', 'broken_files'], true) && !$i->url);
    }

    private static function fromGroup(string $code, Collection $rows): array
    {
        /** @var SeoIssue $first */
        $first = $rows->first();
        $n = $rows->count();
        $byKeyword = $code === 'keyword_not_ranking';
        $names = $rows->map(fn ($i) => $byKeyword ? '"' . $i->subject . '"' : Analyzer::pathOf((string) $i->url))->values();
        $on = $n === 1 ? $names[0] : $n . ($byKeyword ? ' tracked keywords' : ' pages');
        $list = $names->take(self::PAGES_PER_JOB)->implode(', ');
        $title = str_replace('{on}', $on, self::GROUPS[$code]);
        $title = $n > 1 ? str_replace(['a page title of its own', 'a title people click for'], ['a page title of their own', 'titles people click for'], $title) : $title;
        $worst = $rows->sortBy(fn ($i) => SeoIssue::SEVERITY_ORDER[$i->severity] ?? 9)->first();
        $how = trim((string) ($n === 1 ? $first->instructions : '')) ?: (Analyzer::HOW[$code] ?? (string) $first->instructions);

        return self::draft([
            'title' => $title,
            'area' => self::area($first),
            'what' => $how . ($n > 1 ? "\n" . ($byKeyword ? 'Keywords: ' : 'Pages: ') . $list : ''),
            'why' => $n === 1 ? trim($first->title . '. ' . $first->detail) : $n . ($byKeyword ? ' keywords' : ' pages') . ' have this problem. ' . trim((string) $first->detail),
            'url' => $n === 1 ? $first->url : null,
            'keyword' => $n === 1 ? self::keywordOf($first) : null,
            'impact' => self::impact((string) $worst->severity),
            'effort' => $rows->every(fn ($i) => $i->fixType === 'auto') ? 'small' : self::effort($code),
            'issueIds' => $rows->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'sources' => self::sourcesOf($code),
            'check' => $byKeyword && $n === 1 && !$first->url ? ['type' => 'new_page', 'value' => $first->subject] : ['type' => 'problem', 'value' => null],
            'codes' => [$code],
        ], SeoIssue::SEVERITY_WEIGHT[$worst->severity] ?? 1, $n);
    }

    private static function fromIssue(SeoIssue $i): array
    {
        $ev = (array) ($i->evidence ?: []);
        $impact = in_array($ev['impact'] ?? null, ['high', 'medium', 'low'], true) ? $ev['impact'] : self::impact((string) $i->severity);
        $check = match (true) {
            $i->code === 'ub_link_target' => ['type' => 'link_from', 'value' => $ev['domain'] ?? $i->subject],
            in_array($i->code, ['ub_keyword_gap', 'ub_content_idea'], true) && !$i->url => ['type' => 'new_page', 'value' => $ev['keyword'] ?? $i->subject],
            $i->code === 'goal_idea' => self::goalCheck($i->title, $i->url),
            default => ['type' => 'problem', 'value' => null],
        };
        $pages = array_filter(array_map(fn ($a) => Analyzer::pathOf((string) ($a['url'] ?? '')), (array) ($ev['affected'] ?? [])));
        // the research's and the goals' own outline says what to do; the rule text is the general advice after it
        $growth = $i->category === SeoIssue::GROWTH;
        $what = $growth && $i->code !== 'goal_idea'
            ? trim((string) $i->detail) . (trim((string) $i->instructions) !== '' ? "\n" . trim((string) $i->instructions) : '')
            : (trim((string) $i->instructions) ?: (Analyzer::HOW[$i->code] ?? (string) $i->detail));

        return self::draft([
            'title' => $i->title,
            'area' => self::area($i),
            'what' => $what . ($pages ? "\nPages: " . implode(', ', array_slice($pages, 0, self::PAGES_PER_JOB)) . (count($pages) > self::PAGES_PER_JOB ? '…' : '') : ''),
            'why' => $growth && $i->code !== 'goal_idea' ? (self::numbers($i) ?: 'Recommended by the last Ubersuggest research.') : (trim((string) $i->detail) ?: self::numbers($i)),
            'url' => $i->url,
            'keyword' => self::keywordOf($i),
            'impact' => $impact,
            'effort' => $i->fixType === 'auto' ? 'small' : self::effort((string) $i->code),
            'issueIds' => [(int) $i->id],
            'sources' => self::sourcesOf((string) $i->code),
            'check' => $check,
            'codes' => [(string) $i->code],
        ], $growth ? 4 : (SeoIssue::SEVERITY_WEIGHT[$i->severity] ?? 1), max(1, count($pages)));
    }

    /** What the Goals page recommends and was not added from there: Claude's list when there is one, else the rules'. */
    private static function goalIdeas(SeoSite $site, array $d): array
    {
        $items = (array) ($d['goalAi']['items'] ?? []) ?: (array) ($d['goals']['rules'] ?? []);
        $have = $d['issues']->where('code', 'goal_idea')->pluck('fingerprint')->flip();
        $out = [];
        foreach ($items as $g) {
            $title = trim((string) ($g['title'] ?? ''));
            $url = self::absolute($site, (string) ($g['page'] ?? ''));
            if ($title === '' || isset($have[GoalAdvisor::fingerprint($url, $title)])) {
                continue;
            }
            $out[] = self::draft([
                'key' => 'g:' . GoalAdvisor::fingerprint($url, $title),
                'title' => $title, 'area' => 'goals', 'what' => (string) ($g['change'] ?? ''), 'why' => (string) ($g['why'] ?? ''), 'url' => $url, 'keyword' => null,
                'impact' => $g['impact'] ?? 'medium', 'effort' => $g['effort'] ?? 'medium', 'issueIds' => [],
                'sources' => array_values(array_filter(['goals', !empty($d['goals']['behaviour']['available']) ? 'behaviour' : null])),
                'check' => self::goalCheck($title, $url),
            ], 6);
        }

        return $out;
    }

    /** What is not connected yet, so the next analysis knows more. The account's own jobs go with the company's first site only. */
    private static function setup(SeoSite $site, array $d, bool $accountJobs): array
    {
        $out = [];
        $add = function (string $title, string $area, string $what, string $why, string $impact, string $check, array $src) use (&$out) {
            $out[] = self::draft(['key' => 's:' . $check, 'title' => $title, 'area' => $area, 'what' => $what, 'why' => $why, 'url' => null, 'keyword' => null, 'impact' => $impact, 'effort' => 'small',
                'issueIds' => [], 'sources' => $src, 'check' => ['type' => $check, 'value' => null]], $impact === 'high' ? 14 : 3);
        };
        if (!$d['gsc'] && $site->gscStatus !== 'ok') {
            $add('Connect Search Console for ' . $site->name, 'search', 'In Search Console add the service account\'s email (SEO Manager > Settings) as a user of the property for this site, then press Check now on its page.',
                'Without it nobody can see which searches bring people, where the site stands on Google, or whether these changes help.' . ($site->gscError ? ' The last answer: ' . $site->gscError : ''), 'high', 'gsc_connected', ['gsc']);
        }
        if ($d['keywords']->isEmpty()) {
            $add('Track the main searches for ' . $site->name, 'keywords', 'On SEO Manager > Keywords add the 10-20 searches this site should be found for (or tick them on the Ubersuggest page).',
                'No keyword is tracked yet, so there is no position to follow.', 'medium', 'has_keywords', ['keywords']);
        }
        // SEO Manager > Visitor behavior: TouristGuide.ph records itself, every other site through one line in its layout
        if (Schema::hasColumn('seo_sites', 'bhKey') && !SiteBehavior::isTouristGuide($site) && !SiteBehavior::seenAt($site) && ($line = SiteBehavior::snippet($site)) && str_contains($line, 'data-k="dsbh')) {
            $add('Put DS AXIS\'s visitor recording on ' . $site->name, 'visitors',
                'Add this one line to the <head> of every page (in the site\'s main layout, just before </head>), exactly as it is, and deploy: ' . $line
                . ' It records visits, clicks and how far people scroll, without cookies. SEO Manager > Visitor behavior shows them, and the next analyses read them. Once a visit is recorded, this is marked done by itself.',
                'Without it nobody sees where visitors click, how far they read or where they give up, so the advice on sign-ups and sales is a guess.', 'medium', 'bh_recording', ['behaviour']);
        }
        if ($accountJobs) {
            $s = $d['settings'];
            if (!$s->ub()) {
                $add('Connect Ubersuggest', 'keywords', 'SEO Manager > Settings > Connect Ubersuggest, and sign in once.', 'Competitors, missing keywords and link-building ideas come from it; this analysis had none of that new.', 'medium', 'ub_connected', ['ubersuggest']);
            }
            if (!PageSpeed::works($s)) {
                $add('Turn on the phone speed check', 'technical', 'SEO Manager > Settings > Speed on phones has the steps: turn on Google\'s PageSpeed Insights API (free) in the project of your Google service account, then press Test. No key is needed. Once it works, this is marked done by itself and every check tests the speed.',
                    'Google ranks by how fast pages are on phones, and nothing measures that yet.', 'low', 'psi_key', ['speed']);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ helpers

    private static function draft(array $d, float $base, int $n = 1): array
    {
        $d['key'] ??= null;
        $d['title'] = mb_substr(trim((string) $d['title']), 0, 250);
        $d['impact'] = isset(SeoPlanItem::IMPACT[$d['impact']]) ? $d['impact'] : 'medium';
        $d['effort'] = isset(SeoPlanItem::EFFORT[$d['effort']]) ? $d['effort'] : 'medium';
        $d['taskGroup'] = TaskGroups::of($d['codes'] ?? [], $d['area'], $d['check']['type']);
        // high impact first, then the quicker job, then how serious and how many pages
        $d['weight'] = (2 - SeoPlanItem::IMPACT[$d['impact']]) * 100 + (2 - SeoPlanItem::EFFORT[$d['effort']]) * 20 + min(15, $base) + min(4, $n / 3);

        return $d;
    }

    private static function impact(string $severity): string
    {
        return ['critical' => 'high', 'high' => 'high', 'medium' => 'medium', 'low' => 'low'][$severity] ?? 'medium';
    }

    private static function effort(string $code): string
    {
        return in_array($code, self::SMALL, true) ? 'small' : (in_array($code, self::LARGE, true) ? 'large' : 'medium');
    }

    private static function area(SeoIssue $i): string
    {
        $a = self::AREA[$i->code] ?? $i->category;

        return in_array($a, SeoPlanItem::AREAS, true) ? $a : 'technical';
    }

    private static function sourcesOf(string $code): array
    {
        if (str_starts_with($code, 'ub_') || $code === 'link_opportunities') {
            return ['ubersuggest'];
        }
        if ($code === 'goal_idea') {
            return ['goals'];
        }
        if (str_starts_with($code, 'keyword_not_in_')) {
            return ['pages', 'keywords'];
        }
        if ($code === 'keyword_leave') {
            return ['gsc', 'ga'];
        }

        return [['crawl' => 'pages', 'site' => 'site', 'speed' => 'speed', 'gsc' => 'gsc', 'index' => 'gsc', 'ga' => 'ga', 'keywords' => 'keywords', 'ubersuggest' => 'ubersuggest'][Analyzer::SOURCE[$code] ?? 'crawl'] ?? 'pages'];
    }

    private static function keywordOf(SeoIssue $i): ?string
    {
        $ev = (array) ($i->evidence ?: []);
        $k = in_array($i->code, SeoExport::SEARCH_CODES, true) ? $i->subject : ($ev['keyword'] ?? null);

        return $k ? mb_strtolower(mb_substr(trim((string) $k), 0, 190)) : null;
    }

    /** An idea's own numbers in words ("720 searches a month, difficulty 31."). */
    private static function numbers(SeoIssue $i): string
    {
        $ev = (array) ($i->evidence ?: []);
        $p = array_filter([
            isset($ev['volume']) ? number_format((int) $ev['volume']) . ' searches a month' : null,
            isset($ev['difficulty']) ? 'difficulty ' . (int) $ev['difficulty'] . ' of 100' : null,
            isset($ev['authority']) ? 'the site\'s authority is ' . (int) $ev['authority'] . ' of 100' : null,
        ]);

        return $p ? ucfirst(implode(', ', $p)) . ' (Ubersuggest).' : '';
    }

    /** How to see that a Goals idea was done: GA4's own settings, else the page it is about. */
    public static function goalCheck(string $title, ?string $url): array
    {
        if (preg_match('/key event|as a goal/i', $title)) {
            return ['type' => 'key_event', 'value' => null];
        }
        if (preg_match('/google analytics connection|connect google analytics|GA4 is on every page/i', $title)) {
            return ['type' => 'ga_connected', 'value' => null];
        }

        return $url ? ['type' => 'page_changed', 'value' => null] : ['type' => 'none', 'value' => null];
    }

    /** path => times seen on Google in 28 days (the last check). */
    private static function seenOnGoogle(array $d): array
    {
        $out = [];
        foreach ((array) ($d['gsc']['topPages'] ?? []) as $p) {
            $k = Analyzer::pathOf((string) ($p['page'] ?? ''));
            $out[$k] = ($out[$k] ?? 0) + (int) ($p['impressions'] ?? 0);
        }

        return $out;
    }

    /** "/rates" or a full address of the site -> the full address; anything else -> null. */
    public static function absolute(SeoSite $site, ?string $page): ?string
    {
        $page = trim((string) $page);
        if ($page === '' || mb_strlen($page) > 500) {
            return null;
        }
        if (preg_match('#^https?://#i', $page)) {
            return $site->owns($page) ? $page : null;
        }

        return $page[0] === '/' ? rtrim((string) $site->url, '/') . $page : null;
    }

    /** The pages and the keyword as they are now, to compare with later. */
    public static function before(SeoSite $site, array $urls, ?string $keyword): array
    {
        $out = ['pages' => [], 'keyword' => null];
        $urls = array_slice(array_values(array_unique(array_filter($urls))), 0, 12);
        if ($urls) {
            $rows = SeoPage::where('siteId', $site->id)->whereIn('urlHash', array_map('sha1', $urls))->get()->keyBy('urlHash');
            foreach ($urls as $u) {
                if ($p = $rows[sha1($u)] ?? null) {
                    $out['pages'][$u] = PlanChecks::facts(['facts' => (array) ($p->facts ?: [])] + $p->only(['httpStatus', 'title', 'metaDescription', 'h1', 'words', 'imagesNoAlt']))
                        + ['at' => $p->checkedAt ? Carbon::parse($p->checkedAt)->timezone('Asia/Manila')->format('Y-m-d H:i') : null];
                }
            }
        }
        if ($keyword) {
            $k = SeoKeyword::active()->where('siteId', $site->id)->where('keyword', SeoKeyword::clean($keyword))->first();
            $out['keyword'] = $k ? ['position' => $k->position, 'clicks' => $k->clicks, 'impressions' => $k->impressions, 'volume' => $k->volume] : null;
        }

        return $out;
    }
}
