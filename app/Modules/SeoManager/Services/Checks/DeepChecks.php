<?php

namespace App\Modules\SeoManager\Services\Checks;

use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\PageSpeed;

/**
 * The deeper checks of a site, from what the crawl read (each page's facts), the sitemap,
 * the site-wide probe (robots.txt, https, www, 404s, icon), PageSpeed Insights and the
 * tracked keywords. Returns the problems found (the Analyzer keeps them as issues) and a
 * health list: each check with pass / warn / fail / unknown, for the site's page.
 *
 * Problems that come from the site's template (missing viewport, Open Graph, language...)
 * are ONE problem listing the pages, so a template fault counts once in the score; problems
 * of one page (broken structured data, a wrong canonical) are per page.
 */
final class DeepChecks
{
    private array $issues = [];
    private array $health = [];

    const STOP = ['a', 'an', 'and', 'the', 'of', 'in', 'on', 'at', 'to', 'for', 'with', 'by', 'or', 'is', 'sa', 'ng', 'mga', 'na', 'at', 'ang', 'ni', 'para'];

    /**
     * @param array $pages       url => crawl result (status, title, h1, facts...)
     * @param array $fromSitemap url => true
     * @param array $sitemap     Crawler::$sitemap
     * @param array $probe       SiteProbe::run() or [] when it did not run
     * @param array $speed       url => PageSpeed::read() result
     * @param iterable $keywords the tracked keywords (SeoKeyword)
     */
    public static function run(SeoSite $site, array $pages, array $fromSitemap, array $sitemap, array $probe, array $speed, iterable $keywords): array
    {
        $c = new self();
        $c->pages($site, $pages);
        $c->files($site, $pages);
        $c->sitemapAndRedirects($pages, $fromSitemap, $sitemap);
        if ($probe) {
            $c->probe($probe, $pages);
        }
        $c->speed($speed);
        $c->keywords($pages, $keywords);

        return ['issues' => $c->issues, 'health' => array_values($c->health)];
    }

    private function add(string $code, string $category, string $severity, string $title, string $detail, ?string $url = null, ?string $subject = null, array $evidence = []): void
    {
        $this->issues[] = compact('code', 'category', 'severity', 'title', 'detail', 'url', 'subject', 'evidence');
    }

    private function health(string $key, string $label, string $state, string $note): void
    {
        $this->health[$key] = compact('key', 'label', 'state', 'note');
    }

    /** "1 page has", "3 pages have". */
    private static function n(int $n, string $one, string $many): string
    {
        return number_format($n) . ' ' . ($n === 1 ? $one : $many);
    }

    private static function ok(array $p): bool
    {
        $s = (int) ($p['httpStatus'] ?? 0);

        return $s >= 200 && $s < 300;
    }

    private static function norm(string $u): string
    {
        return rtrim(SeoSite::normalUrl(preg_replace('/#.*$/', '', $u)), '/');
    }

    /** One problem for many pages: "Pages: /a, /b (+ 12 more)". */
    private function many(string $code, string $category, string $severity, string $title, string $detail, array $affected): void
    {
        if (!$affected) {
            return;
        }
        $n = count($affected);
        $this->add($code, $category, $severity, sprintf($title, $n), $detail, null, null, ['affected' => array_slice($affected, 0, 40), 'total' => $n]);
    }

    // ------------------------------------------------------------------ each page

