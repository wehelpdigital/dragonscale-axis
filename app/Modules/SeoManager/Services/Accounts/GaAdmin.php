<?php

namespace App\Modules\SeoManager\Services\Accounts;

use App\Modules\SeoManager\Support\GoogleAuth;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Google Analytics' settings, through Google's own Admin API (analyticsadmin.googleapis.com), with the
 * SEO Manager's service account. Reading needs the Viewer role on the property; a change needs Editor,
 * and the "Google Analytics Admin API" turned on in the key's Google Cloud project. v1beta where Google
 * has it, v1alpha for enhanced measurement and event create rules (only there).
 *
 * Google keeps some settings to its own screens and offers no way to change them from outside:
 * internal traffic, unwanted referrals, cross-domain, the Search Console link. Those stay with the admin.
 */
final class GaAdmin
{
    const API = 'https://analyticsadmin.googleapis.com/';
    const EDIT = 'https://www.googleapis.com/auth/analytics.edit';
    /** The enhanced measurement switches DS AXIS may turn on, by the name the AI uses. */
    const FEATURES = [
        'scrolls' => 'scrollsEnabled', 'outbound_clicks' => 'outboundClicksEnabled', 'site_search' => 'siteSearchEnabled', 'video_engagement' => 'videoEngagementEnabled',
        'file_downloads' => 'fileDownloadsEnabled', 'page_changes' => 'pageChangesEnabled', 'form_interactions' => 'formInteractionsEnabled',
    ];
    const MATCH = ['equals' => 'EQUALS', 'contains' => 'CONTAINS', 'starts_with' => 'STARTS_WITH', 'ends_with' => 'ENDS_WITH', 'regex' => 'REGULAR_EXPRESSION'];
    const RETENTION_MONTHS = ['TWO_MONTHS' => 2, 'FOURTEEN_MONTHS' => 14, 'TWENTY_SIX_MONTHS' => 26, 'THIRTY_EIGHT_MONTHS' => 38, 'FIFTY_MONTHS' => 50];

    public function __construct(private array $creds)
    {
    }

    public function email(): string
    {
        return (string) ($this->creds['client_email'] ?? '');
    }

    /** "properties/345678901", "345678901" -> "345678901" */
    public static function id(?string $property): string
    {
        return preg_replace('/\D/', '', (string) $property);
    }

    /** Google Analytics' own screen for the property's settings. */
    public static function adminUrl(string $propertyId, ?string $accountId): string
    {
        return 'https://analytics.google.com/analytics/web/#/' . ($accountId ? 'a' . $accountId : '') . 'p' . self::id($propertyId) . '/admin';
    }

    // ------------------------------------------------------------------ reading

    public function property(string $pid): array
    {
        return $this->call('get', 'v1beta/properties/' . self::id($pid));
    }

    public function keyEvents(string $pid): array
    {
        return (array) ($this->call('get', 'v1beta/properties/' . self::id($pid) . '/keyEvents', [], false, ['pageSize' => 200])['keyEvents'] ?? []);
    }

    public function retention(string $pid): array
    {
        return $this->call('get', 'v1beta/properties/' . self::id($pid) . '/dataRetentionSettings');
    }

    /** The web data streams only. */
    public function streams(string $pid): array
    {
        $all = (array) ($this->call('get', 'v1beta/properties/' . self::id($pid) . '/dataStreams', [], false, ['pageSize' => 50])['dataStreams'] ?? []);

        return array_values(array_filter($all, fn ($s) => ($s['type'] ?? '') === 'WEB_DATA_STREAM'));
    }

    public function enhanced(string $stream): array
    {
        return $this->call('get', 'v1alpha/' . $this->name($stream, 'dataStreams') . '/enhancedMeasurementSettings');
    }

    public function rules(string $stream): array
    {
        return (array) ($this->call('get', 'v1alpha/' . $this->name($stream, 'dataStreams') . '/eventCreateRules', [], false, ['pageSize' => 50])['eventCreateRules'] ?? []);
    }

    public function dimensions(string $pid): array
    {
        return (array) ($this->call('get', 'v1beta/properties/' . self::id($pid) . '/customDimensions', [], false, ['pageSize' => 200])['customDimensions'] ?? []);
    }

    // ------------------------------------------------------------------ changing

    public function addKeyEvent(string $pid, string $event, string $counting = 'ONCE_PER_EVENT'): array
    {
        return $this->call('post', 'v1beta/properties/' . self::id($pid) . '/keyEvents', ['eventName' => $event, 'countingMethod' => $counting], true);
    }

    public function deleteKeyEvent(string $name): void
    {
        $this->call('delete', 'v1beta/' . $this->name($name, 'keyEvents'), [], true);
    }

    public function setRetention(string $pid, string $eventDataRetention): array
    {
        return $this->call('patch', 'v1beta/properties/' . self::id($pid) . '/dataRetentionSettings', ['eventDataRetention' => $eventDataRetention], true, ['updateMask' => 'eventDataRetention']);
    }

    /** $values: [apiField => bool]. */
    public function setEnhanced(string $stream, array $values): array
    {
        return $this->call('patch', 'v1alpha/' . $this->name($stream, 'dataStreams') . '/enhancedMeasurementSettings', $values, true, ['updateMask' => implode(',', array_keys($values))]);
    }

    public function addRule(string $stream, array $rule): array
    {
        return $this->call('post', 'v1alpha/' . $this->name($stream, 'dataStreams') . '/eventCreateRules', $rule, true);
    }

    public function deleteRule(string $name): void
    {
        $this->call('delete', 'v1alpha/' . $this->name($name, 'eventCreateRules'), [], true);
    }

    public function addDimension(string $pid, array $d): array
    {
        return $this->call('post', 'v1beta/properties/' . self::id($pid) . '/customDimensions', $d, true);
    }

    public function archiveDimension(string $name): void
    {
        $this->call('post', 'v1beta/' . $this->name($name, 'customDimensions') . ':archive', [], true);
    }

    // ------------------------------------------------------------------

    /** Only the property's own resource names go into an address. */
    private function name(string $name, string $kind): string
    {
        if (!preg_match('#^properties/\d+/' . $kind . '/[A-Za-z0-9_-]+$#', $name) && !preg_match('#^properties/\d+/dataStreams/\d+/' . $kind . '/[A-Za-z0-9_-]+$#', $name)) {
            throw new RuntimeException('Not a Google Analytics ' . $kind . ' name: ' . mb_substr($name, 0, 80));
        }

        return $name;
    }

    private function call(string $method, string $path, array $body = [], bool $write = false, array $query = []): array
    {
        $req = Http::withToken(GoogleAuth::token($this->creds, $write ? self::EDIT : GoogleAuth::GA))->acceptJson()->timeout(25);
        $url = self::API . $path . ($query ? '?' . http_build_query($query) : '');
        $res = match ($method) {
            'get' => $req->get($url),
            'delete' => $req->delete($url),
            'patch' => $req->patch($url, $body),
            default => $body ? $req->post($url, $body) : $req->withBody('{}', 'application/json')->post($url),
        };
        if (!$res->successful()) {
            throw GaError::from($res, $this->email(), $write);
        }

        return (array) $res->json();
    }
}
