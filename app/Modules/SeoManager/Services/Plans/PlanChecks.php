<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use App\Modules\SeoManager\Services\Checks\DeepChecks;
use App\Modules\SeoManager\Services\Checks\PageFiles;
use App\Modules\SeoManager\Services\Checks\SiteProbe;
use App\Modules\SeoManager\Services\Crawler;
use App\Modules\SeoManager\Services\GoalAdvisor;
use App\Modules\SeoManager\Services\IndexWatch;
use App\Modules\SeoManager\Services\PageSpeed;
use App\Modules\SeoManager\Support\SeoBadge;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Was it really done? Every thing marked done in the action plan is looked at on the live website:
 * right away, the next day, a few days later, then every week (and every day while the change is not
 * there), up to half a year. A problem is judged by the same rules that found it
 * (Analyzer::pageFindings, DeepChecks, SiteProbe, PageSpeed); a new page has to open, be allowed on
 * Google and name its keyword; a link has to be on the page given; changes nothing on a page can
 * prove say so instead of guessing.
 *
 * What a look can say: ok (the change is there), changed (the page is different now, whether it is
 * exactly this only a person can tell), missing (not there), back (it was there, and the problem
 * came back), waiting (only a later full check or Google can tell), unseen (nothing to look at).
 * A page that does not answer changes nothing: it is looked at again the next day.
 */
final class PlanChecks
{
    const PER_PASS = 20;
    const PASS_SECONDS = 60;
    const STOP_DAYS = 180;        // after this long it is no longer looked at
    const PAGES = 25;             // pages read for one item, at most
    const HISTORY = 30;

    /** Problems of one page, judged by Analyzer::pageFindings. Same family: a title that is now too short is not "fixed". */
    const PAGE = [
        'title_missing' => 'title', 'title_long' => 'title', 'title_short' => 'title',
        'desc_missing' => 'desc', 'desc_long' => 'desc', 'desc_short' => 'desc',
        'h1_missing' => 'h1', 'h1_multiple' => 'h1',
        'http_error' => null, 'noindex' => null, 'thin_content' => null, 'images_alt' => null, 'slow_page' => null, 'broken_links' => null, 'canonical_elsewhere' => null,
    ];

    /** Judged by DeepChecks on the pages concerned. */
    const DEEP = ['schema_invalid', 'schema_errors', 'schema_warnings', 'schema_missing', 'schema_identity', 'og_missing', 'lang_missing', 'viewport_missing', 'canonical_missing',
        'canonical_multiple', 'canonical_broken', 'hreflang_invalid', 'headings_order', 'images_size', 'render_blocking', 'mixed_content', 'html_heavy', 'internal_nofollow',
        'generic_anchors', 'no_internal_links', 'desc_duplicate'];

    /** Judged by SiteProbe; the health line that says when it could not tell. */
    const SITE = ['robots_missing' => 'robots', 'robots_blocks_all' => 'robots', 'robots_blocked_pages' => 'robots', 'robots_no_sitemap' => 'robots',
        'http_no_redirect' => 'https', 'http_temp_redirect' => 'https', 'host_duplicate' => 'host', 'soft_404' => 'notfound', 'favicon_missing' => 'favicon'];

    private ?Crawler $crawler = null;
    private array $pages = [];
    private array $sites = [];
    private array $probes = [];
    private array $maps = [];

    // ------------------------------------------------------------------ the worker

    /** Look at what is due (seo:work, every minute). Returns how many were looked at. */
    public static function work(int $max = self::PER_PASS, int $seconds = self::PASS_SECONDS): int
    {
        $due = SeoPlanItem::active()->where('status', SeoPlanItem::DONE)->whereNotNull('nextCheckAt')->where('nextCheckAt', '<=', Carbon::now())
            ->orderBy('nextCheckAt')->orderBy('id')->limit($max)->pluck('id')->all();

        return self::look($due, $seconds);
    }

    /** Look at these items now. */
    public static function look(array $ids, int $seconds = self::PASS_SECONDS): int
    {
        if (!$ids) {
            return 0;
        }
        $start = microtime(true);
        $me = new self();
        $n = 0;
        // the same site's pages are read once
        foreach (SeoPlanItem::active()->whereIn('id', $ids)->where('status', SeoPlanItem::DONE)->orderBy('siteId')->orderBy('nextCheckAt')->get() as $item) {
            if ($n && microtime(true) - $start > $seconds) {
                break;
            }
            $lock = Cache::lock('seo-plan-item-' . $item->id, 300);
            if (!$lock->get()) {
                continue;
            }
            try {
                $me->one($item);
                $n++;
            } finally {
                $lock->release();
            }
        }

        return $n;
    }

