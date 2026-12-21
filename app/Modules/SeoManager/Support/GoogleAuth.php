<?php

namespace App\Modules\SeoManager\Support;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Support\GoogleSearchConsole;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * A Google access token from a service account key (the same signed-JWT exchange as
 * App\Support\GoogleSearchConsole, for any scope). SEO Manager's own key comes first (SEO
 * Manager > Settings); without it, TouristGuidePh's RG_GSC_CREDENTIALS is used.
 */
final class GoogleAuth
{
    const GSC = 'https://www.googleapis.com/auth/webmasters.readonly';
    const GSC_WRITE = 'https://www.googleapis.com/auth/webmasters';   // only to send a sitemap again (Services\Desktop\SitemapPing)
    const GA = 'https://www.googleapis.com/auth/analytics.readonly';

    /** Read and check a pasted key: the JSON itself or base64 of it. */
    public static function parse(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if ($raw[0] !== '{' && ($b = base64_decode($raw, true)) !== false && str_starts_with(ltrim($b), '{')) {
            $raw = $b;
        }
        $j = json_decode($raw, true);
        if (!is_array($j) || empty($j['client_email']) || empty($j['private_key']) || !str_contains((string) $j['private_key'], 'PRIVATE KEY')) {
            return null;
        }

        return [
            'type' => $j['type'] ?? 'service_account',
            'project_id' => $j['project_id'] ?? null,
            'private_key_id' => $j['private_key_id'] ?? null,
            'private_key' => $j['private_key'],
            'client_email' => $j['client_email'],
            'token_uri' => $j['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        ];
    }

    /** The key to use for this admin and where it came from: [json, 'seo'|'touristguideph'] or [null, null]. */
    public static function credentials(?SeoSetting $settings): array
    {
        $own = $settings ? $settings->google() : null;
        if ($own) {
            return [$own, 'seo'];
        }
        try {
            $rg = GoogleSearchConsole::credentials();
        } catch (\Throwable $e) {
            $rg = null;
        }

        return $rg ? [$rg, 'touristguideph'] : [null, null];
    }

    public static function token(array $creds, string $scope): string
    {
        $uri = $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';

        return Cache::remember('seo_google_token:' . md5($creds['client_email'] . '|' . $scope), 3000, function () use ($creds, $scope, $uri) {
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode([
                'iss' => $creds['client_email'], 'scope' => $scope, 'aud' => $uri,
                'iat' => $now, 'exp' => $now + 3600,
            ]));
            $key = @openssl_pkey_get_private($creds['private_key']);
            if (!$key || !openssl_sign($head . '.' . $claims, $sig, $key, OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('The service account key could not sign a request (is private_key complete?).');
            }
            $res = Http::asForm()->timeout(20)->post($uri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $head . '.' . $claims . '.' . $b64($sig),
            ]);
            if (!$res->successful() || !$res->json('access_token')) {
                throw new RuntimeException('Google refused the service account: ' . ($res->json('error_description') ?: $res->json('error') ?: 'HTTP ' . $res->status()));
            }

            return (string) $res->json('access_token');
        });
    }
}