    private function pages(SeoSite $site, array $pages): void
    {
        $home = self::norm($site->url);
        // a page reached through a redirect is the page it lands on: checked once, under that address when it was read too
        $direct = [];
        foreach ($pages as $u => $p) {
            if (empty($p['facts']['redirects'])) {
                $direct[self::norm($u)] = true;
            }
        }
        $read = array_filter($pages, fn ($p) => self::ok($p) && !empty($p['facts']) && array_key_exists('schema', $p['facts'])
            && (empty($p['facts']['redirects']) || !isset($direct[self::norm((string) ($p['facts']['finalUrl'] ?? ''))])));
        $indexable = array_filter($read, fn ($p) => !$p['noindex']);
        if (!$read) {
            return;
        }

        $noSchema = $schemaWarn = $noOg = $noLang = $noViewport = $noCanonical = $badHreflang = $headings = $noSize = $blocking = $mixed = $heavy = $nofollow = $generic = $deadEnd = [];
        $withSchema = 0;
        $schemaErrors = 0;
        $linkedTo = [];
        // A page read through a redirect is the address it lands on. Search Console still names old addresses
        // (anee.io's /index.php/... copies, 2026-12-25): links to the landing address count for that page, and the
        // page's own links to it are not another page's.
        $at = fn (string $u, array $p): string => self::norm(!empty($p['facts']['redirects']) && !empty($p['facts']['finalUrl'])
            ? (string) $p['facts']['finalUrl'] : $u);
        foreach ($read as $u => $p) {
            foreach ((array) ($p['internalLinks'] ?? []) as $l) {
                $n = self::norm($l);
                if ($n !== $at($u, $p)) {
                    $linkedTo[$n] = true;
                }
            }
        }

        foreach ($read as $u => $p) {
            $f = $p['facts'];
            $sd = (array) ($f['schema'] ?? []);
            $types = (array) ($sd['types'] ?? []);
            $live = !$p['noindex'];

            // structured data
            if (!empty($sd['invalid'])) {
                $this->add('schema_invalid', 'schema', 'high', 'Structured data Google cannot read',
                    'A JSON-LD block on this page is broken, so Google ignores all of it: ' . implode(' ', array_slice($sd['invalid'], 0, 3)), $u, null, ['problems' => $sd['invalid']]);
                $schemaErrors++;
            }
            if (!empty($sd['errors'])) {
                $names = array_values(array_unique(array_map(fn ($e) => preg_replace('/ step \d+$/', '', $e['type']), $sd['errors'])));
                $this->add('schema_errors', 'schema', 'medium', 'Structured data is missing required fields (' . implode(', ', array_slice($names, 0, 3)) . ')',
                    'Google shows no rich result (stars, prices, FAQs, breadcrumbs...) for an item missing a required field.', $u, null, ['schema' => $sd['errors']]);
                $schemaErrors++;
            }
            if (!empty($sd['warnings']) && $live) {
                $schemaWarn[] = ['url' => $u, 'note' => implode('; ', array_map(fn ($w) => $w['type'] . ': ' . implode(', ', $w['missing']), array_slice($sd['warnings'], 0, 3)))];
            }
            if ($types) {
                $withSchema++;
            } elseif ($live) {
                $noSchema[] = ['url' => $u, 'note' => null];
            }

            if ($live) {
                $og = (array) ($f['og'] ?? []);
                $miss = array_keys(array_filter(['og:title' => empty($og['title']), 'og:description' => empty($og['description']), 'og:image' => empty($og['image']), 'twitter:card' => empty($f['twitterCard'])]));
                if ($miss) {
                    $noOg[] = ['url' => $u, 'note' => 'no ' . implode(', ', $miss)];
                }
                if (empty($f['lang'])) {
                    $noLang[] = ['url' => $u, 'note' => null];
                }
                if (empty($f['canonicalCount']) && empty($p['canonical'])) {
                    $noCanonical[] = ['url' => $u, 'note' => null];
                }
            }
            if (array_key_exists('viewport', $f) && !$f['viewport']) {
                $noViewport[] = ['url' => $u, 'note' => null];
            }
            if ((int) ($f['canonicalCount'] ?? 0) > 1) {
                $this->add('canonical_multiple', 'technical', 'medium', $f['canonicalCount'] . ' canonical tags on one page',
                    'With more than one canonical tag Google ignores them all and picks the page address itself.', $u, null, ['count' => (int) $f['canonicalCount']]);
            }

            // hreflang: valid codes, and the page names itself
            $hl = (array) ($f['hreflang'] ?? []);
            if ($hl) {
                $bad = array_values(array_filter(array_map(fn ($h) => $h['lang'] ?? '', $hl), fn ($l) => !preg_match('/^(x-default|[a-z]{2,3}(-[a-z]{4})?(-([a-z]{2}|\d{3}))?)$/i', $l)));
                $self = (bool) array_filter($hl, fn ($h) => !empty($h['href']) && self::norm($h['href']) === self::norm($u));
                if ($bad || !$self) {
                    $badHreflang[] = ['url' => $u, 'note' => trim(($bad ? 'unknown codes: ' . implode(', ', array_slice($bad, 0, 4)) : '') . (!$self ? ($bad ? '; ' : '') . 'does not list itself' : ''))];
                }
            }

            $h = (array) ($f['headings'] ?? []);
            if (!empty($h['skips']) || !empty($h['empty'])) {
                $headings[] = ['url' => $u, 'note' => trim(implode(', ', (array) ($h['skips'] ?? [])) . (!empty($h['empty']) ? (!empty($h['skips']) ? '; ' : '') . $h['empty'] . ' empty heading(s)' : ''))];
            }
            $imgs = (int) ($f['images'] ?? 0);
            $ns = (int) ($f['imagesNoSize'] ?? 0);
            if ($ns >= 3 || ($imgs > 0 && $ns >= 1 && $ns === $imgs && $imgs >= 2)) {
                $noSize[] = ['url' => $u, 'note' => $ns . ' of ' . $imgs . ' pictures'];
            }
            if ((int) ($f['blockingScripts'] ?? 0) >= 3) {
                $blocking[] = ['url' => $u, 'note' => (int) $f['blockingScripts'] . ' scripts'];
            }
            if (!empty($f['mixed'])) {
                $mixed[] = ['url' => $u, 'note' => implode(', ', array_slice((array) $f['mixed'], 0, 3))];
            }
            if ((int) ($p['bytes'] ?? 0) > (int) config('seo.crawl.heavy_bytes', 1000000)) {
                $heavy[] = ['url' => $u, 'note' => round($p['bytes'] / 1048576, 1) . ' MB of HTML'];
            }
            $links = (array) ($f['links'] ?? []);
            if ((int) ($links['nofollow'] ?? 0) > 0) {
                $nofollow[] = ['url' => $u, 'note' => (int) $links['nofollow'] . ' link(s)'];
            }
            if ((int) ($links['genericCount'] ?? 0) >= 2) {
                $generic[] = ['url' => $u, 'note' => (int) $links['genericCount'] . ' like "' . implode('", "', array_slice((array) ($links['generic'] ?? []), 0, 3)) . '"'];
            }
            $out = array_filter(array_map([self::class, 'norm'], (array) ($p['internalLinks'] ?? [])), fn ($l) => $l !== self::norm($u));
            if ($live && !$out) {
                $deadEnd[] = ['url' => $u, 'note' => null];
            }
        }

        // a canonical that points at a page that is broken, hidden or moved
        foreach ($read as $u => $p) {
            $can = $p['canonical'] ?? null;
            if (!$can || self::norm($can) === self::norm($u)) {
                continue;
            }
            foreach ($pages as $tu => $tp) {
                if (self::norm($tu) !== self::norm($can)) {
                    continue;
                }
                $why = !self::ok($tp) ? 'it answers ' . ($tp['httpStatus'] ?: 'nothing') : ($tp['noindex'] ? 'it is hidden from Google (noindex)' : (!empty($tp['facts']['redirects']) ? 'it redirects elsewhere' : null));
                if ($why) {
                    $this->add('canonical_broken', 'technical', 'high', 'Canonical points to a page Google cannot use',
                        'Its canonical tag names ' . $can . ', but ' . $why . '.', $u, null, ['canonical' => $can]);
                }
            }
        }

        // the same meta description on several pages
        $descs = [];
        foreach ($indexable as $u => $p) {
            $d = mb_strtolower(trim((string) ($p['metaDescription'] ?? '')));
            if ($d !== '') {
                // one page under two spellings ("https://x.ph" and "https://x.ph/") shares nothing with itself
                $descs[$d][self::norm($u)] ??= $u;
            }
        }
        $dup = [];
        foreach ($descs as $d => $urls) {
            $urls = array_values($urls);
            if (count($urls) > 1) {
                foreach ($urls as $u) {
                    $dup[] = ['url' => $u, 'note' => 'same as ' . (count($urls) - 1) . ' other page(s)'];
                }
            }
        }

        // pages in the sitemap no read page links to (with too few pages read, this says little)
        $orphans = [];
        if (count($read) >= 5) {
            foreach ($indexable as $u => $p) {
                if ($at($u, $p) !== $home && !isset($linkedTo[$at($u, $p)])) {
                    $orphans[] = ['url' => !empty($p['facts']['redirects']) && !empty($p['facts']['finalUrl']) ? (string) $p['facts']['finalUrl'] : $u, 'note' => null];
                }
            }
        }

        // the addresses themselves
        $urls = [];
        foreach ($read as $u => $p) {
            $path = (string) parse_url($u, PHP_URL_PATH);
            $q = (string) parse_url($u, PHP_URL_QUERY);
            $why = array_filter([
                preg_match('/[A-Z]/', $path) ? 'capital letters' : null,
                str_contains($path, '_') ? 'underscores' : null,
                preg_match('/%20|\s/', $path) ? 'spaces' : null,
                mb_strlen($u) > 115 ? mb_strlen($u) . ' characters long' : null,
                $q !== '' && substr_count($q, '&') >= 2 ? 'many ? parameters' : null,
            ]);
            if ($why) {
                $urls[] = ['url' => $u, 'note' => implode(', ', $why)];
            }
        }

        $this->many('schema_missing', 'schema', 'low', '%d page(s) have no structured data', 'Without schema.org data Google cannot show rich results (stars, prices, FAQs, events, breadcrumbs) for these pages.', $noSchema);
        $this->many('schema_warnings', 'schema', 'low', 'Structured data on %d page(s) could say more', 'These items have what Google requires but miss fields it recommends, so their rich results are weaker or less likely.', $schemaWarn);
        $this->many('og_missing', 'social', 'low', '%d page(s) share badly on Facebook and Messenger', 'Without Open Graph tags (og:title, og:description, og:image) and a twitter:card, a shared link shows no picture or the wrong text.', $noOg);
        $this->many('lang_missing', 'technical', 'low', '%d page(s) do not say their language', 'The <html lang="..."> attribute is missing: Google and screen readers have to guess the language.', $noLang);
        $this->many('viewport_missing', 'technical', 'high', '%d page(s) are not set up for phones', 'There is no <meta name="viewport"> tag, so phones show the desktop page shrunk. Google ranks by the phone version.', $noViewport);
        $this->many('canonical_missing', 'technical', 'low', '%d page(s) have no canonical tag', 'A canonical tag tells Google the one true address of a page, so ?ref= and other copies do not split its ranking.', $noCanonical);
        $this->many('hreflang_invalid', 'technical', 'low', 'Language links (hreflang) are wrong on %d page(s)', 'Google ignores hreflang with unknown language codes or that does not include the page itself.', $badHreflang);
        $this->many('headings_order', 'content', 'low', 'Headings skip levels on %d page(s)', 'Headings should go H1 → H2 → H3 without skipping, and say something: it is how Google and screen readers see the outline.', $headings);
        $this->many('images_size', 'technical', 'low', 'Pictures without a size on %d page(s)', 'A picture with no width and height makes the page jump while it loads (layout shift, one of Google\'s Core Web Vitals).', $noSize);
        $this->many('render_blocking', 'technical', 'low', 'Scripts hold up %d page(s)', 'Three or more scripts in <head> without async or defer must load before anything shows.', $blocking);
        $this->many('mixed_content', 'technical', 'medium', 'Insecure http:// files on %d secure page(s)', 'A https:// page loading pictures, scripts or styles over http:// shows a "not secure" warning, and browsers block some of them.', $mixed);
        $this->many('html_heavy', 'technical', 'low', 'Very heavy HTML on %d page(s)', 'Over 1 MB of HTML is slow to download and read on phones.', $heavy);
        $this->many('internal_nofollow', 'links', 'low', 'Links to your own pages marked nofollow on %d page(s)', 'rel="nofollow" on links to your own pages tells Google not to follow them, so those pages get less of the site\'s strength.', $nofollow);
        $this->many('generic_anchors', 'links', 'low', 'Links that say "click here" on %d page(s)', 'The words of a link tell Google what the linked page is about; "click here" and "read more" say nothing.', $generic);
        $this->many('no_internal_links', 'links', 'low', '%d page(s) link to no other page of the site', 'A page with no links onward is a dead end for visitors and for Google.', $deadEnd);
        $this->many('orphan_pages', 'links', 'low', '%d page(s) that no other page links to', 'Of the pages read, none links to these. Google finds and values pages through links; a page only in the sitemap is weak.', $orphans);
        $this->many('desc_duplicate', 'content', 'low', '%d page(s) share a meta description', 'Each page should have its own description; shared ones make the pages look alike in Google.', $dup);
        $this->many('url_format', 'technical', 'low', '%d page address(es) are hard to read', 'Good addresses are short, lowercase, with hyphens between words and few ? parameters.', $urls);

        // home page: who the site is
        foreach ($read as $u => $p) {
            if (self::norm($u) !== $home || $p['noindex']) {
                continue;
            }
            $types = (array) ($p['facts']['schema']['types'] ?? []);
            $identity = array_filter($types, fn ($t) => in_array($t, StructuredData::IDENTITY, true) || in_array(StructuredData::ALIAS[$t] ?? '', StructuredData::IDENTITY, true));
            if (!$identity) {
                $this->add('schema_identity', 'schema', 'low', 'The home page does not say who the site is',
                    'Add Organization (or LocalBusiness) and WebSite structured data to the home page: the name, logo, address and social profiles Google uses for the business panel and the site name in results.', $u);
            }
        }

        $n = count($read);
        $this->health('mobile', 'Set up for phones', $noViewport ? 'fail' : 'pass', $noViewport ? count($noViewport) . ' of ' . $n . ' pages have no viewport tag' : 'Every page read has a viewport tag');
        $this->health('schema', 'Structured data', $schemaErrors ? 'fail' : ($withSchema ? ($noSchema || $schemaWarn ? 'warn' : 'pass') : 'warn'),
            $withSchema . ' of ' . $n . ' pages have it' . ($schemaErrors ? ', ' . $schemaErrors . ' with errors' : '') . ($schemaWarn ? ', ' . count($schemaWarn) . ' could say more' : ''));
        $this->health('social', 'Sharing on Facebook / Messenger', $noOg ? 'warn' : 'pass', $noOg ? self::n(count($noOg), 'page misses', 'pages miss') . ' Open Graph tags' : 'Every page has Open Graph tags');
        $this->health('canonical', 'Canonical tags', $noCanonical ? 'warn' : 'pass', $noCanonical ? self::n(count($noCanonical), 'page has', 'pages have') . ' none' : 'Every page names its address');
        $this->health('lang', 'Language set', $noLang ? 'warn' : 'pass', $noLang ? self::n(count($noLang), 'page does', 'pages do') . ' not say its language' : 'Every page says its language');
        $this->health('headings', 'Heading order', $headings ? 'warn' : 'pass', $headings ? self::n(count($headings), 'page skips', 'pages skip') . ' a heading level' : 'Headings are in order');
        $this->health('mixed', 'No insecure files', $mixed ? 'fail' : 'pass', $mixed ? self::n(count($mixed), 'page loads', 'pages load') . ' http:// files' : 'Nothing loads over http://');
        $this->health('links', 'Links between pages', $orphans || $deadEnd ? 'warn' : 'pass', $orphans || $deadEnd ? self::n(count($orphans), 'page', 'pages') . ' nobody links to, ' . self::n(count($deadEnd), 'dead end', 'dead ends') : 'Every page read is linked and links on');
    }

