<?php

namespace App\Modules\SeoManager\Services\Checks;

use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Support\Facades\Http;

/**
 * The checks of the site as a whole, a handful of requests: robots.txt, the http:// address
 * (it should send people to https://), the other host (www. or not: it should send people to
 * the main one), an address that does not exist (it should answer 404, not 200: a "soft 404"),
 * and /favicon.ico when the home page names no icon. A request that fails says "unknown",
 * never "broken": only what was seen is reported.
 */
final class SiteProbe
{
    public static function run(SeoSite $site, bool $homeHasIcon): array
    {
        $root = rtrim(SeoSite::normalUrl($site->url), '/');
        $p = parse_url($root);
        $scheme = strtolower($p['scheme'] ?? 'https');
        $host = strtolower($p['host'] ?? $site->host);
        $out = ['root' => $root, 'https' => $scheme === 'https'];

        // robots.txt
        $r = self::get($root . '/robots.txt');
        $out['robots'] = ['status' => $r['status'], 'error' => $r['error']];
        if ($r['status'] !== null && $r['status'] >= 200 && $r['status'] < 300 && trim($r['body']) !== '' && !preg_match('/^\s*</', $r['body'])) {
            $robots = new Robots($r['body']);
            $out['robots'] += ['found' => true, 'blocksAll' => $robots->blocksAll(), 'sitemaps' => $robots->sitemaps(), 'text' => mb_substr($r['body'], 0, 20000)];
        } else {
            $out['robots']['found'] = $r['status'] !== null && $r['status'] >= 400 && $r['status'] < 500 ? false : null;   // 404 = none; 5xx / no answer = unknown
        }

        // http:// -> https://
        if ($scheme === 'https') {
            $h = self::get('http://' . $host . '/', false);
            $to = (string) ($h['location'] ?? '');
            $out['httpRedirect'] = [
                'status' => $h['status'],
                'location' => $to,
                'ok' => $h['status'] === null ? null : ($h['status'] >= 300 && $h['status'] < 400 && str_starts_with(strtolower($to), 'https://')),
                'permanent' => in_array($h['status'], [301, 308], true),
            ];
        }

        // www. or not: the other one should send people here
        $other = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
        $o = self::get($scheme . '://' . $other . '/', false);
        $out['otherHost'] = [
            'host' => $other,
            'status' => $o['status'],
            'location' => $o['location'] ?? null,
            'duplicate' => $o['status'] !== null && $o['status'] >= 200 && $o['status'] < 300,
        ];

        // an address that cannot exist
        $made = $root . '/axis-seo-check-' . substr(sha1($host . date('Y-m-d')), 0, 10) . '-not-a-page';
        $n = self::get($made);
        $out['notFound'] = ['url' => $made, 'status' => $n['status'], 'soft404' => $n['status'] !== null && $n['status'] >= 200 && $n['status'] < 300];

        // the icon Google shows beside the site's results
        if (!$homeHasIcon) {
            $f = self::get($root . '/favicon.ico');
            $out['favicon'] = ['linked' => false, 'icoStatus' => $f['status'], 'ok' => $f['status'] !== null ? ($f['status'] >= 200 && $f['status'] < 300) : null];
        } else {
            $out['favicon'] = ['linked' => true, 'ok' => true];
        }

        return $out;
    }

    /** One GET, following redirects or not. Never throws. */
    private static function get(string $url, bool $follow = true): array
    {
        try {
            $res = Http::timeout((int) config('seo.crawl.timeout', 15))->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent')])
                ->withOptions(['allow_redirects' => $follow ? ['max' => 5] : false])->get($url);

            return ['status' => $res->status(), 'body' => (string) $res->body(), 'location' => $res->header('Location'), 'error' => null];
        } catch (\Throwable $e) {
            return ['status' => null, 'body' => '', 'location' => null, 'error' => mb_substr($e->getMessage(), 0, 150)];
        }
    }
}
