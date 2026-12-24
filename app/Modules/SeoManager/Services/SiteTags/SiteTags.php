<?php

namespace App\Modules\SeoManager\Services\SiteTags;

use App\Modules\SeoManager\Models\SeoSite;
use Illuminate\Support\Facades\Http;

/**
 * SEO Manager > Settings > Analytics and search verification (2026-12-24): what each website carries in its pages,
 * set in one place. for() picks the website's store; check() reads the live home page and says what is there.
 * Reading a page is a plain request: no script runs, so Google Analytics counts nothing.
 */
final class SiteTags
{
    public static function for(SeoSite $site): ?SiteTagStore
    {
        return match ($site->businessKey) {
            'anee' => new AneeTags($site),
            'touristguideph' => new TouristGuideTags($site),
            default => null,
        };
    }

    /** @return array{ok: bool, message: string, url: string, status: int, lines: list<array{label: string, state: string, detail: string}>} */
    public static function check(SeoSite $site, SiteTagStore $store): array
    {
        $url = rtrim($site->url, '/') . '/';
        try {
            $res = Http::timeout(20)->withHeaders(['User-Agent' => (string) config('seo.crawl.user_agent'), 'Accept' => 'text/html'])->get($url);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'The home page did not answer: ' . $e->getMessage(), 'url' => $url, 'status' => 0, 'lines' => []];
        }
        $final = (string) ($res->effectiveUri() ?? $url);
        if (!$res->successful()) {
            return ['ok' => false, 'message' => 'The home page answered ' . $res->status() . ', so it could not be read.', 'url' => $final, 'status' => $res->status(), 'lines' => []];
        }
        $html = (string) $res->body();
        $metas = self::metas($html);

        $lines = [];
        foreach ($store->expected() as $e) {
            [$label, $kind] = $e;
            $found = $kind === 'meta'
                ? in_array($e[3], $metas[strtolower($e[2])] ?? [], true)
                : (str_contains($html, $e[2]) || str_contains($html, str_replace('/', '\/', $e[2])));
            $lines[] = ['label' => $label, 'state' => $found ? 'ok' : 'missing', 'detail' => $found ? 'On the page.' : 'Not on the page yet.'];
        }
        $gsc = (string) $site->gscProperty;
        if (str_starts_with($gsc, 'sc-domain:') && !collect($store->expected())->contains(fn ($e) => ($e[2] ?? '') === 'google-site-verification')) {
            $lines[] = ['label' => 'Google Search Console', 'state' => 'info', 'detail' => 'A Domain property (' . $gsc . '), proven by a DNS record, which a page cannot show.' . ($site->gscStatus === 'ok' ? ' SEO Manager reads it, so it works.' : '')];
        }
        $lines = array_merge($lines, $store->liveExtra());

        $missing = count(array_filter($lines, fn ($l) => $l['state'] === 'missing'));
        $message = $lines === []
            ? 'The page was read. Nothing is set to look for.'
            : ($missing ? $missing . ' of ' . count($lines) . ' things are not right yet: see the list.' : 'Everything set here is on the live site.');

        return ['ok' => $missing === 0, 'message' => $message, 'url' => $final, 'status' => $res->status(), 'lines' => $lines];
    }

    /** meta name or property (lower case) => its contents */
    private static function metas(string $html): array
    {
        $out = [];
        preg_match_all('~<meta\b[^>]*>~i', $html, $tags);
        foreach ($tags[0] as $tag) {
            preg_match_all('~\b(name|property|content)\s*=\s*(["\'])(.*?)\2~is', $tag, $m, PREG_SET_ORDER);
            $a = [];
            foreach ($m as $x) {
                $a[strtolower($x[1])] = html_entity_decode($x[3], ENT_QUOTES);
            }
            $key = $a['name'] ?? $a['property'] ?? null;
            if ($key !== null && isset($a['content'])) {
                $out[strtolower($key)][] = $a['content'];
            }
        }

        return $out;
    }
}