    // ------------------------------------------------------------------ pictures and files that do not load

    /** A broken file on this many pages or more is the template's: one problem listing the pages. */
    const TEMPLATE_PAGES = 3;

    /** Where a picture is something a visitor sees (not a share picture, an icon or structured data). */
    private static function seen(array $f): bool
    {
        return !preg_match('/^(share picture|site icon|picture in the structured data)/', (string) ($f['where'] ?? ''));
    }

    /**
     * What Checks\PageFiles found broken (facts.broken; only pages whose files were asked for). A file on
     * TEMPLATE_PAGES pages or more is one problem (the layout's logo, a style file every page loads);
     * the others are one problem per page, its pictures in one and its other files in another.
     */
    private function files(SeoSite $site, array $pages): void
    {
        $direct = [];
        foreach ($pages as $u => $p) {
            if (empty($p['facts']['redirects'])) {
                $direct[self::norm($u)] = true;
            }
        }
        $read = array_filter($pages, fn ($p) => self::ok($p) && isset($p['facts']['broken'])
            && (empty($p['facts']['redirects']) || !isset($direct[self::norm((string) ($p['facts']['finalUrl'] ?? ''))])));
        if (!$read) {
            return;
        }
        $on = [];   // file => [page => what PageFiles said]
        $partial = 0;
        foreach ($read as $u => $p) {
            foreach ((array) $p['facts']['broken'] as $b) {
                $on[(string) $b['url']][$u] = $b;
            }
            $partial += !empty($p['facts']['filesPartial']) ? 1 : 0;
        }
        $byPage = [];
        foreach ($on as $file => $pagesOf) {
            $b = reset($pagesOf);
            $pic = $b['kind'] === 'image';
            $code = $pic ? 'broken_images' : 'broken_files';
            if (count($pagesOf) < self::TEMPLATE_PAGES) {
                foreach ($pagesOf as $u => $e) {
                    $byPage[$u][$code][] = $e;
                }
                continue;
            }
            $n = count($pagesOf);
            $noun = PageFiles::NOUN[$b['kind']] ?? 'file';
            $what = ['url' => $file, 'kind' => $b['kind'], 'where' => $b['where'], 'status' => $b['status'], 'why' => $b['why']];
            $this->add($code, 'technical', $pic ? (self::seen($b) ? 'high' : 'medium') : (in_array($b['kind'], ['style', 'script'], true) ? 'high' : 'medium'),
                'A ' . $noun . ' on ' . $n . ' pages does not load: ' . PageFiles::name($file, $site, 70),
                ucfirst($noun) . ' ' . $file . ' ' . $b['why'] . '. Every page that has it (the ' . $b['where'] . ') ' . ($pic ? 'shows an empty space or a broken-picture sign there.' : 'may look or work wrong.')
                . ' It is likely in the site\'s layout, so one change mends all of them.',
                null, $file, ['files' => [$what], 'affected' => array_map(fn ($u, $e) => ['url' => $u, 'note' => $e['where']], array_keys(array_slice($pagesOf, 0, 40, true)), array_slice($pagesOf, 0, 40, true)), 'total' => $n]);
        }
        foreach ($byPage as $u => $codes) {
            foreach ($codes as $code => $list) {
                $n = count($list);
                $pic = $code === 'broken_images';
                $kinds = array_values(array_unique(array_map(fn ($e) => PageFiles::NOUN[$e['kind']] ?? 'file', $list)));
                $title = $pic ? $n . ' picture' . ($n === 1 ? ' does' : 's do') . ' not load'
                    : $n . ' file' . ($n === 1 ? ' does' : 's do') . ' not load (' . implode(', ', array_slice($kinds, 0, 3)) . ')';
                $visible = $pic && count(array_filter($list, fn ($e) => self::seen($e)));
                $detail = $pic
                    ? ($visible ? 'Visitors see an empty space or a broken-picture sign where ' . ($n === 1 ? 'it' : 'they') . ' should be.' : 'The picture shown when the page is shared, or the site icon, is missing.')
                    : 'Without ' . ($n === 1 ? 'it' : 'them') . ' the page may look or work wrong.';
                $detail .= ' ' . implode('; ', array_map(fn ($e) => PageFiles::name($e['url'], $site, 70) . ' ' . $e['why'], array_slice($list, 0, 3))) . ($n > 3 ? '; and ' . ($n - 3) . ' more' : '') . '.';
                $sev = $pic ? ($visible ? 'high' : 'medium') : (count(array_filter($list, fn ($e) => in_array($e['kind'], ['style', 'script'], true))) ? 'high' : 'medium');
                $this->add($code, 'technical', $sev, $title, $detail, $u, null, ['files' => array_slice($list, 0, 20), 'count' => $n]);
            }
        }
        $pagesWith = count(array_unique(array_merge(...array_values(array_map('array_keys', $on)) ?: [[]])));
        $this->health('files', 'Pictures and files load', $on ? 'fail' : ($partial ? 'warn' : 'pass'),
            ($on ? self::n(count($on), 'picture or file does', 'pictures and files do') . ' not load, on ' . self::n($pagesWith, 'page', 'pages') : 'Every picture and file asked for loads')
            . ($partial ? ' (' . self::n($partial, 'page was', 'pages were') . ' not asked about in full: the most a check asks is ' . (int) config('seo.crawl.max_files_checked', 300) . ')' : ''));
    }

