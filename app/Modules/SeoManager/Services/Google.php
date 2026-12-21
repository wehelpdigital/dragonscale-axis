<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Support\GoogleAuth;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Search Console (searchAnalytics.query) and Google Analytics 4 (Data API v1beta
 * runReport), read with the service account saved in SEO Manager > Settings. Read-only.
 * Every failure is a RuntimeException in plain words, for the page and the check's steps.
 */
final class Google
{
    const GSC_API = 'https://www.googleapis.com/webmasters/v3';
    const GA_API = 'https://analyticsdata.googleapis.com/v1beta';

    private array $creds;

    public string $source;

    public function __construct(array $creds, string $source = 'seo')
    {
        $this->creds = $creds;
        $this->source = $source;
    }

    /** null when no service account key is saved anywhere. */
    public static function for(?SeoSetting $settings): ?self
    {
        [$creds, $source] = GoogleAuth::credentials($settings);

        return $creds ? new self($creds, $source) : null;
    }

    public function email(): string
    {
        return (string) $this->creds['client_email'];
    }

    // ------------------------------------------------------------------ Search Console

    /** Properties the account can read: [siteUrl => permissionLevel]. */
    public function gscSites(): array
    {
        $res = Http::withToken(GoogleAuth::token($this->creds, GoogleAuth::GSC))->timeout(20)->get(self::GSC_API . '/sites');
        if (!$res->successful()) {
            throw new RuntimeException('Search Console: ' . ($res->json('error.message') ?: 'HTTP ' . $res->status()));
        }
        $out = [];
        foreach ((array) $res->json('siteEntry', []) as $s) {
            if (($s['permissionLevel'] ?? '') !== 'siteUnverifiedUser' && !empty($s['siteUrl'])) {
                $out[$s['siteUrl']] = $s['permissionLevel'] ?? '';
            }
        }

        return $out;
    }

    /** sitemaps.submit: Google reads the sitemap again soon. The service account needs Full (or Owner) permission on the property. */
    public function submitSitemap(string $property, string $sitemap): void
    {
        $res = Http::withToken(GoogleAuth::token($this->creds, GoogleAuth::GSC_WRITE))->timeout(20)
            ->send('PUT', self::GSC_API . '/sites/' . rawurlencode($property) . '/sitemaps/' . rawurlencode($sitemap));
        if ($res->successful()) {
            return;
        }
        $msg = $res->json('error.message') ?: 'HTTP ' . $res->status();
        if ($res->status() === 403) {
            $msg .= ' Give ' . $this->email() . ' Full permission (not Restricted) on this property in Search Console > Settings > Users and permissions.';
        }
        throw new RuntimeException('Search Console did not take the sitemap: ' . $msg);
    }

    /** The site's property: the one typed in, else the domain or URL-prefix property the account can read. */
    public function gscProperty(SeoSite $site): ?string
    {
        if (trim((string) $site->gscProperty) !== '') {
            return trim($site->gscProperty);
        }
        $sites = $this->gscSites();
        $h = $site->host;
        foreach (["sc-domain:$h", "https://$h/", "https://www.$h/", "http://$h/", "http://www.$h/"] as $p) {
            if (isset($sites[$p])) {
                return $p;
            }
        }

        return null;
    }

