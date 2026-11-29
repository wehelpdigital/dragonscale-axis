<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Services\Studio\Platforms\LinkedinPlatform;
use App\Services\Studio\Platforms\MetaPlatform;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\Platforms\TiktokPlatform;
use App\Services\Studio\Platforms\XPlatform;
use App\Services\Studio\Platforms\YoutubePlatform;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Signing accounts in (code -> tokens -> candidate accounts), saving them,
 * and renewing tokens that run out.
 */
class StudioPlatformsTest extends StudioTestCase
{
    private const REDIRECT = 'https://axis.test/studio-accounts/callback';

    public function test_the_registry_maps_platforms_to_their_apps(): void
    {
        $this->assertInstanceOf(MetaPlatform::class, StudioPlatforms::forPlatform('facebook'));
        $this->assertInstanceOf(MetaPlatform::class, StudioPlatforms::forPlatform('instagram'));
        $this->assertInstanceOf(YoutubePlatform::class, StudioPlatforms::forPlatform('youtube'));
        $this->assertInstanceOf(TiktokPlatform::class, StudioPlatforms::forPlatform('tiktok'));
        $this->assertInstanceOf(LinkedinPlatform::class, StudioPlatforms::forPlatform('linkedin'));
        $this->assertInstanceOf(XPlatform::class, StudioPlatforms::forApp('x'));
        $this->assertSame('google', StudioPlatforms::forPlatform('youtube')->app());

        $meta = StudioPlatforms::forApp('meta');
        $this->assertFalse($meta->configured());
        $this->app('meta', 'meta-app', 'meta-secret');
        $this->assertTrue($meta->configured());
        $this->assertSame('meta-app', $meta->clientId());
        $this->assertSame('meta-secret', $meta->clientSecret());
    }

    public function test_an_app_that_is_not_set_up_says_so(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Studio > Settings');
        StudioPlatforms::forApp('tiktok')->authorizeUrl('state', self::REDIRECT);
    }

