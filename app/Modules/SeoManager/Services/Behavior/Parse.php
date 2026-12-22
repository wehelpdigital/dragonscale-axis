<?php

namespace App\Modules\SeoManager\Services\Behavior;

/**
 * What the visitor behaviour recorder reads from a beacon (Services\Behavior\Recorder): bots, the page
 * address as stored, device, system, browser and where a visit came from. Ported from TouristGuide.ph's
 * App\Support\Behavior, without what only that site has (its member pages and page kinds).
 */
final class Parse
{
    /** Search engines, link previews, monitors, test browsers and scripts: never recorded. */
    public static function isBot(?string $ua): bool
    {
        if (!$ua || strlen($ua) < 20) {
            return true;
        }

        return (bool) preg_match('~bot\b|bot/|crawl|spider|slurp|mediapartners|adsbot|bingpreview|facebookexternalhit|facebookcatalog|embedly|quora link|whatsapp|telegrambot|skypeuripreview|headless|lighthouse|pagespeed|chrome-lighthouse|gtmetrix|pingdom|uptime|statuscake|python|curl/|wget|httpclient|okhttp|java/|go-http|axios|node-fetch|undici|phantomjs|selenium|playwright|puppeteer|google-inspectiontool|ahrefs|semrush|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|perplexitybot|ccbot|yandex|baiduspider|applebot|duckduckbot|preview~i', $ua);
    }

    /** Path as stored: no query, no slash at the end, tokens and long ids folded to *. */
    public static function path(string $u): string
    {
        $p = (string) (parse_url($u, PHP_URL_PATH) ?: '/');
        $p = '/' . trim($p, '/');
        // a token in the address (a reset or sign-in link: 20+ letters and digits, no hyphens) is one
        // page, not one per visitor; slugs with words and years stay as they are
        $p = preg_replace('~/(?=[A-Za-z0-9_]{20,}(?:/|$))(?=[^/]*\d)(?=[^/]*[A-Za-z])[A-Za-z0-9_]+~', '/*', $p);
        $p = preg_replace('~[^\x21-\x7E]~', '', (string) $p);

        return substr((string) $p, 0, 255) ?: '/';
    }

    /** The kind of page: its first path segment ("home" for the homepage), as the snippet sends it. */
    public static function pageType($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $v = strtolower(trim($v));

        return preg_match('~^[a-z][a-z0-9_]{0,23}$~', $v) ? $v : null;
    }

    /** mobile | tablet | desktop, from the user agent and the screen width. */
    public static function device(string $ua, ?int $screenW): string
    {
        if (preg_match('~iPad|Tablet|PlayBook|Silk|Kindle|Android(?!.*Mobile)~i', $ua)) {
            return 'tablet';
        }
        if (preg_match('~Mobi|iPhone|iPod|Android|Windows Phone|Opera Mini~i', $ua)) {
            return 'mobile';
        }
        // iPadOS reports a Mac user agent: a touch Mac screen narrower than a laptop is a tablet
        if ($screenW && $screenW < 768) {
            return 'mobile';
        }

        return 'desktop';
    }

    /** Device bucket of a viewport width (heatmaps compare like with like). */
    public static function widthBucket(?int $vw): string
    {
        if (!$vw) {
            return 'desktop';
        }

        return $vw < 768 ? 'mobile' : ($vw < 1024 ? 'tablet' : 'desktop');
    }

    public static function os(string $ua): ?string
    {
        foreach (['Android' => 'Android', 'iPhone|iPad|iPod' => 'iOS', 'CrOS' => 'ChromeOS', 'Windows' => 'Windows', 'Mac OS X|Macintosh' => 'macOS', 'Linux' => 'Linux'] as $re => $name) {
            if (preg_match('~' . $re . '~', $ua)) {
                return $name;
            }
        }

        return null;
    }

    public static function browser(string $ua): ?string
    {
        foreach ([
            'FBAN|FBAV|FB_IAB|FBIOS' => 'Facebook app', 'Instagram' => 'Instagram app', 'Line/' => 'LINE app', 'TikTok|musical_ly|BytedanceWebview' => 'TikTok app',
            'Edg/|EdgA/|EdgiOS/' => 'Edge', 'OPR/|Opera' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'UCBrowser' => 'UC Browser',
            'Firefox/|FxiOS/' => 'Firefox', 'Chrome/|CriOS/' => 'Chrome', 'Safari/' => 'Safari',
        ] as $re => $name) {
            if (preg_match('~' . $re . '~', $ua)) {
                return $name;
            }
        }

        return null;
    }