    // ------------------------------------------------------------------ sitemap, redirects

    private function sitemapAndRedirects(array $pages, array $fromSitemap, array $sitemap): void
    {
        if (!empty($sitemap['url'])) {
            if (empty($sitemap['ok'])) {
                $why = $sitemap['status'] ? 'it answers ' . $sitemap['status'] : ($sitemap['error'] ?: 'it could not be opened');
                if ($sitemap['status'] && $sitemap['status'] < 300 && !empty($sitemap['error'])) {
                    $why = $sitemap['error'];
                }
                $this->add('sitemap_missing', 'technical', 'medium', 'No readable sitemap',
                    'Google uses the sitemap to find every page; ' . $sitemap['url'] . ' could not be read: ' . $why . '.', null, null, ['sitemap' => $sitemap['url'], 'status' => $sitemap['status']]);
                $this->health('sitemap', 'Sitemap', 'fail', 'Could not be read (' . $why . ')');
            }
        }

        $bad = [];
        $chains = [];
        foreach ($pages as $u => $p) {
            $hops = (int) ($p['facts']['redirects'] ?? 0);
            if ($hops >= 2) {
                $chains[] = ['url' => $u, 'note' => $hops . ' redirects to ' . ($p['facts']['finalUrl'] ?? '?')];
            }
            if (!isset($fromSitemap[$u])) {
                continue;
            }
            $why = null;
            if (!self::ok($p) && !$hops) {
                $why = $p['httpStatus'] ? 'answers ' . $p['httpStatus'] : 'could not be opened';
            } elseif ($hops) {
                $why = 'redirects to ' . ($p['facts']['finalUrl'] ?? 'another address');
            } elseif (!empty($p['noindex'])) {
                $why = 'is hidden from Google (noindex)';
            } elseif (!empty($p['canonical']) && self::norm($p['canonical']) !== self::norm($u)) {
                $why = 'its canonical is ' . $p['canonical'];
            }
            if ($why) {
                $bad[] = ['url' => $u, 'note' => $why];
            }
        }
        $this->many('sitemap_bad_urls', 'technical', 'medium', '%d address(es) in the sitemap Google should not get',
            'A sitemap should list only the real, working, indexable address of each page. These answer an error, redirect, are hidden or name another page.', $bad);
        $this->many('redirect_chain', 'technical', 'low', '%d address(es) go through several redirects',
            'Each extra redirect slows the page and loses some of its ranking; link straight to the final address.', $chains);
        if (!empty($sitemap['ok'])) {
            $this->health('sitemap', 'Sitemap', $bad ? 'warn' : 'pass', number_format((int) $sitemap['count']) . ' addresses' . ($bad ? ', ' . count($bad) . ' of those read should not be there' : ', the ones read are fine'));
        }
        $this->health('redirects', 'Redirects', $chains ? 'warn' : 'pass', $chains ? self::n(count($chains), 'address goes', 'addresses go') . ' through 2+ redirects' : 'No redirect chains');
    }

