<?php

namespace App\Modules\SeoManager\Http\Middleware;

use App\Modules\SeoManager\Models\SeoSetting;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "DS AXIS SEO Helper" extension's door into /api/seo-ext/v1/*: "Authorization: Bearer
 * seo_..." (the key made on SEO Manager > Settings; only its sha256 is stored). The admin's
 * settings row rides on the request as the 'seoSetting' attribute.
 */
class SeoExtensionToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!Schema::hasTable('seo_settings')) {
            return self::error('not_installed', 'SEO Manager is not installed on this server yet.', 503);
        }
        $setting = SeoSetting::findByExtToken((string) $request->bearerToken());
        if (!$setting) {
            return self::error('unauthorized', 'This extension key is not valid. Make a new one in DS AXIS > SEO Manager > Settings.', 401);
        }
        $now = Carbon::now();
        $version = mb_substr((string) $request->header('X-Agent-Version', ''), 0, 20);
        // seen-at is written at most every 20 s; a new version (just updated) is written at once
        if (!$setting->extSeenAt || $setting->extSeenAt->lt($now->copy()->subSeconds(20)) || ($version !== '' && $version !== (string) $setting->extVersion)) {
            $setting->forceFill(['extSeenAt' => $now, 'extVersion' => $version !== '' ? $version : $setting->extVersion])->save();
        }
        $request->attributes->set('seoSetting', $setting);

        return $next($request);
    }

    public static function error(string $code, string $message, int $status): Response
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
