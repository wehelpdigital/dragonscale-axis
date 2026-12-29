<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use App\Support\RgInsights;
use Illuminate\Http\Request;

/**
 * TouristGuidePh > Store traffic (2026-12-30): how people use the store owners' business pages on the site
 * (/business/{slug}). The list has every store (or one client's, ?owner=) with its numbers; a store's page
 * (?id=) has three tabs: Overview (who visits: country, device, new or back again, signed in or not; where they
 * came from and went next, when, what they tapped, how far they scrolled; the store's own counters: contact
 * taps, its card shown and clicked on the guides and in the trip builder), Heatmaps (the page in a frame with
 * ?_hm=1, as in SEO Manager > Visitor behavior: the store's page and the guides its card is on) and Visits (one
 * by one, each opened on its own page).
 *
 * Everything is read from the site's own recording through App\Support\RgInsights: /bh/api/stores and
 * /bh/api/store (the site's App\Services\StoreTraffic), heatmap, sessions and session. No names, emails or IP
 * addresses: a visitor is the recording's random id.
 */
class RgStoreTrafficController extends Controller
{
    public const TABS = [
        'overview' => ['Overview', 'bx-pie-chart-alt-2'],
        'heatmap' => ['Heatmaps', 'bx-target-lock'],
        'visits' => ['Visits', 'bx-walk'],
    ];

    public const SORTS = ['views', 'visitors', 'avg_s', 'contacts', 'page_views', 'impressions', 'clicks', 'name', 'published'];

    public const DEVICES = ['mobile' => ['Phone', 'bx-mobile'], 'desktop' => ['Desktop', 'bx-desktop'], 'tablet' => ['Tablet', 'bx-tab']];

    /** The store's own counters of contact taps (rg_business_stats), in words. */
    public const CONTACTS = [
        'contact_call' => ['Call', 'bx-phone'], 'contact_facebook' => ['Facebook or Messenger', 'bxl-messenger'], 'contact_website' => ['Website', 'bx-globe'],
        'contact_directions' => ['Directions', 'bx-map'], 'contact_email' => ['Email', 'bx-envelope'],
    ];

    /** The countries most visitors come from (the server has no intl extension everywhere). */
    private const COUNTRIES = [
        'PH' => 'Philippines', 'US' => 'United States', 'CA' => 'Canada', 'GB' => 'United Kingdom', 'AU' => 'Australia', 'NZ' => 'New Zealand',
        'SG' => 'Singapore', 'MY' => 'Malaysia', 'ID' => 'Indonesia', 'TH' => 'Thailand', 'VN' => 'Vietnam', 'JP' => 'Japan', 'KR' => 'South Korea',
        'CN' => 'China', 'HK' => 'Hong Kong', 'TW' => 'Taiwan', 'MO' => 'Macao', 'IN' => 'India', 'AE' => 'United Arab Emirates', 'SA' => 'Saudi Arabia',
        'QA' => 'Qatar', 'KW' => 'Kuwait', 'OM' => 'Oman', 'BH' => 'Bahrain', 'IL' => 'Israel', 'DE' => 'Germany', 'FR' => 'France', 'IT' => 'Italy',
        'ES' => 'Spain', 'NL' => 'Netherlands', 'BE' => 'Belgium', 'CH' => 'Switzerland', 'AT' => 'Austria', 'IE' => 'Ireland', 'SE' => 'Sweden',
        'NO' => 'Norway', 'DK' => 'Denmark', 'FI' => 'Finland', 'PL' => 'Poland', 'RU' => 'Russia', 'BR' => 'Brazil', 'MX' => 'Mexico', 'ZA' => 'South Africa',
    ];

    public static function countryName(?string $code): string
    {
        $code = strtoupper((string) $code);
        if ($code === '') {
            return 'Unknown';
        }
        if (isset(self::COUNTRIES[$code])) {
            return self::COUNTRIES[$code];
        }

        return class_exists(\Locale::class) ? (\Locale::getDisplayRegion('-' . $code, 'en') ?: $code) : $code;
    }

    /** The dates: a preset (?range=) or ?from= and ?to=, strings only (a crafted ?range[]= must not break a page). */
    private static function rangeQuery(Request $r): array
    {
        return array_filter(['range' => $r->query('range'), 'from' => $r->query('from'), 'to' => $r->query('to')], fn ($v) => is_string($v) && $v !== '');
    }

    private static function rg(Request $r): array
    {
        return RgInsights::range(Request::create('/', 'GET', self::rangeQuery($r)));
    }

    private static function dates(array $rg): array
    {
        return ['from' => $rg['from'], 'to' => $rg['to']];
    }

    private static function str(Request $r, string $key, int $max = 120): string
    {
        $v = $r->query($key);

        return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
    }

    private static function shared(): array
    {
        return ['site' => RgInsights::url(), 'source' => RgInsights::source(), 'canSwitch' => RgInsights::canSwitch()];
    }