    // ------------------------------------------------------------------ the site as a whole

    private function probe(array $pr, array $pages): void
    {
        $root = $pr['root'] ?? '';
        if (empty($pr['https'])) {
            $this->add('https_missing', 'technical', 'critical', 'The site is not on https://',
                'The site\'s address is ' . $root . '. Browsers mark http:// sites "not secure" and Google prefers https://.', null);
            $this->health('https', 'Secure (https://)', 'fail', 'The site is on http://');
        } elseif (isset($pr['httpRedirect'])) {
            $h = $pr['httpRedirect'];
            if ($h['ok'] === false) {
                $this->add('http_no_redirect', 'technical', 'high', 'http:// does not send people to https://',
                    'Opening http:// ' . ($h['status'] ? 'answers ' . $h['status'] : 'does not answer') . ' instead of a 301 redirect to the https:// page, so Google may see two copies of the site.', null, null, ['status' => $h['status']]);
                $this->health('https', 'Secure (https://)', 'fail', 'http:// does not redirect to https://');
            } elseif ($h['ok'] === true && !$h['permanent']) {
                $this->add('http_temp_redirect', 'technical', 'low', 'http:// redirects with a temporary (' . $h['status'] . ') redirect',
                    'Use a permanent 301 redirect from http:// to https://, so Google moves everything to the https:// address.', null, null, ['status' => $h['status']]);
                $this->health('https', 'Secure (https://)', 'warn', 'http:// redirects, but temporarily (' . $h['status'] . ')');
            } else {
                $this->health('https', 'Secure (https://)', $h['ok'] === null ? 'unknown' : 'pass', $h['ok'] === null ? 'http:// did not answer' : 'https://, and http:// redirects to it');
            }
        }

        $o = $pr['otherHost'] ?? null;
        if ($o) {
            if (!empty($o['duplicate'])) {
                $this->add('host_duplicate', 'technical', 'medium', 'The site opens at two addresses (' . $o['host'] . ' too)',
                    $o['host'] . ' shows the site instead of redirecting to the main address, so Google may split the site\'s ranking between two copies.', null, null, ['host' => $o['host']]);
                $this->health('host', 'One address', 'fail', $o['host'] . ' opens the site too');
            } else {
                $this->health('host', 'One address', 'pass', $o['status'] === null ? $o['host'] . ' does not exist (fine)' : $o['host'] . ' redirects to the main address');
            }
        }

        $r = $pr['robots'] ?? null;
        if ($r) {
            if ($r['found'] === false) {
                $this->add('robots_missing', 'technical', 'low', 'No robots.txt', 'Add a robots.txt that lets search engines in and names the sitemap (Sitemap: https://.../sitemap.xml).', null);
                $this->health('robots', 'robots.txt', 'warn', 'None (answers ' . $r['status'] . ')');
            } elseif ($r['found'] === true) {
                if (!empty($r['blocksAll'])) {
                    $this->add('robots_blocks_all', 'technical', 'critical', 'robots.txt shuts Google out of the whole site',
                        'robots.txt has "Disallow: /" for Google: no page can be read. If the site should be on Google, remove it now.', null);
                    $this->health('robots', 'robots.txt', 'fail', 'Blocks the whole site');
                } else {
                    $robots = new Robots((string) ($r['text'] ?? ''));
                    $blocked = [];
                    foreach ($pages as $u => $p) {
                        if (!$robots->allows($u)) {
                            $blocked[] = ['url' => $u, 'note' => null];
                        }
                    }
                    $this->many('robots_blocked_pages', 'technical', 'high', 'robots.txt blocks %d page(s) that are in the sitemap or get searches',
                        'Google may not read these pages. Remove the Disallow rule that matches them, or take them out of the sitemap.', $blocked);
                    if (empty($r['sitemaps'])) {
                        $this->add('robots_no_sitemap', 'technical', 'low', 'robots.txt does not name the sitemap', 'Add a line "Sitemap: https://.../sitemap.xml" so every search engine finds it.', null);
                    }
                    $this->health('robots', 'robots.txt', $blocked ? 'fail' : (empty($r['sitemaps']) ? 'warn' : 'pass'),
                        $blocked ? 'Blocks ' . count($blocked) . ' page(s)' : (empty($r['sitemaps']) ? 'Found, but it does not name the sitemap' : 'Found, lets Google in, names the sitemap'));
                }
            } else {
                $this->health('robots', 'robots.txt', 'unknown', 'Could not be read' . ($r['status'] ? ' (answers ' . $r['status'] . ')' : ''));
            }
        }

        $nf = $pr['notFound'] ?? null;
        if ($nf) {
            if (!empty($nf['soft404'])) {
                $this->add('soft_404', 'technical', 'medium', 'Missing pages answer "200 OK" (soft 404)',
                    'An address that does not exist (' . $nf['url'] . ') answers 200 instead of 404, so Google may keep dead and junk addresses as pages.', null, null, ['tested' => $nf['url'], 'status' => $nf['status']]);
            }
            $this->health('notfound', 'Missing pages answer 404', $nf['status'] === null ? 'unknown' : (!empty($nf['soft404']) ? 'fail' : 'pass'),
                $nf['status'] === null ? 'No answer' : 'A made-up address answers ' . $nf['status']);
        }

        $fav = $pr['favicon'] ?? null;
        if ($fav) {
            if ($fav['ok'] === false) {
                $this->add('favicon_missing', 'technical', 'low', 'No site icon (favicon)', 'Google shows the site icon beside every result on phones; the home page names none and /favicon.ico is missing. Add a square icon of 48×48 or larger.', null);
            }
            $this->health('favicon', 'Site icon', $fav['ok'] === false ? 'warn' : ($fav['ok'] === null ? 'unknown' : 'pass'), $fav['ok'] === false ? 'None' : ($fav['linked'] ? 'Named by the home page' : '/favicon.ico'));
        }
    }

