<?php

namespace App\Modules\SeoManager\Services\Accounts;

use App\Modules\SeoManager\Models\SeoSetting;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * The internet address the admin uses DS AXIS from (2026-12-22; a step said "search Google for 'what is my IP'
 * and copy the number shown"): kept when they open the Action plan, so a step about internal traffic can give it.
 *
 * It never goes to the AI: Claude writes OWNER_IP where the address goes, and DS AXIS puts it in (fill()).
 * Behind Cloudflare the visitor's address is CF-Connecting-IP; a private or reserved address (this PC, a test)
 * is never kept.
 */
final class OwnerIp
{
    const MARK = 'OWNER_IP';

    public static function ready(): bool
    {
        return Schema::hasColumn('seo_settings', 'ownerIp');
    }

    public static function of(Request $request): ?string
    {
        foreach ([$request->headers->get('CF-Connecting-IP'), $request->ip()] as $ip) {
            $ip = trim((string) $ip);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
        }

        return null;
    }

    /** Remembered at most once an hour while it stays the same. */
    public static function seen(Request $request, int $userId): void
    {
        $ip = $userId > 0 ? self::of($request) : null;
        if (!$ip || !self::ready()) {
            return;
        }
        $s = SeoSetting::for($userId);
        $at = $s->ownerIpAt ? Carbon::parse($s->ownerIpAt) : null;
        if ($s->ownerIp === $ip && $at && $at->gt(Carbon::now()->subHour())) {
            return;
        }
        $s->forceFill(['ownerIp' => $ip, 'ownerIpAt' => Carbon::now()])->save();
    }

    /** ['ip', 'at'] or null. */
    public static function last(int $userId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $s = SeoSetting::active()->forUser($userId)->first();

        return $s && $s->ownerIp ? ['ip' => (string) $s->ownerIp, 'at' => $s->ownerIpAt ? Carbon::parse($s->ownerIpAt) : null] : null;
    }

    /**
     * Steps with the address in them: OWNER_IP becomes the address (said once where it comes from), and a step
     * that only sends the owner to look their address up goes when DS AXIS knows it.
     */
    public static function fill(array $steps, int $userId): array
    {
        $last = self::last($userId);
        $out = [];
        $said = false;
        foreach ($steps as $s) {
            if ($last && preg_match('/what\s*is\s*my\s*ip|whatismyip/i', $s) && !str_contains($s, self::MARK)) {
                continue;   // DS AXIS knows it
            }
            if (str_contains($s, self::MARK)) {
                $s = (string) preg_replace_callback('/' . self::MARK . '/', function () use ($last, &$said) {
                    if (!$last) {
                        return 'your office\'s internet address (on the office internet, search Google for "what is my IP" and copy the number shown)';
                    }
                    if ($said) {
                        return $last['ip'];
                    }
                    $said = true;

                    return $last['ip'] . ' (the address you last used DS AXIS from' . ($last['at'] ? ', on ' . $last['at']->format('j M Y, g:i A') : '')
                        . '; if you were not at the office then, use the office\'s address)';
                }, $s);
            }
            $out[] = $s;
        }

        return $out;
    }
}
