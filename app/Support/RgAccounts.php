<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;

/**
 * The TouristGuide.ph member accounts for TouristGuidePh > Clients (RgOwnersController). The accounts live
 * in the site's own database in production (its rg:cloud-sync-db never copies rg_owners), so this admin
 * asks the site: its /axis/api/accounts (App\Http\Controllers\AxisAccountsApiController over there).
 * Same address and key as the visitor behavior reports (RgInsights): RG_INSIGHTS_URL, else the frontend
 * URL (in production a .test / localhost one falls back to RG_INSIGHTS_LIVE_URL), the Local / Live switch
 * off production, and RG_INSIGHTS_KEY, else RG_INQUIRY_KEY, sent as X-RG-Insights-Key.
 *
 * Account types (the site's AccountRoles): traveler = a regular client (the default), business = a store
 * owner (the business tools: store, products, photos, Insights), admin = a store owner who also has the
 * site's /admin.
 */
final class RgAccounts
{
    public const ROLES = [
        'traveler' => 'Regular client',
        'business' => 'Store owner',
        'admin' => 'Admin',
    ];

    public const ROLE_HELP = [
        'traveler' => 'Plans trips, saves places and writes reviews. No business tools. Every new account starts here.',
        'business' => 'Everything a regular client has, plus My businesses: their store, products, photos and Insights (impressions and clicks).',
        'admin' => 'A store owner who can also open the site\'s admin (accounts, trips, businesses, settings). Signs in there with Google or the same password.',
    ];

    public const ROLE_BADGES = ['traveler' => 'bg-secondary', 'business' => 'bg-success', 'admin' => 'bg-primary'];

    public const STATUSES = ['active' => 'Active', 'suspended' => 'Suspended', 'pending' => 'Pending'];

    public const STATUS_BADGES = ['active' => 'bg-success', 'suspended' => 'bg-danger', 'pending' => 'bg-warning text-dark'];

    public static function list(array $params): array
    {
        return self::call('GET', '/axis/api/accounts', array_filter($params, fn ($v) => $v !== null && $v !== ''));
    }

    public static function get(int $id): array
    {
        return self::call('GET', '/axis/api/accounts/' . $id);
    }

    public static function create(array $data): array
    {
        return self::call('POST', '/axis/api/accounts', $data);
    }

    public static function update(int $id, array $data): array
    {
        return self::call('POST', '/axis/api/accounts/' . $id, $data);
    }

    public static function setRole(int $id, string $role, bool $hideBusinesses, ?string $by): array
    {
        return self::call('POST', '/axis/api/accounts/' . $id . '/role', ['role' => $role, 'hide_businesses' => $hideBusinesses, 'by' => $by]);
    }

    public static function setPassword(int $id, ?string $password, ?string $by): array
    {
        return self::call('POST', '/axis/api/accounts/' . $id . '/password', ['password' => $password, 'by' => $by]);
    }

    /**
     * @return array{ok: bool, data?: array, status?: int, error?: string, errors?: array}
     */
    public static function call(string $method, string $path, array $data = []): array
    {
        $base = RgInsights::url();
        if (RgInsights::key() === '') {
            return ['ok' => false, 'error' => 'No key is set: add RG_INSIGHTS_KEY (or RG_INQUIRY_KEY) to this admin\'s .env, the same value as the site\'s RG_INSIGHTS_KEY (or RG_MOTHER_INQUIRY_KEY).'];
        }
        try {
            $req = Http::withHeaders(['X-RG-Insights-Key' => RgInsights::key(), 'Accept' => 'application/json'])
                ->timeout(30)->connectTimeout(8);
            $res = $method === 'GET' ? $req->get($base . $path, $data) : $req->asJson()->post($base . $path, $data);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Could not reach ' . $base . ' (' . $e->getMessage() . ').'];
        }
        $json = $res->json();
        $message = is_array($json) && !empty($json['message']) ? (string) $json['message'] : null;
        if ($res->status() === 401) {
            return ['ok' => false, 'status' => 401, 'error' => $base . ' refused the key. Use the same value for RG_INSIGHTS_KEY here and on the site (or leave both empty to use the inquiry key both apps share).'];
        }
        if ($res->status() === 404 && !is_array($json)) {
            return ['ok' => false, 'status' => 404, 'error' => $base . ' does not have the accounts connection yet: deploy the latest TouristGuidePh code there.'];
        }
        if (!$res->successful() || !is_array($json) || empty($json['ok'])) {
            return ['ok' => false, 'status' => $res->status(), 'error' => $message ?? ($base . ' answered HTTP ' . $res->status() . '.'), 'errors' => is_array($json['errors'] ?? null) ? $json['errors'] : []];
        }
        return ['ok' => true, 'status' => $res->status(), 'data' => $json];
    }

    /** An ISO time from the site as Manila time, e.g. "Dec 23, 2026 9:14 PM". */
    public static function when(?string $iso, bool $ago = false): string
    {
        if (!$iso) {
            return $ago ? 'never' : '';
        }
        try {
            $t = \Carbon\Carbon::parse($iso)->setTimezone('Asia/Manila');
        } catch (\Throwable $e) {
            return '';
        }
        return $ago ? $t->diffForHumans() : $t->format('M j, Y g:i A');
    }
}
