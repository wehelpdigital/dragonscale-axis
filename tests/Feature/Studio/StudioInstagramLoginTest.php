<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\Platforms\InstagramLoginPlatform;
use App\Services\Studio\Platforms\MetaPlatform;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * 2026-12-09: John Tugare's own Instagram (switched to a Creator account,
 * no Facebook Page) connects through Instagram's own login
 * (InstagramLoginPlatform, graph.instagram.com). Saved as platform
 * "instagram" with meta.app "instagram"; an Instagram connected through a
 * Facebook Page keeps posting through MetaPlatform.
 */
class StudioInstagramLoginTest extends StudioTestCase
{
    private const REDIRECT = 'https://axis.test/studio-oauth-callback';

    private const CAPTION = 'Plant before the rains #anee';

    protected function setUp(): void
    {
        parent::setUp();

        // Instagram pulls the file from a signed link; the real route lives in routes/web.php.
        if (! Route::has('studio-public-media')) {
            Route::get('/studio-public-media/{id}/{name}', fn () => 'file')->name('studio-public-media');
            Route::getRoutes()->refreshNameLookups();
        }
    }

    private function ig(array $over = []): StudioAccount
    {
        return $this->account('instagram', array_merge([
            'externalId' => '17841400001',
            'name' => 'John Tugare',
            'username' => 'johntugare',
            'profileUrl' => 'https://www.instagram.com/johntugare',
            'accessToken' => 'ig-long-token',
            'tokenExpiresAt' => now('Asia/Manila')->addDays(50),
            'scopes' => 'instagram_business_basic,instagram_business_content_publish',
            'meta' => ['app' => 'instagram', 'accountType' => 'MEDIA_CREATOR', 'tokenAt' => now('Asia/Manila')->subDays(10)->getTimestamp()],
        ], $over));
    }

    private function schedule(StudioMedia $media, StudioAccount $account, array $options = []): StudioPost
    {
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $media->id, 'caption' => self::CAPTION,
            'scheduledAt' => now('Asia/Manila')->subMinute(), 'status' => 'scheduled', 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => $account->platform, 'status' => 'scheduled',
            'options' => $options, 'scheduledAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);

        return $post;
    }

    private function target(StudioPost $post): StudioPostTarget
    {
        return StudioPostTarget::where('postId', $post->id)->firstOrFail();
    }

