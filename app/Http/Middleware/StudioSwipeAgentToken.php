<?php

namespace App\Http\Middleware;

use App\Models\StudioSwipeSetting;
use App\Services\Studio\StudioSwipes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "DS AXIS Swipe File" extension's door into /api/studio-swipe/v1/*:
 * "Authorization: Bearer sws_..." (the key made on Studio > Swipe file; only
 * its sha256 is stored). The admin's row rides on the request.
 */
class StudioSwipeAgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! StudioSwipes::installed()) {
            return self::error('not_installed', 'The swipe file is not installed on this server yet.', 503);
        }
        $setting = StudioSwipeSetting::findByAgentToken((string) $request->bearerToken());
        if (! $setting) {
            return self::error('unauthorized', 'This extension key is not valid. Make a new one in DS AXIS > Studio > Swipe file > Extension.', 401);
        }
        $now = StudioSwipeSetting::now();
        $version = mb_substr((string) $request->header('X-Agent-Version', ''), 0, 20);
        // seen-at is written at most every 20 s; a new version (just updated) is written at once
        if (! $setting->agentSeenAt || $setting->agentSeenAt->lt($now->copy()->subSeconds(20)) || ($version !== '' && $version !== (string) $setting->agentVersion)) {
            $setting->forceFill(['agentSeenAt' => $now, 'agentVersion' => $version !== '' ? $version : $setting->agentVersion])->save();
        }
        $request->attributes->set('studioSwipeSetting', $setting);

        return $next($request);
    }

    public static function error(string $code, string $message, int $status): Response
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
