<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Google Sheets' REST API with the service account saved in ClassMarker > Settings (google.sa,
 * encrypted): a JWT signed with its private key (openssl, as App\Support\GoogleSearchConsole does) for
 * the spreadsheets scope, and the few calls the old updateGoogleSpreadsheet made. Each course's sheet
 * must be shared with the service account's client_email as an Editor.
 */
final class GoogleSheets
{
    public const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    public const API = 'https://sheets.googleapis.com/v4/spreadsheets';

    private const TIMEOUT = 30;

    private function __construct(private readonly array $key)
    {
    }

    public static function ready(): bool
    {
        try {
            return self::parseKey((string) VdCmSetting::get('google.sa')) !== [];
        } catch (SheetError $e) {
            return false;
        }
    }

    public static function make(): self
    {
        $json = VdCmSetting::get('google.sa');
        if (! $json) {
            throw new SheetError('Add a Google service account in ClassMarker > Settings first.', 'setup');
        }

        return new self(self::parseKey($json));
    }

    /**
     * The service account JSON Google gives ("Create key" > JSON), checked: a service account with
     * client_email and a private key this server can sign with.
     *
     * @throws SheetError
     */
    public static function parseKey(string $json): array
    {
        $key = json_decode(trim($json), true);
        if (! is_array($key) || ($key['type'] ?? '') !== 'service_account' || empty($key['client_email']) || empty($key['private_key'])) {
            throw new SheetError('That is not a Google service account key. In Google Cloud, open the service account, Keys > Add key > JSON, and paste the whole file.', 'key');
        }
        if (! filter_var($key['client_email'], FILTER_VALIDATE_EMAIL)) {
            throw new SheetError('The key\'s client_email is not an email address.', 'key');
        }
        if (! @openssl_pkey_get_private((string) $key['private_key'])) {
            throw new SheetError('The key\'s private_key could not be read. Paste the whole JSON file as Google gave it.', 'key');
        }

        return $key;
    }

    public function email(): string
    {
        return (string) $this->key['client_email'];
    }

    /** @return array<string, int> each tab's title => its sheetId */
    public function tabs(string $spreadsheetId): array
    {
        $json = $this->call('get', self::API . '/' . rawurlencode($spreadsheetId) . '?fields=' . rawurlencode('sheets.properties(sheetId,title)'), null, $spreadsheetId);
        $out = [];
        foreach ((array) ($json['sheets'] ?? []) as $sheet) {
            $p = (array) ($sheet['properties'] ?? []);
            if (isset($p['title'], $p['sheetId'])) {
                $out[(string) $p['title']] = (int) $p['sheetId'];
            }
        }

        return $out;
    }

    public function batch(string $spreadsheetId, array $requests): array
    {
        return $this->call('post', self::API . '/' . rawurlencode($spreadsheetId) . ':batchUpdate', ['requests' => $requests], $spreadsheetId);
    }

    /** Copies a tab (into the same spreadsheet, as "Copy of ..."); its new sheetId. */
    public function copyTo(string $spreadsheetId, int $sheetId, string $destination): int
    {
        $json = $this->call('post', self::API . '/' . rawurlencode($spreadsheetId) . '/sheets/' . $sheetId . ':copyTo', ['destinationSpreadsheetId' => $destination], $spreadsheetId);
        if (! isset($json['sheetId'])) {
            throw new SheetError('Google did not say which tab it made.', 'answer');
        }

        return (int) $json['sheetId'];
    }

    public function clear(string $spreadsheetId, string $range): void
    {
        $this->call('post', self::API . '/' . rawurlencode($spreadsheetId) . '/values/' . rawurlencode($range) . ':clear', [], $spreadsheetId);
    }

    /** Writes the values as they are (RAW, like the old tool: text stays text). */
    public function update(string $spreadsheetId, string $range, array $values): void
    {
        $this->call('put', self::API . '/' . rawurlencode($spreadsheetId) . '/values/' . rawurlencode($range) . '?valueInputOption=RAW',
            ['range' => $range, 'majorDimension' => 'ROWS', 'values' => $values], $spreadsheetId);
    }

    private function call(string $method, string $url, ?array $body, string $spreadsheetId, bool $again = true): array
    {
        try {
            $req = Http::withToken($this->token())->acceptJson()->timeout(self::TIMEOUT);
            $res = $body === null ? $req->{$method}($url) : $req->{$method}($url, $body === [] ? (object) [] : $body);
        } catch (ConnectionException $e) {
            throw new SheetError('Google could not be reached. Try again in a minute.', 'http');
        }
        if ($res->successful()) {
            return (array) $res->json();
        }
        $said = (string) ($res->json('error.message') ?? '');
        switch (true) {
            case $res->status() === 401 && $again:
                Cache::forget($this->cacheKey());

                return $this->call($method, $url, $body, $spreadsheetId, false);
            case $res->status() === 403 && preg_match('/has not been used|is disabled|SERVICE_DISABLED/i', $said . ' ' . $res->body()):
                throw new SheetError('The Google Sheets API is off in the service account\'s Google Cloud project. Switch it on (APIs & Services > Library > Google Sheets API), wait a few minutes and try again.', 'api_off');
            case $res->status() === 403:
                throw new SheetError('The Google Sheet is not shared with ' . $this->email() . '. Open the sheet, press Share and add that address as an Editor.', 'not_shared');
            case $res->status() === 404:
                throw new SheetError('Google has no sheet with the ID ' . $spreadsheetId . '. Check the course\'s Google Sheet ID.', 'not_found');
            case $res->status() === 429:
                throw new SheetError('Google asks us to slow down. Try again in a minute.', 'rate');
            default:
                throw new SheetError('Google said: ' . ($said !== '' ? mb_substr($said, 0, 200) : 'HTTP ' . $res->status()) . '.', 'answer');
        }
    }

    private function cacheKey(): string
    {
        return 'vd_cm_google_token:' . md5($this->email() . '|' . self::SCOPE);
    }

    private function token(): string
    {
        return Cache::remember($this->cacheKey(), 3000, function () {
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $aud = (string) ($this->key['token_uri'] ?? 'https://oauth2.googleapis.com/token');
            $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claims = $b64(json_encode(['iss' => $this->email(), 'scope' => self::SCOPE, 'aud' => $aud, 'iat' => $now, 'exp' => $now + 3600]));
            $pkey = openssl_pkey_get_private((string) $this->key['private_key']);
            if (! $pkey || ! openssl_sign($head . '.' . $claims, $sig, $pkey, OPENSSL_ALGO_SHA256)) {
                throw new SheetError('The service account key could not sign a request. Paste the whole JSON again.', 'key');
            }
            try {
                $res = Http::asForm()->timeout(20)->post($aud, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $head . '.' . $claims . '.' . $b64($sig),
                ]);
            } catch (ConnectionException $e) {
                throw new SheetError('Google could not be reached. Try again in a minute.', 'http');
            }
            if (! $res->successful() || ! $res->json('access_token')) {
                throw new SheetError('Google refused the service account: ' . ($res->json('error_description') ?: $res->json('error') ?: 'HTTP ' . $res->status()) . '.', 'auth');
            }

            return (string) $res->json('access_token');
        });
    }
}
