<?php

namespace App\Services\Meetly;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * This app reading Meetly (the contract's AXIS → Meetly §2 and §3), signed
 * like every call between the two:
 *
 *   health()      GET /api/axis/v1/health         {app, version, time, users, payingUsers, livekit, mother}
 *   client($ref)  GET /api/axis/v1/clients/{ref}  the client's live usage, meetings and recordings
 *
 * Used by the admin pages only, and Meetly being down must never break them:
 * every method answers {ok, status, data, message} and never throws. The last
 * health answer is kept (lastHealth()) for the dashboard's link status.
 */
class MeetlyApp
{
    public const BASE = '/api/axis/v1';

    private const LAST_HEALTH = 'meetly:last-health';

    public function configured(): bool
    {
        return (string) config('meetly.app_url', '') !== '' && trim((string) config('meetly.api_token', '')) !== '';
    }

    public function health(): array
    {
        $result = $this->get('/health', 'health');
        try {
            Cache::put(self::LAST_HEALTH, $result + ['at' => MeetlyTime::now()->toIso8601String()], now()->addDays(7));
        } catch (\Throwable $e) {
            // Only the dashboard's memory of it.
        }

        return $result;
    }

    public static function lastHealth(): ?array
    {
        try {
            $last = Cache::get(self::LAST_HEALTH);

            return is_array($last) ? $last : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function client(string $ref): array
    {
        return $this->get('/clients/'.rawurlencode($ref), 'client');
    }

    private function get(string $path, string $note): array
    {
        $base = rtrim((string) config('meetly.app_url', ''), '/');
        $secret = trim((string) config('meetly.api_token', ''));
        $path = self::BASE.$path;

        if ($base === '' || $secret === '') {
            return ['ok' => false, 'status' => null, 'data' => [], 'message' => 'Meetly is not linked yet: set MEETLY_APP_URL and MEETLY_API_TOKEN.'];
        }

        $headers = MeetlySignature::headers($secret, 'GET', $path, null);
        $started = microtime(true);
        try {
            $response = Http::withHeaders($headers)
                ->connectTimeout(min(5, $this->timeout()))
                ->timeout($this->timeout())
                ->withOptions(['allow_redirects' => false])
                ->get($base.$path);
        } catch (\Throwable $e) {
            if (class_exists(\Illuminate\Http\Client\StrayRequestException::class) && $e instanceof \Illuminate\Http\Client\StrayRequestException) {
                throw $e; // Tests only.
            }
            MeetlyApiLog::record('out', 'GET', $path, null, 'unreachable', $this->ms($started), ['note' => $note, 'request_id' => $headers[MeetlySignature::HEADER_REQUEST_ID]]);

            return ['ok' => false, 'status' => null, 'data' => [], 'message' => 'Meetly is not reachable just now.'];
        }

        $status = $response->status();
        $decoded = $response->json();
        $decoded = is_array($decoded) ? $decoded : [];
        $ok = $response->successful() && is_array($decoded['data'] ?? null);
        MeetlyApiLog::record('out', 'GET', $path, $status, $ok ? null : 'http_'.$status, $this->ms($started), ['note' => $note, 'request_id' => $headers[MeetlySignature::HEADER_REQUEST_ID]]);

        if ($ok) {
            return ['ok' => true, 'status' => $status, 'data' => $decoded['data'], 'message' => ''];
        }

        $said = trim((string) ($decoded['message'] ?? ''));
        $message = match (true) {
            $status === 401 => 'Meetly refused the signature: check MEETLY_API_TOKEN and both servers\' clocks.',
            $status === 404 => $said !== '' ? $said : 'Meetly does not know that.',
            $response->successful() => 'Meetly answered without data.',
            default => 'Meetly answered '.$status.($said !== '' ? ': '.$said : '.'),
        };

        return ['ok' => false, 'status' => $status, 'data' => [], 'message' => $message];
    }

    private function timeout(): int
    {
        return max(1, (int) config('meetly.app_timeout', 8));
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
