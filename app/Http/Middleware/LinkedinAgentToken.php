<?php

namespace App\Http\Middleware;

use App\Models\LinkedinSetting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Chrome extension's door into /api/linkedin/v1/*: "Authorization: Bearer
 * lia_..." (the key made on LinkedIn > Settings; only its sha256 is stored).
 * The admin's settings row rides on the request as "linkedinSetting".
 */
class LinkedinAgentToken
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $installed = Schema::hasTable('linkedin_settings');
        } catch (\Throwable $e) {
            $installed = false;
        }
        if (! $installed) {
            return self::error('not_installed', 'The LinkedIn module is not installed on this server yet.', 503);
        }

        $setting = LinkedinSetting::findByAgentToken((string) $request->bearerToken());
        if (! $setting) {
            return self::error('unauthorized', 'This extension key is not valid. Copy a new one from LinkedIn > Settings in DS AXIS.', 401);
        }

        $now = LinkedinSetting::now();
        $version = mb_substr((string) $request->header('X-Agent-Version', ''), 0, 20);
        // A new version is kept at once (an updated extension's new steps are handed out from its first call).
        if (! $setting->agentLastSeenAt || $setting->agentLastSeenAt->lt($now->copy()->subSeconds(20)) || ($version !== '' && $version !== (string) $setting->agentVersion)) {
            $setting->forceFill(['agentLastSeenAt' => $now, 'agentVersion' => $version !== '' ? $version : $setting->agentVersion])->save();
        }
        $request->attributes->set('linkedinSetting', $setting);

        return $next($request);
    }

    public static function error(string $code, string $message, int $status): Response
    {
        return response()->json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status);
    }
}