    private function one(SeoPlanItem $item): void
    {
        $site = $this->sites[$item->siteId] ??= (SeoSite::active()->find($item->siteId) ?: false);
        if (!$site) {
            $item->update(['nextCheckAt' => null]);   // the website is no longer in SEO Manager

            return;
        }
        try {
            $r = $this->judge($item, $site);
        } catch (\Throwable $e) {
            Log::warning('SEO action plan check failed', ['item' => $item->id, 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            $r = self::is('error', 'It could not be checked: ' . $e->getMessage());
        }
        $item->refresh();
        if ($item->status === SeoPlanItem::DONE) {
            self::save($item, $r);
        }
    }

    /** Keep what was seen and when to look again. */
    private static function save(SeoPlanItem $item, array $r): void
    {
        $now = Carbon::now();
        $old = $item->checkState;
        $state = $r['state'];
        if ($state === 'error') {
            $item->update(['checkNote' => mb_substr($r['note'] . ($old && $old !== SeoPlanItem::WAITING ? ' What was seen before still stands.' : ''), 0, 600), 'checks' => $item->checks + 1,
                'checkedAt' => $now, 'nextCheckAt' => $now->copy()->addDay()]);

            return;
        }
        if ($state === SeoPlanItem::MISSING && $item->confirmedAt) {
            $state = SeoPlanItem::BACK;
        }
        $item->fill([
            'checkState' => $state, 'checkNote' => mb_substr($r['note'], 0, 600), 'checkDetails' => array_slice($r['details'] ?? [], 0, 40),
            'checks' => $item->checks + 1, 'checkedAt' => $now,
        ]);
        if (!$item->confirmedAt && in_array($state, [SeoPlanItem::OK, SeoPlanItem::CHANGED], true)) {
            $item->confirmedAt = $now;
        }
        if ($state !== $old) {
            $h = $item->history ?: [];
            $h[] = ['at' => $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i'), 'state' => $state, 'note' => mb_substr($r['note'], 0, 250)];
            $item->history = array_slice($h, -self::HISTORY);
        }
        $item->nextCheckAt = self::next($item, $state);
        $item->save();

        // the check that found the problem may have opened it again before the change was live
        if ($state === SeoPlanItem::OK && $item->issueIds) {
            if (SeoIssue::whereIn('id', $item->issueIds)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->update(['status' => SeoIssue::DONE, 'doneAt' => $item->doneAt ?: $now, 'updated_at' => $now])) {
                SeoBadge::forget((int) $item->usersId);
            }
        }
    }

    private static function next(SeoPlanItem $item, string $state): ?Carbon
    {
        $now = Carbon::now();
        $age = $item->doneAt ? (int) $item->doneAt->diffInDays($now, true) : 0;
        if ($state === SeoPlanItem::UNSEEN || $age > self::STOP_DAYS) {
            return null;
        }
        if ($state === SeoPlanItem::OK || $state === SeoPlanItem::CHANGED) {
            $since = $item->confirmedAt ? (float) $item->confirmedAt->diffInDays($now, true) : 0;
            $days = $since < 0.9 ? 1 : ($since < 3.9 ? 3 : ($since < 60 ? 7 : 30));

            return $now->copy()->addDays($days);
        }

        return $now->copy()->addDays($age < 30 ? 1 : 7);   // not there, came back, or waiting
    }

    // ------------------------------------------------------------------ one item

    /** Is the page on Google now? IndexWatch asks Google's URL Inspection every few days. */
    private static function onGoogle(SeoIssue $i): array
    {
        $c = $i->url ? IndexWatch::of((int) $i->siteId, $i->url) : null;
        if (!$c) {
            return self::is(SeoPlanItem::UNSEEN, 'DS AXIS does not ask Google about this page, so it counts as you say.');
        }
        if ($c->state === \App\Modules\SeoManager\Models\SeoIndexCheck::INDEXED) {
            return self::is(SeoPlanItem::OK, 'Google has it now' . ($c->indexedAt ? ' (seen on ' . $c->indexedAt->timezone('Asia/Manila')->format('Y-m-d') . ')' : '') . '.');
        }

        return self::is(SeoPlanItem::WAITING, 'Google does not have it yet' . ($c->coverage ? ' ("' . $c->coverage . '")' : '') . '. DS AXIS asks Google again every few days.');
    }

    private static function is(string $state, string $note, array $details = []): array
    {
        return ['state' => $state, 'note' => $note, 'details' => $details];
    }

    public function judge(SeoPlanItem $item, SeoSite $site): array
    {
        $type = $item->checkRule['type'] ?? 'none';
        $value = trim((string) ($item->checkRule['value'] ?? ''));
        switch ($type) {
            case 'problem':
                return $this->problems($item, $site);
            case 'title_has':
            case 'h1_has':
            case 'text_has':
                return $this->has($item, $site, $type, $value);
            case 'answers':
                return $this->answers($item);
            case 'page_changed':
                return $item->url ? $this->changed($item, $item->url) : self::is(SeoPlanItem::UNSEEN, 'There is no page to look at for this one; it counts as you say.');
            case 'new_page':
                return $this->newPage($item, $site, $item->resultUrl ?: $item->url, $value ?: (string) $item->keyword);
            case 'link_from':
                return $this->linkFrom($item, $site, $value);
            case 'key_event':
                return $this->keyEvents($site);
            case 'ga_connected':
                return $site->ga4PropertyId && $site->gaStatus === 'ok' ? self::is(SeoPlanItem::OK, 'Google Analytics answers for this site.')
                    : self::is(SeoPlanItem::MISSING, $site->ga4PropertyId ? 'Google Analytics does not answer yet' . ($site->gaError ? ': ' . $site->gaError : '. The next check asks again.') : 'The site has no GA4 property id yet (Sites > Edit).');
            case 'gsc_connected':
                return $site->gscStatus === 'ok' ? self::is(SeoPlanItem::OK, 'Search Console answers for this site.')
                    : self::is(SeoPlanItem::MISSING, 'Search Console does not answer for this site yet' . ($site->gscError ? ': ' . $site->gscError : '. Press Check now on its page after you add the service account.'));
            case 'ub_connected':
                return SeoSetting::for((int) $item->usersId)->ub() ? self::is(SeoPlanItem::OK, 'Ubersuggest is connected.') : self::is(SeoPlanItem::MISSING, 'Ubersuggest is not connected yet (Settings).');
            case 'psi_key':
                return PageSpeed::works(SeoSetting::for((int) $item->usersId)) ? self::is(SeoPlanItem::OK, 'Google tests the speed on phones.') : self::is(SeoPlanItem::MISSING, 'Google does not let us test the speed yet: Settings > Speed on phones says why.');
            case 'bh_recording':
                return SiteBehavior::recording($site) ? self::is(SeoPlanItem::OK, 'DS AXIS records the visits of this site (SEO Manager > Visitor behavior).')
                    : self::is(SeoPlanItem::MISSING, 'No visit was recorded in the last 7 days: the line is not on the pages yet, or the site had no visitors.');
            case 'has_keywords':
                $n = SeoKeyword::active()->where('siteId', $site->id)->count();

                return $n ? self::is(SeoPlanItem::OK, $n . ' keyword' . ($n === 1 ? ' is' : 's are') . ' tracked now.') : self::is(SeoPlanItem::MISSING, 'No keyword is tracked for this site yet.');
        }

        return self::is(SeoPlanItem::UNSEEN, 'Nothing on the website shows this one, so it counts as you say.');
    }

    // ------------------------------------------------------------------ the problems it covers

    private function problems(SeoPlanItem $item, SeoSite $site): array
    {
        $issues = SeoIssue::whereIn('id', $item->issueIds ?: [0])->where('siteId', $site->id)->get();
        if ($issues->isEmpty()) {
            return $item->url ? $this->changed($item, $item->url) : self::is(SeoPlanItem::UNSEEN, 'The problem it was about is not kept any more.');
        }
        $rows = [];
        foreach ($issues as $i) {
            $r = $this->problem($item, $site, $i);
            $rows[] = ['issueId' => (int) $i->id, 'title' => $i->title, 'url' => $i->url, 'state' => $r['state'], 'note' => mb_substr($r['note'], 0, 300)];
        }
        if (count($rows) === 1) {
            return self::is($rows[0]['state'], $rows[0]['note'], $rows);
        }
        $n = array_count_values(array_column($rows, 'state'));
        $of = count($rows);
        $fixed = ($n[SeoPlanItem::OK] ?? 0) + ($n[SeoPlanItem::CHANGED] ?? 0);
        $first = fn (string $state) => collect($rows)->firstWhere('state', $state);
        $more = fn (int $k) => $k > 1 ? ' (and ' . ($k - 1) . ' more)' : '';
        $where = fn (array $r) => $r['url'] ? Analyzer::pathOf($r['url']) : $r['title'];
        if (!empty($n[SeoPlanItem::MISSING])) {
            $r = $first(SeoPlanItem::MISSING);

            return self::is(SeoPlanItem::MISSING, $fixed . ' of ' . $of . ' are fixed. Still there: ' . $where($r) . ': ' . $r['note'] . $more($n[SeoPlanItem::MISSING]), $rows);
        }
        if (!empty($n['error'])) {
            return self::is('error', 'Some pages did not answer: ' . $first('error')['note'], $rows);
        }
        if (!empty($n[SeoPlanItem::WAITING])) {
            return self::is(SeoPlanItem::WAITING, ($fixed ? $fixed . ' of ' . $of . ' are done. ' : '') . $first(SeoPlanItem::WAITING)['note'], $rows);
        }
        if (!empty($n[SeoPlanItem::CHANGED])) {
            return self::is(SeoPlanItem::CHANGED, 'The pages changed. ' . $where($first(SeoPlanItem::CHANGED)) . ': ' . $first(SeoPlanItem::CHANGED)['note'] . $more($n[SeoPlanItem::CHANGED]), $rows);
        }
        if (!empty($n[SeoPlanItem::OK])) {
            return self::is(SeoPlanItem::OK, 'All ' . $of . ' are fixed.', $rows);
        }

        return self::is(SeoPlanItem::UNSEEN, 'Nothing on the website shows these, so they count as you say.', $rows);
    }

    private function problem(SeoPlanItem $item, SeoSite $site, SeoIssue $i): array
    {
        $code = (string) $i->code;
        if (!$i->url && (array_key_exists($code, self::PAGE) || in_array($code, ['title_duplicate', 'keyword_not_in_title', 'keyword_not_in_h1'], true))) {
            return self::is(SeoPlanItem::UNSEEN, 'There is no page to look at.');
        }
        if (array_key_exists($code, self::PAGE)) {
            return $this->pageProblem($item, $site, $i);
        }
        if (in_array($code, self::DEEP, true)) {
            return $this->deep($site, $i);
        }
        if (isset(self::SITE[$code])) {
            return $this->wholeSite($site, $i);
        }

        return match ($code) {
            'title_duplicate' => $this->sharedTitle($i),
            'url_format' => $this->addresses($i),
            'sitemap_missing', 'sitemap_bad_urls', 'redirect_chain' => $this->sitemap($site, $i),
            'https_missing' => $this->https($site),
            'core_web_vitals' => $this->speed($item, $i),
            'orphan_pages' => $this->laterCheck($item, $i, 'orphan_pages') ?? self::is(SeoPlanItem::WAITING, 'The next full check of the site counts the links between its pages again.'),
            'keyword_not_in_title', 'keyword_not_in_h1' => $this->keywordOnPage($i),
            'low_ctr', 'losing_clicks', 'high_leave', 'keyword_leave', 'striking_distance', 'keyword_wrong_page', 'keyword_dropped', 'keyword_not_ranking' => $this->search($item, $site, $i),
            'ub_keyword_gap', 'ub_content_idea' => $this->newPage($item, $site, $item->resultUrl ?: $i->url, (string) ($i->evidence['keyword'] ?? $i->subject), (bool) $i->url),
            'ub_link_target' => $this->linkFrom($item, $site, (string) ($i->evidence['domain'] ?? $i->subject)),
            'link_opportunities' => $this->anyLink($site, (array) ($i->evidence['domains'] ?? [])),
            'not_indexed' => self::onGoogle($i),
            'broken_images', 'broken_files' => $this->files($i),
            default => $i->url ? $this->changed($item, $i->url) : self::is(SeoPlanItem::UNSEEN, 'Nothing on the website shows this one, so it counts as you say.'),
        };
    }

    /** A page that cannot be judged now: null when it can. $moved = "it sends people elsewhere" settles the problem. */
    private function notReadable(array $p, string $url): ?array
    {
        $s = $p['httpStatus'];
        if ($s === null || $s >= 500 || in_array($s, [401, 403, 429], true)) {
            return self::is('error', Analyzer::pathOf($url) . ($s === null ? ' did not open' : ' answered ' . $s) . '. It is looked at again tomorrow.');
        }
        if ($s >= 400) {
            return self::is(SeoPlanItem::MISSING, 'The page answers ' . $s . ' now. If it was removed on purpose, send its address to the page that replaces it.');
        }
        if (self::moved($p, $url)) {
            return self::is(SeoPlanItem::OK, 'The address now sends people to ' . Analyzer::pathOf((string) $p['facts']['finalUrl']) . '.');
        }

        return null;
    }

    private static function moved(array $p, string $url): bool
    {
        $final = (string) ($p['facts']['finalUrl'] ?? '');

        return !empty($p['facts']['redirects']) && $final !== '' && rtrim(Analyzer::pathOf($final), '/') !== rtrim(Analyzer::pathOf($url), '/');
    }

    private function pageProblem(SeoPlanItem $item, SeoSite $site, SeoIssue $i): array
    {
        $p = $this->page($i->url);
        $code = $i->code;
        if ($code === 'http_error') {
            $s = $p['httpStatus'];

            return $s === null || $s >= 400 ? self::is(SeoPlanItem::MISSING, $s ? 'It still answers ' . $s . '.' : 'It still does not open.')
                : self::is(SeoPlanItem::OK, self::moved($p, $i->url) ? 'It now sends people to ' . Analyzer::pathOf((string) $p['facts']['finalUrl']) . '.' : 'The page opens now.');
        }
        if ($no = $this->notReadable($p, $i->url)) {
            return $no;
        }
        if ($code === 'broken_links') {
            $had = array_filter(array_column((array) ($i->evidence['links'] ?? []), 'url'));
            $still = array_values(array_intersect($had, $p['internalLinks']));
            $broken = (new Crawler())->brokenLinks($had ? $still : $p['internalLinks']);

            return $broken ? self::is(SeoPlanItem::MISSING, count($broken) . ' broken link' . (count($broken) === 1 ? '' : 's') . ' still: ' . implode(', ', array_map(fn ($b) => Analyzer::pathOf($b['url']), array_slice($broken, 0, 3))) . '.')
                : self::is(SeoPlanItem::OK, 'The broken links are gone.');
        }
        $family = self::PAGE[$code];
        foreach (Analyzer::pageFindings($site, $i->url, $p) as $f) {
            if ($f['code'] === $code || ($family && (self::PAGE[$f['code']] ?? null) === $family)) {
                return self::is(SeoPlanItem::MISSING, rtrim($f['title'] . '. ' . ($f['code'] === $code ? '' : $f['detail'])));
            }
        }
        $was = $item->before['pages'][$i->url] ?? [];

        return self::is(SeoPlanItem::OK, match (true) {
            $family === 'title' => 'The title is now "' . self::cut($p['title']) . '" (' . mb_strlen((string) $p['title']) . ' characters).',
            $family === 'desc' => 'The description is now ' . mb_strlen((string) $p['metaDescription']) . ' characters: "' . self::cut($p['metaDescription']) . '"',
            $family === 'h1' => 'The page has one main heading: "' . self::cut($p['h1']) . '"',
            $code === 'thin_content' => 'The page has ' . number_format((int) $p['words']) . ' words now' . (isset($was['words']) ? ' (it had ' . number_format((int) $was['words']) . ')' : '') . '.',
            $code === 'images_alt' => 'Every picture has its alt text now.',
            $code === 'slow_page' => 'The page opened in ' . round($p['loadMs'] / 1000, 1) . ' seconds.',
            $code === 'noindex' => 'Google may show the page now.',
            default => 'The problem is not there any more.',
        });
    }

    /** Pictures and files that did not load: the ones listed that the pages still load, asked for again (Checks\PageFiles). */
    private function files(SeoIssue $i): array
    {
        $listed = array_values(array_unique(array_filter(array_column((array) ($i->evidence['files'] ?? []), 'url'))));
        $urls = $i->url ? [$i->url] : array_slice(array_values(array_filter(array_column((array) ($i->evidence['affected'] ?? []), 'url'))), 0, 5);
        if (!$listed || !$urls) {
            return self::is(SeoPlanItem::WAITING, 'The next full check of the site asks for its pictures and files again.');
        }
        $still = [];
        $read = 0;
        foreach ($urls as $u) {
            $p = $this->page($u);
            if ($no = $this->notReadable($p, $u)) {
                if ($i->url) {
                    return $no;
                }
                continue;
            }
            $read++;
            $on = array_column((array) ($p['facts']['resources'] ?? []), null, 'url');
            foreach ($listed as $f) {
                if (isset($on[$f])) {
                    $still[$f] ??= ['kind' => $on[$f]['kind'], 'referer' => $u];
                }
            }
        }
        if (!$read) {
            return self::is('error', 'The pages did not answer. They are looked at again tomorrow.');
        }
        if (!$still) {
            return self::is(SeoPlanItem::OK, count($listed) === 1 ? 'The page does not load it any more.' : 'The pages do not load them any more.');
        }
        $seen = PageFiles::look($still, 60);
        $bad = array_filter($seen, fn ($r) => $r['broken']);
        if (!$bad && count($seen) < count($still)) {
            return self::is('error', 'The files did not all answer in time. They are looked at again tomorrow.');
        }
        if ($bad) {
            $names = array_map(fn ($u) => PageFiles::name($u) . ' (' . $bad[$u]['why'] . ')', array_slice(array_keys($bad), 0, 3));

            return self::is(SeoPlanItem::MISSING, (count($bad) === 1 ? 'Still does not load: ' : count($bad) . ' still do not load: ') . implode(', ', $names) . (count($bad) > 3 ? '…' : '.'));
        }

        return self::is(SeoPlanItem::OK, count($still) === 1 ? 'It loads now.' : 'All ' . count($still) . ' load now.');
    }

    /** Several pages had one title: the page's own title has to be its own now. */
    private function sharedTitle(SeoIssue $i): array
    {
        $p = $this->page($i->url);
        if ($no = $this->notReadable($p, $i->url)) {
            return $no;
        }
        $mine = mb_strtolower(trim((string) $p['title']));
        $same = [];
        foreach (array_slice((array) ($i->evidence['pages'] ?? []), 0, 10) as $u) {
            // the page itself, also under its other spelling ("https://x.ph" is "https://x.ph/")
            if (rtrim(preg_replace('/#.*$/', '', $u), '/') === rtrim(preg_replace('/#.*$/', '', (string) $i->url), '/')) {
                continue;
            }
            $q = $this->page($u);
            if (($q['httpStatus'] ?? 500) < 300 && !self::moved($q, $u) && $mine !== '' && mb_strtolower(trim((string) $q['title'])) === $mine) {
                $same[] = Analyzer::pathOf($u);
            }
        }

        return $same ? self::is(SeoPlanItem::MISSING, 'It still has the same title as ' . implode(', ', array_slice($same, 0, 3)) . '.') : self::is(SeoPlanItem::OK, 'It has a title of its own: "' . self::cut($p['title']) . '"');
    }

    private function deep(SeoSite $site, SeoIssue $i): array
    {
        $urls = $i->url ? [$i->url] : array_slice(array_values(array_filter(array_column((array) ($i->evidence['affected'] ?? []), 'url'))), 0, self::PAGES);
        if (!$urls) {
            return $this->laterCheck(null, $i, (string) $i->code) ?? self::is(SeoPlanItem::WAITING, 'The next full check of the site looks at this again.');
        }
        $pages = [];
        $down = [];
        foreach ($urls as $u) {
            $p = $this->page($u);
            $s = $p['httpStatus'];
            if ($s === null || $s >= 500 || in_array($s, [401, 403, 429], true)) {
                $down[] = $u;
                continue;
            }
            $pages[$u] = $p;
            if ($i->code === 'canonical_broken' && !empty($p['canonical'])) {
                $pages[$p['canonical']] ??= $this->page($p['canonical']);
            }
        }
        if (!$pages) {
            return self::is('error', Analyzer::pathOf($down[0]) . ' did not answer. It is looked at again tomorrow.');
        }
        $still = [];
        foreach (DeepChecks::run($site, $pages, [], [], [], [], [])['issues'] as $f) {
            if ($f['code'] !== $i->code) {
                continue;
            }
            foreach ($f['url'] ? [['url' => $f['url'], 'note' => null]] : (array) ($f['evidence']['affected'] ?? []) as $a) {
                if (in_array($a['url'], $urls, true)) {
                    $still[] = $a + ['title' => $f['title']];
                }
            }
        }
        $n = count($urls) - count($down);
        if ($still) {
            return $i->url ? self::is(SeoPlanItem::MISSING, 'Still there: ' . $still[0]['title'] . '.')
                : self::is(SeoPlanItem::MISSING, 'Still on ' . count($still) . ' of ' . $n . ' page' . ($n === 1 ? '' : 's') . ': ' . implode(', ', array_map(fn ($a) => Analyzer::pathOf($a['url']) . ($a['note'] ? ' (' . $a['note'] . ')' : ''), array_slice($still, 0, 3))) . '.');
        }
        if ($down) {
            return self::is('error', count($down) . ' page' . (count($down) === 1 ? '' : 's') . ' did not answer. Looked at again tomorrow.');
        }
        $total = (int) ($i->evidence['total'] ?? $n);

        return self::is(SeoPlanItem::OK, $i->url ? 'Fixed on the page.' : 'Fixed on all ' . $n . ' pages looked at' . ($total > $n ? ' (of ' . $total . '; the next full check reads the rest)' : '') . '.');
    }

    private function wholeSite(SeoSite $site, SeoIssue $i): array
    {
        $probe = $this->probes[$site->id] ??= (function () use ($site) {
            $home = $this->page(rtrim($site->url, '/') . '/');

            return SiteProbe::run($site, !empty($home['facts']['favicon']));
        })();
        $pages = [];
        foreach ((array) ($i->evidence['affected'] ?? []) as $a) {
            $pages[(string) ($a['url'] ?? '')] = ['httpStatus' => null, 'noindex' => false];
        }
        $r = DeepChecks::run($site, $pages, [], [], $probe, [], []);
        foreach ($r['issues'] as $f) {
            if ($f['code'] === $i->code) {
                return self::is(SeoPlanItem::MISSING, 'Still there: ' . $f['title'] . '.');
            }
        }
        $h = collect($r['health'])->firstWhere('key', self::SITE[$i->code]);
        if (!$h || $h['state'] === 'unknown') {
            return self::is('error', 'The website did not answer this one. It is looked at again tomorrow.');
        }

        return self::is(SeoPlanItem::OK, 'Fixed: ' . $h['label'] . ': ' . lcfirst($h['note']) . '.');
    }

    private function https(SeoSite $site): array
    {
        $p = $this->page('https://' . (string) parse_url(SeoSite::normalUrl($site->url), PHP_URL_HOST) . '/');

        return $p['httpStatus'] !== null && $p['httpStatus'] < 400
            ? self::is(SeoPlanItem::OK, 'The site opens on https:// now.' . (str_starts_with(strtolower($site->url), 'http://') ? ' Change its address in SEO Manager > Sites to https:// too.' : ''))
            : self::is(SeoPlanItem::MISSING, 'https:// does not open yet.');
    }

    /** The sitemap as it is now, and the addresses of it that were wrong. */
    private function sitemap(SeoSite $site, SeoIssue $i): array
    {
        [$map, $listed] = $this->maps[$site->id] ??= (function () use ($site) {
            $c = new Crawler();
            $c->urls($site, 5000);

            return [$c->sitemap, $c->fromSitemap];
        })();
        if (empty($map['ok'])) {
            $down = $map['status'] === null || $map['status'] >= 500;

            return self::is($i->code === 'sitemap_missing' && !$down ? SeoPlanItem::MISSING : 'error', 'The sitemap could not be read' . ($map['status'] ? ' (it answers ' . $map['status'] . ')' : '') . '.');
        }
        if ($i->code === 'sitemap_missing') {
            return self::is(SeoPlanItem::OK, 'The sitemap is there, with ' . number_format((int) $map['count']) . ' addresses.');
        }
        $urls = array_slice(array_values(array_filter(array_column((array) ($i->evidence['affected'] ?? []), 'url'))), 0, self::PAGES);
        $pages = [];
        foreach ($urls as $u) {
            if (isset($listed[$u])) {
                $pages[$u] = $this->page($u);   // one taken out of the sitemap is settled
            }
        }
        foreach ($pages ? DeepChecks::run($site, $pages, $listed, $map, [], [], [])['issues'] : [] as $f) {
            if ($f['code'] === $i->code) {
                $a = (array) ($f['evidence']['affected'] ?? []);

                return self::is(SeoPlanItem::MISSING, 'Still ' . count($a) . ' of ' . count($urls) . ': ' . implode(', ', array_map(fn ($x) => Analyzer::pathOf($x['url']) . ' ' . $x['note'], array_slice($a, 0, 2))) . '.');
            }
        }

        return self::is(SeoPlanItem::OK, $i->code === 'redirect_chain' ? 'The sitemap sends nobody through several redirects any more.' : 'The wrong addresses are out of the sitemap, or answer correctly now.');
    }

    /** An address that was hard to read: gone, or it sends people to the new one. */
    private function addresses(SeoIssue $i): array
    {
        $urls = array_slice(array_values(array_filter(array_column((array) ($i->evidence['affected'] ?? []), 'url'))), 0, self::PAGES);
        $still = [];
        foreach ($urls as $u) {
            $p = $this->page($u);
            if (($p['httpStatus'] ?? 500) < 400 && !self::moved($p, $u)) {
                $still[] = Analyzer::pathOf($u);
            }
        }

        return $still ? self::is(SeoPlanItem::MISSING, count($still) . ' of ' . count($urls) . ' still open at the old address: ' . implode(', ', array_slice($still, 0, 3)) . '.')
            : self::is(SeoPlanItem::OK, 'The old addresses send people to the new ones.');
    }

    private function speed(SeoPlanItem $item, SeoIssue $i): array
    {
        $psi = PageSpeed::for(SeoSetting::for((int) $item->usersId));
        if (!$psi || !$i->url) {
            return self::is(SeoPlanItem::UNSEEN, 'Measuring this needs the speed check (Settings > Speed on phones).');
        }
        try {
            $m = Cache::remember('seo:plan:psi:' . sha1($i->url), 6 * 3600, fn () => $psi->test($i->url));
        } catch (\Throwable $e) {
            return self::is('error', 'PageSpeed Insights did not answer: ' . mb_substr($e->getMessage(), 0, 150) . '.');
        }
        $score = $m['score'] !== null ? ' (speed score ' . $m['score'] . (isset($i->evidence['score']) ? ', it was ' . $i->evidence['score'] : '') . ')' : '';
        if ($m['verdict'] === 'good') {
            return self::is(SeoPlanItem::OK, 'Fast on phones now' . $score . '.');
        }
        $better = ($m['score'] !== null && isset($i->evidence['score']) && $m['score'] - $i->evidence['score'] >= 8) || ($m['lcp'] && !empty($i->evidence['lcp']) && $m['lcp'] <= $i->evidence['lcp'] * 0.8);

        return $better ? self::is(SeoPlanItem::CHANGED, 'Faster than before, not fast enough yet' . $score . '.')
            : self::is(SeoPlanItem::MISSING, 'Still slow on phones' . $score . '.' . (($m['source'] ?? '') === 'field' ? ' Google\'s numbers cover the last 28 days, so they follow slowly.' : ''));
    }

    private function keywordOnPage(SeoIssue $i): array
    {
        $p = $this->page($i->url);
        if ($no = $this->notReadable($p, $i->url)) {
            return $no;
        }
        $title = $i->code === 'keyword_not_in_title';
        $now = (string) ($title ? $p['title'] : $p['h1']);

        return DeepChecks::contains($now, DeepChecks::tokens((string) $i->subject))
            ? self::is(SeoPlanItem::OK, ($title ? 'The title' : 'The main heading') . ' says it now: "' . self::cut($now) . '"')
            : self::is(SeoPlanItem::MISSING, '"' . $i->subject . '" is not in the ' . ($title ? 'title' : 'main heading') . ' yet: "' . self::cut($now) . '"');
    }

    /**
     * Problems Google or the visitors showed (few clicks, close to the top, people leave...): their
     * numbers take weeks, so first whether the page changed at all, with where the keyword stands.
     */
    private function search(SeoPlanItem $item, SeoSite $site, SeoIssue $i): array
    {
        $byKeyword = str_starts_with((string) $i->code, 'keyword_') || $i->code === 'striking_distance';
        $k = $byKeyword && $i->subject ? SeoKeyword::active()->where('siteId', $site->id)->where('keyword', SeoKeyword::clean($i->subject))->first() : null;
        $fresh = $k && $k->positionAt && $item->doneAt && Carbon::parse($k->positionAt)->gt($item->doneAt);
        if ($i->code === 'keyword_not_ranking' && $fresh && $k->position !== null) {
            return self::is(SeoPlanItem::OK, 'Google shows the site for "' . $i->subject . '" now, at position ' . round($k->position, 1) . '.');
        }
        if ($i->code === 'keyword_wrong_page' && $fresh && $k->rankingUrl && $k->targetUrl && Analyzer::pathOf($k->rankingUrl) === Analyzer::pathOf($k->targetUrl)) {
            return self::is(SeoPlanItem::OK, 'Google shows the page you chose now.');
        }
        if ($done = $this->laterCheck($item, $i, (string) $i->code)) {
            return $done;
        }
        $place = $k && $k->position !== null ? ' "' . $i->subject . '" is at position ' . round($k->position, 1) . ' now.' : '';
        if (!$i->url) {
            return self::is(SeoPlanItem::WAITING, 'Google does not show the site for "' . $i->subject . '" yet. New pages take weeks.' . $place);
        }
        $r = $this->changed($item, $i->url, $i->code === 'low_ctr' ? ['title', 'description'] : null);
        $r['note'] .= $place;

        return $r;
    }

    /** A full check after it was done did not find the problem any more: it is gone. Null when none ran yet, or it did. */
    private function laterCheck(?SeoPlanItem $item, SeoIssue $i, string $code): ?array
    {
        $since = $item?->doneAt ?: $i->doneAt;
        $run = SeoRun::where('siteId', $i->siteId)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
        if (!$since || !$run || !$run->startedAt || $run->startedAt->lte($since) || !in_array(Analyzer::SOURCE[$code] ?? '', (array) ($run->stats['ran'] ?? []), true)) {
            return null;
        }

        return (int) $i->lastSeenRunId >= (int) $run->id ? null
            : self::is(SeoPlanItem::OK, 'The full check on ' . $run->finishedAt->timezone('Asia/Manila')->format('j M') . ' did not find it any more.');
    }

    // ------------------------------------------------------------------ changes to see on a page

    /** Is the page different from what it was when the plan was made? $only = these parts. */
    private function changed(SeoPlanItem $item, string $url, ?array $only = null): array
    {
        $p = $this->page($url);
        if ($no = $this->notReadable($p, $url)) {
            return $no;
        }
        $was = $item->before['pages'][$url] ?? null;
        if (!$was) {
            return self::is(SeoPlanItem::UNSEEN, 'The page was not read before the change, so there is nothing to compare with.');
        }
        $diff = self::difference($was, self::facts($p), $only);

        return $diff ? self::is($only ? SeoPlanItem::OK : SeoPlanItem::CHANGED, ($only ? '' : 'The page changed: ') . implode(', ', $diff) . '.')
            : self::is(SeoPlanItem::MISSING, $only ? 'The title and the description are still the same.' : 'The page still looks the same as when the plan was made.');
    }

    /** A page as a few facts to compare with later ($p: Crawler::page(), or a seo_pages row in the same shape). */
    public static function facts(array $p): array
    {
        $f = (array) ($p['facts'] ?? []);

        return [
            'title' => $p['title'] ?? null, 'description' => $p['metaDescription'] ?? null, 'h1' => $p['h1'] ?? null, 'words' => (int) ($p['words'] ?? 0),
            'images' => isset($f['images']) ? (int) $f['images'] : null, 'noAlt' => (int) ($p['imagesNoAlt'] ?? 0),
            'links' => isset($f['links']['internal']) ? (int) $f['links']['internal'] : null,
            'schema' => array_values(array_unique(array_map('strval', (array) ($f['schema']['types'] ?? [])))),
        ];
    }

    /** What is different, in words. A page that lists news differs a little every day: small moves do not count. */
    public static function difference(array $was, array $now, ?array $only = null): array
    {
        $out = [];
        $see = fn (string $k) => $only === null || in_array($k, $only, true);
        foreach (['title' => 'new title', 'description' => 'new description', 'h1' => 'new main heading'] as $k => $label) {
            $a = trim((string) ($was[$k] ?? ''));
            $b = trim((string) ($now[$k] ?? ''));
            if ($see($k) && $a !== $b) {
                $out[] = $b === '' ? 'the ' . ($k === 'h1' ? 'main heading' : $k) . ' was taken out' : $label . ' "' . self::cut($b) . '"';
            }
        }
        $w0 = (int) ($was['words'] ?? 0);
        $w1 = (int) ($now['words'] ?? 0);
        if ($see('words') && abs($w1 - $w0) >= max(20, $w0 * 0.03)) {
            $out[] = number_format($w1) . ' words (it had ' . number_format($w0) . ')';
        }
        if ($see('images') && isset($was['images'], $now['images']) && $was['images'] !== $now['images']) {
            $out[] = $now['images'] . ' pictures (it had ' . $was['images'] . ')';
        }
        if ($see('noAlt') && (int) ($was['noAlt'] ?? 0) > (int) ($now['noAlt'] ?? 0)) {
            $out[] = 'more pictures with alt text';
        }
        if ($see('links') && isset($was['links'], $now['links']) && abs($now['links'] - $was['links']) >= 3) {
            $out[] = $now['links'] . ' links to the site\'s pages (it had ' . $was['links'] . ')';
        }
        $new = array_diff((array) ($now['schema'] ?? []), (array) ($was['schema'] ?? []));
        if ($see('schema') && $new) {
            $out[] = 'new structured data (' . implode(', ', array_slice($new, 0, 3)) . ')';
        }

        return $out;
    }

    private function has(SeoPlanItem $item, SeoSite $site, string $type, string $words): array
    {
        $url = $item->url;
        if (!$url || $words === '') {
            return self::is(SeoPlanItem::UNSEEN, 'There is nothing to look for; it counts as you say.');
        }
        $p = $this->page($url);
        if ($no = $this->notReadable($p, $url)) {
            return $no;
        }
        $label = ['title_has' => 'title', 'h1_has' => 'main heading', 'text_has' => 'text'][$type];
        $text = (string) ($type === 'title_has' ? $p['title'] : ($type === 'h1_has' ? $p['h1'] : ($p['text'] ?? '')));
        $found = $type === 'text_has'
            ? str_contains(self::plain($text), self::plain($words)) || (count(DeepChecks::tokens($words)) <= 4 && DeepChecks::contains($text, DeepChecks::tokens($words)))
            : DeepChecks::contains($text, DeepChecks::tokens($words));

        return $found ? self::is(SeoPlanItem::OK, 'The ' . $label . ' of the page says "' . self::cut($words) . '" now.')
            : self::is(SeoPlanItem::MISSING, '"' . self::cut($words) . '" is not in the ' . $label . ' of the page yet' . ($type === 'text_has' ? '' : ': "' . self::cut($text) . '"') . '.');
    }

    /**
     * A page given answers to what people ask (content growth): at least half of the questions are on it, as
     * they were given or with their words in the same order (a word or two more between them is fine).
     */
    private function answers(SeoPlanItem $item): array
    {
        $qs = array_values(array_filter(array_map(fn ($q) => trim((string) $q), (array) ($item->checkRule['questions'] ?? []))));
        if (!$item->url || !$qs) {
            return self::is(SeoPlanItem::UNSEEN, 'There is nothing to look for; it counts as you say.');
        }
        $p = $this->page($item->url);
        if ($no = $this->notReadable($p, $item->url)) {
            return $no;
        }
        $text = self::plain((string) ($p['text'] ?? ''));
        $missing = array_values(array_filter($qs, fn ($q) => !self::asked($text, $q)));
        $have = count($qs) - count($missing);
        $details = ['questions' => count($qs), 'found' => $have, 'notFound' => $missing];

        return $have * 2 >= count($qs)
            ? self::is(SeoPlanItem::OK, 'The page answers ' . $have . ' of the ' . count($qs) . ' questions now.', $details)
            : self::is(SeoPlanItem::MISSING, 'The page has ' . $have . ' of the ' . count($qs) . ' questions yet; not found: "' . self::cut($missing[0]) . '"' . (count($missing) > 1 ? ' and ' . (count($missing) - 1) . ' more' : '') . '.', $details);
    }

    /** Is the question on the page ($text: plain): as it is, or its words in the same order with at most two more between them. */
    private static function asked(string $text, string $question): bool
    {
        $q = self::plain($question);
        if ($q === '' || str_contains($text, $q)) {
            return $q !== '';
        }
        $words = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 3) {
            return false;
        }
        $re = '/\b' . implode('(?:\s+\S+){0,2}?\s+', array_map(fn ($w) => preg_quote($w, '/') . '(?:s|es)?', $words)) . '\b/u';

        return (bool) @preg_match($re, $text);
    }

    /** The page for a keyword: it opens, Google may show it, and its title or main heading says the keyword. */
    private function newPage(SeoPlanItem $item, SeoSite $site, ?string $url, string $keyword, bool $existing = false): array
    {
        if (!$url) {
            return self::is(SeoPlanItem::WAITING, 'Give the address of the new page, then DS AXIS can look at it.');
        }
        if (!$site->owns($url)) {
            return self::is(SeoPlanItem::MISSING, $url . ' is not a page of ' . $site->host . '.');
        }
        $p = $this->page($url);
        $s = $p['httpStatus'];
        if ($s === null || $s >= 500) {
            return self::is('error', Analyzer::pathOf($url) . ' did not open. It is looked at again tomorrow.');
        }
        if ($s >= 400) {
            return self::is(SeoPlanItem::MISSING, Analyzer::pathOf($url) . ' is not there yet (it answers ' . $s . ').');
        }
        if ($p['noindex']) {
            return self::is(SeoPlanItem::MISSING, 'The page is there but hidden from Google (noindex).');
        }
        $tokens = DeepChecks::tokens($keyword);
        if (!$tokens || DeepChecks::contains($p['title'] . ' ' . $p['h1'], $tokens)) {
            return self::is(SeoPlanItem::OK, 'The page is there, Google may show it' . ($tokens ? ', and its title or heading says "' . $keyword . '"' : '') . ' (' . number_format((int) $p['words']) . ' words).');
        }
        if ($existing) {
            $was = $item->before['pages'][$url] ?? null;
            $diff = $was ? self::difference($was, self::facts($p)) : [];
            if ($diff) {
                return self::is(SeoPlanItem::CHANGED, 'The page changed (' . implode(', ', array_slice($diff, 0, 3)) . '), but its title and heading do not say "' . $keyword . '" yet.');
            }
        }

        return self::is(SeoPlanItem::MISSING, 'Neither the title ("' . self::cut($p['title']) . '") nor the main heading says "' . $keyword . '" yet.');
    }

    // ------------------------------------------------------------------ links from other websites

    private function linkFrom(SeoPlanItem $item, SeoSite $site, string $domain): array
    {
        $from = $domain !== '' ? SeoSite::hostOf($domain) : '';
        if ($item->resultUrl) {
            $html = self::outside($item->resultUrl);
            if ($html === null) {
                return self::is('error', SeoSite::hostOf($item->resultUrl) . ' did not let DS AXIS read that page. It is looked at again tomorrow.');
            }
            if (preg_match_all('#<a\b[^>]*href\s*=\s*["\']?([^"\'\s>]+)[^>]*>#i', $html, $m, PREG_SET_ORDER)) {
                foreach ($m as $a) {
                    if (preg_match('#^(https?:)?//#i', $a[1]) && $site->owns(str_starts_with($a[1], '//') ? 'https:' . $a[1] : html_entity_decode($a[1]))) {
                        return self::is(SeoPlanItem::OK, 'The link to ' . $site->host . ' is on the page' . (preg_match('/rel\s*=\s*["\'][^"\']*(nofollow|sponsored|ugc)/i', $a[0]) ? ' (marked nofollow, so Google gives it less weight)' : '') . '.');
                    }
                }
            }

            return self::is(SeoPlanItem::MISSING, 'There is no link to ' . $site->host . ' on that page (yet).');
        }
        if ($from !== '' && $this->linksFrom($site, [$from])) {
            return self::is(SeoPlanItem::OK, 'Ubersuggest lists a link from ' . $from . ' to the site.');
        }

        return self::is(SeoPlanItem::WAITING, 'No link ' . ($from !== '' ? 'from ' . $from . ' ' : '') . 'seen yet. When they add it, give the address of that page here, or wait until Ubersuggest lists it.');
    }

    private function anyLink(SeoSite $site, array $domains): array
    {
        $got = $domains ? $this->linksFrom($site, $domains) : [];

        return $got ? self::is(SeoPlanItem::OK, 'New links: ' . implode(', ', array_slice($got, 0, 4)) . '.')
            : self::is(SeoPlanItem::WAITING, 'None of these sites links to ' . $site->host . ' yet, as far as Ubersuggest knows.');
    }

    /** The domains among these Ubersuggest lists as linking to the site. */
    private function linksFrom(SeoSite $site, array $domains): array
    {
        $domains = array_values(array_unique(array_filter(array_map(fn ($d) => SeoSite::hostOf((string) $d), $domains))));
        $rows = SeoUbItem::where('siteId', $site->id)->where('kind', 'backlink')->where(function ($q) use ($domains) {
            $q->whereIn('domain', $domains)->orWhereIn('domain', array_map(fn ($d) => 'www.' . $d, $domains));
        })->pluck('domain')->map(fn ($d) => SeoSite::hostOf((string) $d))->unique()->values()->all();

        return array_values(array_intersect($domains, $rows));
    }

    /** The HTML of a page on another website, or null. Public web addresses only, also after redirects. */
    private static function outside(string $url): ?string
    {
        if (!self::isPublic($url)) {
            return null;
        }
        try {
            $res = Http::timeout((int) config('seo.crawl.timeout', 15))->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])
                ->withOptions(['allow_redirects' => ['max' => 5, 'on_redirect' => function ($req, $res, $uri) {
                    if (!self::isPublic((string) $uri)) {
                        throw new \RuntimeException('That address is not on the public web.');
                    }
                }]])->get($url);

            return $res->successful() ? mb_substr((string) $res->body(), 0, 3000000) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** http(s), a real host name, and not one that leads into a private network. */
    public static function isPublic(string $url): bool
    {
        $p = parse_url($url);
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if (!in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || $host === '' || isset($p['user'])
            || (isset($p['port']) && !in_array((int) $p['port'], [80, 443], true))) {
            return false;
        }
        $open = fn (string $ip) => (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $open($host);
        }
        if (!str_contains($host, '.') || !preg_match('/\.[a-z][a-z0-9-]{1,}$/', $host) || preg_match('/\.(local|localhost|internal|lan|home|corp)$/', $host)) {
            return false;
        }
        if (!app()->runningUnitTests()) {
            foreach (@gethostbynamel($host) ?: [] as $ip) {
                if (!$open($ip)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function keyEvents(SeoSite $site): array
    {
        $d = (new GoalAdvisor($site, SeoSetting::for((int) $site->usersId)))->data();
        if (($d['ga']['status'] ?? '') !== 'ok') {
            return self::is('error', 'Google Analytics did not answer. It is asked again tomorrow.');
        }
        $goals = array_column((array) ($d['ga']['goals'] ?? []), 'label');

        return $goals ? self::is(SeoPlanItem::OK, 'GA4 counts ' . count($goals) . ' goal' . (count($goals) === 1 ? '' : 's') . ': ' . implode(', ', array_slice($goals, 0, 4)) . '.')
            : self::is(SeoPlanItem::MISSING, 'GA4 counts no key event yet. It starts counting the day after you mark one.');
    }

    // ------------------------------------------------------------------ reading

    /** A live page, read once per pass (with its text). */
    public function page(string $url): array
    {
        if (!isset($this->pages[$url])) {
            if (!$this->crawler) {
                $this->crawler = new Crawler();
                $this->crawler->keepText = true;
            }
            if (count($this->pages) >= 80) {
                array_shift($this->pages);
            }
            $this->pages[$url] = $this->crawler->page($url);
        }

        return $this->pages[$url];
    }

    private static function cut($v, int $n = 70): string
    {
        $v = trim((string) $v);

        return mb_strlen($v) > $n ? mb_substr($v, 0, $n - 1) . '…' : $v;
    }

    private static function plain(string $v): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($v)));
    }
}