    // ------------------------------------------------------------------ speed on phones

    private function speed(array $speed): void
    {
        $poor = $work = 0;
        foreach ($speed as $u => $m) {
            if (!is_array($m) || empty($m['verdict']) || $m['verdict'] === 'good') {
                continue;
            }
            $poor += $m['verdict'] === 'poor' ? 1 : 0;
            $work += $m['verdict'] === 'needs_work' ? 1 : 0;
            $this->add('core_web_vitals', 'technical', $m['verdict'] === 'poor' ? 'high' : 'medium',
                ($m['verdict'] === 'poor' ? 'Slow on phones' : 'Could be faster on phones') . ($m['score'] !== null ? ' (speed score ' . $m['score'] . ')' : ''),
                'On a phone this page ' . PageSpeed::describe($m) . ' (' . PageSpeed::whose($m) . ').'
                    . ($m['fixes'] ? ' What to fix first: ' . implode('; ', array_slice($m['fixes'], 0, 3)) . '.' : ''),
                $u, null, array_filter(['score' => $m['score'], 'lcp' => $m['lcp'], 'inp' => $m['inp'], 'cls' => $m['cls'], 'tbt' => $m['tbt'], 'source' => $m['source'], 'fixes' => $m['fixes']], fn ($v) => $v !== null && $v !== []));
        }
        if ($speed) {
            $n = count($speed);
            $this->health('speed', 'Speed on phones (Core Web Vitals)', $poor ? 'fail' : ($work ? 'warn' : 'pass'),
                $poor || $work ? $poor . ' slow, ' . $work . ' could be faster, of ' . $n . ' tested' : 'The ' . $n . ' page(s) tested are fast');
        }
    }

