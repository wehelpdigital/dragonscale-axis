<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\RgDb;

class RgSettingsController extends Controller
{
    public function index()
    {
        if (!RgDb::schema()->hasTable('rg_settings')) {
            return view('resortGuruAdmin.pending', ['title' => 'Settings']);
        }
        // Touch the helper so the Frontend URL row self-seeds if
        // missing — the operator sees a populated tab on first visit.
        \App\Support\RgFrontend::url();

        $rows = RgDb::table('rg_settings')->orderBy('group')->orderBy('sort_order')->orderBy('key')->get();
        $grouped = $rows->groupBy('group');
        return view('resortGuruAdmin.settings', compact('grouped'));
    }

    public function update(Request $request)
    {
        $inputs = $request->except(['_token', '_method']);
        $notes = [];
        foreach ($inputs as $key => $value) {
            $value = is_array($value) ? json_encode($value) : trim((string) $value);
            [$value, $note] = self::cleanSiteTag((string) $key, $value);
            if ($note) $notes[] = $note;
            RgDb::table('rg_settings')->where('key', $key)->update([
                'value' => $value,
                'updated_at' => now(),
            ]);
        }
        // The frontend-URL cache is request-scoped — flush so the
        // redirect-target page renders any "View live" links with
        // the new value immediately.
        \App\Support\RgFrontend::flushCache();
        $back = redirect()->route('resort-guru-settings.index')->with('success', 'Settings saved.');
        return $notes ? $back->with('warning', implode(' ', $notes)) : $back;
    }

    /**
     * Verification codes and tracking IDs (tabs "Search verification" and "Analytics"): keep the code
     * when a whole <meta> tag or snippet was pasted, and say so when a value does not look right.
     * The frontend (App\Support\SiteTags) checks the format again and leaves out what does not fit.
     * SEO Manager > Settings > Analytics and search verification (Services\SiteTags\TouristGuideTags) cleans with it too.
     *
     * @return array{0: string, 1: ?string} the value to store and a note for the operator
     */
    public static function cleanSiteTag(string $key, string $value): array
    {
        if ($value === '') return [$value, null];
        $verify = ['verify_google', 'verify_bing', 'verify_yandex', 'verify_pinterest', 'verify_facebook'];
        if (in_array($key, $verify, true)) {
            if (stripos($value, '<meta') !== false && preg_match_all('~\bcontent\s*=\s*(["\'])(.*?)\1~is', $value, $m)) {
                $value = implode(', ', array_unique(array_map('trim', $m[2])));
            }
            $bad = array_filter(preg_split('~[\s,;]+~', $value, -1, PREG_SPLIT_NO_EMPTY), fn ($c) => !preg_match('~^[A-Za-z0-9_\-+/=.:]{4,200}$~', $c));
            return [$value, $bad ? "{$key}: \"" . implode(' ', $bad) . '" is not a verification code and will be ignored.' : null];
        }
        // Google AdSense (tab "Ads"): the publisher id from a pasted snippet, the slot number from a pasted ad unit
        if ($key === 'ads_mode') {
            $mode = strtolower($value);
            return in_array($mode, ['placeholder', 'adsense', 'off'], true) ? [$mode, null] : ['placeholder', 'ads_mode: unknown mode, set back to placeholder.'];
        }
        if ($key === 'ads_client') {
            if (preg_match('~\bca-pub-\d{8,20}\b~', $value, $m)) return [$m[0], null];
            if (preg_match('~^pub-\d{8,20}$~', $value)) return ['ca-' . $value, null];
            return [$value, 'ads_client: this is not an AdSense publisher ID (ca-pub- and digits), so no ads will show until it is fixed.'];
        }
        if (str_starts_with($key, 'ads_slot_')) {
            if (preg_match('~data-ad-slot\s*=\s*["\']?(\d{6,20})~i', $value, $m)) return [$m[1], null];
            if (preg_match('~^\d{6,20}$~', $value)) return [$value, null];
            return [$value, "{$key}: paste the ad unit code from AdSense or its data-ad-slot number; this value will be ignored."];
        }
        $id = match ($key) {
            'analytics_ga4_id' => preg_match_all('~\b(?:G|AW|DC)-[A-Z0-9]{4,20}\b~', strtoupper($value), $m) ? implode(', ', array_unique($m[0])) : null,
            'analytics_gtm_id' => preg_match('~\bGTM-[A-Z0-9]{4,12}\b~', strtoupper($value), $m) ? $m[0] : null,
            'analytics_clarity_id' => preg_match('~(?:clarity\.ms/tag/|["\']script["\']\s*,\s*["\'])([a-z0-9]{6,20})\b~i', $value, $m) ? strtolower($m[1])
                : (preg_match('~^[a-z0-9]{6,20}$~i', $value) ? strtolower($value) : null),
            'analytics_meta_pixel_id' => preg_match('~fbq\(\s*["\']init["\']\s*,\s*["\'](\d{6,20})~', $value, $m) ? $m[1]
                : (preg_match('~^\d{6,20}$~', $value) ? $value : null),
            default => false,
        };
        if ($id === false) return [$value, null];
        if ($id === null) return [$value, "{$key}: this does not look like an ID for that service, so nothing will load until it is fixed."];
        return [$id, null];
    }

