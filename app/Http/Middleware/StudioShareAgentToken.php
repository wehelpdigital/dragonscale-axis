<?php

namespace App\Http\Middleware;

use App\Models\StudioShareSetting;
use App\Services\Studio\StudioProfileShares;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "DS AXIS Facebook Sharer" extension's door into /api/studio-share/v1/*:
 * "Authorization: Bearer fbs_..." (the key made on Studio > Settings; only its
 * sha256 is stored). The admin's settings row rides on the request.
 */
class StudioShareAgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! StudioProfileShares::installed()) {
            return self::error('not_installed', 'Sharing to Facebook is not installed on this server yet.', 503);
        }
        $setting = StudioShareSetting::findByAgentToken((string) $request->bearerToken());
        if (! $setting) {
            return self::error('unauthorized', 'This extension key is not valid. Make a new one in DS AXIS > Studio > Settings > Share to my Facebook profile.', 401);
        }
        $now = StudioShareSetting::now();
        $version = mb_substr((string) $request->header('X-Agent-Version', ''), 0, 20);
        // seen-at is written at most every 20 s; a new version (just updated) is written at once
        if (! $setting->agentSeenAt || $setting->agentSeenAt->lt($now->copy()->subSeconds(20)) || ($version !== '' && $version !== (string) $setting->agentVersion)) {
            $setting->forceFill(['agentSeenAt' => $now, 'agentVersion' => $version !== '' ? $version : $setting->agentVersion])->save();
        }
        $request->attributes->set('studioShareSetting', $setting);

        return $next($request);
    }

    public static function error(string $code, string $message, int $status): Response
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