    /** [source, source name] of a visit from its referrer and campaign tags. $ownHost: the site's own host. */
    public static function source(?string $refHost, string $ownHost, array $utm, bool $gclid, bool $fbclid): array
    {
        $medium = strtolower((string) ($utm['utm_medium'] ?? ''));
        $src = strtolower((string) ($utm['utm_source'] ?? ''));
        if ($gclid || preg_match('~^(cpc|ppc|paid|paidsearch|paid_social|paidsocial|display|cpm)$~', $medium)) {
            return ['paid', $src !== '' ? $src : ($gclid ? 'google ads' : null)];
        }
        if ($medium === 'email' || $medium === 'newsletter') {
            return ['email', $src ?: null];
        }
        $h = strtolower((string) $refHost);
        $h = (string) preg_replace('~^(www\.|m\.|l\.|lm\.|mobile\.)~', '', $h);
        $own = (string) preg_replace('~^www\.~', '', strtolower($ownHost));
        if ($h !== '' && $h === $own) {
            return ['internal', null];
        }
        $groups = [
            'ai' => ['chatgpt.com' => 'chatgpt', 'chat.openai.com' => 'chatgpt', 'perplexity.ai' => 'perplexity', 'claude.ai' => 'claude', 'gemini.google.com' => 'gemini', 'copilot.microsoft.com' => 'copilot', 'you.com' => 'you.com', 'phind.com' => 'phind', 'meta.ai' => 'meta ai', 'deepseek.com' => 'deepseek', 'chat.deepseek.com' => 'deepseek'],
            'search' => ['google.' => 'google', 'bing.com' => 'bing', 'search.yahoo.' => 'yahoo', 'yahoo.' => 'yahoo', 'duckduckgo.com' => 'duckduckgo', 'yandex.' => 'yandex', 'baidu.com' => 'baidu', 'ecosia.org' => 'ecosia', 'search.brave.com' => 'brave', 'naver.com' => 'naver', 'startpage.com' => 'startpage', 'qwant.com' => 'qwant', 'aol.com' => 'aol'],
            'social' => ['facebook.com' => 'facebook', 'fb.com' => 'facebook', 'messenger.com' => 'messenger', 'instagram.com' => 'instagram', 't.co' => 'x', 'twitter.com' => 'x', 'x.com' => 'x', 'tiktok.com' => 'tiktok', 'youtube.com' => 'youtube', 'youtu.be' => 'youtube', 'pinterest.' => 'pinterest', 'reddit.com' => 'reddit', 'linkedin.com' => 'linkedin', 'lnkd.in' => 'linkedin', 'threads.net' => 'threads', 'threads.com' => 'threads', 'quora.com' => 'quora', 'tumblr.com' => 'tumblr', 'viber.com' => 'viber'],
            'email' => ['mail.google.com' => 'gmail', 'outlook.live.com' => 'outlook', 'outlook.office.com' => 'outlook', 'mail.yahoo.com' => 'yahoo mail'],
        ];
        if ($h !== '') {
            foreach (['ai', 'email', 'search', 'social'] as $g) {
                foreach ($groups[$g] as $needle => $name) {
                    $hit = str_ends_with($needle, '.') ? (str_starts_with($h, $needle) || str_contains($h, '.' . $needle)) : ($h === $needle || str_ends_with($h, '.' . $needle));
                    if ($hit) {
                        return [$g, $name];
                    }
                }
            }
        }
        if ($fbclid) {
            return ['social', 'facebook'];
        }
        if ($src !== '') {
            foreach (['social' => '~facebook|fb|instagram|ig|tiktok|twitter|x\b|youtube|pinterest|reddit|linkedin|threads|messenger|viber~', 'ai' => '~chatgpt|openai|perplexity|claude|gemini|copilot~'] as $g => $re) {
                if (preg_match($re, $src)) {
                    return [$g, $src];
                }
            }

            return ['campaign', $src];
        }
        if ($h !== '') {
            return ['referral', substr($h, 0, 60)];
        }

        return ['direct', null];
    }
}
