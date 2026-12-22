<?php

namespace App\Modules\SeoManager\Services\Behavior;

use App\Modules\SeoManager\Models\SeoSite;
use App\Support\RgInsights;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Visitor behaviour of any SEO Manager site, from the one place that has it:
 *  - TouristGuide.ph records it itself (its rg_bh_* tables, its /bh/api reports): read through
 *    App\Support\RgInsights;
 *  - every other site: the snippet public/seo-app/dsbh.js on its pages posts to DS AXIS
 *    (/api/seo-bh/v1/c?k=<seo_sites.bhKey>, Recorder) and BehaviorReports reads the seo_bh_* tables.
 * Both answer in the same shape: ['ok' => bool, 'data' => the report with 'ok', 'error' => ...].
 *
 * Reports: status, overview, pages, paths, page, heatmap, sessions, session, events, flows, live.
 * Params as the site's /bh/api takes them: from, to (Y-m-d, Philippine days), and per report sort,
 * dir, type, q, page, per, min, path, device, source, country, event, returning, min_views, id.
 */
final class SiteBehavior
{
    /** The snippet's version (?v=): raise it only when dsbh.js changes in a way old pages must not cache. */
    public const VERSION = 1;

    public const REPORTS = ['status', 'overview', 'pages', 'paths', 'page', 'heatmap', 'sessions', 'session', 'events', 'flows', 'live'];

    /** A site counts as recording when its last beacon is this recent. */
    public const RECORDING_DAYS = 7;

    public const SOURCE_LABELS = RgInsights::SOURCE_LABELS;

    /** TouristGuide.ph's actions, and the generic ones the snippet records on the other sites. */
    public const EVENT_LABELS = RgInsights::EVENT_LABELS + [
        'download' => 'Downloaded a file',
        'subscribe_submit' => 'Sent a subscribe form',
    ];

    public static function isTouristGuide(SeoSite $site): bool
    {
        if ($site->businessKey !== 'touristguideph') {
            return false;
        }
        $hosts = ['touristguide.ph', SeoSite::hostOf(RgInsights::liveUrl())];
        try {
            $hosts[] = SeoSite::hostOf(RgInsights::localUrl());
        } catch (\Throwable $e) {
            // the frontend address could not be read: the live one is enough
        }

        return in_array((string) $site->host, array_filter($hosts), true);
    }

