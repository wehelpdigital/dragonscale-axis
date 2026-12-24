<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Checks\StructuredData;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;

/**
 * Reads a site's pages the way a search engine's first look does: the sitemap for the
 * addresses, then each page's status (and the redirects on the way), title, meta description,
 * H1s, canonical, robots noindex, words, pictures without alt text, how long it took, whether
 * the links to the site's own pages work, and the "facts" the deeper checks use: structured
 * data, Open Graph, language, viewport, hreflang, heading order, picture sizes, scripts that
 * hold up the page, mixed content, the links' kinds and every picture and file the page loads
 * (for Checks\PageFiles, which asks whether they load). Never throws for one page: a page that
 * fails is a result.
 */
final class Crawler
{
    private array $linkStatus = [];
    private int $linksChecked = 0;

    /** What the sitemap gave: its address, its answer, how many addresses. */
    public array $sitemap = ['url' => null, 'status' => null, 'ok' => false, 'count' => 0, 'error' => null];

    /** The addresses that came from the sitemap (url => true). */
    public array $fromSitemap = [];

    /** Also give each page's text ('text': everything a visitor reads, menus and footers too). Off for a check: it is not kept. */
    public bool $keepText = false;

    /** The pictures and files of one page that are asked for, at most (Checks\PageFiles). */
    const FILES_PER_PAGE = 80;

    /** Trackers' and ads' scripts and pixels: not the site's pictures or files, and they answer robots oddly. */
    const TRACKERS = ['google-analytics.com', 'googletagmanager.com', 'doubleclick.net', 'googlesyndication.com', 'googleadservices.com', 'facebook.net', 'facebook.com',
        'hotjar.com', 'clarity.ms', 'bat.bing.com', 'analytics.tiktok.com', 'cloudflareinsights.com'];

    const GENERIC_ANCHORS = ['click here', 'here', 'read more', 'more', 'learn more', 'click', 'this', 'this link', 'link', 'see more', 'more info', 'details', 'go', 'continue'];

    /** Up to $limit page addresses: the sitemap's (a sitemap index is followed, three files deep at most). */
    public function urls(SeoSite $site, int $limit, array $extra = []): array
    {
        $seen = [];
        $add = function (string $u) use (&$seen, $site, $limit) {
            $u = trim(html_entity_decode($u));
            if ($u === '' || count($seen) >= $limit || !preg_match('#^https?://#i', $u) || !$site->owns($u)) {
                return;
            }
            $u = preg_replace('/#.*$/', '', $u);
            // "https://x.ph" is the home page "https://x.ph/" (a browser always asks for "/"): one page, not two
            // (2026-12-24: anee.io's sitemap named the bare host and Search Console the slash, so the home page was
            // read twice and "shared" its own title and description).
            if (preg_match('#^https?://[^/?]+$#i', $u)) {
                $u .= '/';
            }
            $seen[$u] = true;
        };

        // the pages Google shows most come first, then the sitemap
        foreach ($extra as $u) {
            $add((string) $u);
        }
        foreach ($this->sitemapUrls($site->sitemap(), 0) as $u) {
            $this->fromSitemap[preg_replace('/#.*$/', '', trim(html_entity_decode($u)))] = true;
            $add($u);
            if (count($seen) >= $limit) {
                break;
            }
        }
        if (!$seen) {
            $add(rtrim($site->url, '/') . '/');
        }

        return array_keys($seen);
    }

