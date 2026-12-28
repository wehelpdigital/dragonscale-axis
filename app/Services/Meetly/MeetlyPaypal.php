<?php

namespace App\Services\Meetly;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * PayPal's Orders API (v2) for Meetly checkouts: the twin of
 * App\Services\Games\GamesPaypal, reading the account from
 * MeetlySettings::paypalAccount() (MEETLY_PAYPAL_*, the _SANDBOX pair while
 * Settings test with PayPal's Sandbox, or the company account of Games >
 * Website > Payments); on('live' | 'sandbox') pins one mode's account, a
 * payment's own. Only the calls: MeetlyPayments decides what an answer means.
 *
 * Every call answers ['ok' => bool, 'status' => int, 'json' => array,
 * 'issue' => ?string]: the HTTP status (0 when PayPal could not be reached)
 * and PayPal's issue code on a refusal (ORDER_ALREADY_CAPTURED, say).
 */
class MeetlyPaypal
{
    public const BASES = [
        'sandbox' => 'https://api-m.sandbox.paypal.com',
        'live' => 'https://api-m.paypal.com',
    ];

    /** null: the account checkouts use now. */
    private ?string $mode = null;

    /** The same calls on one mode's account (a payment's own, whatever Settings use now); null: now's. */
    public function on(?string $mode): self
    {
        $pinned = clone $this;
        $pinned->mode = in_array($mode, ['live', 'sandbox'], true) ? $mode : null;

        return $pinned;
    }

    /** The mode these calls go to. */
    public function mode(): string
    {
        return $this->account()['mode'];
    }

    public function createOrder(array $body, string $requestId): array
    {
        return $this->call('POST', '/v2/checkout/orders', $body, ['PayPal-Request-Id' => $requestId, 'Prefer' => 'return=representation']);
    }

    public function order(string $orderId): array
    {
        return $this->call('GET', '/v2/checkout/orders/'.rawurlencode($orderId));
    }

    public function capture(string $orderId): array
    {
        return $this->call('POST', '/v2/checkout/orders/'.rawurlencode($orderId).'/capture', null,
            ['PayPal-Request-Id' => 'meetly-capture-'.$orderId, 'Prefer' => 'return=representation']);
    }

    /** The approval page in an order's links: only ever a paypal.com address. */
    public static function approveUrl(array $order): ?string
    {
        foreach ((array) ($order['links'] ?? []) as $link) {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true) && ! empty($link['href'])) {
                $href = (string) $link['href'];

                return self::isPaypalUrl($href) ? $href : null;
            }
        }

        return null;
    }

    public static function isPaypalUrl(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return ($parts['scheme'] ?? '') === 'https' && ($host === 'paypal.com' || str_ends_with($host, '.paypal.com'));
    }

    private function call(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $token = $this->token();
        if (! $token['ok']) {
            return $token + ['json' => []];
        }

        $answer = $this->send($method, $path, $body, $headers, (string) $token['token']);
        if ($answer['status'] === 401) {
            // A token PayPal dropped early: a new one, once.
            Cache::forget($this->tokenKey());
            $token = $this->token();
            if ($token['ok']) {
                $answer = $this->send($method, $path, $body, $headers, (string) $token['token']);
            }
        }

        return $answer;
    }

    private function send(string $method, string $path, ?array $body, array $headers, string $token): array
    {
        try {
            $request = Http::withToken($token)->acceptJson()->withHeaders($headers)->connectTimeout(8)->timeout(30);
            $response = $method === 'GET'
                ? $request->get($this->base().$path)
                : $request->withBody($body === null ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES), 'application/json')->post($this->base().$path);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => 0, 'json' => [], 'issue' => 'UNREACHABLE'];
        }

        $json = (array) ($response->json() ?? []);

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'json' => $json,
            'issue' => $response->successful() ? null : (string) ($json['details'][0]['issue'] ?? $json['name'] ?? $json['error'] ?? 'HTTP_'.$response->status()),
        ];
    }

    /** An access token, kept until shortly before PayPal says it expires. */
    private function token(): array
    {
        $key = $this->tokenKey();
        if ($cached = Cache::get($key)) {
            return ['ok' => true, 'status' => 200, 'token' => $cached, 'issue' => null];
        }

        $pp = $this->account();
        if ($pp['clientId'] === '' || $pp['secret'] === '') {
            return ['ok' => false, 'status' => 0, 'token' => null, 'issue' => 'NOT_SET_UP'];
        }

        try {
            $response = Http::asForm()->acceptJson()->withBasicAuth($pp['clientId'], $pp['secret'])
                ->connectTimeout(8)->timeout(20)
                ->post($this->base().'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => 0, 'token' => null, 'issue' => 'UNREACHABLE'];
        }

        $token = (string) $response->json('access_token', '');
        if (! $response->successful() || $token === '') {
            return ['ok' => false, 'status' => $response->status(), 'token' => null, 'issue' => (string) ($response->json('error') ?: 'HTTP_'.$response->status())];
        }
        Cache::put($key, $token, max(60, (int) $response->json('expires_in', 3600) - 120));

        return ['ok' => true, 'status' => 200, 'token' => $token, 'issue' => null];
    }

    private function tokenKey(): string
    {
        $pp = $this->account();

        return 'meetly.paypal.token.'.md5($pp['mode'].'|'.$pp['clientId'].'|'.$pp['secret']);
    }

    private function base(): string
    {
        return self::BASES[$this->account()['mode']] ?? self::BASES['sandbox'];
    }

    private function account(): array
    {
        return MeetlySettings::paypalAccount($this->mode);
    }
}
