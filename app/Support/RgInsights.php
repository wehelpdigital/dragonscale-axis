<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads the visitor behavior reports of the TouristGuidePh public site (its /bh/api/{report},
 * App\Http\Controllers\BehaviorApiController over there) for TouristGuidePh > Visitor Behavior.
 * The site records the visits in its own database (the live one in production), so the admin asks
 * the site rather than reading a table.
 *
 * Source: RG_INSIGHTS_URL, else the frontend URL (RgFrontend). In production a .test / localhost
 * frontend URL falls back to RG_INSIGHTS_LIVE_URL (https://touristguide.ph). Off production the
 * admin can switch between the local site and the live one (session key rg_insights_src).
 * Key: RG_INSIGHTS_KEY, else RG_INQUIRY_KEY (the key both apps already share).
 */
final class RgInsights
{
    public static function localUrl(): string
    {
        return rtrim((string) (config('services.resort_guru.insights_url') ?: RgFrontend::url()), '/');
    }

    public static function liveUrl(): string
    {
        $u = self::absolute((string) config('services.resort_guru.insights_live_url', ''));
        return $u !== '' ? $u : 'https://touristguide.ph';
    }

    /**
     * An address with its scheme and host, no slash at the end: "touristguide.ph" becomes
     * https://touristguide.ph; an empty or broken one gives ''.
     */
    private static function absolute(string $u): string
    {
        $u = rtrim(trim($u), '/');
        if ($u === '') return '';
        if (!preg_match('~^https?://~i', $u)) $u = 'https://' . ltrim($u, '/');
        return filter_var($u, FILTER_VALIDATE_URL) && parse_url($u, PHP_URL_HOST) ? $u : '';
    }

    private static function isDevHost(string $url): bool
    {
        return (bool) preg_match('~^https?://([^/:]+\.test|localhost|127\.0\.0\.1)([:/]|$)~i', $url);
    }

    /** Whether the admin may switch sources (only off production, where the local site differs from the live one). */
    public static function canSwitch(): bool
    {
        return !app()->environment('production') && self::localUrl() !== self::liveUrl();
    }

    public static function source(): string
    {
        if (self::canSwitch()) return session('rg_insights_src') === 'live' ? 'live' : 'local';
        return 'default';
    }

    public static function url(): string
    {
        $src = self::source();
        if ($src === 'live') return self::liveUrl();
        // an empty frontend address (RG_FRONTEND_URL or the Frontend URL setting left blank) reads the live site
        $u = self::absolute(self::localUrl());
        if ($u === '' || (app()->environment('production') && self::isDevHost($u))) $u = self::liveUrl();
        return $u;
    }

    public static function key(): string
    {
        return (string) (config('services.resort_guru.insights_key') ?: config('services.resort_guru.inquiry_key') ?: '');
    }

    /**
     * @return array{ok: bool, data?: array, error?: string, status?: int}
     */
    public static function get(string $report, array $params = [], int $ttl = 60): array
    {
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '');
        $base = self::url();
        $url = $base . '/bh/api/' . $report;
        if (self::key() === '') {
            return ['ok' => false, 'error' => 'No key is set: add RG_INSIGHTS_KEY (or RG_INQUIRY_KEY) to this admin\'s .env, the same value as the site\'s RG_INSIGHTS_KEY (or RG_MOTHER_INQUIRY_KEY).'];
        }
        $cacheKey = 'rg_insights:' . md5($url . '?' . http_build_query($params));
        if ($ttl > 0 && is_array($hit = Cache::get($cacheKey))) return $hit;

        try {
            $res = Http::withHeaders(['X-RG-Insights-Key' => self::key(), 'Accept' => 'application/json'])
                ->timeout(30)->connectTimeout(8)->get($url, $params);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not reach ' . $base . ' (' . $e->getMessage() . ').'];
        }
        $json = $res->json();
        if ($res->status() === 401) {
            return ['ok' => false, 'status' => 401, 'error' => $base . ' refused the key. Use the same value for RG_INSIGHTS_KEY here and on the site (or leave both empty to use the inquiry key both apps share).'];
        }
        if ($res->status() === 404 && !is_array($json)) {
            return ['ok' => false, 'status' => 404, 'error' => $base . ' has no visitor behavior reports yet: deploy the latest TouristGuidePh code there.'];
        }
        if (!$res->successful() || !is_array($json) || empty($json['ok'])) {
            return ['ok' => false, 'status' => $res->status(), 'error' => (is_array($json) && !empty($json['message'])) ? $json['message'] : $base . ' answered HTTP ' . $res->status() . '.'];
        }
        $out = ['ok' => true, 'data' => $json];
        if ($ttl > 0) Cache::put($cacheKey, $out, $ttl);
        return $out;
    }

    /** Date range from the request: a preset (7, 28, 90, 365 days) or from/to, in Philippine days. */
    public static function range(\Illuminate\Http\Request $r): array
    {
        $tz = 'Asia/Manila';
        $today = now($tz)->startOfDay();
        $preset = (string) $r->query('range', '');
        $from = (string) $r->query('from', '');
        $to = (string) $r->query('to', '');
        $valid = fn ($d) => (bool) preg_match('~^\d{4}-\d{2}-\d{2}$~', $d);
        if ($preset === '' && $valid($from) && $valid($to)) {
            return ['from' => $from, 'to' => $to, 'range' => 'custom'];
        }
        $days = in_array($preset, ['1', '7', '28', '90', '365'], true) ? (int) $preset : 28;
        return ['from' => $today->copy()->subDays($days - 1)->toDateString(), 'to' => $today->toDateString(), 'range' => (string) $days];
    }

    /** Seconds as "1m 05s" / "42s". */
    public static function dur($s): string
    {
        $s = (int) round((float) $s);
        if ($s < 60) return $s . 's';
        if ($s < 3600) return intdiv($s, 60) . 'm ' . str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT) . 's';
        return intdiv($s, 3600) . 'h ' . str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT) . 'm';
    }

    /** Change against the previous period as a badge: [text, bootstrap colour]. */
    public static function delta($now, $before, bool $lowerIsBetter = false): ?array
    {
        $now = (float) $now; $before = (float) $before;
        if ($before <= 0) return $now > 0 ? ['new', 'info'] : null;
        $pct = ($now - $before) / $before * 100;
        if (abs($pct) < 0.5) return ['0%', 'secondary'];
        $good = $lowerIsBetter ? $pct < 0 : $pct > 0;
        return [($pct > 0 ? '+' : '') . number_format($pct, abs($pct) < 10 ? 1 : 0) . '%', $good ? 'success' : 'danger'];
    }

    public const SOURCE_LABELS = [
        'search' => 'Search engines', 'social' => 'Social media', 'ai' => 'AI assistants', 'direct' => 'Direct', 'referral' => 'Other sites',
        'internal' => 'Back after 30 min', 'email' => 'Email', 'paid' => 'Paid ads', 'campaign' => 'Campaign links',
    ];

    public const TYPE_LABELS = [
        'home' => 'Homepage', 'guide' => 'Keyword guides', 'town_guide' => 'Town guides', 'blog' => 'Blog', 'fiesta' => 'Fiestas',
        'hub' => 'Hubs (food, buys, activities, cultures)', 'hub_item' => 'Hub item pages', 'destinations' => 'Destinations and regions',
        'history' => 'History trails', 'markers' => 'Historical markers', 'heroes' => 'Philippine heroes', 'trivia' => 'Trivia', 'map' => 'Interactive map',
        'travel' => 'Travel essentials', 'shared_trip' => 'Shared trips', 'planner' => 'Trip planner', 'member' => 'Member pages', 'info' => 'About, contact, legal',
        'business' => 'For business', 'account' => 'Sign in and sign up', 'landing' => 'Landing pages', 'not_found' => 'Not found (404)', 'other' => 'Other',
    ];

    public const EVENT_LABELS = [
        'search' => 'Searched', 'search_select' => 'Picked a search result', 'search_no_results' => 'Search with no results',
        'plan_trip_click' => 'Clicked "Plan your trip"', 'planner_step' => 'Trip planner step', 'planner_destination' => 'Planner destination', 'trip_created' => 'Created a trip',
        'save_to_trip' => 'Saved to a trip', 'sign_up_click' => 'Clicked sign up', 'sign_up_submit' => 'Sent the sign-up form', 'sign_in_click' => 'Clicked sign in', 'sign_in_submit' => 'Sent the sign-in form',
        'list_business_click' => 'Clicked "List your business"', 'inquiry_submit' => 'Sent a business inquiry', 'outbound' => 'Left through a link',
        'share' => 'Shared', 'contact_click' => 'Phone or email link', 'video_play' => 'Played a video', 'map_province' => 'Opened a province on the map',
        'rage_click' => 'Rage clicks (3+ fast clicks)', 'review_submit' => 'Sent a review', 'comment_submit' => 'Sent a comment', 'contact_submit' => 'Sent the contact form', 'form_submit' => 'Sent another form',
    ];
}