    private function live(StudioAccount $account, string $mediaId): StudioPostTarget
    {
        $p = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media()->id, 'caption' => 'A post',
            'scheduledAt' => now('Asia/Manila')->subHours(30), 'status' => 'published', 'publishedAt' => now('Asia/Manila')->subHours(30), 'delete_status' => 'active']);

        return StudioPostTarget::create(['postId' => $p->id, 'accountId' => $account->id, 'platform' => 'instagram', 'status' => 'published', 'externalId' => $mediaId,
            'externalUrl' => 'https://www.instagram.com/p/abc/', 'publishedAt' => $p->publishedAt, 'delete_status' => 'active']);
    }

    private function signInFakes(array $me = [], ?array $token = null): void
    {
        Http::fake([
            'api.instagram.com/oauth/access_token' => Http::response($token ?? ['data' => [['access_token' => 'ig-short', 'user_id' => '17841400001',
                'permissions' => 'instagram_business_basic,instagram_business_content_publish']]]),
            'graph.instagram.com/access_token*' => Http::response(['access_token' => 'ig-long-token', 'token_type' => 'bearer', 'expires_in' => 5183944]),
            'graph.instagram.com/v27.0/me*' => Http::response(array_merge(['user_id' => '17841400001', 'id' => '2600000000099', 'username' => 'johntugare',
                'name' => 'John Tugare', 'account_type' => 'MEDIA_CREATOR', 'profile_picture_url' => 'https://cdn.test/jt.jpg'], $me)),
        ]);
    }

    // ------------------------------------------------------------------
    // The app and the sign-in

    public function test_the_sign_in_page_asks_for_posting_and_views_only_when_settings_say_so(): void
    {
        $this->app('instagram', '990011223344', 'ig-secret');
        $platform = StudioPlatforms::forApp('instagram');
        $this->assertInstanceOf(InstagramLoginPlatform::class, $platform);

        $url = $platform->authorizeUrl('st', self::REDIRECT);
        $this->assertStringStartsWith('https://www.instagram.com/oauth/authorize?', $url);
        $this->assertStringContainsString('client_id=990011223344', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertStringContainsString('scope=instagram_business_basic%2Cinstagram_business_content_publish&', $url);
        $this->assertStringContainsString('redirect_uri=' . rawurlencode(self::REDIRECT), $url);
        // the account signed in on instagram.com is used (a forced password step loses the way back)
        $this->assertStringNotContainsString('force_reauth', $url);
        $this->assertStringContainsString('force_reauth=true', StudioPlatforms::forApp('instagram')->freshLogin()->authorizeUrl('st', self::REDIRECT));

        StudioSetting::put('app.meta.insights', '1');
        $this->assertStringContainsString('instagram_business_content_publish%2Cinstagram_business_manage_insights', $platform->authorizeUrl('st', self::REDIRECT));
        StudioSetting::put('app.instagram.insights', '0');
        $this->assertStringNotContainsString('manage_insights', $platform->authorizeUrl('st', self::REDIRECT), 'its own switch wins');
    }

    public function test_the_meta_app_id_saved_as_the_instagram_app_id_is_caught_before_the_redirect(): void
    {
        Http::fake();
        $this->app('meta', '1234567890123456', 'm-secret');
        $this->app('instagram', '1234567890123456', 'ig-secret');
        try {
            StudioPlatforms::forApp('instagram')->checkApp();
            $this->fail('the Meta App ID was taken as the Instagram app ID');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is the Meta App ID', $e->getMessage());
            $this->assertStringContainsString('Business login settings', $e->getMessage());
        }

        $this->app('instagram', 'my-instagram-app', 'ig-secret');
        try {
            StudioPlatforms::forApp('instagram')->checkApp();
            $this->fail('a name was taken as the Instagram app ID');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is not an app ID', $e->getMessage());
        }

        // the right ID goes on to Instagram's sign-in; nothing is asked of Instagram first
        $this->app('instagram', '990011223344', 'ig-secret');
        StudioPlatforms::forApp('instagram')->checkApp();
        Http::assertNothingSent();
    }

    public function test_sign_in_gives_the_professional_account_with_a_60_day_token(): void
    {
        $this->app('instagram', '990011223344', 'ig-secret');
        $this->signInFakes();

        $candidates = StudioPlatforms::forApp('instagram')->connect('the-code#_', self::REDIRECT);

        $this->assertCount(1, $candidates);
        $c = $candidates[0];
        $this->assertSame(['instagram', '17841400001', 'John Tugare', 'johntugare', 'https://www.instagram.com/johntugare', 'https://cdn.test/jt.jpg', 'ig-long-token', null],
            [$c['platform'], $c['externalId'], $c['name'], $c['username'], $c['profileUrl'], $c['avatarUrl'], $c['accessToken'], $c['refreshToken']]);
        $this->assertSame(['instagram', 'MEDIA_CREATOR', '2600000000099'], [$c['meta']['app'], $c['meta']['accountType'], $c['meta']['scopedId']]);
        $this->assertSame(60, (int) round(now('Asia/Manila')->diffInDays($c['tokenExpiresAt'])));
        $this->assertSame('instagram_business_basic,instagram_business_content_publish', $c['scopes']);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.instagram.com/oauth/access_token' && $r->method() === 'POST'
            && $r['grant_type'] === 'authorization_code' && $r['code'] === 'the-code' && $r['client_id'] === '990011223344' && $r['client_secret'] === 'ig-secret'
            && $r['redirect_uri'] === self::REDIRECT);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.instagram.com/access_token?') && $r['grant_type'] === 'ig_exchange_token'
            && $r['access_token'] === 'ig-short' && $r['client_secret'] === 'ig-secret');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'graph.instagram.com/v27.0/me') && $r['access_token'] === 'ig-long-token');

        // saved, it posts through Instagram's login; one linked to a Facebook Page still goes through Meta
        $account = StudioPlatforms::saveAccount($this->brand(), $c, $this->admin()->id);
        $this->assertInstanceOf(InstagramLoginPlatform::class, StudioPlatforms::forAccount($account));
        $this->assertInstanceOf(MetaPlatform::class, StudioPlatforms::forAccount($this->account('instagram', ['externalId' => '1789', 'meta' => ['pageId' => '111']])));
    }

    public function test_a_flat_token_answer_works_too(): void
    {
        $this->app('instagram', '990011223344', 'ig-secret');
        $this->signInFakes(['user_id' => null], ['access_token' => 'ig-short', 'user_id' => 17841400001, 'permissions' => ['instagram_business_basic', 'instagram_business_content_publish']]);

        [$c] = StudioPlatforms::forApp('instagram')->connect('code', self::REDIRECT);

        $this->assertSame('17841400001', $c['externalId'], 'the professional account id from the token answer, not the app-scoped id');
    }

    public function test_a_personal_account_is_told_to_switch_to_creator(): void
    {
        $this->app('instagram', '990011223344', 'ig-secret');
        $this->signInFakes(['account_type' => 'PERSONAL']);

        try {
            StudioPlatforms::forApp('instagram')->connect('code', self::REDIRECT);
            $this->fail('connected a personal account');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('@johntugare is a personal Instagram account', $e->getMessage());
            $this->assertStringContainsString('Settings > Account type and tools > Switch to professional account', $e->getMessage());
            $this->assertStringContainsString('Creator', $e->getMessage());
        }
    }

    public function test_posting_switched_off_on_the_permission_screen_is_refused(): void
    {
        $this->app('instagram', '990011223344', 'ig-secret');
        $this->signInFakes([], ['data' => [['access_token' => 'ig-short', 'user_id' => '17841400001', 'permissions' => 'instagram_business_basic']]]);

        $this->expectExceptionMessage('posting was switched off');
        StudioPlatforms::forApp('instagram')->connect('code', self::REDIRECT);
    }

    public function test_a_refused_code_shows_instagrams_words(): void
    {
        $this->app('instagram', '990011223344', 'ig-secret');
        Http::fake(['api.instagram.com/oauth/access_token' => Http::response(['error_type' => 'OAuthException', 'code' => 400,
            'error_message' => 'Error validating verification code. Please make sure your redirect_uri is identical'], 400)]);

        try {
            StudioPlatforms::forApp('instagram')->connect('code', self::REDIRECT);
            $this->fail('connected with a refused code');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Error validating verification code', $e->getMessage());
            $this->assertStringContainsString('OAuth redirect URIs', $e->getMessage());
            $this->assertSame(0, $e->getCode());
        }
    }

    // ------------------------------------------------------------------
    // Posting

    public function test_a_reel_is_pulled_from_a_signed_link_then_published_when_finished(): void
    {
        $ig = $this->ig();
        $post = $this->schedule($this->media('video', 1500), $ig, ['shareToFeed' => false]);
        Http::fake([
            'graph.instagram.com/v27.0/17841400001/media_publish' => Http::response(['id' => '18000000555']),
            'graph.instagram.com/v27.0/17841400001/media' => Http::response(['id' => 'cont-1']),
            'graph.instagram.com/v27.0/cont-1*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS', 'id' => 'cont-1'])->push(['status_code' => 'FINISHED', 'id' => 'cont-1']),
            'graph.instagram.com/v27.0/18000000555*' => Http::response(['permalink' => 'https://www.instagram.com/reel/Cabc/', 'id' => '18000000555']),
        ]);

        StudioPublisher::publishDue();

        $link = route('studio-public-media', ['id' => $post->mediaId, 'name' => 'clip.mp4']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'graph.instagram.com/v27.0/17841400001/media') && $r['media_type'] === 'REELS'
            && str_starts_with((string) $r['video_url'], $link . '?') && str_contains($r['video_url'], 'signature=')
            && $r['share_to_feed'] === 'false' && $r['caption'] === self::CAPTION && $r['access_token'] === 'ig-long-token' && ! isset($r['upload_type']));
        $target = $this->target($post);
        $this->assertSame(['processing', 'cont-1'], [$target->status, $target->processing['containerId']]);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $this->target($post)->status);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'media_publish'));

        $this->travel(1)->minutes();
        $this->assertSame(1, StudioPublisher::checkProcessing());
        $target = $this->target($post);
        $this->assertSame(['published', '18000000555', 'https://www.instagram.com/reel/Cabc/'], [$target->status, $target->externalId, $target->externalUrl]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'media_publish') && $r['creation_id'] === 'cont-1');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'facebook.com'));
    }

    public function test_a_reel_made_from_a_design_gives_instagram_its_cover_frame(): void
    {
        $ig = $this->ig();
        $post = $this->schedule($this->media('video', 1500, ['durationMs' => 8000, 'meta' => ['presetKey' => 'story', 'coverMs' => 3200]]), $ig);
        Http::fake(['graph.instagram.com/v27.0/17841400001/media' => Http::response(['id' => 'cont-2'])]);

        StudioPublisher::publishDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/17841400001/media') && $r['media_type'] === 'REELS' && (string) $r['thumb_offset'] === '3200');
        $this->assertSame('processing', $this->target($post)->status);
    }

    public function test_a_jpeg_photo_goes_out_and_a_png_is_refused_before_anything_is_sent(): void
    {
        $ig = $this->ig();
        $png = $this->schedule($this->media('image', 800, ['mime' => 'image/png', 'name' => 'card.png']), $ig);
        Http::fake(['graph.instagram.com/v27.0/17841400001/media' => Http::response(['id' => 'cont-photo'])]);

        StudioPublisher::publishDue();

        $this->assertSame('failed', $this->target($png)->status);
        $this->assertStringContainsString('JPEG', $this->target($png)->lastError);
        Http::assertNothingSent();

        $jpeg = $this->schedule($this->media('image', 800), $ig);
        StudioPublisher::publishDue();

        $this->assertSame(['processing', 'cont-photo'], [$this->target($jpeg)->status, $this->target($jpeg)->processing['containerId']]);
        $link = route('studio-public-media', ['id' => $jpeg->mediaId, 'name' => 'clip.jpg']);
        Http::assertSent(fn (Request $r) => str_starts_with((string) ($r['image_url'] ?? ''), $link . '?') && $r['caption'] === self::CAPTION);
    }

    public function test_a_file_instagram_cannot_use_fails_with_its_reason(): void
    {
        $ig = $this->ig();
        $post = $this->schedule($this->media('video', 1500), $ig);
        Http::fake([
            'graph.instagram.com/v27.0/17841400001/media' => Http::response(['id' => 'cont-2']),
            'graph.instagram.com/v27.0/cont-2*' => Http::response(['status_code' => 'ERROR', 'status' => 'Error: Media download has failed', 'id' => 'cont-2']),
        ]);

        StudioPublisher::publishDue();
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('Media download has failed', $target->lastError);
    }

    public function test_errors_say_whether_to_reconnect_or_retry(): void
    {
        $ig = $this->ig();
        $media = $this->media('video', 1500);
        $t = $this->target($this->schedule($media, $ig));
        $platform = StudioPlatforms::forAccount($ig);
        $answer = [];
        Http::fake(['graph.instagram.com/*' => function () use (&$answer) {
            return Http::response(...$answer);
        }]);

        foreach ([
            [[['error' => ['message' => 'Error validating access token: Session has expired', 'type' => 'OAuthException', 'code' => 190]], 400], StudioPlatform::SIGNED_OUT],
            [[['error' => ['message' => 'Invalid OAuth access token']], 401], StudioPlatform::SIGNED_OUT],
            [[['error' => ['message' => 'Application request limit reached', 'code' => 4]], 400], StudioPlatform::RETRY],
            [[['error' => ['message' => 'Too many calls']], 429], StudioPlatform::RETRY],
            [[['error' => ['message' => 'An unexpected error has occurred', 'code' => 2]], 500], StudioPlatform::RETRY],
            [[['error' => ['message' => 'Unsupported post request', 'code' => 100]], 400], 0],
        ] as [$response, $kind]) {
            $answer = $response;
            try {
                $platform->publish($t, $media);
                $this->fail('published through ' . json_encode($response));
            } catch (RuntimeException $e) {
                $this->assertSame($kind, $e->getCode(), json_encode($response));
                $this->assertStringContainsString($response[0]['error']['message'], $e->getMessage());
            }
        }

        // through the publisher, a refused token marks the account expired
        $answer = [['error' => ['message' => 'Error validating access token', 'code' => 190]], 400];
        $post = $this->schedule($this->media('image', 600), $ig);
        StudioPublisher::publishDue();
        $this->assertSame('failed', $this->target($post)->status);
        $this->assertSame('expired', $ig->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Renewing the sign-in

    public function test_the_token_is_renewed_when_it_has_ten_days_left(): void
    {
        $ig = $this->ig(['tokenExpiresAt' => now('Asia/Manila')->addDays(5)]);
        Http::fake(['graph.instagram.com/refresh_access_token*' => Http::response(['access_token' => 'ig-token-2', 'token_type' => 'bearer', 'expires_in' => 5184000])]);

        StudioPlatforms::forAccount($ig)->refreshIfNeeded($ig);

        $ig = $ig->fresh();
        $this->assertSame(['ig-token-2', 'connected'], [$ig->accessToken, $ig->status]);
        $this->assertSame(60, (int) round(now('Asia/Manila')->diffInDays($ig->tokenExpiresAt)));
        $this->assertSame(now('Asia/Manila')->getTimestamp(), $ig->meta['tokenAt']);
        $this->assertSame('instagram', $ig->meta['app'], 'the rest of meta is kept');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://graph.instagram.com/refresh_access_token?') && $r['grant_type'] === 'ig_refresh_token'
            && $r['access_token'] === 'ig-long-token');
    }

    public function test_a_token_with_time_left_or_less_than_a_day_old_is_not_renewed(): void
    {
        Http::fake();
        $far = $this->ig(['tokenExpiresAt' => now('Asia/Manila')->addDays(40)]);
        StudioPlatforms::forAccount($far)->refreshIfNeeded($far);

        $young = $this->ig(['externalId' => '17841400002', 'tokenExpiresAt' => now('Asia/Manila')->addDays(5), 'meta' => ['app' => 'instagram', 'tokenAt' => now('Asia/Manila')->subHours(3)->getTimestamp()]]);
        StudioPlatforms::forAccount($young)->refreshIfNeeded($young);

        Http::assertNothingSent();
    }

    public function test_a_refused_renewal_or_a_token_that_ran_out_ends_the_sign_in(): void
    {
        $ig = $this->ig(['tokenExpiresAt' => now('Asia/Manila')->addDays(3)]);
        Http::fake(['graph.instagram.com/refresh_access_token*' => Http::response(['error' => ['message' => 'Error validating access token: The user has not authorized application', 'code' => 190]], 400)]);
        try {
            StudioPlatforms::forAccount($ig)->refreshIfNeeded($ig);
            $this->fail('kept a sign-in Instagram would not renew');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('has not authorized application', $e->getMessage());
            $this->assertStringContainsString('Reconnect the account', $e->getMessage());
        }
        $this->assertSame('expired', $ig->fresh()->status);

        $gone = $this->ig(['externalId' => '17841400003', 'tokenExpiresAt' => now('Asia/Manila')->subHour()]);
        try {
            StudioPlatforms::forAccount($gone)->refreshIfNeeded($gone);
            $this->fail('kept a sign-in that ran out');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('60 days', $e->getMessage());
        }
        $this->assertSame('expired', $gone->fresh()->status);
        Http::assertSentCount(1);
    }

    public function test_instagram_being_busy_does_not_end_a_sign_in_that_still_works(): void
    {
        $ig = $this->ig(['tokenExpiresAt' => now('Asia/Manila')->addDays(3)]);
        Http::fake(['graph.instagram.com/refresh_access_token*' => Http::response(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2]], 503)]);

        StudioPlatforms::forAccount($ig)->refreshIfNeeded($ig);

        $this->assertSame(['connected', 'ig-long-token'], [$ig->fresh()->status, $ig->fresh()->accessToken]);
    }

    // ------------------------------------------------------------------
    // Numbers

    public function test_page_growth_reads_the_account_and_with_the_insights_permission_yesterday(): void
    {
        $ig = $this->ig(['scopes' => 'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_insights']);
        Http::fake([
            'graph.instagram.com/v27.0/17841400001/insights*' => Http::response(['data' => [
                ['name' => 'views', 'period' => 'day', 'total_value' => ['value' => 900]],
                ['name' => 'reach', 'period' => 'day', 'total_value' => ['value' => 610]],
                ['name' => 'total_interactions', 'period' => 'day', 'total_value' => ['value' => 75]],
            ]]),
            'graph.instagram.com/v27.0/17841400001*' => Http::response(['followers_count' => 830, 'follows_count' => 120, 'media_count' => 64, 'id' => '17841400001']),
        ]);

        $row = StudioAccountStats::snapshot($ig);

        $this->assertSame([830, 120, 64, '2026-11-24', 900, 610, 75, null],
            [$row->followers, $row->following, $row->posts, $row->insightsDate->toDateString(), $row->dayViews, $row->dayReach, $row->dayEngagements, $row->note]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/insights') && $r['metric'] === 'views,reach,total_interactions' && $r['period'] === 'day'
            && $r['metric_type'] === 'total_value' && (int) $r['since'] === now('Asia/Manila')->startOfDay()->subDay()->getTimestamp());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'facebook.com'));
    }

    public function test_without_the_insights_permission_page_growth_says_what_to_switch_on(): void
    {
        $ig = $this->ig();
        Http::fake(['graph.instagram.com/v27.0/17841400001*' => Http::response(['followers_count' => 830, 'follows_count' => 120, 'media_count' => 64])]);

        [$values, $note] = StudioPlatforms::forAccount($ig)->accountStats($ig);

        $this->assertSame(['followers' => 830, 'following' => 120, 'posts' => 64], $values);
        $this->assertStringContainsString('Read views and reach', $note);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/insights'));
    }

    public function test_results_read_the_posts_numbers_and_with_the_permission_its_reach(): void
    {
        $plain = $this->live($this->ig(), '18000000555');
        $withInsights = $this->live($this->ig(['externalId' => '17841400002', 'scopes' => 'instagram_business_basic,instagram_business_content_publish,instagram_business_manage_insights']), '18000000777');
        Http::fake([
            'graph.instagram.com/v27.0/18000000555*' => Http::response(['like_count' => 50, 'comments_count' => 7, 'media_product_type' => 'REELS', 'id' => '18000000555']),
            'graph.instagram.com/v27.0/18000000777/insights*' => Http::response(['data' => [
                ['name' => 'views', 'period' => 'lifetime', 'values' => [['value' => 1500]]],
                ['name' => 'reach', 'period' => 'lifetime', 'values' => [['value' => 980]]],
                ['name' => 'saved', 'period' => 'lifetime', 'values' => [['value' => 12]]],
                ['name' => 'shares', 'period' => 'lifetime', 'values' => [['value' => 4]]],
            ]]),
            'graph.instagram.com/v27.0/18000000777*' => Http::response(['like_count' => 80, 'comments_count' => 9, 'total_views_count' => 1400, 'media_product_type' => 'REELS', 'id' => '18000000777']),
        ]);

        StudioInsights::refresh($plain);
        StudioInsights::refresh($withInsights);

        $this->assertSame(['likes' => 50, 'comments' => 7], $plain->fresh()->metrics);
        $this->assertStringContainsString('Read views and reach', $plain->fresh()->metricsNote);
        $this->assertSame(['likes' => 80, 'comments' => 9, 'shares' => 4, 'saves' => 12, 'views' => 1500, 'reach' => 980], $withInsights->fresh()->metrics);
        $this->assertNull($withInsights->fresh()->metricsNote);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '18000000777/insights') && $r['metric'] === 'views,reach,saved,shares');
    }
}
