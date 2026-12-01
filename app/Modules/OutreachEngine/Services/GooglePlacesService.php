<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client for Google Places API (New) - Text Search, restricted to one grid cell.
 *
 * Why the New API and not the legacy Nearby Search this module started on:
 *   - Google stopped letting new Cloud projects enable the legacy Places API, so a
 *     fresh key only ever works against places.googleapis.com.
 *   - Nearby Search returned no phone and no website, so every lead had to be
 *     looked up again before it was any use. Text Search hands both back in the
 *     same response (the field mask below), along with the Maps link and the
 *     address split into city and province.
 *   - locationRestriction keeps every result INSIDE the cell. A legacy radius was
 *     only a bias, so a cell's 60 results could be businesses from next door.
 *
 * A cell is searched as a rectangle: the centre plus or minus radiusKm in each
 * direction. Text Search accepts only a rectangle as a hard restriction, and it
 * makes subdivision exact - the four half-size quadrants GeoGridService::subdivide()
 * produces tile their parent square with no gap and no overlap.
 *
 * Every failure is returned (never thrown) as an ->['error'] string prefixed with a
 * status token, because the scraper has to tell a quota stall (OVER_QUERY_LIMIT -
 * wait, then retry the same cell) apart from a dead key (REQUEST_DENIED - stop, a
 * human must fix Settings). Callers classify with isRetryableError() / isFatalError()
 * instead of matching on prose.
 */
class GooglePlacesService
{
    const SEARCH_ENDPOINT = 'https://places.googleapis.com/v1/places:searchText';

    /** Text Search pages are 20 places at most; three pages (60) is Google's ceiling. */
    const PAGE_SIZE = 20;

    /** Widest half-size a cell may ask for, matching the start form's top option. */
    const MAX_RADIUS_METERS = 50000;

    /** Places is normally sub-second; 20s only covers a bad network day. */
    const TIMEOUT_SECONDS = 20;

    /**
     * What each search asks Google for. The rating, phone and website fields put
     * the request on the Text Search Enterprise SKU - still far cheaper than one
     * search plus a Place Details call per business, which is the only other way
     * to get a phone number and a website out of Google.
     */
    const FIELD_MASK = 'places.id,places.displayName,places.formattedAddress,places.addressComponents,'
        . 'places.location,places.types,places.primaryType,places.businessStatus,places.googleMapsUri,'
        . 'places.rating,places.userRatingCount,places.nationalPhoneNumber,places.internationalPhoneNumber,'
        . 'places.websiteUri,nextPageToken';

    /** Worth another attempt later: the key and the request were both fine. */
    const RETRYABLE_STATUSES = [
        'OVER_QUERY_LIMIT',
        'UNKNOWN_ERROR',
        'HTTP_ERROR',
        'TRANSPORT_ERROR',
    ];

    /** Will keep failing identically until someone edits the settings. */
    const FATAL_STATUSES = [
        'REQUEST_DENIED',
        'NOT_CONFIGURED',
        // The month's Google spending limit is reached: park the sweep, cells unspent.
        SpendGuard::STATUS_TOKEN,
    ];

    /** Plain advice that ends every "the key is wrong" message. */
    const KEY_ADVICE = 'In Google Cloud Console, create a server key: enable "Places API (New)", '
        . 'set Application restrictions to None (a website-restricted key never works from a server) '
        . 'and API restrictions to Places API (New). Paste it under Lead Finder > Settings.';

    protected OutreachSetting $settings;

