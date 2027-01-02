<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmSetting;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * ClassMarker's API (https://www.classmarker.com/online-testing/docs/api/), the calls this module needs:
 * GET /v1.json (what the key can see: links and their tests) and GET /v1/links/recent_results.json
 * (results of every link finished after a time, 200 a page, at most 3 months back).
 *
 * Every call is signed with api_key, timestamp (seconds) and signature = sha256(api_key . secret .
 * timestamp), ClassMarker's current way; the old tool's md5 is tried once if sha256 is refused, and the
 * one that worked is kept (api.signature). ClassMarker allows 30 calls an hour per key: we count ours
 * (api.calls) and stop at 28, and keep its "ask again after" (api.waitUntil) when it says so.
 * The key and the secret are never logged or put in a message.
 */
final class ClassmarkerApi
{
    public const BASE = 'https://api.classmarker.com';

    public const PER_HOUR = 30;

    /** Calls left unused each hour (for "Test connection" and a person pressing a button). */
    public const SPARE = 2;

    /** ClassMarker's most results a page (its limit can only be lowered). */
    public const PAGE = 200;

    private const TIMEOUT = 40;

    public function __construct(private readonly string $key, private readonly string $secret)
    {
    }

    public static function ready(): bool
    {
        return VdCmSetting::has('api.key') && VdCmSetting::has('api.secret');
    }

    public static function make(): self
    {
        $key = VdCmSetting::get('api.key');
        $secret = VdCmSetting::get('api.secret');
        if (! $key || ! $secret) {
            throw new ClassmarkerError('Add the ClassMarker API key and secret in ClassMarker > Settings first.', 'setup');
        }

        return new self($key, $secret);
    }

    /**
     * GET /v1.json: the links (and groups) the key can read, with their tests.
     *
     * @return array{links: array<int, array{id: int, name: string, tests: array<int, array{id: int, name: string}>}>}
     */
    public function account(): array
    {
        $json = $this->get('/v1.json');
        $links = [];
        foreach ((array) ($json['links'] ?? []) as $wrap) {
            $link = (array) ($wrap['link'] ?? $wrap);
            $tests = [];
            foreach ((array) ($link['assigned_tests'] ?? []) as $t) {
                $t = (array) ($t['test'] ?? $t);
                if (isset($t['test_id'])) {
                    $tests[] = ['id' => (int) $t['test_id'], 'name' => (string) ($t['test_name'] ?? '')];
                }
            }
            if (isset($link['link_id'])) {
                $links[] = ['id' => (int) $link['link_id'], 'name' => (string) ($link['link_name'] ?? ''), 'tests' => $tests];
            }
        }

        return ['links' => $links];
    }