    // ------------------------------------------------------------------ keywords on their pages

    private function keywords(array $pages, iterable $keywords): void
    {
        $byNorm = [];
        foreach ($pages as $u => $p) {
            $byNorm[self::norm($u)] = $p;
        }
        foreach ($keywords as $k) {
            if (!$k->targetUrl) {
                continue;
            }
            $p = $byNorm[self::norm($k->targetUrl)] ?? null;
            if (!$p || !self::ok($p) || $p['noindex']) {
                continue;
            }
            $tokens = self::tokens((string) $k->keyword);
            if (!$tokens) {
                continue;
            }
            $sev = ((int) $k->volume >= 100 || ($k->position !== null && $k->position <= 20)) ? 'medium' : 'low';
            if (!self::contains((string) $p['title'], $tokens)) {
                $this->add('keyword_not_in_title', 'keywords', $sev, '"' . $k->keyword . '" is not in its page\'s title',
                    'The page you chose for this keyword has the title "' . trim((string) $p['title']) . '". The words people search should be in the title, near the start.', $k->targetUrl, $k->keyword, ['title' => $p['title'], 'volume' => $k->volume]);
            }
            if (!self::contains((string) $p['h1'], $tokens)) {
                $this->add('keyword_not_in_h1', 'keywords', 'low', '"' . $k->keyword . '" is not in its page\'s main heading',
                    'The H1 of the page you chose for this keyword is "' . trim((string) $p['h1']) . '". Say the search phrase (or close to it) in the main heading.', $k->targetUrl, $k->keyword, ['h1' => $p['h1']]);
            }
        }
    }

    /** "Best Beach Resorts in Batangas" -> ["best", "beach", "resorts", "batangas"] */
    public static function tokens(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter($words, fn ($w) => mb_strlen($w) > 1 && !in_array($w, self::STOP, true)));
    }

    /** Are all the words there (a plural "s" either way is fine)? */
    public static function contains(string $text, array $tokens): bool
    {
        $have = array_flip(self::tokens($text));
        foreach ($tokens as $t) {
            // "variety" and "varieties" too (2026-12-24: a page titled "Rice Varieties" did not say "rice variety")
            $alts = [$t, $t . 's', $t . 'es', preg_replace('/(es|s)$/u', '', $t), preg_replace('/(?<=[^aeiou])y$/u', 'ies', $t), preg_replace('/ies$/u', 'y', $t)];
            if (!array_filter($alts, fn ($a) => isset($have[$a]))) {
                return false;
            }
        }

        return true;
    }
}