    public function testGuides()
    {
        $dummyClients = RgDb::schema()->hasTable('rg_owners')
            ? RgDb::table('rg_owners')->where('email', 'LIKE', '%@dummy.test')->orderBy('id')->get()
            : collect();

        $sampleProperties = RgDb::schema()->hasTable('rg_resorts')
            ? RgDb::table('rg_resorts')->where('status', 'published')->orderBy('id')->limit(4)->get()
            : collect();

        // Keywords with active listings — these are the ones to click on
        $keywordsWithBids = collect();
        if (RgDb::schema()->hasTable('rg_listings') && RgDb::schema()->hasTable('rg_keywords')) {
            $rows = RgDb::table('rg_listings as l')
                ->join('rg_keywords as k', 'k.id', '=', 'l.keyword_id')
                ->join('rg_seo_pages as p', 'p.keyword_id', '=', 'k.id')
                ->where('l.status', 'active')
                ->where('p.is_published', 1)
                ->select(
                    'k.id as keyword_id',
                    'k.phrase',
                    'k.search_volume_monthly',
                    'p.slug as page_slug',
                    DB::raw('COUNT(l.id) as bid_count'),
                    DB::raw('MAX(l.bid_gp) as top_bid'),
                    DB::raw('SUM(l.base_gp + l.bid_gp) as total_gp_committed')
                )
                ->groupBy('k.id', 'k.phrase', 'k.search_volume_monthly', 'p.slug')
                ->orderByDesc('total_gp_committed')
                ->limit(10)
                ->get();
            $keywordsWithBids = $rows;
        }

        $stats = [
            'keywords' => RgDb::schema()->hasTable('rg_keywords') ? RgDb::table('rg_keywords')->count() : 0,
            'pages_total' => RgDb::schema()->hasTable('rg_seo_pages') ? RgDb::table('rg_seo_pages')->count() : 0,
            'pages_published' => RgDb::schema()->hasTable('rg_seo_pages') ? RgDb::table('rg_seo_pages')->where('is_published', 1)->count() : 0,
            'clients' => RgDb::schema()->hasTable('rg_owners') ? RgDb::table('rg_owners')->count() : 0,
            'properties' => RgDb::schema()->hasTable('rg_resorts') ? RgDb::table('rg_resorts')->count() : 0,
            'properties_published' => RgDb::schema()->hasTable('rg_resorts') ? RgDb::table('rg_resorts')->where('status', 'published')->count() : 0,
            'listings_active' => RgDb::schema()->hasTable('rg_listings') ? RgDb::table('rg_listings')->where('status', 'active')->count() : 0,
            'bid_events' => RgDb::schema()->hasTable('rg_listing_bids') ? RgDb::table('rg_listing_bids')->count() : 0,
            'gp_topups_pending' => RgDb::schema()->hasTable('rg_gp_topups') ? RgDb::table('rg_gp_topups')->where('status', 'pending')->count() : 0,
        ];

        $frontendUrl = \App\Support\RgFrontend::url();

        return view('resortGuruAdmin.test-guides', compact(
            'dummyClients', 'sampleProperties', 'keywordsWithBids', 'stats', 'frontendUrl'
        ));
    }
}
