<?php

namespace App\Services\Studio;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * A link's preview for a link post (2026-12-18, the user: "have a feature to be able to
 * share a link or a youtube video ... when i just share a link or schedule to post it, it
 * does not auto create the preview of it in the social media").
 *
 * get($url) reads the page the way the platforms' previewers do (its og: / twitter: tags,
 * else its <title> and description) and gives {url, title, description, image, site, kind,
 * videoId, found, note}. YouTube links (watch, youtu.be, shorts, live, embed) are read from
 * YouTube's oEmbed answer and its own thumbnail. The composer shows the card; the platforms
 * draw their own from the address (Facebook), or get these fields (LinkedIn's article,
 * Pinterest's pin picture). Kept for six hours per address.
 *
 * Only public web addresses are read: an address on this server's own network (localhost,
 * private or reserved ranges, also after a redirect) is refused.
 */
class StudioLinkPreview
{
    /** Tests turn the DNS look-up off (example.com addresses). */
    public static bool $checkDns = true;

    private const CACHE_SECONDS = 21600;

    private const TIMEOUT = 10;

    /** At most this much of a page is read (the tags are in its head). */
    private const MAX_BYTES = 1_500_000;

    /** Some sites give the full tags only to the platforms' own previewers. */
    private const AGENT = 'Mozilla/5.0 (compatible; DSAXIS-LinkPreview/1.0; +https://www.facebook.com/externalhit_uatext.php) facebookexternalhit/1.1';

