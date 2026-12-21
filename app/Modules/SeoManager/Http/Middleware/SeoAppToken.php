<?php

namespace App\Modules\SeoManager\Http\Middleware;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "DS AXIS Desktop" app's door into /api/seo-app/v1/*: "Authorization: Bearer seoapp_..." (made
 * on SEO Manager > Settings; only its sha256 is stored). X-App-Version and X-App-Machine say which
 * app on which computer. The admin's settings row rides on the request as 'seoSetting'.
 */
class SeoAppToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!DesktopApp::ready()) {
            return SeoExtensionToken::error('not_installed', 'DS AXIS is being updated. Try again in a few minutes.', 503);
        }
        $setting = SeoSetting::findByAppToken((string) $request->bearerToken());
        if (!$setting) {
            return SeoExtensionToken::error('unauthorized', 'This connection code is not valid any more. Make a new one in DS AXIS > SEO Manager > Settings > Desktop app.', 401);
        }
        $now = Carbon::now();
        $version = mb_substr(preg_replace('/[^0-9.]/', '', (string) $request->header('X-App-Version', '')), 0, 20);
        $machine = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $request->header('X-App-Machine', ''))), 0, 80);
        $set = [];
        if (!$setting->appSeenAt || $setting->appSeenAt->lt($now->copy()->subSeconds(20))) {
            $set['appSeenAt'] = $now;
        }
        if ($version !== '' && $version !== (string) $setting->appVersion) {
            $set['appVersion'] = $version;
        }
        if ($machine !== '' && $machine !== (string) $setting->appMachine) {
            $set['appMachine'] = $machine;
        }
        if ($set) {
            $setting->forceFill($set)->save();
        }
        $request->attributes->set('seoSetting', $setting);

        return $next($request);
    }
}
