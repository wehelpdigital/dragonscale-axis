<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\UbConnect;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for Ubersuggest's official connection (its MCP server and sign-in), speaking as the
 * real one was seen to on 2026-12-20: JSON-RPC over one POST each, a tool's answer as JSON text,
 * failures as isError with "Error: ...", the sign-in as OAuth with PKCE. The answers have the
 * real tools' shapes.
 */
trait FakesUbersuggest
{
    protected string $mcp = 'https://ubersuggest-mcp.neilpatelapi.com';

    /** [tool, arguments] of every call, in order. */
    protected array $ubCalls = [];
    /** tool => array | fn (array $args, int $nth): array|string|int ("Error: ..." = the tool failed, a number = that HTTP status). */
    protected array $ubAnswers = [];
    /** The access token the server takes now (a renewal moves it on), and the refresh token that works (null = none does). */
    protected string $ubToken = 'at-1';
    protected ?string $ubRefresh = 'rt-1';
    protected int $ubRenewals = 0;
    protected int $ubSignIns = 0;
    /** Answer as a stream of events instead of plain JSON. */
    protected bool $ubSse = false;
    /** The requests to its sign-in (register, token, revoke) and the JSON-RPC methods called. */
    protected array $ubSignIn = [];
    protected array $ubMethods = [];

    protected function fakeUbersuggest(array $answers = []): void
    {
        $this->ubAnswers = $answers + $this->ubAnswers;
        Http::fake(['ubersuggest-mcp.neilpatelapi.com/*' => fn (Request $r) => $this->ubersuggest($r)]);
    }

    /** The admin's account, connected. */
    protected function connectUbersuggest(int $expiresIn = 3600): SeoSetting
    {
        $this->fakeUbersuggest();
        $s = SeoSetting::for($this->admin()->id);
        $s->setUb(['clientId' => 'ubersuggest-mcp', 'accessToken' => $this->ubToken, 'refreshToken' => $this->ubRefresh, 'expiresAt' => now()->getTimestamp() + $expiresIn]);
        $s->forceFill(['ubEmail' => 'owner@example.test', 'ubConnectedAt' => now()])->save();

        return $s;
    }

