<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Google Search Console data for TouristGuidePh > Visitor Behavior > Search Console: what people
 * searched on Google before they came, clicks, impressions, click rate and position, per day, query,
 * page, device and country. Read-only, through a Google Cloud service account that was added as a
 * user of the Search Console property.
 *
 * Config (config/services.php resort_guru): RG_GSC_CREDENTIALS = the service account's JSON key (the
 * JSON itself, base64 of it, or a file path), RG_GSC_PROPERTY = sc-domain:example.ph or
 * https://example.ph/ (empty: the property for the site's host that the account can read).
 */
final class GoogleSearchConsole
{
    private const SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    private const API = 'https://www.googleapis.com/webmasters/v3';

    public static function credentials(): ?array
    {
        $raw = trim((string) config('services.resort_guru.gsc_credentials'));
        if ($raw === '') return null;
        if ($raw[0] !== '{') {
            if (is_file($raw)) $raw = (string) file_get_contents($raw);
            elseif (($b = base64_decode($raw, true)) !== false && str_starts_with(ltrim($b), '{')) $raw = $b;
        }
        $j = json_decode($raw, true);
        return is_array($j) && !empty($j['client_email']) && !empty($j['private_key']) ? $j : null;
    }

    public static function configured(): bool
    {
        return self::credentials() !== null;
    }

    public static function clientEmail(): ?string
    {
        return self::credentials()['client_email'] ?? null;
    }

    private static function token(): string
    {
        $c = self::credentials();
        if (!$c) throw new \RuntimeException('No service account key is set (RG_GSC_CREDENTIALS).');
        return Cache::remember('rg_gsc_token:' . md5($c['client_email']), 3000, function () use ($c) {
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode([
                'iss' => $c['client_email'], 'scope' => self::SCOPE,
                'aud' => $c['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                'iat' => $now, 'exp' => $now + 3600,
            ]));
            $key = openssl_pkey_get_private($c['private_key']);
            if (!$key || !openssl_sign($head . '.' . $claims, $sig, $key, OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('The service account key could not sign a request (is private_key complete?).');
            }
            $res = Http::asForm()->timeout(20)->post($c['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $head . '.' . $claims . '.' . $b64($sig),
            ]);
            if (!$res->successful() || !$res->json('access_token')) {
                throw new \RuntimeException('Google refused the service account: ' . ($res->json('error_description') ?: $res->json('error') ?: 'HTTP ' . $res->status()));
            }
            return (string) $res->json('access_token');
        });
    }

    /** Properties the service account can read: [siteUrl => permissionLevel]. */
    public static function sites(): array
    {
        return Cache::remember('rg_gsc_sites:' . md5((string) self::clientEmail()), 600, function () {
            $res = Http::withToken(self::token())->timeout(20)->get(self::API . '/sites');
            if (!$res->successful()) throw new \RuntimeException('Search Console: ' . ($res->json('error.message') ?: 'HTTP ' . $res->status()));
            $out = [];
            foreach ((array) $res->json('siteEntry', []) as $s) {
                if (($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser') $out[$s['siteUrl']] = $s['permissionLevel'] ?? '';
            }
            return $out;
        });
    }

    /** The property to read: RG_GSC_PROPERTY, else the domain or URL-prefix property of $host. */
    public static function property(string $host): ?string
    {
        $set = trim((string) config('services.resort_guru.gsc_property'));
        if ($set !== '') return $set;
        $host = strtolower(preg_replace('~^www\.~', '', $host));
        $sites = self::sites();
        foreach (["sc-domain:$host", "https://$host/", "https://www.$host/", "http://$host/", "http://www.$host/"] as $p) {
            if (isset($sites[$p])) return $p;
        }
        return null;
    }

    /**
     * searchAnalytics.query. $dims: date, query, page, device, country. Rows come back as
     * ['keys' => [...], 'clicks', 'impressions', 'ctr', 'position'].
     */
    public static function query(string $property, string $from, string $to, array $dims = [], int $limit = 50, array $filters = []): array
    {
        $body = ['startDate' => $from, 'endDate' => $to, 'rowLimit' => $limit, 'dataState' => 'all'];
        if ($dims) $body['dimensions'] = $dims;
        if ($filters) $body['dimensionFilterGroups'] = [['filters' => $filters]];
        $ck = 'rg_gsc_q:' . md5($property . json_encode($body));
        return Cache::remember($ck, 3 * 3600, function () use ($property, $body) {
            $res = Http::withToken(self::token())->timeout(30)
                ->post(self::API . '/sites/' . rawurlencode($property) . '/searchAnalytics/query', $body);
            if (!$res->successful()) throw new \RuntimeException('Search Console: ' . ($res->json('error.message') ?: 'HTTP ' . $res->status()));
            return (array) $res->json('rows', []);
        });
    }
}
