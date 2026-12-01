<?php

namespace App\Services\Games;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * PayPal's Orders API (v2) for the web checkout, with the account set in
 * Games > Website > Payments (client ID and secret, sandbox or live). Only the
 * calls: GamePayments decides what an answer means.
 *
 *   createOrder()  a CAPTURE order; PayPal answers with the page the buyer
 *                  approves it on (the "payer-action" link)
 *   order()        an order as it stands (its status, its capture, the payer)
 *   capture()      takes the money of an approved order (idempotent: the
 *                  PayPal-Request-Id is the order's own)
 *
 * Every call answers ['ok' => bool, 'status' => int, 'json' => array,
 * 'issue' => ?string]: the HTTP status (0 when PayPal could not be reached)
 * and PayPal's issue code on a refusal (ORDER_ALREADY_CAPTURED, say).
 */
class GamesPaypal
{
    public const BASES = [
        'sandbox' => 'https://api-m.sandbox.paypal.com',
        'live' => 'https://api-m.paypal.com',
    ];

    public function createOrder(array $body, string $requestId): array
    {
        return $this->call('POST', '/v2/checkout/orders', $body, ['PayPal-Request-Id' => $requestId, 'Prefer' => 'return=representation']);
    }

    public function order(string $orderId): array
    {
        return $this->call('GET', '/v2/checkout/orders/' . rawurlencode($orderId));
    }

    public function capture(string $orderId): array
    {
        return $this->call('POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', null,
            ['PayPal-Request-Id' => 'capture-' . $orderId, 'Prefer' => 'return=representation']);
    }

    /** Whether the saved client ID and secret work (Payments > Settings, "Test PayPal"). */
    public function test(): array
    {
        Cache::forget($this->tokenKey());
        $token = $this->token(true);

        return $token['ok']
            ? ['ok' => true, 'message' => 'PayPal answered: the ' . GamesSiteSettings::paypal()['mode'] . ' account works.']
            : ['ok' => false, 'message' => 'PayPal refused the client ID and secret (' . ($token['issue'] ?: 'HTTP ' . $token['status']) . '). Check them, and that they are for ' . GamesSiteSettings::paypal()['mode'] . '.'];
    }

    /** The approval page in an order's links. */
    public static function approveUrl(array $order): ?string
    {
        foreach ((array) ($order['links'] ?? []) as $link) {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true) && ! empty($link['href'])) {
                return (string) $link['href'];
            }
        }

        return null;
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
                ? $request->get($this->base() . $path)
                : $request->withBody($body === null ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES), 'application/json')->post($this->base() . $path);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => 0, 'json' => [], 'issue' => 'UNREACHABLE'];
        }

        $json = (array) ($response->json() ?? []);

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'json' => $json,
            'issue' => $response->successful() ? null : (string) ($json['details'][0]['issue'] ?? $json['name'] ?? $json['error'] ?? 'HTTP_' . $response->status()),
        ];
    }

    /** An access token, kept until shortly before PayPal says it expires. */
    private function token(bool $fresh = false): array
    {
        $key = $this->tokenKey();
        if (! $fresh && ($cached = Cache::get($key))) {
            return ['ok' => true, 'status' => 200, 'token' => $cached, 'issue' => null];
        }

        $pp = GamesSiteSettings::paypal();
        if ($pp['clientId'] === '' || $pp['secret'] === '') {
            return ['ok' => false, 'status' => 0, 'token' => null, 'issue' => 'NOT_SET_UP'];
        }

        try {
            $response = Http::asForm()->acceptJson()->withBasicAuth($pp['clientId'], $pp['secret'])
                ->connectTimeout(8)->timeout(20)
                ->post($this->base() . '/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'status' => 0, 'token' => null, 'issue' => 'UNREACHABLE'];
        }

        $token = (string) $response->json('access_token', '');
        if (! $response->successful() || $token === '') {
            return ['ok' => false, 'status' => $response->status(), 'token' => null, 'issue' => (string) ($response->json('error') ?: 'HTTP_' . $response->status())];
        }
        Cache::put($key, $token, max(60, (int) $response->json('expires_in', 3600) - 120));

        return ['ok' => true, 'status' => 200, 'token' => $token, 'issue' => null];
    }

    private function tokenKey(): string
    {
        $pp = GamesSiteSettings::paypal();

        return 'games.paypal.token.' . md5($pp['mode'] . '|' . $pp['clientId'] . '|' . $pp['secret']);
    }

    private function base(): string
    {
        return self::BASES[GamesSiteSettings::paypal()['mode']] ?? self::BASES['sandbox'];
    }
}
