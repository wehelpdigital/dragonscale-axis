<?php

namespace App\Services\Meetly;

use Illuminate\Support\Facades\Http;

/**
 * Account actions on a Meetly user, asked of Meetly directly (the client
 * page's Account card):
 *
 *   POST {MEETLY_APP_URL}/api/axis/v1/clients/{ref}/{action}
 *     password-reset-link  {by}                   Meetly e-mails a reset link
 *     password             {by, password, notify} sets a new password (never kept here)
 *     sign-in-link         {by}                   a one-time 30-minute sign-in link by e-mail
 *     verify-email         {by}
 *     admin                {by, make}             Meetly /admin access on or off
 *     delete               {by, confirmEmail}     closes the account for good
 *
 * Signed like every call between the two apps, and never an event: an event
 * is stored and retried, and a password must never be stored anywhere. Only
 * the path and status are logged (MeetlyApiLog). Answers
 * {ok, status, data, message} and never throws.
 */
class MeetlyAccounts
{
    public const ACTIONS = ['password-reset-link', 'password', 'sign-in-link', 'verify-email', 'admin', 'delete'];

    public function configured(): bool
    {
        return (string) config('meetly.app_url', '') !== '' && trim((string) config('meetly.api_token', '')) !== '';
    }

    /** @param  array<string, mixed>  $body  the action's fields; `by` is added from $by */
    public function act(string $ref, string $action, array $body, array $by): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            return ['ok' => false, 'status' => 422, 'data' => [], 'message' => 'Unknown account action.'];
        }

        $base = rtrim((string) config('meetly.app_url', ''), '/');
        $secret = trim((string) config('meetly.api_token', ''));
        if ($base === '' || $secret === '') {
            return ['ok' => false, 'status' => null, 'data' => [], 'message' => 'Meetly is not linked yet: set MEETLY_APP_URL and MEETLY_API_TOKEN.'];
        }

        $path = MeetlyApp::BASE.'/clients/'.rawurlencode($ref).'/'.$action;
        $json = (string) json_encode($body + ['by' => $by], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = MeetlySignature::headers($secret, 'POST', $path, $json);
        $started = microtime(true);
        $timeout = max(1, (int) config('meetly.app_timeout', 8));

        try {
            $response = Http::withHeaders($headers)
                ->connectTimeout(min(5, $timeout))
                ->timeout(max(15, $timeout))
                ->withOptions(['allow_redirects' => false])
                ->withBody($json, 'application/json')
                ->post($base.$path);
        } catch (\Throwable $e) {
            if (class_exists(\Illuminate\Http\Client\StrayRequestException::class) && $e instanceof \Illuminate\Http\Client\StrayRequestException) {
                throw $e; // Tests only.
            }
            MeetlyApiLog::record('out', 'POST', $path, null, 'unreachable', self::ms($started), ['note' => 'account:'.$action, 'request_id' => $headers[MeetlySignature::HEADER_REQUEST_ID]]);

            return ['ok' => false, 'status' => null, 'data' => [], 'message' => 'Meetly is not reachable just now. Nothing was changed.'];
        }

        $status = $response->status();
        $decoded = $response->json();
        $decoded = is_array($decoded) ? $decoded : [];
        $ok = $response->successful() && is_array($decoded['data'] ?? null);
        MeetlyApiLog::record('out', 'POST', $path, $status, $ok ? null : 'http_'.$status, self::ms($started), ['note' => 'account:'.$action, 'request_id' => $headers[MeetlySignature::HEADER_REQUEST_ID]]);

        if ($ok) {
            return ['ok' => true, 'status' => $status, 'data' => $decoded['data'], 'message' => (string) ($decoded['data']['message'] ?? 'Done.')];
        }

        $said = trim((string) ($decoded['message'] ?? ''));

        return ['ok' => false, 'status' => $status, 'data' => [], 'message' => match (true) {
            $status === 401 => 'Meetly refused the signature: check MEETLY_API_TOKEN and both servers\' clocks.',
            $said !== '' => $said,
            default => 'Meetly answered '.$status.'.',
        }];
    }

    private static function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