    /**
     * @return array{ok: bool, data?: array, error?: string, status?: int}
     */
    public static function get(SeoSite $site, string $report, array $params = [], int $ttl = 60): array
    {
        if (self::isTouristGuide($site)) {
            return RgInsights::get($report, $params, $ttl);
        }
        if (!in_array($report, self::REPORTS, true)) {
            return ['ok' => false, 'status' => 404, 'error' => 'There is no "' . $report . '" report.'];
        }
        $params = array_filter($params, fn ($v) => $v !== null && $v !== '');
        $key = 'seo_bh:' . $site->id . ':' . $report . ':' . md5(json_encode($params));
        if ($ttl > 0 && is_array($hit = Cache::get($key))) {
            return $hit;
        }
        if (!BehaviorReports::ready() || !Schema::hasColumn('seo_sites', 'bhKey')) {
            return ['ok' => false, 'status' => 503, 'error' => 'The visitor behaviour tables are not there yet: the database update (migration) has not run.'];
        }
        try {
            $data = self::local($site, $report, $params);
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'status' => 500, 'error' => 'The ' . $report . ' report could not be read: ' . mb_substr($e->getMessage(), 0, 200)];
        }
        // the same plain arrays the site's JSON gives
        $out = ['ok' => true, 'data' => json_decode(json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), true)];
        if ($ttl > 0) {
            Cache::put($key, $out, $ttl);
        }

        return $out;
    }

    private static function local(SeoSite $site, string $report, array $p): array
    {
        if ($report === 'status') {
            return self::status($site);
        }
        $r = new BehaviorReports((int) $site->id, $p['from'] ?? null, $p['to'] ?? null);
        $s = fn (string $k) => isset($p[$k]) && is_scalar($p[$k]) ? mb_substr(trim((string) $p[$k]), 0, 255) : null;

        return match ($report) {
            'overview' => $r->overview(),
            'pages' => $r->pages(['sort' => $s('sort'), 'dir' => $s('dir'), 'type' => $s('type'), 'q' => $s('q'), 'page' => $s('page'), 'per' => $s('per'), 'min' => $s('min')]),
            'paths' => $r->paths($s('q')),
            'page' => $r->page((string) ($s('path') ?? '/')),
            'heatmap' => $r->heatmap((string) ($s('path') ?? '/'), (string) ($s('device') ?? 'desktop')),
            'sessions' => $r->sessionList(['page' => $s('page'), 'source' => $s('source'), 'device' => $s('device'), 'country' => $s('country'), 'path' => $s('path'),
                'event' => $s('event'), 'returning' => $s('returning'), 'min_views' => $s('min_views')]),
            'session' => $r->session((int) $s('id')),
            'events' => $r->actions(),
            'flows' => $r->flows(),
            'live' => $r->live(),
        };
    }

    /** Whether the snippet sends visits, in the shape the setup tab reads. */
    private static function status(SeoSite $site): array
    {
        $site = SeoSite::query()->find($site->id) ?: $site;   // the last beacon as it is now, not as the page loaded it
        $seen = self::seenAt($site);

        return BehaviorReports::status((int) $site->id) + [
            'url' => rtrim((string) $site->url, '/'),
            'collecting' => self::recording($site),
            'seen_at' => $seen ? $seen->toDateTimeString() : null,
            'has_key' => (string) ($site->bhKey ?? '') !== '',
        ];
    }

    /** The site's public key for the snippet; made once (the first time it is asked for). */
    public static function key(SeoSite $site): string
    {
        if ((string) ($site->bhKey ?? '') !== '') {
            return (string) $site->bhKey;
        }
        if (!Schema::hasColumn('seo_sites', 'bhKey')) {
            return '';
        }
        $current = DB::table('seo_sites')->where('id', $site->id)->value('bhKey');
        for ($i = 0; !$current && $i < 3; $i++) {
            try {
                // only when it is still empty: two pages opening at once keep the same key
                DB::table('seo_sites')->where('id', $site->id)->whereNull('bhKey')->update(['bhKey' => 'dsbh' . Str::lower(Str::random(28))]);
            } catch (\Illuminate\Database\QueryException $e) {
                // the same random key twice (unique): try another
            }
            $current = DB::table('seo_sites')->where('id', $site->id)->value('bhKey');
        }
        $site->setAttribute('bhKey', $current);
        $site->syncOriginalAttribute('bhKey');

        return (string) $current;
    }

    /** The tag to put on every page of the site, before </head>. */
    public static function snippet(SeoSite $site): string
    {
        return '<script defer src="' . e(self::scriptUrl()) . '" data-k="' . e(self::key($site)) . '"></script>';
    }

    public static function scriptUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . '/seo-app/dsbh.js?v=' . self::VERSION;
    }

    /** The last beacon DS AXIS took for the site (Philippine time), or null. */
    public static function seenAt(SeoSite $site): ?Carbon
    {
        $v = $site->bhSeenAt ?? null;
        if (!$v) {
            return null;
        }
        try {
            return $v instanceof Carbon ? $v : Carbon::parse((string) $v, config('app.timezone'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Does the site send visits? Others: a beacon in the last 7 days. TouristGuide.ph: its own status report says so. */
    public static function recording(SeoSite $site): bool
    {
        if (self::isTouristGuide($site)) {
            $res = RgInsights::get('status', [], 300);
            $st = ($res['ok'] ?? false) ? (array) ($res['data'] ?? []) : null;
            if (!$st || empty($st['tables']) || empty($st['collecting'])) {
                return false;
            }
            if ((int) ($st['views_24h'] ?? 0) > 0) {
                return true;
            }
            $last = $st['last_view_at'] ?? null;

            return $last && Carbon::parse((string) $last, 'UTC')->gt(Carbon::now('UTC')->subDays(self::RECORDING_DAYS));
        }
        $seen = self::seenAt($site);

        return $seen !== null && $seen->gt(Carbon::now()->subDays(self::RECORDING_DAYS));
    }

    /** A beacon came in: remember when, at most once a minute (one small write, never per message). */
    public static function seen(SeoSite $site): void
    {
        $seen = self::seenAt($site);
        if ($seen && $seen->gt(Carbon::now()->subMinute())) {
            return;
        }
        $now = Carbon::now();
        DB::table('seo_sites')->where('id', $site->id)->update(['bhSeenAt' => $now->toDateTimeString()]);
        $site->setAttribute('bhSeenAt', $now->toDateTimeString());
        Cache::forget('seo_bh_site:' . $site->bhKey);
    }

    /** The site a snippet key belongs to (cached a minute; deleted sites never). */
    public static function siteForKey(string $key): ?SeoSite
    {
        if (!preg_match('~^[A-Za-z0-9]{20,40}$~', $key) || !Schema::hasColumn('seo_sites', 'bhKey')) {
            return null;
        }
        $id = Cache::remember('seo_bh_site:' . $key, 60, fn () => (int) DB::table('seo_sites')->where('bhKey', $key)->where('delete_status', 'active')->value('id'));

        return $id ? SeoSite::active()->find($id) : null;
    }

    /** May this Origin (or Referer) post for the site: the site's own host, or www. of it. */
    public static function allowedOrigin(SeoSite $site, ?string $origin): ?string
    {
        $origin = trim((string) $origin);
        if ($origin === '' || $origin === 'null' || !preg_match('~^https?://~i', $origin)) {
            return null;
        }
        $host = SeoSite::hostOf($origin);
        if ($host === '' || $host !== (string) $site->host) {
            return null;
        }
        $p = parse_url($origin);

        return strtolower($p['scheme'] ?? 'https') . '://' . strtolower((string) ($p['host'] ?? '')) . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    // ------------------------------------------------------------------ words for the pages

    public static function dur($s): string
    {
        return RgInsights::dur($s);
    }

    public static function delta($now, $before, bool $lowerIsBetter = false): ?array
    {
        return RgInsights::delta($now, $before, $lowerIsBetter);
    }

    public static function eventLabel(?string $name): string
    {
        $name = (string) $name;

        return self::EVENT_LABELS[$name] ?? ucfirst(str_replace('_', ' ', $name));
    }

    /** A kind of page: TouristGuide.ph's own names, else the first part of the address. */
    public static function typeLabel(?string $type, bool $touristGuide): string
    {
        $type = (string) $type;
        if ($touristGuide) {
            return RgInsights::TYPE_LABELS[$type] ?? $type;
        }
        if ($type === 'home') {
            return 'Homepage';
        }
        if ($type === 'other' || $type === '') {
            return 'Other';
        }

        return '/' . str_replace('_', '-', $type) . ' pages';
    }

    /** Admin's sites grouped by company for the website picker: [company name => [SeoSite, ...]]. */
    public static function grouped(iterable $sites): array
    {
        $out = [];
        foreach ($sites as $s) {
            $b = $s->business();
            $out[$b['name'] ?? $s->businessKey][] = $s;
        }

        return $out;
    }
}
