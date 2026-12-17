<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoSite;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;

/**
 * Reads a site's pages the way a search engine's first look does: the sitemap for the
 * addresses, then each page's status, title, meta description, H1s, canonical, robots
 * noindex, words, pictures without alt text, how long it took, and whether the links to
 * the site's own pages work. Never throws for one page: a page that fails is a result.
 */
final class Crawler
{
    private array $linkStatus = [];
    private int $linksChecked = 0;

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
            $seen[$u] = true;
        };

        // the pages Google shows most come first, then the sitemap
        foreach ($extra as $u) {
            $add((string) $u);
        }
        foreach ($this->sitemapUrls($site->sitemap(), 0) as $u) {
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
        try {
            $res = Http::timeout((int) config('seo.crawl.timeout', 15))->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])->get($url);
        } catch (\Throwable $e) {
            return [];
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
        if (stripos($body, '<sitemapindex') !== false) {
            $out = [];
            foreach (array_slice($locs, 0, 3) as $child) {
                $out = array_merge($out, $this->sitemapUrls(html_entity_decode($child), $depth + 1));
            }

            return $out;
        }

        return array_map('html_entity_decode', $locs);
    }

    /** Read one page. */
    public function page(string $url): array
    {
        $out = [
            'url' => $url, 'httpStatus' => null, 'title' => null, 'metaDescription' => null, 'h1' => null, 'h1Count' => 0,
            'canonical' => null, 'noindex' => false, 'words' => 0, 'imagesNoAlt' => 0, 'brokenLinks' => [], 'loadMs' => null,
            'bytes' => null, 'error' => null, 'internalLinks' => [],
        ];
        $t = microtime(true);
        try {
            $res = Http::timeout((int) config('seo.crawl.timeout', 15))->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])->get($url);
        } catch (\Throwable $e) {
            $out['error'] = 'Could not be opened: ' . mb_substr($e->getMessage(), 0, 150);
            $out['loadMs'] = (int) round((microtime(true) - $t) * 1000);

            return $out;
        }
        $out['loadMs'] = (int) round((microtime(true) - $t) * 1000);
        $out['httpStatus'] = $res->status();
        $html = (string) $res->body();
        $out['bytes'] = strlen($html);
        if (stripos((string) $res->header('X-Robots-Tag'), 'noindex') !== false) {
            $out['noindex'] = true;
        }
        if (!$res->successful() || $html === '') {
            return $out;
        }

        return array_merge($out, $this->read($html, $url, $out['noindex']));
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

        $host = SeoSite::hostOf($url);
        $links = [];
        foreach ($x->query('//a[@href]') as $a) {
            $abs = self::absolute(trim($a->getAttribute('href')), $url);
            if ($abs && SeoSite::hostOf($abs) === $host) {
                $links[preg_replace('/#.*$/', '', $abs)] = true;
            }
        }

        return [
            'title' => $title !== null ? mb_substr($title, 0, 300) : null,
            'metaDescription' => $desc !== null ? mb_substr($desc, 0, 500) : null,
            'h1' => $h1s->length ? mb_substr((string) $text($h1s->item(0)), 0, 300) : null,
            'h1Count' => min(255, $h1s->length),
            'canonical' => $canonical ? (self::absolute($canonical, $url) ?: $canonical) : null,
            'noindex' => $noindex || str_contains($robots, 'noindex'),
            'words' => $words,
            'imagesNoAlt' => min(65535, $noAlt),
            'internalLinks' => array_keys($links),
        ];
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
