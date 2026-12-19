<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Support\UbError;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Ubersuggest's official connection: its MCP server (https://ubersuggest.com/en/mcp), the same
 * data and daily searches as its web app, for any program the account's owner signs in.
 *
 * Signing in is OAuth 2.1: begin() registers this server and gives the address of Ubersuggest's
 * sign-in page; finish() swaps the code it sends back for a token, kept encrypted on the admin's
 * settings row and renewed by itself. call() runs one of Ubersuggest's tools (domain_overview,
 * competitors, match_keywords...) and returns its answer as an array. The server keeps no
 * session: every call is one POST.
 */
final class UbConnect
{
    /** Only what the research reads. */
    const SCOPES = 'profile domain keywords backlinks projects';

    const PROTOCOL = '2025-06-18';
    const CLIENT = 'SEO Manager';

    private bool $greeted = false;
    private string $protocol = self::PROTOCOL;
    private ?string $session = null;
    private int $id = 0;

    public function __construct(private SeoSetting $s)
    {
    }

    public static function for(int $userId): self
    {
        return new self(SeoSetting::for($userId));
    }

    public function connected(): bool
    {
        return $this->s->ub() !== null;
    }

    // ------------------------------------------------------------------ signing in

    /**
     * Start a sign-in that comes back to $redirect. Returns where to send the admin ('url') and
     * what finish() needs (kept in their session): state, verifier, clientId, redirect.
     */
    public static function begin(string $redirect): array
    {
        $meta = self::meta();
        $res = self::post($meta['registration_endpoint'], [
            'client_name' => self::CLIENT, 'redirect_uris' => [$redirect], 'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'], 'token_endpoint_auth_method' => 'none', 'scope' => self::SCOPES,
        ]);
        $clientId = $res->json('client_id');
        if (!$res->successful() || !is_string($clientId) || $clientId === '') {
            throw new UbError($res->serverError() ? UbError::OFFLINE : UbError::REFUSED, 'Ubersuggest did not let DS AXIS start the sign-in (' . self::reason($res) . '). Try again in a few minutes.');
        }
        $verifier = Str::random(64);
        $state = Str::random(40);
        $sep = str_contains($meta['authorization_endpoint'], '?') ? '&' : '?';