    /**
     * searchAnalytics.query. Rows come back as ['keys' => [...], 'clicks', 'impressions', 'ctr', 'position'];
     * here as [dim => value, ..., clicks, impressions, ctr, position].
     */
    public function gscQuery(string $property, string $from, string $to, array $dims = [], int $limit = 250, array $filters = []): array
    {
        $body = ['startDate' => $from, 'endDate' => $to, 'rowLimit' => max(1, min(25000, $limit)), 'dataState' => 'all'];
        if ($dims) {
            $body['dimensions'] = array_values($dims);
        }
        if ($filters) {
            $body['dimensionFilterGroups'] = [['filters' => $filters]];
        }
        $res = Http::withToken(GoogleAuth::token($this->creds, GoogleAuth::GSC))->timeout(30)
            ->post(self::GSC_API . '/sites/' . rawurlencode($property) . '/searchAnalytics/query', $body);
        if (!$res->successful()) {
            throw new RuntimeException('Search Console: ' . ($res->json('error.message') ?: 'HTTP ' . $res->status()));
        }
        $out = [];
        foreach ((array) $res->json('rows', []) as $r) {
            $row = [];
            foreach (array_values($dims) as $i => $d) {
                $row[$d] = (string) ($r['keys'][$i] ?? '');
            }
            $row['clicks'] = (int) round((float) ($r['clicks'] ?? 0));
            $row['impressions'] = (int) round((float) ($r['impressions'] ?? 0));
            $row['ctr'] = (float) ($r['ctr'] ?? 0);
            $row['position'] = round((float) ($r['position'] ?? 0), 2);
            $out[] = $row;
        }

        return $out;
    }

    // ------------------------------------------------------------------ Google Analytics 4

    /**
     * properties/{id}:runReport. Returns rows as [dimension => value, metric => number].
     * $dims / $metrics are GA4 API names (date, landingPage, sessionDefaultChannelGroup;
     * sessions, totalUsers, engagedSessions, engagementRate, userEngagementDuration, screenPageViews, keyEvents).
     */
    public function gaReport(string $propertyId, string $from, string $to, array $dims, array $metrics, int $limit = 1000, ?array $orderBy = null): array
    {
        $id = preg_replace('/\D/', '', $propertyId);
        if ($id === '') {
            throw new RuntimeException('Google Analytics: the GA4 property id is a number, like 345678901 (Admin > Property details).');
        }
        $body = [
            'dateRanges' => [['startDate' => $from, 'endDate' => $to]],
            'dimensions' => array_map(fn ($d) => ['name' => $d], array_values($dims)),
            'metrics' => array_map(fn ($m) => ['name' => $m], array_values($metrics)),
            'limit' => (string) max(1, min(100000, $limit)),
        ];
        if ($orderBy) {
            $body['orderBys'] = [$orderBy];
        }
        $res = Http::withToken(GoogleAuth::token($this->creds, GoogleAuth::GA))->timeout(30)
            ->post(self::GA_API . '/properties/' . $id . ':runReport', $body);
        if (!$res->successful()) {
            throw new RuntimeException('Google Analytics: ' . ($res->json('error.message') ?: 'HTTP ' . $res->status()));
        }
        $dimNames = array_map(fn ($h) => (string) ($h['name'] ?? ''), (array) $res->json('dimensionHeaders', []));
        $metNames = array_map(fn ($h) => (string) ($h['name'] ?? ''), (array) $res->json('metricHeaders', []));
        $out = [];
        foreach ((array) $res->json('rows', []) as $r) {
            $row = [];
            foreach ($dimNames as $i => $n) {
                $row[$n] = (string) ($r['dimensionValues'][$i]['value'] ?? '');
            }
            foreach ($metNames as $i => $n) {
                $row[$n] = (float) ($r['metricValues'][$i]['value'] ?? 0);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * GA4 runReport, asking for keyEvents (conversions) first and, when the property answers that the
     * metric is unknown (older properties call them conversions), again without it.
     */
    public function gaReportWithKeyEvents(string $propertyId, string $from, string $to, array $dims, array $metrics, int $limit = 1000, ?array $orderBy = null): array
    {
        try {
            return $this->gaReport($propertyId, $from, $to, $dims, array_merge($metrics, ['keyEvents']), $limit, $orderBy);
        } catch (RuntimeException $e) {
            if (!preg_match('/keyEvents|not a valid metric|Did you mean/i', $e->getMessage())) {
                throw $e;
            }

            return $this->gaReport($propertyId, $from, $to, $dims, $metrics, $limit, $orderBy);
        }
    }

    /** "20261205" -> "2026-12-05" */
    public static function gaDate(string $d): string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m) ? "$m[1]-$m[2]-$m[3]" : $d;
    }
}