    private function sitemapUrls(string $url, int $depth): array
    {
        if ($depth > 2) {
            return [];
        }
        if ($depth === 0) {
            $this->sitemap['url'] = $url;
        }
        try {
            $res = Http::timeout((int) config('seo.crawl.timeout', 15))->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])->get($url);
        } catch (\Throwable $e) {
            if ($depth === 0) {
                $this->sitemap['error'] = mb_substr($e->getMessage(), 0, 150);
            }

            return [];
        }
        if ($depth === 0) {
            $this->sitemap['status'] = $res->status();
        }
        if (!$res->successful()) {
            return [];
        }
        $body = (string) $res->body();
        if (str_starts_with($body, "\x1f\x8b")) {
            $body = (string) @gzdecode($body);
        }
        preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $body, $m);
        $locs = $m[1] ?? [];
        if ($depth === 0) {
            $this->sitemap['ok'] = (bool) preg_match('/<(urlset|sitemapindex)\b/i', $body);
            if (!$this->sitemap['ok']) {
                $this->sitemap['error'] = 'It is not a sitemap (no <urlset> or <sitemapindex>).';
            }
        }
        if (stripos($body, '<sitemapindex') !== false) {
            $out = [];
            foreach (array_slice($locs, 0, 3) as $child) {
                $out = array_merge($out, $this->sitemapUrls(html_entity_decode($child), $depth + 1));
            }

            if ($depth === 0) {
                $this->sitemap['count'] = count($out);
            }

            return $out;
        }
        if ($depth === 0) {
            $this->sitemap['count'] = count($locs);
        }

        return array_map('html_entity_decode', $locs);
    }

    /** Read one page. */
    public function page(string $url): array
    {
        $out = [
            'url' => $url, 'httpStatus' => null, 'title' => null, 'metaDescription' => null, 'h1' => null, 'h1Count' => 0,
            'canonical' => null, 'noindex' => false, 'words' => 0, 'imagesNoAlt' => 0, 'brokenLinks' => [], 'loadMs' => null,
            'bytes' => null, 'error' => null, 'internalLinks' => [], 'facts' => ['redirects' => 0, 'finalUrl' => null],
        ];
        $t = microtime(true);
        try {
            $res = Http::timeout((int) config('seo.crawl.timeout', 15))->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])
                ->withOptions(['allow_redirects' => ['max' => 10, 'track_redirects' => true]])->get($url);
        } catch (\Throwable $e) {
            $out['error'] = 'Could not be opened: ' . mb_substr($e->getMessage(), 0, 150);
            $out['loadMs'] = (int) round((microtime(true) - $t) * 1000);

            return $out;
        }
        $out['loadMs'] = (int) round((microtime(true) - $t) * 1000);
        $out['httpStatus'] = $res->status();
        // the addresses it went through (Guzzle keeps them when it follows redirects)
        $hops = array_values(array_filter((array) ($res->headers()['X-Guzzle-Redirect-History'] ?? [])));
        $out['facts']['redirects'] = count($hops);
        $out['facts']['finalUrl'] = $hops ? (string) end($hops) : null;
        if ($hops && $res->successful()) {
            $out['redirectedTo'] = (string) end($hops);
        }
        $html = (string) $res->body();
        $out['bytes'] = strlen($html);
        if (stripos((string) $res->header('X-Robots-Tag'), 'noindex') !== false) {
            $out['noindex'] = true;
        }
        if (!$res->successful() || $html === '') {
            return $out;
        }
        $read = $this->read($html, $out['facts']['finalUrl'] ?: $url, $out['noindex']);
        $read['facts'] = $out['facts'] + $read['facts'];

        return array_merge($out, $read);
    }

    /** The SEO facts of one HTML page. */
    public function read(string $html, string $url, bool $noindex = false): array
    {
        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $x = new DOMXPath($dom);

        $text = fn ($n) => $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent)) : null;
        $attr = function (string $q, string $a) use ($x) {
            $n = $x->query($q)->item(0);

            return $n ? trim((string) $n->getAttribute($a)) : null;
        };

        $title = $text($x->query('//head/title')->item(0) ?: $x->query('//title')->item(0));
        $desc = $attr('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]', 'content');
        $robots = strtolower((string) $attr('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="robots"]', 'content'));
        $canonical = $attr('//link[translate(@rel,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="canonical"]', 'href');
        $h1s = $x->query('//h1');
        // read now: an h1 inside a <header> is taken out with it below, and a removed node cannot be read (2026-12-24)
        $h1 = $h1s->length ? mb_substr((string) $text($h1s->item(0)), 0, 300) : null;
        $h1Count = min(255, $h1s->length);

        // the deeper checks' facts, read before scripts, navigation and footers are taken out
        $facts = $this->facts($x, $url);
        $host = SeoSite::hostOf($url);
        $links = [];
        foreach ($x->query('//a[@href]') as $a) {
            $abs = self::absolute(trim($a->getAttribute('href')), $url);
            if ($abs && SeoSite::hostOf($abs) === $host) {
                $links[preg_replace('/#.*$/', '', $abs)] = true;
            }
        }

        $all = null;
        if ($this->keepText) {
            $parts = [];
            foreach ($x->query('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript)]') as $n) {
                $parts[] = $n->nodeValue;
            }
            $all = mb_substr(trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts))), 0, 200000);
        }

        // words of the visible text (scripts, styles, navigation and footers left out)
        foreach (['//script', '//style', '//noscript', '//nav', '//footer', '//header', '//svg'] as $q) {
            foreach (iterator_to_array($x->query($q)) as $n) {
                $n->parentNode && $n->parentNode->removeChild($n);
            }
        }
        $body = $x->query('//body')->item(0);
        $words = $body ? count(preg_split('/\s+/u', trim((string) $text($body)), -1, PREG_SPLIT_NO_EMPTY)) : 0;

        $noAlt = 0;
        foreach ($x->query('//img') as $img) {
            if (!$img->hasAttribute('alt') || trim($img->getAttribute('alt')) === '') {
                $noAlt++;
            }
        }

        return [
            'title' => $title !== null ? mb_substr($title, 0, 300) : null,
            'metaDescription' => $desc !== null ? mb_substr($desc, 0, 500) : null,
            'h1' => $h1,
            'h1Count' => $h1Count,
            'canonical' => $canonical ? (self::absolute($canonical, $url) ?: $canonical) : null,
            'noindex' => $noindex || str_contains($robots, 'noindex'),
            'words' => $words,
            'imagesNoAlt' => min(65535, $noAlt),
            'internalLinks' => array_keys($links),
            'facts' => $facts,
        ] + ($all !== null ? ['text' => $all] : []);
    }

    /** Structured data, social tags, language, viewport, hreflang, headings, pictures, scripts, mixed content, links. */
    private function facts(DOMXPath $x, string $url): array
    {
        $lower = 'translate(%s,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")';
        $meta = function (string $attr, string $value) use ($x, $lower): ?string {
            $n = $x->query('//meta[' . sprintf($lower, '@' . $attr) . '="' . $value . '"]')->item(0);
            $v = $n ? trim((string) $n->getAttribute('content')) : '';

            return $v !== '' ? $v : null;
        };

        $jsonLd = [];
        foreach ($x->query('//script[' . sprintf($lower, '@type') . '="application/ld+json"]') as $n) {
            $jsonLd[] = (string) $n->textContent;
        }
        $micro = [];
        foreach ($x->query('//*[@itemtype]') as $n) {
            foreach (preg_split('/\s+/', trim((string) $n->getAttribute('itemtype'))) as $t) {
                if ($t !== '') {
                    $micro[] = $t;
                }
            }
        }

        $hreflang = [];
        foreach ($x->query('//link[@hreflang]') as $n) {
            if (count($hreflang) < 30) {
                $hreflang[] = ['lang' => trim((string) $n->getAttribute('hreflang')), 'href' => self::absolute(trim((string) $n->getAttribute('href')), $url) ?? ''];
            }
        }

        // heading order: H2 straight to H4 skips a level; a heading with no words says nothing
        $skips = [];
        $empty = 0;
        $prev = 0;
        foreach ($x->query('//h1|//h2|//h3|//h4|//h5|//h6') as $h) {
            $level = (int) substr(strtolower($h->nodeName), 1);
            if ($prev > 0 && $level > $prev + 1) {
                $skips['H' . $prev . ' → H' . $level] = true;
            }
            $prev = $level;
            $words = trim(preg_replace('/\s+/u', ' ', (string) $h->textContent));
            $alt = $x->query('.//img[@alt!=""]', $h)->length;
            if ($words === '' && !$alt) {
                $empty++;
            }
        }

        $images = 0;
        $noSize = 0;
        foreach ($x->query('//img') as $img) {
            $src = trim((string) ($img->getAttribute('src') ?: $img->getAttribute('data-src')));
            if ($src === '' || str_starts_with($src, 'data:')) {
                continue;
            }
            $images++;
            $style = strtolower((string) $img->getAttribute('style'));
            if ((!$img->hasAttribute('width') || !$img->hasAttribute('height')) && !(str_contains($style, 'width') && str_contains($style, 'height')) && !str_contains($style, 'aspect-ratio')) {
                $noSize++;
            }
        }

        $blocking = 0;
        foreach ($x->query('//head/script[@src]') as $sc) {
            $type = strtolower(trim((string) $sc->getAttribute('type')));
            if (!$sc->hasAttribute('async') && !$sc->hasAttribute('defer') && $type !== 'module') {
                $blocking++;
            }
        }

        $mixed = [];
        if (str_starts_with(strtolower($url), 'https://')) {
            $q = '//img/@src|//script/@src|//iframe/@src|//source/@src|//video/@src|//audio/@src|//embed/@src|//object/@data|//link[' . sprintf($lower, '@rel') . '="stylesheet"]/@href';
            foreach ($x->query($q) as $a) {
                $v = trim((string) $a->value);
                if (stripos($v, 'http://') === 0 && count($mixed) < 10) {
                    $mixed[$v] = true;
                }
            }
        }

        $host = SeoSite::hostOf($url);
        $internal = [];
        $nofollow = 0;
        $generic = [];
        $genericCount = 0;
        foreach ($x->query('//a[@href]') as $a) {
            $abs = self::absolute(trim($a->getAttribute('href')), $url);
            if (!$abs) {
                continue;
            }
            $mine = SeoSite::hostOf($abs) === $host;
            if ($mine) {
                $internal[preg_replace('/#.*$/', '', $abs)] = true;
                if (str_contains(strtolower((string) $a->getAttribute('rel')), 'nofollow')) {
                    $nofollow++;
                }
            }
            $anchor = mb_strtolower(trim(preg_replace('/[\s»«→›‹>.!:]+/u', ' ', (string) $a->textContent)));
            if ($anchor !== '' && in_array($anchor, self::GENERIC_ANCHORS, true) && !$x->query('.//img[@alt!=""]', $a)->length && trim((string) $a->getAttribute('aria-label')) === '') {
                $genericCount++;
                $generic[$anchor] = true;
            }
        }

        $icon = $x->query('//link[contains(' . sprintf($lower, '@rel') . ',"icon")]')->length > 0;
        $lang = $x->query('//html/@lang')->item(0);

        return [
            'lang' => $lang ? (trim((string) $lang->value) ?: null) : null,
            'viewport' => $meta('name', 'viewport') !== null,
            'canonicalCount' => $x->query('//link[' . sprintf($lower, '@rel') . '="canonical"]')->length,
            'og' => ['title' => $meta('property', 'og:title') !== null, 'description' => $meta('property', 'og:description') !== null, 'image' => $meta('property', 'og:image') !== null],
            'twitterCard' => $meta('name', 'twitter:card') !== null,
            'hreflang' => $hreflang,
            'schema' => StructuredData::check($jsonLd, $micro),
            'headings' => ['skips' => array_keys($skips), 'empty' => $empty],
            'images' => $images,
            'imagesNoSize' => $noSize,
            'blockingScripts' => $blocking,
            'mixed' => array_keys($mixed),
            'links' => ['internal' => count($internal), 'nofollow' => $nofollow, 'generic' => array_slice(array_keys($generic), 0, 6), 'genericCount' => $genericCount],
            'favicon' => $icon,
            'resources' => $this->files($x, $url, $jsonLd),
        ];
    }

    /**
     * The pictures and files the page loads: [url, kind (image | style | script | font | media), where
     * (in words)], at most FILES_PER_PAGE, the pictures people see first. A lazy-loaded picture counts by
     * its data-src; trackers' scripts and pixels, and pictures inside <noscript>, are left out.
     */
    private function files(DOMXPath $x, string $url, array $jsonLd): array
    {
        $base = $url;
        $b = $x->query('//base[@href]')->item(0);
        if ($b && ($abs = self::absolute(trim((string) $b->getAttribute('href')), $url))) {
            $base = $abs;
        }
        $out = [];
        $add = function (?string $raw, string $kind, string $where) use (&$out, $base) {
            $raw = trim(html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5));
            if ($raw === '' || count($out) >= self::FILES_PER_PAGE || preg_match('#^(data:|blob:|about:|javascript:|\#|\{\{|\$\{|<)#i', $raw)) {
                return;
            }
            $abs = self::absolute($raw, $base);
            if (!$abs || !preg_match('#^https?://[^/?\#\s]+#i', $abs)) {
                return;
            }
            $abs = self::tidy($abs);
            $host = SeoSite::hostOf($abs);
            foreach (self::TRACKERS as $t) {
                if ($host === $t || str_ends_with($host, '.' . $t)) {
                    return;
                }
            }
            $out[$abs] ??= ['url' => $abs, 'kind' => $kind, 'where' => $where];
        };
        $attr = fn (\DOMElement $n, string ...$names) => array_reduce($names, fn ($v, $a) => $v !== '' ? $v : trim((string) $n->getAttribute($a)), '');

        // the pictures people see
        foreach ($x->query('//img[not(ancestor::noscript)]') as $img) {
            $src = trim((string) $img->getAttribute('src'));
            if ($src !== '' && !str_starts_with(strtolower($src), 'data:')) {
                $add($src, 'image', 'picture');
            }
            $add($attr($img, 'data-src', 'data-lazy-src', 'data-original'), 'image', 'picture');
            foreach (self::srcset($attr($img, 'srcset', 'data-srcset')) as $u) {
                $add($u, 'image', 'picture (one of its sizes)');
            }
        }
        foreach ($x->query('//picture/source') as $s) {
            foreach (self::srcset($attr($s, 'srcset', 'data-srcset')) as $u) {
                $add($u, 'image', 'picture (one of its sizes)');
            }
        }
        foreach ($x->query('//video[@poster]') as $v) {
            $add($v->getAttribute('poster'), 'image', 'video poster');
        }
        foreach ($x->query('//*[@style]') as $n) {
            if (preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', (string) $n->getAttribute('style'), $m)) {
                foreach ($m[2] as $u) {
                    $add($u, 'image', 'background picture');
                }
            }
        }

        // what makes the page look and work
        foreach ($x->query('//link[@href]') as $l) {
            $rel = preg_split('/\s+/', strtolower(trim((string) $l->getAttribute('rel'))));
            $href = (string) $l->getAttribute('href');
            if (in_array('stylesheet', $rel, true)) {
                $add($href, 'style', 'style file');
            } elseif (array_intersect(['icon', 'apple-touch-icon', 'apple-touch-icon-precomposed'], $rel)) {
                $add($href, 'image', 'site icon');
            } elseif (in_array('preload', $rel, true)) {
                $as = strtolower(trim((string) $l->getAttribute('as')));
                $kind = ['style' => 'style', 'script' => 'script', 'font' => 'font', 'image' => 'image'][$as] ?? null;
                if ($kind) {
                    $add($href, $kind, $kind === 'font' ? 'font' : 'file loaded early (preload)');
                }
            }
        }
        foreach ($x->query('//script[@src]') as $s) {
            $add($s->getAttribute('src'), 'script', 'script');
        }
        foreach ($x->query('//style') as $s) {
            if (preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', (string) $s->textContent, $m)) {
                foreach (array_slice($m[2], 0, 10) as $u) {
                    $font = (bool) preg_match('/\.(woff2?|ttf|otf|eot)(\?|#|$)/i', $u);
                    $add($u, $font ? 'font' : 'image', $font ? 'font' : 'background picture');
                }
            }
        }
        foreach ($x->query('//video[@src]|//video/source[@src]|//audio[@src]|//audio/source[@src]') as $m) {
            $add($m->getAttribute('src'), 'media', str_contains($m->getNodePath() ?? '', 'audio') ? 'audio' : 'video');
        }

        // what shows when the page is shared, and on Google
        $lower = 'translate(%s,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")';
        foreach (['og:image' => 'property', 'og:image:secure_url' => 'property', 'twitter:image' => 'name'] as $tag => $by) {
            foreach ($x->query('//meta[' . sprintf($lower, '@' . $by) . '="' . $tag . '"]') as $n) {
                $add($n->getAttribute('content'), 'image', 'share picture (' . ($tag === 'twitter:image' ? 'twitter:image' : 'og:image') . ')');
            }
        }
        foreach ($jsonLd as $j) {
            preg_match_all('/"(?:image|logo|thumbnailUrl)"\s*:\s*\[?\s*"((?:\\\\.|[^"\\\\])+)"/', $j, $m);
            foreach (array_slice($m[1], 0, 5) as $u) {
                $u = json_decode('"' . $u . '"');
                if (is_string($u)) {
                    $add($u, 'image', 'picture in the structured data');
                }
            }
        }

        return array_values($out);
    }

    /** The addresses of a srcset ("a.jpg 1x, b.jpg 2x"), the way a browser reads it (an address may hold commas). */
    public static function srcset(string $v): array
    {
        $out = [];
        $n = strlen($v);
        $i = 0;
        while ($i < $n && count($out) < 8) {
            while ($i < $n && (ctype_space($v[$i]) || $v[$i] === ',')) {
                $i++;
            }
            $start = $i;
            while ($i < $n && !ctype_space($v[$i])) {
                $i++;
            }
            $u = substr($v, $start, $i - $start);
            if ($u === '') {
                break;
            }
            if (str_ends_with($u, ',')) {
                $out[] = rtrim($u, ',');
                continue;
            }
            $out[] = $u;
            while ($i < $n && $v[$i] !== ',') {   // its width or density
                $i++;
            }
        }

        return array_values(array_filter($out, 'strlen'));
    }

    /** An address as a browser asks for it: no #part, spaces as %20, "/a/../b" as "/b". */
    public static function tidy(string $abs): string
    {
        $abs = str_replace(' ', '%20', (string) preg_replace('/#.*$/s', '', trim($abs)));
        $p = parse_url($abs);
        if (!$p || empty($p['host']) || empty($p['path']) || !preg_match('#/\.\.?(/|$)#', $p['path'])) {
            return $abs;
        }
        $segs = [];
        foreach (explode('/', $p['path']) as $s) {
            if ($s === '.') {
                continue;
            }
            if ($s === '..') {
                if (count($segs) > 1) {
                    array_pop($segs);
                }
                continue;
            }
            $segs[] = $s;
        }
        $path = implode('/', $segs);

        return ($p['scheme'] ?? 'https') . '://' . $p['host'] . (!empty($p['port']) ? ':' . $p['port'] : '') . ($path === '' ? '/' : $path) . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /** Check up to config seo.crawl.max_links_checked of a page's links to the site's own pages. */
    public function brokenLinks(array $links, array $knownGood = []): array
    {
        $max = (int) config('seo.crawl.max_links_checked', 60);
        $broken = [];
        foreach ($links as $l) {
            if (isset($knownGood[$l])) {
                continue;
            }
            if (!array_key_exists($l, $this->linkStatus)) {
                if ($this->linksChecked >= $max) {
                    continue;
                }
                $this->linksChecked++;
                try {
                    $r = Http::timeout(10)->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])->head($l);
                    $code = $r->status();
                    if ($code === 405 || $code === 403) {   // some servers refuse HEAD
                        $code = Http::timeout(10)->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])->get($l)->status();
                    }
                } catch (\Throwable $e) {
                    $code = 0;
                }
                $this->linkStatus[$l] = $code;
            }
            $code = $this->linkStatus[$l];
            if ($code === 0 || $code >= 400) {
                $broken[] = ['url' => $l, 'status' => $code];
            }
        }

        return array_slice($broken, 0, 20);
    }

    public static function absolute(string $href, string $base): ?string
    {
        if ($href === '' || preg_match('#^(mailto:|tel:|javascript:|data:|\#)#i', $href)) {
            return null;
        }
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        $b = parse_url($base);
        if (!$b || empty($b['host'])) {
            return null;
        }
        $root = ($b['scheme'] ?? 'https') . '://' . $b['host'] . (!empty($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($href, '//')) {
            return ($b['scheme'] ?? 'https') . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $root . $href;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');

        return $root . $dir . $href;
    }
}