    /**
     * One page of GET /v1/links/recent_results.json: the results finished after $after (unix seconds).
     *
     * @return array{results: array<int, array>, more: bool, next: ?int, serverTime: ?int}
     */
    public function linkResults(int $after, int $limit = self::PAGE): array
    {
        $json = $this->get('/v1/links/recent_results.json', ['finishedAfterTimestamp' => $after, 'limit' => max(1, min(self::PAGE, $limit))]);
        $results = [];
        foreach ((array) ($json['results'] ?? []) as $wrap) {
            $r = $wrap['result'] ?? null;
            if (is_array($r)) {
                $results[] = $r;
            }
        }

        return [
            'results' => $results,
            'more' => filter_var($json['more_results_exist'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'next' => isset($json['next_finished_after_timestamp']) && is_numeric($json['next_finished_after_timestamp']) ? (int) $json['next_finished_after_timestamp'] : null,
            'serverTime' => isset($json['server_timestamp']) && is_numeric($json['server_timestamp']) ? (int) $json['server_timestamp'] : null,
        ];
    }

    /** Our calls in the last hour. */
    public static function callsThisHour(): int
    {
        return count(self::recentCalls());
    }

    /** When ClassMarker (or our own count) lets us call again; null = now. */
    public static function nextCallAt(): ?int
    {
        $now = Carbon::now()->timestamp;
        $wait = VdCmSetting::int('api.waitUntil');
        if ($wait !== null && $wait > $now) {
            return $wait;
        }
        $calls = self::recentCalls();
        if (count($calls) >= self::PER_HOUR - self::SPARE) {
            return min($calls) + 3600;
        }

        return null;
    }

    /** "10:42 AM" in Manila (where the team is). */
    public static function clock(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, 'Asia/Manila')->format('g:i A');
    }

    private function get(string $path, array $query = []): array
    {
        $chosen = VdCmSetting::get('api.signature');
        $algo = $chosen === 'md5' ? 'md5' : 'sha256';
        $json = $this->send($path, $query, $algo);
        if ($chosen === null && $this->errorCode($json) === 'apiKeyAuthFail') {
            // never signed before: the old tool's md5 may be the one this key takes
            $again = $this->send($path, $query, 'md5');
            if ($this->errorCode($again) === null) {
                VdCmSetting::put('api.signature', 'md5');

                return $again;
            }
        }
        $this->check($json);
        if ($chosen === null) {
            VdCmSetting::put('api.signature', $algo);
        }

        return $json;
    }

    private function send(string $path, array $query, string $algo): array
    {
        $at = self::nextCallAt();
        if ($at !== null) {
            $wait = VdCmSetting::int('api.waitUntil');
            throw new ClassmarkerError(($wait !== null && $wait >= $at)
                ? 'ClassMarker asked us to wait. It answers again at ' . self::clock($at) . ' (Manila).'
                : 'ClassMarker allows ' . self::PER_HOUR . ' calls an hour and we have used them. Try again at ' . self::clock($at) . ' (Manila).', 'rate', $at);
        }
        $ts = Carbon::now()->timestamp;
        $signature = $algo === 'md5' ? md5($this->key . $this->secret . $ts) : hash('sha256', $this->key . $this->secret . $ts);
        self::noteCall($ts);
        try {
            $res = Http::acceptJson()->timeout(self::TIMEOUT)->get(self::BASE . $path, $query + [
                'api_key' => $this->key, 'signature' => $signature, 'timestamp' => $ts,
            ]);
        } catch (ConnectionException $e) {
            throw new ClassmarkerError('ClassMarker could not be reached. Try again in a minute.', 'http');
        }
        $json = $res->json();
        if (! is_array($json)) {
            throw new ClassmarkerError('ClassMarker answered with HTTP ' . $res->status() . ' and no data.', 'http');
        }
        if ($res->status() >= 400 && ! isset($json['status'])) {
            throw new ClassmarkerError('ClassMarker answered with HTTP ' . $res->status() . '.', 'http');
        }

        return $json;
    }

    private function errorCode(array $json): ?string
    {
        return ($json['status'] ?? '') === 'error' ? (string) ($json['error']['error_code'] ?? 'error') : null;
    }

    private function check(array $json): void
    {
        $status = (string) ($json['status'] ?? '');
        if ($status === 'ok' || $status === 'no_results') {
            return;
        }
        $code = $this->errorCode($json) ?? 'answer';
        $said = trim((string) ($json['error']['error_message'] ?? ''));
        switch ($code) {
            case 'rateLimitExceeded':
                $at = (int) ($json['error']['next_request_after'] ?? 0);
                $at = $at > Carbon::now()->timestamp ? $at : Carbon::now()->timestamp + 3600;
                VdCmSetting::put('api.waitUntil', (string) $at);
                throw new ClassmarkerError('ClassMarker allows ' . self::PER_HOUR . ' calls an hour. It answers again at ' . self::clock($at) . ' (Manila).', 'rate', $at);
            case 'apiKeyAuthFail':
                throw new ClassmarkerError('ClassMarker did not accept the API key and secret. Check both in Settings.', 'auth');
            case 'apiKeyInactive':
                throw new ClassmarkerError('This API key is switched off in ClassMarker. Switch it on there (My Account > API keys).', 'auth');
            case 'apiKeyNoGroupPermission':
            case 'apiKeyNoLinkPermission':
                throw new ClassmarkerError('This API key may not read these results. In ClassMarker, give the key access to the links.', 'auth');
            case 'timeStampOutOfRange':
                throw new ClassmarkerError('This server\'s clock and ClassMarker\'s differ by more than 5 minutes, so ClassMarker refused the call.', 'clock');
            case 'finishedAfterTimestampTooEarly':
                throw new ClassmarkerError('ClassMarker only gives results from the last 3 months.', 'too_early');
            default:
                throw new ClassmarkerError('ClassMarker said: ' . ($said !== '' ? mb_substr($said, 0, 200) : $code) . '.', $code);
        }
    }

    /** @return array<int, int> our calls' times in the last hour */
    private static function recentCalls(): array
    {
        $since = Carbon::now()->timestamp - 3600;
        $calls = json_decode((string) VdCmSetting::get('api.calls', '[]'), true);

        return array_values(array_filter(is_array($calls) ? array_map('intval', $calls) : [], fn ($t) => $t > $since));
    }

    private static function noteCall(int $ts): void
    {
        $calls = self::recentCalls();
        $calls[] = $ts;
        VdCmSetting::put('api.calls', json_encode(array_slice($calls, -60)));
    }
}
