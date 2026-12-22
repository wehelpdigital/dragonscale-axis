<?php

namespace App\Modules\SeoManager\Services\Checks;

use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Crawler;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Pictures and files that do not load (2026-12-23, the user: "run a process to check potential broken
 * images as well or resources. sometimes i noticed it happens"). Every check asks for each picture,
 * style file, script, font, video and share picture the pages read load (Crawler::files), once for the
 * whole site and a few at a time: a quick HEAD first, then a real GET with a browser's name and the page
 * as the referrer when the HEAD is refused or fails (some servers refuse HEAD; some give pictures to a
 * site's visitors but not to a robot). The fonts and background pictures named in the site's own style
 * files are asked for too.
 *
 * A file is broken when it answers an error, does not answer, or answers with a web page where a picture
 * or a file should be (many sites answer a missing file with their home page or a "not found" page with
 * status 200). DeepChecks turns what is broken into problems; PlanChecks asks again after a fix.
 */
final class PageFiles
{
    const CONCURRENCY = 6;
    const TIMEOUT = 10;
    /** The most a check spends asking (a slow website must not stop the check): what is left is asked next time. */
    const SECONDS = 150;
    const STYLE_FILES = 6;          // the site's own style files read for their fonts and pictures
    const PER_STYLE_FILE = 40;
    const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    const NOUN = ['image' => 'picture', 'style' => 'style file', 'script' => 'script', 'font' => 'font', 'media' => 'video or sound'];
    const HTML = ['text/html', 'application/xhtml+xml'];

    /**
     * Asks for the files of the pages read.
     *
     * @param array $pages url => Crawler::page() result (its facts.resources)
     * @param string[] $first files asked for before the rest (the ones broken last time), so the most a check asks never hides whether they were fixed
     * @return array{pages: array<string, array{broken: array, files: int, all: bool}>, used: array<string, true>, asked: array<string, true>, count: int, broken: int}
     */
    public static function check(SeoSite $site, array $pages, array $first = [], ?int $max = null): array
    {
        $max ??= max(20, (int) config('seo.crawl.max_files_checked', 300));
        $files = [];   // url => [kind, where, pages: [page => where]]
        $put = function (array $r, string $page, ?string $where = null) use (&$files) {
            $files[$r['url']] ??= ['kind' => $r['kind'], 'where' => $r['where'], 'pages' => []];
            $files[$r['url']]['pages'][$page] ??= $where ?? $r['where'];
        };
        foreach ($pages as $u => $p) {
            foreach ((array) ($p['facts']['resources'] ?? []) as $r) {
                if (!empty($r['url'])) {
                    $put($r, $u);
                }
            }
        }

        // the site's own style files: read once, their fonts and pictures belong to every page that loads them
        $seen = [];
        $own = array_filter(array_keys($files), fn ($f) => $files[$f]['kind'] === 'style' && $site->owns($f));
        foreach (array_slice(array_values($own), 0, self::STYLE_FILES) as $css) {
            $s = self::inStyle($css);
            $seen[$css] = self::judge($s['seen'], 'style');
            if ($seen[$css]['broken']) {
                $seen[$css] = self::judge(self::get($css, (string) array_key_first($files[$css]['pages'])), 'style');
            }
            foreach ($s['refs'] as $r) {
                foreach ($files[$css]['pages'] as $u => $w) {
                    $put($r, $u);
                }
            }
        }

        // what was broken last time first, then the site's own pictures, its files, then other websites'
        $first = array_flip($first);
        $rank = ['image' => 0, 'style' => 1, 'script' => 1, 'font' => 2, 'media' => 3];
        $order = array_keys($files);
        usort($order, fn ($a, $b) => [isset($first[$a]) ? 0 : 1, $site->owns($a) ? 0 : 1, $rank[$files[$a]['kind']] ?? 3, $a]
            <=> [isset($first[$b]) ? 0 : 1, $site->owns($b) ? 0 : 1, $rank[$files[$b]['kind']] ?? 3, $b]);
        $ask = [];
        foreach ($order as $f) {
            if (count($ask) + count($seen) >= $max) {
                break;
            }
            if (!isset($seen[$f])) {
                $ask[$f] = ['kind' => $files[$f]['kind'], 'referer' => (string) array_key_first($files[$f]['pages'])];
            }
        }
        $seen += self::look($ask);

        $out = [];
        foreach ($pages as $u => $p) {
            if (isset($p['facts']['resources'])) {
                $out[$u] = ['broken' => [], 'files' => 0, 'all' => true];
            }
        }
        $broken = 0;
        foreach ($files as $f => $x) {
            $r = $seen[$f] ?? null;
            if ($r && $r['broken']) {
                $broken++;
            }
            foreach ($x['pages'] as $u => $where) {
                if (!isset($out[$u])) {
                    continue;
                }
                $out[$u]['files']++;
                if (!$r) {
                    $out[$u]['all'] = false;
                } elseif ($r['broken'] && count($out[$u]['broken']) < 30) {
                    $out[$u]['broken'][] = ['url' => $f, 'kind' => $x['kind'], 'where' => $where, 'status' => (int) $r['status'], 'why' => $r['why']];
                }
            }
        }

        return ['pages' => $out, 'used' => array_fill_keys(array_keys($files), true), 'asked' => array_fill_keys(array_keys($seen), true), 'count' => count($seen), 'broken' => $broken];
    }

    /**
     * Asks for these files: url => [kind, referer (the page that loads it)]. Returns url => [status (0 = no
     * answer), type (its content type), broken, why (in words, null when it loads)]. Never throws.
     */
    public static function look(array $files, ?int $seconds = null): array
    {
        $until = microtime(true) + ($seconds ?? self::SECONDS);
        $out = self::heads(array_keys($files), $until);
        foreach ($out as $u => $r) {
            $kind = (string) ($files[$u]['kind'] ?? 'image');
            if (self::judge($r, $kind)['broken']) {
                if (microtime(true) > $until) {
                    unset($out[$u]);   // not sure without the browser's GET: asked next time
                    continue;
                }
                $out[$u] = self::get($u, $files[$u]['referer'] ?? null);   // a HEAD can be refused or answered wrongly: a browser's GET decides
            }
            $out[$u] = self::judge($out[$u], $kind);
        }

        return $out;
    }

    /** A file's address in a few words: "/images/x.webp" on the site, "cdn.example/x.jpg" elsewhere. */
    public static function name(string $url, ?SeoSite $site = null, int $max = 80): string
    {
        $p = parse_url($url) ?: [];
        $path = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
        $name = $site && $site->owns($url) ? $path : SeoSite::hostOf($url) . $path;

        return mb_strlen($name) > $max ? mb_substr($name, 0, $max - 1) . '…' : $name;
    }

    // ------------------------------------------------------------------ asking

    /** HEAD, a few at a time. */
    private static function heads(array $urls, float $until): array
    {
        $out = [];
        $ua = (string) config('seo.crawl.user_agent');
        foreach (array_chunk($urls, self::CONCURRENCY) as $chunk) {
            if (microtime(true) > $until) {
                break;
            }
            try {
                $res = Http::pool(function (Pool $pool) use ($chunk, $ua) {
                    foreach ($chunk as $k => $u) {
                        $pool->as('f' . $k)->timeout(self::TIMEOUT)->withHeaders(['User-Agent' => $ua])->withOptions(['allow_redirects' => ['max' => 5]])->head($u);
                    }
                });
                foreach ($chunk as $k => $u) {
                    $out[$u] = self::seen($res['f' . $k] ?? null);
                }
            } catch (\Throwable $e) {
                // one of them could not even be sent: each on its own
                foreach ($chunk as $u) {
                    try {
                        $out[$u] = self::seen(Http::timeout(self::TIMEOUT)->withHeaders(['User-Agent' => $ua])->withOptions(['allow_redirects' => ['max' => 5]])->head($u));
                    } catch (\Throwable $e2) {
                        $out[$u] = self::seen($e2);
                    }
                }
            }
        }

        return $out;
    }

    /** A browser's GET of the first bytes, with the page as the referrer. */
    private static function get(string $url, ?string $referer): array
    {
        try {
            return self::seen(Http::timeout(self::TIMEOUT)
                ->withHeaders(array_filter(['User-Agent' => self::BROWSER, 'Accept' => '*/*', 'Referer' => $referer ?: null, 'Range' => 'bytes=0-2047']))
                ->withOptions(['allow_redirects' => ['max' => 5], 'stream' => true])->get($url));
        } catch (\Throwable $e) {
            return self::seen($e);
        }
    }

    private static function seen($r): array
    {
        if ($r instanceof Response) {
            $type = strtolower(trim(explode(';', (string) $r->header('Content-Type'))[0]));

            return ['status' => $r->status(), 'type' => $type !== '' ? $type : null];
        }

        return ['status' => 0, 'type' => null, 'error' => $r instanceof \Throwable ? mb_substr($r->getMessage(), 0, 150) : null];
    }

    private static function judge(array $r, string $kind): array
    {
        $s = (int) $r['status'];
        $why = match (true) {
            $s === 0 => 'does not answer',
            $s === 401 || $s === 403 => 'is refused (' . $s . ')',
            $s === 404 || $s === 410 => 'is not there (' . $s . ')',
            $s >= 400 => 'answers ' . $s,
            $s >= 200 && $s < 300 && in_array($r['type'] ?? null, self::HTML, true) => 'answers with a web page, not the ' . (self::NOUN[$kind] ?? 'file'),
            default => null,
        };

        return $r + ['broken' => $why !== null, 'why' => $why];
    }

    /** One of the site's style files: how it answered, and the fonts, pictures and style files it names. */
    private static function inStyle(string $css): array
    {
        try {
            $r = Http::timeout(self::TIMEOUT)->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])->withOptions(['allow_redirects' => ['max' => 5]])->get($css);
        } catch (\Throwable $e) {
            return ['seen' => self::seen($e), 'refs' => []];
        }
        $seen = self::seen($r);
        if (!$r->successful() || in_array($seen['type'], self::HTML, true)) {
            return ['seen' => $seen, 'refs' => []];
        }
        $body = substr((string) $r->body(), 0, 800000);
        $file = basename((string) parse_url($css, PHP_URL_PATH)) ?: 'the style file';
        preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)|@import\s+([\'"])([^\'"]+)\3/i', $body, $m, PREG_SET_ORDER);
        $refs = [];
        foreach ($m as $x) {
            $u = trim(($x[2] ?? '') !== '' ? $x[2] : ($x[4] ?? ''));
            if ($u === '' || preg_match('#^(data:|about:|\#)#i', $u)) {
                continue;
            }
            $abs = Crawler::absolute($u, $css);
            if (!$abs || !preg_match('#^https?://#i', $abs)) {
                continue;
            }
            $abs = Crawler::tidy($abs);
            $kind = preg_match('/\.(woff2?|ttf|otf|eot)(\?|$)/i', $abs) ? 'font' : (preg_match('/\.css(\?|$)/i', $abs) || ($x[4] ?? '') !== '' ? 'style' : 'image');
            $refs[$abs] ??= ['url' => $abs, 'kind' => $kind, 'where' => ['font' => 'font', 'style' => 'style file', 'image' => 'background picture'][$kind] . ' (named in ' . $file . ')'];
            if (count($refs) >= self::PER_STYLE_FILE) {
                break;
            }
        }

        return ['seen' => $seen, 'refs' => array_values($refs)];
    }
}
