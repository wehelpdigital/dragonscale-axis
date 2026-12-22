<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Support\GoogleAuth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    /**
     * Robot visits to leave out of every GA4 report (Services\Accounts\LeaveOut: the site's groups), as a Data
     * API filter expression; null = every visit. Set per site by the check and Goals, never by the looking.
     */
    private ?array $leaveOut = null;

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

    /** Every GA4 report after this leaves out the site's robot groups (Services\Accounts\LeaveOut). */
    public function leavingOut(array $groups): self
    {
        $this->leaveOut = \App\Modules\SeoManager\Services\Accounts\LeaveOut::filter($groups);

        return $this;
    }

    public function leavesOut(): bool
    {
        return $this->leaveOut !== null;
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

    /** Search Console's permission levels in its own words. */
    const LEVELS = ['siteOwner' => 'Owner', 'siteFullUser' => 'Full', 'siteRestrictedUser' => 'Restricted'];

    /** May send a sitemap (Google's help: Owner and Full user may, Restricted may not). */
    const SENDS = ['siteOwner', 'siteFullUser'];

    /**
     * sitemaps.submit: Google reads the sitemap again soon. The service account needs Full (or Owner) permission on
     * the property. Google's refusal is a RuntimeException with its HTTP status as the code (403 = not allowed).
     */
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
        throw new RuntimeException('Search Console did not take the sitemap: ' . $msg, $res->status());
    }

    const INSPECT_API = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    /**
     * URL Inspection (read-only, 2,000 a day per property): is the page on Google? Returns [indexed, verdict
     * (PASS / NEUTRAL / FAIL / PARTIAL), coverage ("Submitted and indexed", "Crawled - currently not indexed",
     * "URL is unknown to Google" ...), lastCrawl (ISO time or null), link (the page's inspection in Search Console)].
     * Google's refusal is a RuntimeException with its HTTP status as the code.
     */
    public function inspect(string $property, string $url): array
    {
        $res = Http::withToken(GoogleAuth::token($this->creds, GoogleAuth::GSC))->timeout(30)
            ->post(self::INSPECT_API, ['inspectionUrl' => $url, 'siteUrl' => $property, 'languageCode' => 'en-US']);
        if (!$res->successful()) {
            throw new RuntimeException('Search Console\'s URL inspection: ' . ($res->json('error.message') ?: 'HTTP ' . $res->status()), $res->status());
        }
        $r = (array) $res->json('inspectionResult.indexStatusResult', []);
        $verdict = strtoupper((string) ($r['verdict'] ?? ''));
        $coverage = trim((string) ($r['coverageState'] ?? ''));
        $indexed = $verdict === 'PASS' || ($coverage !== '' && preg_match('/\bindexed\b/i', $coverage) && !preg_match('/not indexed|unknown/i', $coverage));

        return [
            'indexed' => (bool) $indexed, 'verdict' => $verdict ?: null, 'coverage' => $coverage ?: null,
            'lastCrawl' => ($r['lastCrawlTime'] ?? null) ?: null, 'link' => (string) $res->json('inspectionResult.inspectionResultLink', '') ?: null,
        ];
    }

    /**
     * Where to send a site's sitemap: its property on which the account is Owner or Full (the one typed in first),
     * else the one it would read from, so Google answers and DS AXIS can say why. seen = the properties of this site
     * the account is on, with its permission ('siteFullUser' ...); null when Search Console could not be asked.
     *
     * @return array{property: ?string, seen: ?array}
     */
    public function sitemapProperty(SeoSite $site, string $sitemap): array
    {
        $typed = trim((string) $site->gscProperty);
        try {
            $all = $this->gscSites();
        } catch (RuntimeException $e) {
            if ($typed === '') {
                throw $e;
            }

            return ['property' => $typed, 'seen' => null];
        }
        $host = strtolower((string) (parse_url($sitemap, PHP_URL_HOST) ?: $site->host));
        $seen = [];
        foreach ($all as $url => $level) {
            $domain = str_starts_with($url, 'sc-domain:') ? strtolower(substr($url, 10)) : null;
            if ($url === $typed || ($domain !== null ? ($host === $domain || str_ends_with($host, '.' . $domain)) : str_starts_with($sitemap, $url))) {
                $seen[$url] = $level;
            }
        }
        $sends = array_keys(array_filter($seen, fn ($l) => in_array($l, self::SENDS, true)));
        usort($sends, fn ($a, $b) => [$b === $typed, str_starts_with($b, 'sc-domain:'), strlen($b)] <=> [$a === $typed, str_starts_with($a, 'sc-domain:'), strlen($a)]);
        if ($sends) {
            return ['property' => $sends[0], 'seen' => $seen];
        }

        return ['property' => $typed !== '' ? $typed : $this->gscProperty($site, $all), 'seen' => $seen];
    }

    /** Google said no to a sitemap: what the account is on this property, and what to change, in plain words (≤ 300). */
    public function refusedSitemap(string $property, ?array $seen, string $said): string
    {
        $who = $this->email();
        $level = $seen === null ? null : ($seen[$property] ?? '');
        if ($level === '') {
            $out = 'Search Console said no: ' . $who . ' is not a user of ' . $property . '. Add exactly this email in Search Console > Settings > Users and permissions > Add user, with Full permission, then press Send now.';
        } elseif ($level === 'siteRestrictedUser') {
            $out = 'Search Console said no: ' . $who . ' is Restricted on ' . $property . '. Make it Full in Search Console > Settings > Users and permissions (⋮ beside it > Change permission), then press Send now.';
        } elseif ($level !== null) {
            $out = 'Search Console said no, though ' . $who . ' is ' . (self::LEVELS[$level] ?? $level) . ' on ' . $property . '. A new permission can take a few minutes to count: press Send now again later. Google said: ' . $said;
        } else {
            $out = $said;
        }

        return mb_substr($out, 0, 300);
    }

    /** The site's property: the one typed in, else the domain or URL-prefix property the account can read. */
    public function gscProperty(SeoSite $site, ?array $sites = null): ?string
    {
        if (trim((string) $site->gscProperty) !== '') {
            return trim($site->gscProperty);
        }
        $sites ??= $this->gscSites();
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
     * $filter: one dimension filter, ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'Direct']].
     */
    public function gaReport(string $propertyId, string $from, string $to, array $dims, array $metrics, int $limit = 1000, ?array $orderBy = null, ?array $filter = null): array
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
        if ($filter && $this->leaveOut) {
            $body['dimensionFilter'] = ['andGroup' => ['expressions' => [['filter' => $filter], $this->leaveOut]]];
        } elseif ($filter) {
            $body['dimensionFilter'] = ['filter' => $filter];
        } elseif ($this->leaveOut) {
            $body['dimensionFilter'] = $this->leaveOut;
        }
        $res = Http::withToken(GoogleAuth::token($this->creds, GoogleAuth::GA))->timeout(30)
            ->post(self::GA_API . '/properties/' . $id . ':runReport', $body);
        if (!$res->successful() && $this->leaveOut && $res->status() === 400 && preg_match('/incompatible|not compatible/i', (string) $res->json('error.message'))) {
            // a report the robot groups cannot be put on: that one with every visit, rather than none
            Log::warning('SEO Manager: GA4 report without the robot groups', ['property' => $id, 'error' => mb_substr((string) $res->json('error.message'), 0, 300)]);
            $leave = $this->leaveOut;
            $this->leaveOut = null;
            try {
                return $this->gaReport($propertyId, $from, $to, $dims, $metrics, $limit, $orderBy, $filter);
            } finally {
                $this->leaveOut = $leave;
            }
        }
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