    protected GeoGridService $geo;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
        $this->geo = new GeoGridService();
    }

    /**
     * Is there a Places key saved for this user?
     */
    public function isConfigured(): bool
    {
        return $this->settings->hasPlacesKey();
    }

    /**
     * Text Search for $query inside the square centred on ($lat, $lng).
     *
     * A follow-up page must repeat the exact same arguments plus the token -
     * Google rejects a page request whose other parameters changed.
     *
     * @param  float       $lat
     * @param  float       $lng
     * @param  float       $radiusMeters  Half the square's side, clamped to 50 km.
     * @param  string      $query         Business type, e.g. "resort".
     * @param  string|null $pageToken     nextPageToken from the previous page.
     * @return array ['status'=>string,'results'=>array<int, array>,'nextPageToken'=>?string,'error'=>?string]
     *               Each result is the normalised shape documented on normalizePlace().
     */
    public function searchArea(float $lat, float $lng, float $radiusMeters, string $query, ?string $pageToken = null): array
    {
        if (!$this->isConfigured()) {
            return $this->failure(
                'NOT_CONFIGURED',
                'No Google Places API key is saved. Add one under Lead Finder > Settings.'
            );
        }

        $query = trim($query);

        if ($query === '') {
            return $this->failure('INVALID_REQUEST', 'There is no business type to search for.');
        }

        // Checked on a cell's first page only: once a cell has started, its next pages
        // are allowed through, so a limit never leaves a cell half-read.
        $guard = new SpendGuard($this->settings);
        if (($pageToken === null || $pageToken === '') && $guard->googleBlocked()) {
            $reason = $guard->reason(SpendGuard::GOOGLE);

            return $this->failure(SpendGuard::STATUS_TOKEN, trim(substr($reason, strlen(SpendGuard::STATUS_TOKEN) + 1)));
        }

        $radiusKm = max(0.01, min(self::MAX_RADIUS_METERS, $radiusMeters) / 1000);
        $latDelta = $this->geo->kmToLatDegrees($radiusKm);
        $lngDelta = $this->geo->kmToLngDegrees($radiusKm, $lat);

        $body = [
            'textQuery' => $query,
            'pageSize' => self::PAGE_SIZE,
            'regionCode' => 'PH',
            'languageCode' => 'en',
            'locationRestriction' => [
                'rectangle' => [
                    'low' => [
                        'latitude' => round(max(-90.0, $lat - $latDelta), 7),
                        'longitude' => round(max(-180.0, $lng - $lngDelta), 7),
                    ],
                    'high' => [
                        'latitude' => round(min(90.0, $lat + $latDelta), 7),
                        'longitude' => round(min(180.0, $lng + $lngDelta), 7),
                    ],
                ],
            ],
        ];

        if ($pageToken !== null && $pageToken !== '') {
            $body['pageToken'] = $pageToken;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->withHeaders([
                    'X-Goog-Api-Key' => (string) $this->settings->googlePlacesApiKey,
                    'X-Goog-FieldMask' => self::FIELD_MASK,
                ])
                ->post(self::SEARCH_ENDPOINT, $body);
        } catch (\Throwable $e) {
            return $this->failure(
                'TRANSPORT_ERROR',
                'Could not reach Google Places (' . $e->getMessage() . '). Try again shortly.'
            );
        }

        if (!$response->successful()) {
            [$status, $message] = $this->describeFailure($response);

            return $this->failure($status, $message);
        }

        // Google bills every answered request, an empty patch of map included.
        ApiUsageService::record((int) $this->settings->usersId, OutreachApiUsage::API_PLACES);

        $json = $response->json();

        if (!is_array($json)) {
            return $this->failure('HTTP_ERROR', 'Google Places returned a response we could not read as JSON.');
        }

        $results = [];
        foreach ((array) ($json['places'] ?? []) as $place) {
            if (!is_array($place)) {
                continue;
            }

            $normalised = $this->normalizePlace($place);

            if ($normalised !== null) {
                $results[] = $normalised;
            }
        }

        $token = $json['nextPageToken'] ?? null;

        return [
            // Text Search has no status field of its own. ZERO_RESULTS is kept as the
            // word for "an empty patch of map" - a success, not a fault.
            'status' => empty($results) ? 'ZERO_RESULTS' : 'OK',
            'results' => $results,
            'nextPageToken' => (is_string($token) && $token !== '') ? $token : null,
            'error' => null,
        ];
    }

    /**
     * Should the caller try this same request again later?
     * Reads the status token that every error string is prefixed with.
     */
    public static function isRetryableError(?string $error): bool
    {
        return in_array(static::statusOfError($error), self::RETRYABLE_STATUSES, true);
    }

    /**
     * Is this a dead-key style failure that will repeat until Settings changes?
     * A batch that sees one of these must stop rather than burn through every cell.
     */
    public static function isFatalError(?string $error): bool
    {
        return in_array(static::statusOfError($error), self::FATAL_STATUSES, true);
    }

    /**
     * Pull the leading status token back out of an error string.
     */
    public static function statusOfError(?string $error): string
    {
        $error = trim((string) $error);

        if ($error === '') {
            return '';
        }

        $position = strpos($error, ':');

        return $position === false ? $error : substr($error, 0, $position);
    }

    // ==================== INTERNALS ====================

    /**
     * One Text Search place, flattened into what a lead row needs.
     *
     * @return array{placeId: string, name: string, address: ?string, city: ?string,
     *               province: ?string, latitude: ?float, longitude: ?float,
     *               category: ?string, rating: ?float, ratingsTotal: ?int,
     *               phone: ?string, website: ?string, mapsUrl: ?string,
     *               businessStatus: ?string}|null  Null when the place has no id.
     */
    protected function normalizePlace(array $place): ?array
    {
        $placeId = $this->stringOrNull($place['id'] ?? null);

        if ($placeId === null) {
            return null;
        }

        $types = array_values(array_filter((array) ($place['types'] ?? []), 'is_string'));
        $location = is_array($place['location'] ?? null) ? $place['location'] : [];

        $city = null;
        $province = null;
        foreach ((array) ($place['addressComponents'] ?? []) as $component) {
            if (!is_array($component)) {
                continue;
            }

            $componentTypes = (array) ($component['types'] ?? []);
            $text = $this->stringOrNull($component['longText'] ?? null);

            // In the Philippines Google files the city or municipality as 'locality'
            // and the province as administrative_area_level_2 (level 1 is the region).
            if ($city === null && in_array('locality', $componentTypes, true)) {
                $city = $text;
            }
            if ($province === null && in_array('administrative_area_level_2', $componentTypes, true)) {
                $province = $text;
            }
        }

        return [
            'placeId' => $placeId,
            'name' => (string) $this->stringOrNull($place['displayName']['text'] ?? null),
            'address' => $this->stringOrNull($place['formattedAddress'] ?? null),
            'city' => $city,
            'province' => $province,
            'latitude' => is_numeric($location['latitude'] ?? null) ? (float) $location['latitude'] : null,
            'longitude' => is_numeric($location['longitude'] ?? null) ? (float) $location['longitude'] : null,
            'category' => $this->stringOrNull($place['primaryType'] ?? null) ?? ($types[0] ?? null),
            'rating' => is_numeric($place['rating'] ?? null) ? (float) $place['rating'] : null,
            'ratingsTotal' => is_numeric($place['userRatingCount'] ?? null) ? (int) $place['userRatingCount'] : null,
            'phone' => $this->stringOrNull($place['nationalPhoneNumber'] ?? null)
                ?? $this->stringOrNull($place['internationalPhoneNumber'] ?? null),
            'website' => $this->stringOrNull($place['websiteUri'] ?? null),
            'mapsUrl' => $this->stringOrNull($place['googleMapsUri'] ?? null),
            'businessStatus' => $this->stringOrNull($place['businessStatus'] ?? null),
        ];
    }

    /**
     * Turn a non-2xx answer into [status token, operator-readable sentence].
     *
     * Google's body is {"error": {"code", "message", "status", "details": [{"reason"}]}}.
     * The reason is what tells a website-restricted key from a disabled API from a
     * project without billing, and each of those needs a different fix.
     *
     * @return array{0: string, 1: string}
     */
    protected function describeFailure(Response $response): array
    {
        $code = $response->status();
        $error = (array) data_get($response->json(), 'error', []);
        $googleStatus = (string) ($error['status'] ?? '');
        $googleMessage = trim((string) ($error['message'] ?? ''));

        $reasons = [];
        foreach ((array) ($error['details'] ?? []) as $detail) {
            if (is_array($detail) && !empty($detail['reason'])) {
                $reasons[] = (string) $detail['reason'];
            }
        }

        $said = $googleMessage !== '' ? ' Google said: ' . $googleMessage : '';

        if (in_array('API_KEY_HTTP_REFERRER_BLOCKED', $reasons, true)
            || stripos($googleMessage, 'referer') !== false) {
            return ['REQUEST_DENIED', 'This key only works on certain websites (HTTP referrer restriction), so Google refuses it from a server.' . $said . ' ' . self::KEY_ADVICE];
        }

        if (in_array('API_KEY_IP_ADDRESS_BLOCKED', $reasons, true)) {
            return ['REQUEST_DENIED', 'This key is limited to certain IP addresses and this server is not one of them.' . $said . ' ' . self::KEY_ADVICE];
        }

        if (in_array('SERVICE_DISABLED', $reasons, true)) {
            return ['REQUEST_DENIED', '"Places API (New)" is not enabled on the Google Cloud project this key belongs to.' . $said . ' ' . self::KEY_ADVICE];
        }

        if (in_array('BILLING_DISABLED', $reasons, true)) {
            return ['REQUEST_DENIED', 'Billing is not enabled on the Google Cloud project this key belongs to. Places needs a billing account even inside the free tier.' . $said];
        }

        if (in_array('API_KEY_INVALID', $reasons, true)) {
            return ['REQUEST_DENIED', 'Google does not recognise this API key - it was mistyped or deleted.' . $said . ' ' . self::KEY_ADVICE];
        }

        if ($code === 401 || $code === 403 || $googleStatus === 'PERMISSION_DENIED' || $googleStatus === 'UNAUTHENTICATED') {
            return ['REQUEST_DENIED', 'Google refused this key for Places API (New) - its API restrictions leave Places out, or the API is not enabled on its project.' . $said . ' ' . self::KEY_ADVICE];
        }

        if ($code === 429 || $googleStatus === 'RESOURCE_EXHAUSTED') {
            return ['OVER_QUERY_LIMIT', 'Google is refusing calls for now - the daily quota or the per-minute rate limit is used up. This cell will be retried later.' . $said];
        }

        if ($code === 400 || $googleStatus === 'INVALID_ARGUMENT') {
            return ['INVALID_REQUEST', 'Google rejected the search parameters. While paging, this usually means the page token had expired.' . $said];
        }

        if ($code >= 500) {
            return ['UNKNOWN_ERROR', 'Google Places had a server-side error (HTTP ' . $code . '). The same search usually works on a retry.' . $said];
        }

        return ['HTTP_ERROR', 'Google Places answered HTTP ' . $code . '.' . $said];
    }

    /**
     * Failed search, in the shape callers already destructure.
     */
    protected function failure(string $status, string $message): array
    {
        $error = $status . ': ' . $message;
        Log::warning('[OutreachEngine] Places search failed - ' . $error);

        return [
            'status' => $status,
            'results' => [],
            'nextPageToken' => null,
            'error' => $error,
        ];
    }

    /**
     * Trimmed string, or null for anything empty or non-scalar.
     */
    protected function stringOrNull($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