    /** One store's report (cached 60 s by RgInsights), or why there is none. */
    private static function store(int $id, array $rg): array
    {
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'Pick a store from the list.', 'status' => 404];
        }
        $res = RgInsights::get('store', ['id' => $id] + self::dates($rg));
        if ($res['ok'] && !empty($res['data']['missing'])) {
            return ['ok' => false, 'error' => 'This store is not on the site any more.', 'status' => 404];
        }

        return $res;
    }

    public function index(Request $request)
    {
        $rg = self::rg($request);
        $filters = [
            'q' => self::str($request, 'q'),
            'owner' => max(0, (int) self::str($request, 'owner', 12)),
            'status' => in_array($request->query('status'), ['published', 'draft', 'hidden'], true) ? (string) $request->query('status') : '',
            'sort' => in_array($request->query('sort'), self::SORTS, true) ? (string) $request->query('sort') : 'views',
            'dir' => in_array($request->query('dir'), ['asc', 'desc'], true) ? (string) $request->query('dir') : '',
            'page' => max(1, (int) self::str($request, 'page', 6)),
        ];
        $res = RgInsights::get('stores', self::dates($rg) + array_filter($filters) + ['per' => 50]);

        return view('resortGuruAdmin.store-traffic', [
            'rg' => $rg,
            'filters' => $filters,
            'keep' => self::rangeQuery($request),
            'result' => $res['ok'] ? $res['data'] : null,
            'error' => $res['ok'] ? null : $res['error'],
        ] + self::shared());
    }

    public function show(Request $request)
    {
        $id = (int) self::str($request, 'id', 12);
        $rg = self::rg($request);
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'overview';
        $res = self::store($id, $rg);
        $d = $res['ok'] ? $res['data'] : null;
        $data = [
            'id' => $id, 'tab' => $tab, 'rg' => $rg, 'd' => $d,
            'error' => $d ? null : $res['error'],
            'keep' => ['id' => $id] + self::rangeQuery($request),
            'siblings' => [],
        ] + self::shared();

        if ($d) {
            $owner = (int) ($d['store']['owner']['id'] ?? 0);
            $mine = $owner > 0 ? RgInsights::get('stores', ['owner' => $owner, 'per' => 200, 'sort' => 'name'] + self::dates($rg)) : null;
            $data['siblings'] = $mine && $mine['ok'] ? $mine['data']['rows'] : [];

            if ($tab === 'heatmap') {
                $paths = $d['paths'] ?? [$d['store']['path']];
                $path = self::str($request, 'path', 255);
                $busiest = $d['who']['devices'][0]['k'] ?? 'mobile';
                $data['paths'] = $paths;
                $data['path'] = in_array($path, $paths, true) ? $path : $d['store']['path'];
                $data['device'] = array_key_exists((string) $request->query('device'), self::DEVICES) ? (string) $request->query('device')
                    : (array_key_exists((string) $busiest, self::DEVICES) ? (string) $busiest : 'mobile');
                $data['mode'] = in_array($request->query('mode'), ['clicks', 'scroll', 'attention'], true) ? (string) $request->query('mode') : 'clicks';
            }

            if ($tab === 'visits') {
                $country = strtoupper(self::str($request, 'country', 2));
                $vf = [
                    'device' => array_key_exists((string) $request->query('device'), self::DEVICES) ? (string) $request->query('device') : '',
                    'source' => array_key_exists((string) $request->query('source'), RgInsights::SOURCE_LABELS) ? (string) $request->query('source') : '',
                    'country' => preg_match('~^[A-Z]{2}$~', $country) ? $country : '',
                    'returning' => $request->query('returning') === '1' ? '1' : '',
                    'page' => max(1, (int) self::str($request, 'page', 6)),
                ];
                $data['vf'] = $vf;
                $data['visits'] = RgInsights::get('sessions', self::dates($rg) + ['path' => $d['store']['path']] + array_filter($vf), 30);
            }
        }

        return view('resortGuruAdmin.store-traffic-show', $data);
    }

    /** JSON for the heatmap frame: only the store's own page and the guides its card is on. */
    public function heatmapData(Request $request)
    {
        $rg = self::rg($request);
        $res = self::store((int) self::str($request, 'id', 12), $rg);
        if (!$res['ok']) {
            return response()->json(['ok' => false, 'error' => $res['error']], ($res['status'] ?? 0) === 404 ? 404 : 502);
        }
        $path = self::str($request, 'path', 255);
        if (!in_array($path, $res['data']['paths'] ?? [], true)) {
            return response()->json(['ok' => false, 'error' => 'That page is not this store\'s page or one of the guides its card is on.'], 422);
        }
        $device = array_key_exists((string) $request->query('device'), self::DEVICES) ? (string) $request->query('device') : 'mobile';
        $map = RgInsights::get('heatmap', self::dates($rg) + ['path' => $path, 'device' => $device], 120);

        return response()->json($map, $map['ok'] ? 200 : 502);
    }

    /** One visit that opened the store's page, step by step. */
    public function visit(Request $request)
    {
        $id = (int) self::str($request, 'id', 12);
        $rg = self::rg($request);
        $res = self::store($id, $rg);
        $d = $res['ok'] ? $res['data'] : null;
        $visit = null;
        $error = $d ? null : $res['error'];
        if ($d) {
            $v = RgInsights::get('session', ['id' => (int) self::str($request, 'visit', 12)], 30);
            if (!$v['ok']) {
                $error = $v['error'];
            } elseif (!empty($v['data']['missing'])) {
                $error = 'That visit is not in the records any more (the site keeps visits for 400 days).';
            } elseif (!collect($v['data']['views'] ?? [])->contains(fn ($x) => ($x['path'] ?? '') === $d['store']['path'])) {
                $error = 'That visit did not open this store\'s page.';
            } else {
                $visit = $v['data'];
            }
        }

        return view('resortGuruAdmin.store-traffic-visit', [
            'id' => $id, 'tab' => 'visits', 'rg' => $rg, 'd' => $d, 'visit' => $visit, 'error' => $error,
            'keep' => ['id' => $id] + self::rangeQuery($request),
            'siblings' => [],
        ] + self::shared());
    }
}