    public function test_meta_connect_returns_each_page_and_its_instagram_account(): void
    {
        $this->app('meta', 'meta-app', 'meta-secret');
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token*' => fn (Request $r) => ($r['grant_type'] ?? null) === 'fb_exchange_token'
                ? Http::response(['access_token' => 'long-user-token', 'token_type' => 'bearer', 'expires_in' => 5183944])
                : Http::response(['access_token' => 'short-user-token']),
            'graph.facebook.com/v27.0/me/accounts*' => Http::response(['data' => [
                ['id' => '111', 'name' => 'anee.io', 'access_token' => 'page-token-111', 'picture' => ['data' => ['url' => 'https://img.test/111.jpg']],
                    'instagram_business_account' => ['id' => '1789', 'username' => 'anee.io', 'name' => 'anee', 'profile_picture_url' => 'https://img.test/ig.jpg']],
                ['id' => '222', 'name' => 'Dragon Scale Games', 'access_token' => 'page-token-222'],
            ]]),
        ]);

        $meta = StudioPlatforms::forApp('meta');
        $url = $meta->authorizeUrl('st-1', self::REDIRECT);
        $this->assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', $url);
        $this->assertStringContainsString('client_id=meta-app', $url);
        $this->assertStringContainsString('instagram_content_publish', $url);

        $candidates = $meta->connect('the-code', self::REDIRECT);

        $this->assertCount(3, $candidates);
        [$page, $ig, $other] = $candidates;
        $this->assertSame(['facebook', '111', 'anee.io', 'page-token-111', null, ['pageId' => '111']],
            [$page['platform'], $page['externalId'], $page['name'], $page['accessToken'], $page['tokenExpiresAt'], $page['meta']]);
        $this->assertSame('https://img.test/111.jpg', $page['avatarUrl']);
        $this->assertSame(['instagram', '1789', 'anee.io', 'page-token-111', ['pageId' => '111', 'pageName' => 'anee.io']],
            [$ig['platform'], $ig['externalId'], $ig['username'], $ig['accessToken'], $ig['meta']]);
        $this->assertSame('https://www.instagram.com/anee.io', $ig['profileUrl']);
        $this->assertSame(['facebook', '222'], [$other['platform'], $other['externalId']]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/access_token') && ($r['code'] ?? null) === 'the-code'
            && $r['client_secret'] === 'meta-secret' && $r['redirect_uri'] === self::REDIRECT);
        Http::assertSent(fn (Request $r) => ($r['grant_type'] ?? null) === 'fb_exchange_token' && $r['fb_exchange_token'] === 'short-user-token');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/accounts') && $r['access_token'] === 'long-user-token');
    }

    public function test_meta_with_no_pages_explains_what_to_pick(): void
    {
        $this->app('meta');
        Http::fake([
            'graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
            'graph.facebook.com/v27.0/me/accounts*' => Http::response(['data' => []]),
        ]);

        $this->expectExceptionMessage('pick the Pages');
        StudioPlatforms::forApp('meta')->connect('code', self::REDIRECT);
    }

    public function test_saving_a_candidate_twice_updates_and_revives_the_same_account(): void
    {
        $brand = $this->brand();
        $userId = $this->admin()->id;
        $candidate = [
            'platform' => 'facebook', 'externalId' => '111', 'name' => 'anee.io', 'username' => null, 'avatarUrl' => null,
            'profileUrl' => 'https://www.facebook.com/111', 'accessToken' => 'page-token-1', 'refreshToken' => null,
            'tokenExpiresAt' => null, 'refreshExpiresAt' => null, 'scopes' => MetaPlatform::SCOPES, 'meta' => ['pageId' => '111'],
        ];

        $first = StudioPlatforms::saveAccount($brand, $candidate, $userId);
        $this->assertSame('connected', $first->status);
        $this->assertSame('page-token-1', $first->fresh()->accessToken);
        $this->assertNotSame('page-token-1', DB::table('studio_accounts')->value('accessToken'), 'tokens are encrypted at rest');

        $first->forceFill(['status' => 'expired', 'lastError' => 'Token expired'])->save();
        $second = StudioPlatforms::saveAccount($brand, array_merge($candidate, ['accessToken' => 'page-token-2', 'name' => 'anee.io PH']), $userId);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StudioAccount::count());
        $fresh = $second->fresh();
        $this->assertSame(['connected', null, 'anee.io PH', 'page-token-2'], [$fresh->status, $fresh->lastError, $fresh->name, $fresh->accessToken]);

        // Another brand gets its own row for the same Page.
        StudioPlatforms::saveAccount($this->brand('johntugare'), $candidate, $userId);
        $this->assertSame(2, StudioAccount::count());
    }

    public function test_youtube_connect_reads_the_channel_and_keeps_the_refresh_token(): void
    {
        $this->app('google', 'g-client', 'g-secret');
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.a', 'expires_in' => 3599, 'refresh_token' => '1//refresh', 'scope' => YoutubePlatform::SCOPES]),
            'www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [[
                'id' => 'UC123', 'snippet' => ['title' => 'anee.io', 'customUrl' => '@aneeio', 'thumbnails' => ['default' => ['url' => 'https://yt.test/a.jpg']]],
            ]]]),
        ]);

        $youtube = StudioPlatforms::forApp('google');
        $url = $youtube->authorizeUrl('st', self::REDIRECT);
        $this->assertStringContainsString('access_type=offline', $url);
        $this->assertStringContainsString('prompt=consent', $url);

        [$c] = $youtube->connect('code-1', self::REDIRECT);
        $this->assertSame(['youtube', 'UC123', 'anee.io', '@aneeio', 'ya29.a', '1//refresh'],
            [$c['platform'], $c['externalId'], $c['name'], $c['username'], $c['accessToken'], $c['refreshToken']]);
        $this->assertSame('https://www.youtube.com/@aneeio', $c['profileUrl']);
        $this->assertSame(now('Asia/Manila')->addSeconds(3599)->format('Y-m-d H:i:s'), $c['tokenExpiresAt']->format('Y-m-d H:i:s'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com/token') && $r['grant_type'] === 'authorization_code' && $r['client_secret'] === 'g-secret');
    }

    public function test_tiktok_connect_stores_the_refresh_token_and_both_expiries(): void
    {
        $this->app('tiktok', 'tt-key', 'tt-secret');
        Http::fake([
            'open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'act.1', 'expires_in' => 86400, 'open_id' => 'open-1',
                'refresh_token' => 'rft.1', 'refresh_expires_in' => 31536000, 'scope' => TiktokPlatform::SCOPES, 'token_type' => 'Bearer']),
            'open.tiktokapis.com/v2/user/info/*' => Http::response(['data' => ['user' => ['open_id' => 'open-1', 'union_id' => 'u-1',
                'avatar_url' => 'https://tt.test/a.jpg', 'display_name' => 'anee farms']], 'error' => ['code' => 'ok', 'message' => '']]),
        ]);

        $tiktok = StudioPlatforms::forApp('tiktok');
        $this->assertStringContainsString('client_key=tt-key', $tiktok->authorizeUrl('st', self::REDIRECT));

        [$c] = $tiktok->connect('code-1', self::REDIRECT);
        $account = StudioPlatforms::saveAccount($this->brand(), $c, $this->admin()->id)->fresh();

        $this->assertSame(['tiktok', 'open-1', 'anee farms', 'act.1', 'rft.1'],
            [$account->platform, $account->externalId, $account->name, $account->accessToken, $account->refreshToken]);
        $this->assertSame('2026-11-26 10:00:00', $account->tokenExpiresAt->format('Y-m-d H:i:s'));
        $this->assertSame(now('Asia/Manila')->addSeconds(31536000)->format('Y-m-d H:i:s'), $account->refreshExpiresAt->format('Y-m-d H:i:s'));
        $this->assertSame(['unionId' => 'u-1'], $account->meta);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth/token') && $r['client_key'] === 'tt-key' && $r['code'] === 'code-1');
    }

    public function test_linkedin_connect_reads_the_member(): void
    {
        $this->app('linkedin', 'li-id', 'li-secret');
        Http::fake([
            'www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'li-token', 'expires_in' => 5184000, 'scope' => 'openid,profile,w_member_social']),
            'api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'abc123', 'name' => 'John Tugare', 'picture' => 'https://li.test/p.jpg']),
        ]);

        [$c] = StudioPlatforms::forApp('linkedin')->connect('code', self::REDIRECT);

        $this->assertSame(['linkedin', 'abc123', 'John Tugare', 'li-token', null], [$c['platform'], $c['externalId'], $c['name'], $c['accessToken'], $c['refreshToken']]);
        $this->assertSame(60, (int) round(now('Asia/Manila')->diffInDays($c['tokenExpiresAt'])));
    }

    public function test_x_signs_in_with_pkce_and_basic_auth(): void
    {
        $this->app('x', 'x-client', 'x-secret');
        Http::fake([
            'api.x.com/2/oauth2/token' => Http::response(['token_type' => 'bearer', 'access_token' => 'x-access', 'refresh_token' => 'x-refresh', 'expires_in' => 7200, 'scope' => XPlatform::SCOPES]),
            'api.x.com/2/users/me*' => Http::response(['data' => ['id' => '4401', 'name' => 'Dragon Scale', 'username' => 'dragonscale', 'profile_image_url' => 'https://x.test/p.jpg']]),
        ]);

        $x = StudioPlatforms::forApp('x');
        $this->assertTrue($x->usesPkce());
        $verifier = StudioPlatform::pkceVerifier();
        $challenge = StudioPlatform::pkceChallenge($verifier);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43,128}$/', $verifier);
        $url = $x->authorizeUrl('st', self::REDIRECT, $challenge);
        $this->assertStringContainsString('code_challenge=' . $challenge, $url);
        $this->assertStringContainsString('code_challenge_method=S256', $url);
        $this->assertStringContainsString('offline.access', urldecode($url));

        [$c] = $x->connect('code-9', self::REDIRECT, $verifier);
        $account = StudioPlatforms::saveAccount($this->brand('dragonscalegames'), $c, $this->admin()->id)->fresh();

        $this->assertSame(['x', '4401', 'dragonscale', 'x-access', 'x-refresh', 'https://x.com/dragonscale'],
            [$account->platform, $account->externalId, $account->username, $account->accessToken, $account->refreshToken, $account->profileUrl]);
        $this->assertSame('2026-11-25 12:00:00', $account->tokenExpiresAt->format('Y-m-d H:i:s'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2/token') && $r['code_verifier'] === $verifier
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('x-client:x-secret')));
    }

    public function test_x_refuses_to_sign_in_without_a_challenge(): void
    {
        $this->app('x');
        $this->expectExceptionMessage('PKCE');
        StudioPlatforms::forApp('x')->authorizeUrl('st', self::REDIRECT);
    }

    public function test_a_token_far_from_running_out_is_not_renewed(): void
    {
        $this->app('tiktok');
        Http::fake();
        $account = $this->account('tiktok', ['tokenExpiresAt' => now('Asia/Manila')->addHour(), 'refreshToken' => 'rft.old']);

        StudioPlatforms::forPlatform('tiktok')->refreshIfNeeded($account);

        Http::assertNothingSent();
    }

    public function test_tiktok_renewal_saves_the_rotated_refresh_token(): void
    {
        $this->app('tiktok', 'tt-key', 'tt-secret');
        $account = $this->account('tiktok', ['tokenExpiresAt' => now('Asia/Manila')->addMinutes(5), 'refreshToken' => 'rft.old',
            'refreshExpiresAt' => now('Asia/Manila')->addDays(100)]);
        Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'act.new', 'expires_in' => 86400,
            'refresh_token' => 'rft.new', 'refresh_expires_in' => 31536000, 'open_id' => 'tiktok-123'])]);

        StudioPlatforms::forPlatform('tiktok')->refreshIfNeeded($account);

        $fresh = $account->fresh();
        $this->assertSame(['act.new', 'rft.new', 'connected'], [$fresh->accessToken, $fresh->refreshToken, $fresh->status]);
        $this->assertSame('2026-11-26 10:00:00', $fresh->tokenExpiresAt->format('Y-m-d H:i:s'));
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'rft.old' && $r['client_secret'] === 'tt-secret');
    }

    public function test_x_renewal_saves_whatever_refresh_token_comes_back(): void
    {
        $this->app('x', 'x-client', 'x-secret');
        $account = $this->account('x', ['tokenExpiresAt' => now('Asia/Manila')->subMinute(), 'refreshToken' => 'x-old']);
        Http::fake(['api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-new', 'refresh_token' => 'x-rotated', 'expires_in' => 7200])]);

        StudioPlatforms::forPlatform('x')->refreshIfNeeded($account);

        $fresh = $account->fresh();
        $this->assertSame(['x-new', 'x-rotated'], [$fresh->accessToken, $fresh->refreshToken]);
        Http::assertSent(fn (Request $r) => $r['refresh_token'] === 'x-old' && $r->hasHeader('Authorization', 'Basic ' . base64_encode('x-client:x-secret')));
    }

    public function test_youtube_renewal_keeps_the_refresh_token_when_google_sends_none(): void
    {
        $this->app('google');
        $account = $this->account('youtube', ['tokenExpiresAt' => now('Asia/Manila')->addMinutes(3), 'refreshToken' => '1//keep']);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.new', 'expires_in' => 3599])]);

        StudioPlatforms::forPlatform('youtube')->refreshIfNeeded($account);

        $fresh = $account->fresh();
        $this->assertSame(['ya29.new', '1//keep'], [$fresh->accessToken, $fresh->refreshToken]);
        $this->assertTrue($fresh->tokenExpiresAt->gt(now('Asia/Manila')->addMinutes(50)));
    }

    public function test_a_refused_renewal_marks_the_account_expired(): void
    {
        $this->app('tiktok');
        $account = $this->account('tiktok', ['tokenExpiresAt' => now('Asia/Manila')->subHour(), 'refreshToken' => 'rft.revoked']);
        Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Refresh token is invalid or expired.'], 400)]);

        try {
            StudioPlatforms::forPlatform('tiktok')->refreshIfNeeded($account);
            $this->fail('A refused renewal should throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertStringContainsString('Refresh token is invalid or expired', $e->getMessage());
            $this->assertStringContainsString('Reconnect', $e->getMessage());
        }
        $fresh = $account->fresh();
        $this->assertSame('expired', $fresh->status);
        $this->assertStringContainsString('invalid_grant', $fresh->lastError);
    }

    public function test_linkedin_cannot_renew_so_a_running_out_sign_in_is_expired(): void
    {
        $account = $this->account('linkedin', ['tokenExpiresAt' => now('Asia/Manila')->addMinutes(5)]);
        Http::fake();

        try {
            StudioPlatforms::forPlatform('linkedin')->refreshIfNeeded($account);
            $this->fail('An expiring LinkedIn sign-in should throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('60 days', $e->getMessage());
        }
        $this->assertSame('expired', $account->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_tiktok_chunk_plan_follows_tiktok_rules(): void
    {
        $mb = 1024 * 1024;
        $this->assertSame([3 * $mb, 1], TiktokPlatform::chunkPlan(3 * $mb, 10 * $mb), 'under 5 MB goes whole');
        $this->assertSame([10 * $mb, 1], TiktokPlatform::chunkPlan(10 * $mb, 10 * $mb));
        $this->assertSame([10 * $mb, 2], TiktokPlatform::chunkPlan(25 * $mb, 10 * $mb), 'the last chunk takes the remainder');
        $this->assertSame([10 * $mb, 10], TiktokPlatform::chunkPlan(109 * $mb, 10 * $mb));
    }
}
