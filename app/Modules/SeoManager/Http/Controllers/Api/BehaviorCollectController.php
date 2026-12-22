<?php

namespace App\Modules\SeoManager\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\SeoManager\Services\Behavior\Parse;
use App\Modules\SeoManager\Services\Behavior\Recorder;
use App\Modules\SeoManager\Services\Behavior\SiteBehavior;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/seo-bh/v1/c?k=<seo_sites.bhKey>: page view measurements from public/seo-app/dsbh.js on
 * one of the admin's websites (sendBeacon or fetch, a JSON body sent as text/plain). No session, no
 * CSRF, no cookies. Always answers 204 no-store, so the page never waits on it or learns anything
 * from it; a bot, another website, an unknown key or a body over 64 KB is simply not recorded.
 * TouristGuide.ph records its own visits, so its key records nothing here. The CORS headers are set
 * by Http\Middleware\BehaviorCors (outside the app's own CORS, which would allow every origin).
 */
class BehaviorCollectController extends Controller
{
    public const MAX_BYTES = 65536;

    public function collect(Request $request, Recorder $recorder)
    {
        $none = response()->noContent()->header('Cache-Control', 'no-store');
        $site = SiteBehavior::siteForKey((string) $request->query('k', ''));
        if (!$site || SiteBehavior::isTouristGuide($site) || Parse::isBot($request->userAgent())) {
            return $none;
        }
        // only from the site's own pages: its Origin, else its Referer (a browser always sends one of them here)
        if (!self::fromSite($site, $request)) {
            return $none;
        }

        $raw = $request->getContent();
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            return $none;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $none;
        }

        try {
            if ($recorder->record($site, $data, $request)) {
                SiteBehavior::seen($site);
            }
        } catch (\Throwable $e) {
            // tables not migrated yet, or a bad row: never an error for a beacon
            Log::warning('SEO behaviour collect failed: ' . $e->getMessage());
        }

        return $none;
    }

    /** OPTIONS (a browser asking first): nothing to do but answer; BehaviorCors adds the headers. */
    public function options()
    {
        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public static function fromSite($site, Request $request): bool
    {
        $origin = (string) $request->headers->get('Origin', '');
        if ($origin !== '' && $origin !== 'null') {
            return SiteBehavior::allowedOrigin($site, $origin) !== null;
        }
        $referer = (string) $request->headers->get('Referer', '');

        return $referer !== '' && SiteBehavior::allowedOrigin($site, $referer) !== null;
    }
}