    protected function asked(string $tool): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->ubCalls, fn ($c) => $c[0] === $tool)));
    }

    private function ubersuggest(Request $r)
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        if ($path === '/.well-known/oauth-authorization-server') {
            return Http::response([
                'issuer' => $this->mcp . '/', 'authorization_endpoint' => $this->mcp . '/authorize', 'token_endpoint' => $this->mcp . '/token',
                'registration_endpoint' => $this->mcp . '/register', 'revocation_endpoint' => $this->mcp . '/revoke', 'code_challenge_methods_supported' => ['S256'],
            ]);
        }
        if (in_array($path, ['/register', '/token', '/revoke'], true)) {
            $this->ubSignIn[] = [$path, $r->data()];
            if ($path === '/register') {
                return Http::response($r->data() + ['client_id' => 'ubersuggest-mcp'], 201);
            }
            if ($path === '/revoke') {
                return Http::response([]);
            }
            $d = $r->data();
            if ($d['grant_type'] === 'refresh_token') {
                if ($this->ubRefresh === null || $d['refresh_token'] !== $this->ubRefresh) {
                    return Http::response(['error' => 'invalid_grant', 'error_description' => 'refresh token is not valid'], 400);
                }
                $this->ubRenewals++;
                $n = 1 + $this->ubRenewals;
                $this->ubToken = 'at-' . $n;
                $this->ubRefresh = 'rt-' . $n;
            } elseif ($d['code'] !== 'good-code') {
                return Http::response(['error' => 'invalid_request', 'error_description' => 'code is not valid'], 400);
            } else {
                $this->ubSignIns++;
            }

            return Http::response(['access_token' => $this->ubToken, 'refresh_token' => $this->ubRefresh, 'token_type' => 'Bearer', 'expires_in' => 3600]);
        }

        $this->assertSame('/mcp', $path);
        $this->assertSame('POST', $r->method());
        $this->assertStringContainsString('application/json', $r->header('Accept')[0]);
        $this->assertStringContainsString('text/event-stream', $r->header('Accept')[0]);
        if ($r->header('Authorization') !== ['Bearer ' . $this->ubToken]) {
            return Http::response(['error' => 'invalid_token', 'error_description' => 'Invalid access token'], 401);
        }
        $m = json_decode($r->body(), true);
        $this->ubMethods[] = $m['method'];
        $this->assertSame('2.0', $m['jsonrpc']);
        if ($m['method'] === 'initialize') {
            return $this->rpc($m['id'], ['protocolVersion' => UbConnect::PROTOCOL, 'capabilities' => ['tools' => []], 'serverInfo' => ['name' => 'ubersuggest', 'version' => '1']]);
        }
        $this->assertSame([UbConnect::PROTOCOL], $r->header('MCP-Protocol-Version'));
        if ($m['method'] === 'notifications/initialized') {
            $this->assertArrayNotHasKey('id', $m);

            return Http::response('', 202);
        }
        $this->assertSame('tools/call', $m['method']);
        $tool = $m['params']['name'];
        $args = $m['params']['arguments'];
        $this->ubCalls[] = [$tool, $args];
        $answer = $this->ubAnswers[$tool] ?? self::ubReal($tool, $args);
        if ($answer instanceof \Closure) {
            $answer = $answer($args, count($this->asked($tool)));
        }
        if (is_int($answer)) {
            return Http::response('busy', $answer);
        }

        return $this->rpc($m['id'], ['content' => [['type' => 'text', 'text' => is_string($answer) ? $answer : json_encode($answer ?: new \stdClass())]]] + (is_string($answer) ? ['isError' => true] : []));
    }

    private function rpc(int $id, array $result)
    {
        $json = json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);

        return $this->ubSse
            ? Http::response(": ping\n\nevent: message\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/message\",\"params\":{}}\n\nevent: message\ndata: " . $json . "\n\n", 200, ['Content-Type' => 'text/event-stream'])
            : Http::response($json, 200, ['Content-Type' => 'application/json']);
    }

    /** What the real tools answer, in their real shapes (made-up numbers for touristguide.ph). */
    protected static function ubReal(string $tool, array $args): array
    {
        $d = $args['domain'] ?? '';
        $ideas = fn (array $words) => array_map(fn ($w) => ['keyword' => $w[0], 'search_intent' => 'informational', 'volume' => $w[1], 'sd' => $w[2], 'pd' => 12, 'cpc' => 0.3, 'competition' => 0.1], $words);

        return match ($tool) {
            'auth_status' => ['authenticated' => true, 'email' => 'owner@example.test', 'tier' => 'free'],
            'user_limits' => ['usage' => ['account' => ['reports' => ['used' => 9, 'limit' => 300]], 'projects' => []]],
            'domain_overview' => [
                'domain' => $d, 'organic' => 812, 'traffic' => 5400, 'paidKeywords' => 0, 'paidTraffic' => 0, 'domainAuthority' => 24, 'backlinks' => 1310, 'refDomains' => 140, 'follow' => 900, 'noFollow' => 410,
                'domainTraffic' => ['202611' => ['paidTraffic' => 0, 'searchTraffic' => 5400, 'paidKw' => 0, 'searchKw' => 812], '202610' => ['paidTraffic' => 0, 'searchTraffic' => 4100, 'paidKw' => 0, 'searchKw' => 700]],
                'organicKeywords' => [['keyword' => 'beach resorts batangas', 'volume' => 2900, 'sd' => 38, 'cpc' => 17.2, 'cpcDollars' => 0.3, 'position' => 6, 'traffic' => 120, 'url' => 'https://' . $d . '/batangas', 'domain' => $d . ':organic:en:2608']],
                'notes' => 'traffic is an estimate',
            ],
            'domain_keywords' => ['results' => $d === 'touristguide.ph' ? [
                ['position' => 6, 'keyword' => 'beach resorts batangas', 'search_intent' => 'commercial', 'volume' => 2900, 'cpc' => 0.3, 'pd' => 20, 'sd' => 38, 'traffic' => 120, 'url' => 'https://touristguide.ph/batangas'],
                ['position' => 11, 'keyword' => 'tourist spots in batangas', 'search_intent' => 'informational', 'volume' => 1900, 'cpc' => 0.1, 'pd' => 5, 'sd' => 30, 'traffic' => 40, 'url' => 'https://touristguide.ph/batangas'],
            ] : [['position' => 2, 'keyword' => 'diving in anilao ' . strtok($d, '.'), 'search_intent' => 'informational', 'volume' => 3600, 'cpc' => 0.2, 'pd' => 5, 'sd' => 28, 'traffic' => 900, 'url' => 'https://' . $d . '/anilao-diving-guide']]],
            'competitors' => ['results' => [
                ['domain' => 'facebook.com', 'commonKeywordCount' => 700, 'gapKeywordCount' => 9000, 'traffic' => 9000000, 'organic' => 900000, 'backlinks' => 99999, 'domainAuthority' => 96],
                ['domain' => 'www.touristguide.ph', 'commonKeywordCount' => 812, 'gapKeywordCount' => 0, 'traffic' => 5400, 'organic' => 812, 'backlinks' => 1310, 'domainAuthority' => 24],
                ['domain' => 'travelph.com', 'commonKeywordCount' => 310, 'gapKeywordCount' => 5100, 'traffic' => 42000, 'organic' => 5410, 'backlinks' => 8000, 'domainAuthority' => 41],
                ['domain' => 'beachhopper.ph', 'commonKeywordCount' => 120, 'gapKeywordCount' => 2100, 'traffic' => 18000, 'organic' => 2220, 'backlinks' => 900, 'domainAuthority' => 33],
                ['domain' => 'bignews.ph', 'commonKeywordCount' => 4, 'gapKeywordCount' => 80000, 'traffic' => 700000, 'organic' => 80004, 'backlinks' => 50000, 'domainAuthority' => 70],
                ['domain' => 'smallblog.ph', 'commonKeywordCount' => 3, 'gapKeywordCount' => 60, 'traffic' => 900, 'organic' => 63, 'backlinks' => 40, 'domainAuthority' => 12],
            ]],
            'domain_top_pages' => ['topPages' => [
                ['path' => '/anilao-diving-guide', 'domain' => $d, 'url' => 'https://' . $d . '/anilao-diving-guide', 'title' => 'Anilao diving', 'traffic' => 3200, 'backlinks' => 12, 'refdomains' => 8],
                ['path' => '/calatagan-beaches', 'domain' => $d, 'url' => 'https://' . $d . '/calatagan-beaches', 'title' => 'Calatagan', 'traffic' => 1500, 'backlinks' => 3, 'refdomains' => 2],
            ], 'nextKey' => null],
            'backlinks' => ['done' => true, 'backlinks' => [
                ['url_from' => 'https://news.ph/top-beaches', 'url_to' => 'https://' . $d . '/', 'title' => 'Top beaches', 'anchor' => 'guide', 'nofollow' => false, 'inlink_rank' => 40, 'domain_inlink_rank' => 55, 'first_seen' => '2026-01-02'],
                ['url_from' => 'https://blog.example.ph/trip', 'url_to' => 'https://' . $d . '/', 'title' => 'Trip', 'anchor' => 'here', 'nofollow' => true, 'inlink_rank' => 4, 'domain_inlink_rank' => 18, 'first_seen' => '2026-03-02'],
            ]],
            'backlinks_overview' => ['domainAuthority' => 3, 'backlinks' => 5, 'refDomains' => 2],
            'backlink_opportunity' => ['done' => true, 'nextKey' => null, 'backlinks' => [
                ['backlink' => 'en.wikipedia.org/wiki/Batangas', 'domain_authority' => 98, 'page_authority' => 60, 'competitors_to' => 'travelph.com'],
                ['backlink' => 'bit.ly/abc', 'domain_authority' => 95, 'page_authority' => 50, 'competitors_to' => 'travelph.com'],
                ['backlink' => 'pinoytravel.ph/batangas', 'domain_authority' => 60, 'page_authority' => 20, 'competitors_to' => 'travelph.com'],
                ['backlink' => 'lakwatsero.ph/best-resorts', 'domain_authority' => 47, 'page_authority' => 22, 'competitors_to' => 'travelph.com,beachhopper.ph'],
            ]],
            'match_keywords' => ['searched_keywords' => [['keyword' => $args['keywords'][0], 'volume' => 5000]], 'suggestions' => $ideas([
                ['anilao diving resort', 880, 22], ['calatagan beach resort', 1600, 31], ['batangas private resort', 2400, 44],
                ['batangas beach resort with pool', 720, 60], [$args['keywords'][0] . ' price', 40, 10], ['tiny search', 10, 5],
            ]), 'suggestionCount' => 6, 'nextKey' => null],
            'keyword_overview' => ['keyword' => $args['keyword'], 'volume' => 900, 'sd' => 20, 'pd' => 3, 'cpc' => 0.2],
            default => [],
        };
    }
}
