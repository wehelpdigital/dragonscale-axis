<?php

namespace App\Services\Meet;

use App\Models\StudioSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The ICE servers a meeting's browsers use to find each other: free STUN
 * always (enough for most home and mobile networks), plus a TURN relay for
 * strict office/school firewalls when one is set on the Meetings page:
 *
 *   meet.turn.mode = none | cloudflare | custom
 *   cloudflare: meet.turn.cfKeyId + meet.turn.cfToken (secret). Cloudflare
 *     Realtime TURN, checked 2026-12-02 in its docs: POST
 *     https://rtc.live.cloudflare.com/v1/turn/keys/{keyId}/credentials/generate-ice-servers
 *     with "Authorization: Bearer {token}" and {"ttl": 86400} answers 201
 *     {"iceServers": [{"urls": [stun...]}, {"urls": [turn:..., turns:...], "username", "credential"}]}
 *     (the older .../credentials/generate gave one object, not a list; both are read).
 *     Kept for 6 hours, so most joins never call Cloudflare.
 *   custom: meet.turn.urls (one per line), meet.turn.username, meet.turn.credential (secret).
 *
 * Never throws: when Cloudflare cannot be reached the browsers get STUN only
 * (logged), and a failure is remembered for a minute so joins stay fast.
 */
final class MeetIce
{
    /** {iceServers: [...], ttl: seconds} for RTCPeerConnection. */
    public static function servers(): array
    {
        $servers = [['urls' => array_values((array) config('meet.stun'))]];
        $ttl = (int) config('meet.cloudflare.ttl', 86400);
        try {
            $mode = StudioSetting::get('meet.turn.mode', 'none');
            if ($mode === 'cloudflare') {
                $cf = self::cloudflare();
                if ($cf) {
                    $servers = array_merge($servers, $cf['servers']);
                    $ttl = max(60, $cf['ttl'] - (now()->getTimestamp() - $cf['at']));
                }
            } elseif ($mode === 'custom') {
                $own = self::custom();
                if ($own) {
                    $servers[] = $own;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return ['iceServers' => $servers, 'ttl' => $ttl];
    }

    /** For the settings page: does the saved TURN setup give a relay right now? {turn: bool, message}. */
    public static function check(): array
    {
        $mode = StudioSetting::get('meet.turn.mode', 'none');
        if ($mode === 'cloudflare') {
            $cf = self::cloudflare(true);

            return $cf
                ? ['turn' => true, 'message' => 'Cloudflare gave TURN servers: calls can connect through strict firewalls.']
                : ['turn' => false, 'message' => 'Cloudflare did not give TURN servers. Check the TURN key ID and its secret (meetings still work on STUN).'];
        }
        if ($mode === 'custom') {
            return self::custom()
                ? ['turn' => true, 'message' => 'Your TURN server is offered to every meeting.']
                : ['turn' => false, 'message' => 'Add at least one turn: or turns: address.'];
        }

        return ['turn' => false, 'message' => 'STUN only: fine for most people.'];
    }

    /** @return array{servers: array, ttl: int, at: int}|null */
    private static function cloudflare(bool $fresh = false): ?array
    {
        $keyId = trim((string) StudioSetting::get('meet.turn.cfKeyId'));
        $token = trim((string) StudioSetting::get('meet.turn.cfToken'));
        if ($keyId === '' || $token === '') {
            return null;
        }
        $cacheKey = 'meet:ice:cf:' . sha1($keyId . '|' . $token);
        if (! $fresh) {
            $hit = Cache::get($cacheKey);
            if (is_array($hit)) {
                return empty($hit['failed']) ? $hit : null;
            }
        }

        $ttl = (int) config('meet.cloudflare.ttl', 86400);
        $got = null;
        try {
            $res = Http::timeout(5)->connectTimeout(3)->acceptJson()->withToken($token)
                ->post(sprintf((string) config('meet.cloudflare.url'), rawurlencode($keyId)), ['ttl' => $ttl]);
            if ($res->successful()) {
                $servers = self::turnOnly($res->json('iceServers'));
                if ($servers) {
                    $got = ['servers' => $servers, 'ttl' => $ttl, 'at' => now()->getTimestamp()];
                } else {
                    Log::warning('Meet: Cloudflare TURN answered without TURN servers.');
                }
            } else {
                Log::warning('Meet: Cloudflare TURN answered HTTP ' . $res->status() . '.');
            }
        } catch (\Throwable $e) {
            Log::warning('Meet: Cloudflare TURN could not be reached: ' . $e->getMessage());
        }

        try {
            $got
                ? Cache::put($cacheKey, $got, (int) config('meet.cloudflare.cache', 21600))
                : Cache::put($cacheKey, ['failed' => true], 60);
        } catch (\Throwable $e) {
            report($e);
        }

        return $got;
    }

    /**
     * Cloudflare's entries that carry credentials, without its STUN addresses
     * (ours come first) and without port 53, which browsers block or time out on.
     */
    private static function turnOnly($ice): array
    {
        if (! is_array($ice)) {
            return [];
        }
        if (isset($ice['urls'])) {
            $ice = [$ice]; // the older answer: one object
        }
        $out = [];
        foreach ($ice as $entry) {
            if (! is_array($entry) || empty($entry['username']) || empty($entry['credential'])) {
                continue;
            }
            $urls = array_values(array_filter((array) ($entry['urls'] ?? []), fn ($u) => is_string($u)
                && preg_match('/^turns?:/i', $u)
                && ! preg_match('/:53(\?|$)/', $u)));
            if ($urls) {
                $out[] = ['urls' => $urls, 'username' => (string) $entry['username'], 'credential' => (string) $entry['credential']];
            }
        }

        return $out;
    }

    private static function custom(): ?array
    {
        $urls = self::parseUrls((string) StudioSetting::get('meet.turn.urls', ''));
        if (! $urls) {
            return null;
        }
        $entry = ['urls' => $urls];
        $user = (string) StudioSetting::get('meet.turn.username', '');
        $pass = (string) StudioSetting::get('meet.turn.credential', '');
        if ($user !== '' || $pass !== '') {
            $entry['username'] = $user;
            $entry['credential'] = $pass;
        }

        return $entry;
    }

    /** turn:/turns:/stun: addresses, one per line (or comma separated). */
    public static function parseUrls(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $text) ?: [] as $u) {
            $u = trim($u);
            if ($u !== '' && preg_match('/^(turns?|stuns?):[^\s<>"\']+$/i', $u) && strlen($u) <= 255) {
                $out[] = $u;
            }
        }

        return array_values(array_unique($out));
    }
}