        return [
            'state' => $state, 'verifier' => $verifier, 'clientId' => $clientId, 'redirect' => $redirect,
            'url' => $meta['authorization_endpoint'] . $sep . http_build_query([
                'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $redirect, 'scope' => self::SCOPES, 'state' => $state,
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256',
                'resource' => self::endpoint(),
            ], '', '&', PHP_QUERY_RFC3986),
        ];
    }

    /** The admin signed in: swap the code for a token, keep it, and read whose account it is. */
    public function finish(string $code, array $begun): void
    {
        $res = self::post(self::meta()['token_endpoint'], [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $begun['clientId'], 'code_verifier' => $begun['verifier'],
            'redirect_uri' => $begun['redirect'], 'resource' => self::endpoint(),
        ], true);
        $token = $res->json('access_token');
        if (!$res->successful() || !is_string($token) || $token === '') {
            throw new UbError($res->serverError() ? UbError::OFFLINE : UbError::REFUSED, 'Ubersuggest did not finish the sign-in (' . self::reason($res) . '). Press Connect and try again.');
        }
        $this->s->setUb(self::tokens($res, ['clientId' => $begun['clientId']]));
        $this->s->forceFill(['ubConnectedAt' => Carbon::now(), 'ubError' => null, 'ubEmail' => null])->save();

        try {
            $who = $this->call('auth_status');
            $this->s->forceFill(['ubEmail' => isset($who['email']) ? mb_substr((string) $who['email'], 0, 190) : null])->save();
        } catch (UbError $e) {
            if ($e->kind === UbError::SIGNED_OUT) {
                throw $e;
            }
            // signed in; whose account it is can be read later
        }
    }

    /** Forget the connection (and tell Ubersuggest, when it listens). */
    public function disconnect(): void
    {
        $a = $this->s->ub();
        $this->s->setUb(null);
        $this->s->forceFill(['ubEmail' => null, 'ubConnectedAt' => null, 'ubError' => null])->save();
        if ($a) {
            try {
                self::post(self::meta()['revocation_endpoint'], ['token' => $a['refreshToken'] ?? $a['accessToken'], 'client_id' => $a['clientId']], true);
            } catch (\Throwable $e) {
                // gone here either way
            }
        }
    }

    // ------------------------------------------------------------------ asking

    /**
     * Run one of Ubersuggest's tools; its answer as an array ([] = it has nothing on that).
     *
     * @throws UbError
     */
    public function call(string $tool, array $args = []): array
    {
        $this->greet();
        $res = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $args ?: new \stdClass()]) ?? [];
        $text = '';
        foreach ((array) ($res['content'] ?? []) as $c) {
            if (is_array($c) && ($c['type'] ?? '') === 'text') {
                $text .= (string) ($c['text'] ?? '');
            }
        }
        if (!empty($res['isError'])) {
            throw self::toolError($text);
        }
        if (is_array($res['structuredContent'] ?? null) && $res['structuredContent']) {
            return $res['structuredContent'];
        }
        $json = json_decode($text, true);
        if (is_array($json)) {
            return $json;
        }
        if (trim($text) === '') {
            return [];
        }
        throw self::toolError($text);
    }

    /** What went wrong inside a tool, from the words Ubersuggest uses for it. */
    private static function toolError(string $text): UbError
    {
        $text = trim(preg_replace('/^\s*Error:\s*/i', '', strip_tags($text)));
        $short = mb_substr($text !== '' ? $text : 'no reason given', 0, 160);
        if (preg_match('/timed? ?out|pending|still (building|preparing|running)/i', $text)) {
            return new UbError(UbError::PREPARING, 'Ubersuggest was still preparing this report.');
        }
        if (preg_match('/too many requests|rate.?limit|\b429\b/i', $text) && !preg_match('/daily|today|quota|plan/i', $text)) {
            return new UbError(UbError::OFFLINE, 'Ubersuggest asked to slow down (' . $short . ').');
        }
        if (preg_match('/limit|quota|\b40[23]\b|upgrade|not (included|available) (in|on) your plan/i', $text)) {
            return new UbError(UbError::LIMIT, 'Ubersuggest refused it: today\'s searches are used up, or your plan does not cover it (' . $short . ').');
        }
        if (preg_match('/\b50[0234]\b|temporar|try again/i', $text)) {
            return new UbError(UbError::OFFLINE, 'Ubersuggest had a problem (' . $short . ').');
        }

        return new UbError(UbError::REFUSED, 'Ubersuggest said: ' . $short);
    }

    /** MCP's hello: the protocol version both speak. Once per run of this object. */
    private function greet(): void
    {
        if ($this->greeted) {
            return;
        }
        $hi = $this->rpc('initialize', ['protocolVersion' => self::PROTOCOL, 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => self::CLIENT, 'version' => '1.0']]);
        $this->protocol = is_string($hi['protocolVersion'] ?? null) ? $hi['protocolVersion'] : self::PROTOCOL;
        $this->greeted = true;
        $this->rpc('notifications/initialized', [], true);
    }

    /** One JSON-RPC message; its result (null for a notification). */
    private function rpc(string $method, array $params, bool $notify = false): ?array
    {
        $renewed = false;
        $tries = 0;
        while (true) {
            $msg = ['jsonrpc' => '2.0', 'method' => $method, 'params' => $params ?: new \stdClass()];
            if (!$notify) {
                $msg['id'] = ++$this->id;
            }
            $headers = ['Accept' => 'application/json, text/event-stream'];
            if ($this->greeted) {
                $headers['MCP-Protocol-Version'] = $this->protocol;
            }
            if ($this->session) {
                $headers['Mcp-Session-Id'] = $this->session;
            }
            $token = $this->token();
            try {
                $res = Http::withToken($token)->withHeaders($headers)->withoutRedirecting()->connectTimeout(15)->timeout(80)
                    ->withBody((string) json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json')->post(self::endpoint());
            } catch (ConnectionException $e) {
                if ($tries++ < 1) {
                    Sleep::for(3)->seconds();
                    continue;
                }
                throw new UbError(UbError::OFFLINE, 'Ubersuggest could not be reached.');
            }
            if ($res->status() === 401) {
                if (!$renewed) {
                    $renewed = true;
                    $this->renew($token);
                    continue;
                }
                $this->signedOut();
            }
            if (in_array($res->status(), [429, 500, 502, 503, 504], true)) {
                if ($tries++ < 2) {
                    Sleep::for(3 * $tries)->seconds();
                    continue;
                }
                throw new UbError(UbError::OFFLINE, 'Ubersuggest had a problem (it answered ' . $res->status() . ').');
            }
            if (!$res->successful()) {
                throw new UbError(UbError::REFUSED, 'Ubersuggest said: ' . self::reason($res));
            }
            if ($method === 'initialize' && $res->header('Mcp-Session-Id') !== '') {
                $this->session = $res->header('Mcp-Session-Id');
            }
            if ($notify) {
                return null;
            }
            $answer = self::message($res, $msg['id']);
            if (!$answer) {
                throw new UbError(UbError::OFFLINE, 'Ubersuggest\'s answer could not be read.');
            }
            if (isset($answer['error'])) {
                throw self::toolError((string) ($answer['error']['message'] ?? ''));
            }

            return (array) ($answer['result'] ?? []);
        }
    }

    /** The JSON-RPC answer with this id: the body itself, or one of its "data:" events. */
    private static function message(Response $res, int $id): ?array
    {
        $body = $res->body();
        $all = [];
        if (str_contains(strtolower($res->header('Content-Type')), 'text/event-stream')) {
            foreach (preg_split('/\r?\n\r?\n/', $body) as $event) {
                $data = implode("\n", array_map(fn ($l) => ltrim(substr($l, 5), ' '), array_filter(preg_split('/\r?\n/', $event), fn ($l) => str_starts_with($l, 'data:'))));
                if ($data !== '') {
                    $all[] = json_decode($data, true);
                }
            }
        } else {
            $j = json_decode($body, true);
            $all = is_array($j) && array_is_list($j) ? $j : [$j];
        }
        foreach ($all as $m) {
            if (is_array($m) && ($m['id'] ?? null) == $id && (isset($m['result']) || isset($m['error']))) {
                return $m;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ the token

    private function token(): string
    {
        $a = $this->s->ub();
        if (!$a) {
            throw new UbError(UbError::SIGNED_OUT, $this->s->ubError ?: 'Ubersuggest is not connected: press Connect Ubersuggest in SEO Manager > Settings.');
        }
        if (!empty($a['expiresAt']) && $a['expiresAt'] <= Carbon::now()->getTimestamp() + 60) {
            return $this->renew($a['accessToken']);
        }

        return $a['accessToken'];
    }

    /**
     * A new token for $old. One process at a time: a refresh token works once, and another
     * process may have renewed it a moment ago (then its token is used).
     */
    private function renew(string $old): string
    {
        $lock = Cache::lock('seo-ub-token-' . $this->s->id, 60);
        try {
            $lock->block(45);
        } catch (LockTimeoutException $e) {
            throw new UbError(UbError::OFFLINE, 'The Ubersuggest connection is busy.');
        }
        try {
            $this->s->refresh();
            $a = $this->s->ub();
            if (!$a) {
                throw new UbError(UbError::SIGNED_OUT, $this->s->ubError ?: 'Ubersuggest is not connected: press Connect Ubersuggest in SEO Manager > Settings.');
            }
            if ($a['accessToken'] !== $old) {
                return $a['accessToken'];
            }
            if (empty($a['refreshToken'])) {
                $this->signedOut();
            }
            $res = self::post(self::meta()['token_endpoint'], [
                'grant_type' => 'refresh_token', 'refresh_token' => $a['refreshToken'], 'client_id' => $a['clientId'], 'resource' => self::endpoint(),
            ], true);
            if ($res->serverError() || $res->status() === 429) {
                throw new UbError(UbError::OFFLINE, 'Ubersuggest had a problem (it answered ' . $res->status() . ').');
            }
            if (!$res->successful() || !is_string($res->json('access_token'))) {
                $this->signedOut();
            }
            $this->s->setUb(self::tokens($res, $a));
            $this->s->save();

            return (string) $res->json('access_token');
        } finally {
            $lock->release();
        }
    }

    /** Ubersuggest no longer knows us: forget the token and say so on the pages. */
    private function signedOut(): never
    {
        $msg = 'Ubersuggest ended the connection: press Connect Ubersuggest and sign in again.';
        $this->s->setUb(null);
        $this->s->forceFill(['ubError' => $msg])->save();

        throw new UbError(UbError::SIGNED_OUT, $msg);
    }

    private static function tokens(Response $res, array $old): array
    {
        $ttl = (int) $res->json('expires_in');

        return [
            'clientId' => $old['clientId'],
            'accessToken' => (string) $res->json('access_token'),
            'refreshToken' => is_string($res->json('refresh_token')) ? $res->json('refresh_token') : ($old['refreshToken'] ?? null),
            'expiresAt' => $ttl > 0 ? Carbon::now()->getTimestamp() + $ttl : null,
        ];
    }

    // ------------------------------------------------------------------ addresses

    public static function endpoint(): string
    {
        return rtrim((string) config('seo.ubersuggest.mcp'), '/');
    }

    /** Where Ubersuggest signs programs in, as it publishes it (its usual addresses when it does not answer). */
    private static function meta(): array
    {
        $p = parse_url(self::endpoint());
        $base = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $usual = ['authorization_endpoint' => $base . '/authorize', 'token_endpoint' => $base . '/token', 'registration_endpoint' => $base . '/register', 'revocation_endpoint' => $base . '/revoke'];
        $key = 'seo-ub-signin-' . md5($base);
        $meta = Cache::get($key);
        if (is_array($meta)) {
            return $meta;
        }
        try {
            $res = Http::acceptJson()->withoutRedirecting()->connectTimeout(10)->timeout(20)->get($base . '/.well-known/oauth-authorization-server');
        } catch (ConnectionException $e) {
            return $usual;
        }
        if (!$res->successful()) {
            return $usual;
        }
        $meta = $usual;
        foreach (array_keys($usual) as $k) {
            $url = $res->json($k);
            // tokens only ever go to Ubersuggest
            if (is_string($url) && (str_starts_with($url, $base . '/') || preg_match('#^https://([a-z0-9-]+\.)*(ubersuggest|neilpatel|neilpatelapi)\.com/#i', $url))) {
                $meta[$k] = $url;
            }
        }
        Cache::put($key, $meta, 3600);

        return $meta;
    }

    private static function post(string $url, array $data, bool $form = false): Response
    {
        try {
            $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(15)->timeout(30);

            return $form ? $http->asForm()->post($url, $data) : $http->asJson()->post($url, $data);
        } catch (ConnectionException $e) {
            throw new UbError(UbError::OFFLINE, 'Ubersuggest could not be reached. Try again in a few minutes.');
        }
    }

    /** Why a request was refused, in Ubersuggest's words (never the request itself). */
    private static function reason(Response $res): string
    {
        $why = $res->json('error_description') ?: $res->json('error.message') ?: $res->json('error') ?: $res->json('message');

        return is_string($why) && $why !== '' ? mb_substr(strip_tags($why), 0, 140) : 'it answered ' . $res->status();
    }
}
