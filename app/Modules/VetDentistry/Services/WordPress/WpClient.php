<?php

namespace App\Modules\VetDentistry\Services\WordPress;

use App\Modules\VetDentistry\Models\VdWpSite;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A signed call to a site's DS AXIS plugin (resources/wordpress/CONTRACT.md section 2):
 *
 *   WpClient::for($site)->call('user_lookup', ['email' => 'ann@example.com'])  // the answer's data
 *
 * Throws WpError (reason = the plugin's error code, or no_answer / bad_reply / http_NNN).
 * The answer must carry X-DSAXIS-Reply, the HMAC of the nonce and its body with the site's
 * secret: an answer without it is not the plugin's (a cache page, a firewall's page, another
 * server) and is refused.
 *
 * Tests: Http::fake(['https://site.test/wp-json/dsaxis/v1/ping' => WpClient::fakeReply($site, [...])]).
 */
final class WpClient
{
    public function __construct(private VdWpSite $site)
    {
    }

    public static function for(VdWpSite $site): self
    {
        return new self($site);
    }

    /** The headers of a signed call (also what the hello endpoint checks, the other way round). */
    public static function sign(string $secret, string $siteKey, string $action, string $body, ?int $time = null, ?string $nonce = null): array
    {
        $time = $time ?? time();
        $nonce = $nonce ?? bin2hex(random_bytes(16));

        return [
            'X-DSAXIS-Site' => $siteKey,
            'X-DSAXIS-Time' => (string) $time,
            'X-DSAXIS-Nonce' => $nonce,
            'X-DSAXIS-Signature' => hash_hmac('sha256', $time . "\n" . $nonce . "\n" . $action . "\n" . $body, $secret),
        ];
    }

    /** The signature a reply to $nonce must carry. */
    public static function replySignature(string $secret, string $nonce, string $body): string
    {
        return hash_hmac('sha256', $nonce . "\n" . $body, $secret);
    }

    /**
     * @return array the plugin's data
     * @throws WpError
     */
    public function call(string $action, array $body = [], ?int $timeout = null): array
    {
        if (! preg_match('/^[a-z_]{2,40}$/', $action)) {
            throw new WpError('bad_request', 'Unknown action.');
        }
        $raw = json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timeout = $timeout ?? (int) config('vetdentistry.wordpress.timeout', 30);
        $secret = (string) $this->site->secret;
        if ($secret === '') {
            throw new WpError('no_secret', 'This site has no secret: make a new connection code.');
        }

        $urls = [
            $this->site->url . '/wp-json/dsaxis/v1/' . $action,
            $this->site->url . '/?rest_route=' . rawurlencode('/dsaxis/v1/' . $action),
        ];
        $res = null;
        $nonce = '';
        foreach ($urls as $i => $url) {
            $headers = self::sign($secret, (string) $this->site->siteKey, $action, $raw);
            $nonce = $headers['X-DSAXIS-Nonce'];
            try {
                $res = Http::withHeaders($headers + ['Accept' => 'application/json'])->withBody($raw, 'application/json')
                    ->timeout($timeout)->connectTimeout(min(10, $timeout))->post($url);
            } catch (ConnectionException $e) {
                throw new WpError('no_answer', 'The site did not answer (' . mb_substr($e->getMessage(), 0, 160) . ').');
            }
            // /wp-json/ not served (plain permalinks, a blocked REST API): the other form of the address
            if ($i === 0 && $res->status() === 404 && ! self::isPluginJson($res)) {
                continue;
            }
            break;
        }

        return $this->read($res, $nonce, $secret);
    }

    /** Whether a call works, and what the plugin says about its site (ping), or why not. */
    public function check(): array
    {
        try {
            return ['ok' => true, 'data' => $this->call('ping', [], 20)];
        } catch (WpError $e) {
            return ['ok' => false, 'code' => $e->reason, 'message' => $e->getMessage()];
        }
    }

    private function read(Response $res, string $nonce, string $secret): array
    {
        $body = (string) $res->body();
        $json = json_decode($body, true);
        $sig = (string) $res->header('X-DSAXIS-Reply');
        $signed = $sig !== '' && hash_equals(self::replySignature($secret, $nonce, $body), strtolower($sig));
        if (! is_array($json) || ! array_key_exists('ok', $json)) {
            $what = $res->status() === 404 ? 'no DS AXIS plugin answers there (is it installed and switched on?)' : 'its answer was not the plugin\'s (HTTP ' . $res->status() . ')';
            throw new WpError($res->status() === 404 ? 'no_plugin' : 'bad_reply', 'The site did not answer as the DS AXIS plugin: ' . $what . '.', $res->status());
        }
        if (! $signed) {
            $said = is_array($json['error'] ?? null) ? (string) ($json['error']['message'] ?? '') : '';
            $code = is_array($json['error'] ?? null) ? (string) ($json['error']['code'] ?? '') : '';
            if (in_array($code, ['bad_signature', 'clock', 'replay'], true)) {
                throw new WpError($code, self::refusal($code, $said), $res->status());
            }
            throw new WpError('unsigned', 'The site\'s answer was not signed with this site\'s secret (another site, or an old connection code: paste the new code in the plugin).', $res->status());
        }
        if (empty($json['ok'])) {
            $err = is_array($json['error'] ?? null) ? $json['error'] : [];
            throw new WpError((string) ($err['code'] ?? ('http_' . $res->status())), (string) ($err['message'] ?? 'The plugin refused it.'), $res->status());
        }

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    private static function refusal(string $code, string $said): string
    {
        return match ($code) {
            'clock' => 'The site\'s clock and DS AXIS\'s are more than 5 minutes apart' . ($said ? ' (' . $said . ')' : '') . '.',
            'replay' => 'The site saw this call before.',
            default => 'The plugin did not accept DS AXIS\'s signature: paste this site\'s newest connection code in the plugin (Settings > DS AXIS).',
        };
    }

    private static function isPluginJson(Response $res): bool
    {
        $json = json_decode((string) $res->body(), true);

        return is_array($json) && array_key_exists('ok', $json);
    }

    /**
     * A signed plugin answer for Http::fake (tests): the nonce is read from the request, so it
     * is a callback: Http::fake([$url => WpClient::fakeReply($site, $data)]).
     */
    public static function fakeReply(VdWpSite $site, array $data, bool $ok = true, int $status = 200, ?array $error = null): \Closure
    {
        return function ($request) use ($site, $data, $ok, $status, $error) {
            $body = json_encode($ok ? ['ok' => true, 'data' => (object) $data] : ['ok' => false, 'error' => $error ?? ['code' => 'bad_request', 'message' => 'Refused.']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $nonce = (string) ($request->header('X-DSAXIS-Nonce')[0] ?? '');

            return Http::response($body, $status, ['Content-Type' => 'application/json', 'X-DSAXIS-Reply' => self::replySignature((string) $site->secret, $nonce, $body)]);
        };
    }
}
