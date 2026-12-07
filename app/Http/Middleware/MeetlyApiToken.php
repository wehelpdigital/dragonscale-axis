<?php

namespace App\Http\Middleware;

use App\Services\Meetly\MeetlyApiLog;
use App\Services\Meetly\MeetlySignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Meetly's door into this app (/api/meetly/v1/*), modelled on StreamrApiToken:
 *
 *   1. no MEETLY_API_TOKEN set           -> 503
 *   2. bearer missing or wrong           -> 401
 *   3. X-Meetly-Timestamp off by > 300 s -> 401
 *   4. X-Meetly-Signature does not match -> 401
 *
 * Refusals answer the contract's failure shape {"message": "..."}. The
 * signature is the HMAC of "{timestamp}.{canonical}" with the same token
 * (App\Services\Meetly\MeetlySignature). Every call, refused or not, is
 * written to meetly_api_requests once the response has gone (terminate).
 */
class MeetlyApiToken
{
    private const LOG = 'meetly.api.log';

    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        [$refusal, $code] = $this->refusal($request);

        $response = $refusal ?? $next($request);

        $request->attributes->set(self::LOG, [
            'started' => $started,
            'refused' => $refusal !== null,
            'code' => $code,
        ]);

        return $response;
    }

    /** Written after the response: method, path, status, error code, time taken. */
    public function terminate(Request $request, Response $response): void
    {
        $meta = $request->attributes->get(self::LOG);
        if (! is_array($meta)) {
            return;
        }

        $status = $response->getStatusCode();
        $code = $meta['code'] ?? null;
        if ($code === null && $status >= 400) {
            $code = $status === 429 ? 'rate_limited' : 'http_'.$status;
        }

        MeetlyApiLog::record('in', $request->getMethod(), $request->getPathInfo(), $status, $code,
            (int) round((microtime(true) - (float) $meta['started']) * 1000), [
                'request_id' => $request->header(MeetlySignature::HEADER_REQUEST_ID),
                'ip' => $request->ip(),
                'refusal' => (bool) $meta['refused'],
            ]);
    }

    /** @return array{0: ?Response, 1: ?string} */
    private function refusal(Request $request): array
    {
        $token = trim((string) config('meetly.api_token'));
        if ($token === '') {
            return [response()->json(['message' => 'The Meetly link is not set up in DS AXIS (MEETLY_API_TOKEN).'], 503), 'not_configured'];
        }

        $given = (string) $request->bearerToken();
        if ($given === '' || ! hash_equals($token, $given)) {
            return [response()->json(['message' => 'Unauthenticated.'], 401), 'unauthorized'];
        }

        $timestamp = trim((string) $request->header(MeetlySignature::HEADER_TIMESTAMP, ''));
        $window = max(1, (int) config('meetly.signature_window', 300));
        if (! preg_match('/^\d{1,12}$/', $timestamp) || abs(time() - (int) $timestamp) > $window) {
            return [response()->json(['message' => 'The request time is more than '.$window.' seconds off. Check both servers\' clocks.'], 401), 'stale_timestamp'];
        }

        $given = strtolower(trim((string) $request->header(MeetlySignature::HEADER_SIGNATURE, '')));
        $expected = MeetlySignature::sign($token, (int) $timestamp, MeetlySignature::canonical($request));
        if ($given === '' || ! hash_equals($expected, $given)) {
            return [response()->json(['message' => 'The request signature does not match.'], 401), 'bad_signature'];
        }

        return [null, null];
    }
}