    /** A web address as typed ("www.site.com/page" too), cleaned, or null when it is not one. */
    public static function clean(string $url): ?string
    {
        $url = trim(preg_replace('/\s+/u', '', $url) ?? '');
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . ltrim($url, '/');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || ! str_contains($host, '.') || mb_strlen($url) > 2000) {
            return null;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false && filter_var(self::ascii($url), FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return $url;
    }

    /** A YouTube video's id from any of its addresses, or null. */
    public static function youtubeId(string $url): ?string
    {
        $p = parse_url($url);
        $host = strtolower(preg_replace('/^(www|m|music)\./', '', (string) ($p['host'] ?? '')) ?? '');
        $path = (string) ($p['path'] ?? '');
        $id = null;
        if ($host === 'youtu.be') {
            $id = trim($path, '/');
        } elseif (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
            parse_str((string) ($p['query'] ?? ''), $q);
            if ($path === '/watch' && ! empty($q['v'])) {
                $id = (string) $q['v'];
            } elseif (preg_match('#^/(shorts|live|embed|v)/([^/?]+)#', $path, $m)) {
                $id = $m[2];
            }
        }

        return $id !== null && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
    }

    /**
     * The preview of a link: {url, title, description, image, site, kind: page|youtube,
     * videoId, found: bool (the page gave a title or a picture), note: what to know, or null}.
     * Throws RuntimeException (plain words) when it is not a public web address.
     */
    public static function get(string $url): array
    {
        $clean = self::clean($url);
        if ($clean === null) {
            throw new RuntimeException('That is not a web address. Paste the whole address, like https://anee.io/blog or a YouTube video\'s link.');
        }
        if (! self::publicUrl($clean)) {
            throw new RuntimeException('That address is on a private network, so it has no preview anyone else could see. Use a public web address.');
        }
        $key = 'studio-link-preview-' . md5($clean);
        if (is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $preview = ($id = self::youtubeId($clean)) ? self::youtube($clean, $id) : self::page($clean);
        // a page that did not answer is asked again sooner
        Cache::put($key, $preview, $preview['found'] ? self::CACHE_SECONDS : 300);

        return $preview;
    }

    /** The card's fields from what a client sent back (the composer): only the address is trusted, the rest is read again. */
    public static function forSave(?array $in): ?array
    {
        $url = trim((string) ($in['url'] ?? ''));
        if ($url === '') {
            return null;
        }
        $p = self::get($url);

        return array_intersect_key($p, array_flip(['url', 'title', 'description', 'image', 'site', 'kind', 'videoId']));
    }

    // ------------------------------------------------------------------

    private static function youtube(string $url, string $id): array
    {
        $out = ['url' => $url, 'title' => null, 'description' => null, 'image' => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
            'site' => 'YouTube', 'kind' => 'youtube', 'videoId' => $id, 'found' => true, 'note' => null];
        try {
            $res = Http::timeout(self::TIMEOUT)->acceptJson()->get('https://www.youtube.com/oembed', ['url' => 'https://www.youtube.com/watch?v=' . $id, 'format' => 'json']);
            if ($res->successful()) {
                $out['title'] = self::text((string) $res->json('title'), 200);
                $author = self::text((string) $res->json('author_name'), 120);
                $out['description'] = $author ? 'Video by ' . $author . ' on YouTube' : null;
                $thumb = (string) $res->json('thumbnail_url');
                if (preg_match('#^https://#', $thumb)) {
                    $out['image'] = $thumb;
                }
            } elseif (in_array($res->status(), [401, 403, 404], true)) {
                $out['note'] = 'YouTube says this video is private, removed or cannot be shared, so it may show no preview.';
            }
        } catch (Throwable $e) {
            Log::info('Studio link preview: YouTube did not answer', ['url' => $url, 'error' => $e->getMessage()]);
        }

        return $out;
    }

    private static function page(string $url): array
    {
        $host = self::host($url);
        $out = ['url' => $url, 'title' => null, 'description' => null, 'image' => null, 'site' => $host, 'kind' => 'page', 'videoId' => null, 'found' => false, 'note' => null];
        $final = $url;
        try {
            $res = Http::withHeaders([
                'User-Agent' => self::AGENT,
                'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.5',
                'Accept-Language' => 'en,fil;q=0.8',
            ])->timeout(self::TIMEOUT)->withOptions([
                'stream' => true,
                'allow_redirects' => [
                    'max' => 5,
                    'protocols' => ['http', 'https'],
                    'on_redirect' => function ($request, $response, $uri) use (&$final) {
                        if (! self::publicUrl((string) $uri)) {
                            throw new RuntimeException('The link leads to a private network.');
                        }
                        $final = (string) $uri;
                    },
                ],
            ])->get($url);
            if (! $res->successful()) {
                $out['note'] = 'The page answered ' . $res->status() . ', so no preview was read here. The platforms try again when it goes out.';

                return $out;
            }
            $type = strtolower((string) $res->header('Content-Type'));
            if ($type !== '' && ! str_contains($type, 'html')) {
                $out['note'] = 'This address is a file (' . trim(strtok($type, ';')) . '), not a web page, so it has no preview card.';

                return $out;
            }
            $body = $res->toPsrResponse()->getBody();
            $html = '';
            while (! $body->eof() && strlen($html) < self::MAX_BYTES) {
                $html .= $body->read(65536);
            }
            if (preg_match('/charset=["\']?([\w-]+)/i', $type . ' ' . substr($html, 0, 4000), $m) && ! in_array(strtolower($m[1]), ['utf-8', 'utf8'], true)) {
                $converted = @mb_convert_encoding($html, 'UTF-8', $m[1]);
                if (is_string($converted)) {
                    $html = $converted;
                }
            }
        } catch (Throwable $e) {
            Log::info('Studio link preview: the page could not be read', ['url' => $url, 'error' => $e->getMessage()]);
            $out['note'] = str_contains($e->getMessage(), 'private network')
                ? 'The link leads to a private network, so it has no preview anyone else could see.'
                : 'The page did not answer in time, so no preview was read here. The platforms try again when it goes out.';

            return $out;
        }

        $tags = self::parse($html, $final);
        $out = array_merge($out, array_filter($tags, fn ($v) => $v !== null));
        $out['found'] = $out['title'] !== null || $out['image'] !== null;
        if (! $out['found']) {
            $out['note'] = 'The page has no preview tags (title or picture). Facebook and LinkedIn may show only the address.';
        } elseif ($out['image'] === null) {
            $out['note'] = 'The page has no preview picture: the card shows its title only, and Pinterest cannot pin it.';
        }

        return $out;
    }

    /** {title, description, image, site} from a page's head; null where it says nothing. */
    public static function parse(string $html, string $base): array
    {
        $head = preg_split('#</head\s*>#i', $html, 2)[0] ?? $html;
        $meta = [];
        if (preg_match_all('#<meta\s[^>]*>#i', $head, $all)) {
            foreach ($all[0] as $tag) {
                $attrs = self::attrs($tag);
                $name = strtolower(trim((string) ($attrs['property'] ?? $attrs['name'] ?? $attrs['itemprop'] ?? '')));
                $content = $attrs['content'] ?? null;
                if ($name !== '' && $content !== null && ! isset($meta[$name])) {
                    $meta[$name] = html_entity_decode((string) $content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        }
        $first = function (array $keys) use ($meta) {
            foreach ($keys as $k) {
                if (isset($meta[$k]) && trim($meta[$k]) !== '') {
                    return trim($meta[$k]);
                }
            }

            return null;
        };
        $title = $first(['og:title', 'twitter:title']);
        if ($title === null && preg_match('#<title[^>]*>(.*?)</title>#is', $head, $m)) {
            $title = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $image = $first(['og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image', 'twitter:image:src', 'image']);
        if ($image === null && preg_match('#<link\s[^>]*rel=["\']?image_src[^>]*>#i', $head, $m)) {
            $image = self::attrs($m[0])['href'] ?? null;
        }
        $image = $image !== null ? self::absolute($image, $base) : null;

        return [
            'title' => self::text((string) $title, 200),
            'description' => self::text((string) $first(['og:description', 'twitter:description', 'description']), 400),
            'image' => $image !== null && preg_match('#^https?://#i', $image) ? $image : null,
            'site' => self::text((string) $first(['og:site_name', 'application-name']), 80),
        ];
    }

    /** The attributes of one tag (any order, any quotes). */
    private static function attrs(string $tag): array
    {
        $out = [];
        if (preg_match_all('/([a-zA-Z:_-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/', $tag, $m, PREG_SET_ORDER)) {
            foreach ($m as $a) {
                $out[strtolower($a[1])] = $a[3] !== '' ? $a[3] : ($a[4] ?? '') . ($a[5] ?? '');
            }
        }

        return $out;
    }

    /** An address on a page, made whole against the page's own. */
    private static function absolute(string $ref, string $base): string
    {
        $ref = trim($ref);
        if (preg_match('#^https?://#i', $ref)) {
            return $ref;
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($ref, '//')) {
            return ($b['scheme'] ?? 'https') . ':' . $ref;
        }
        if (str_starts_with($ref, '/')) {
            return $origin . $ref;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($b['path'] ?? '/')) ?: '/';

        return $origin . $dir . $ref;
    }

    private static function text(string $t, int $max): ?string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', $t));
        if ($t === '') {
            return null;
        }

        return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
    }

    private static function host(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    private static function ascii(string $url): string
    {
        return (string) preg_replace_callback('/[^\x20-\x7e]/u', fn ($m) => rawurlencode($m[0]), $url);
    }

    /** A public web address: http(s), and its host is not on a private or reserved network. */
    public static function publicUrl(string $url): bool
    {
        $p = parse_url($url);
        if (! in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }
        $public = fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $public($host);
        }
        if (! self::$checkDns) {
            return true;
        }
        $ips = @gethostbynamel($host);

        // an address that does not resolve here is left to the request (it fails there)
        return $ips === false || collect($ips)->every($public);
    }
}
