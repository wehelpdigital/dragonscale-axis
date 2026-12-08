<?php

namespace Tests\Feature\Studio;

use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\Platforms\TiktokPlatform;
use App\Services\Studio\Platforms\XPlatform;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * What the platforms' docs said on 2026-12-02, checked before the first real
 * connection: permissions unticked on a consent screen, LinkedIn's photo
 * types, video upload links and share-only tokens, its API version, TikTok's
 * title length and private-account rule, and renewing a rotating refresh
 * token once when two runs want it at the same time.
 */
class StudioConnectChecksTest extends StudioTestCase
{
    private const REDIRECT = 'https://axis.test/studio-oauth-callback';

    private function schedulePost(StudioMedia $media, $account, array $options = []): StudioPost
    {
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $media->id, 'caption' => 'Grow with #dragon_scale',
            'scheduledAt' => now('Asia/Manila')->subMinute(), 'status' => 'scheduled', 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => $account->platform, 'status' => 'scheduled',
            'options' => $options, 'scheduledAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active']);

        return $post;
    }

    private function target(StudioPost $post): StudioPostTarget
    {
        return StudioPostTarget::where('postId', $post->id)->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Permissions switched off on the consent screen
    // ------------------------------------------------------------------

    public function test_youtube_asks_for_both_permissions_and_says_so_when_one_was_unticked(): void
    {
        $this->app('google', 'g-client', 'g-secret');
        $google = StudioPlatforms::forApp('google');
        $this->assertStringContainsString('prompt=consent%20select_account', $google->authorizeUrl('st', self::REDIRECT));

        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29', 'expires_in' => 3599, 'refresh_token' => '1//r',
            'scope' => 'https://www.googleapis.com/auth/youtube.upload'])]);
        try {
            $google->connect('code', self::REDIRECT);
            $this->fail('connected without youtube.readonly');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tick both boxes', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/channels'));
    }

    public function test_a_time_limited_google_sign_in_records_when_it_ends(): void
    {
        $this->app('google', 'g-client', 'g-secret');
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29', 'expires_in' => 3599, 'refresh_token' => '1//r', 'refresh_token_expires_in' => 604799,
                'scope' => 'https://www.googleapis.com/auth/youtube.readonly https://www.googleapis.com/auth/youtube.upload']),
            'www.googleapis.com/youtube/v3/channels*' => Http::response(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'anee.io']]]]),
        ]);
        [$c] = StudioPlatforms::forApp('google')->connect('code', self::REDIRECT);
        $account = StudioPlatforms::saveAccount($this->brand(), $c, $this->admin()->id)->fresh();
        $this->assertSame(7, (int) round(now('Asia/Manila')->diffInDays($account->signInEndsAt())), 'shows "sign-in ends in 7 days"');
    }

    public function test_tiktok_says_so_when_posting_was_switched_off(): void
    {
        $this->app('tiktok', 'tt-key', 'tt-secret');
        Http::fake(['open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'act.1', 'expires_in' => 86400, 'open_id' => 'open-1',
            'refresh_token' => 'rft.1', 'refresh_expires_in' => 31536000, 'scope' => 'user.info.basic'])]);

        $this->expectExceptionMessage('posting was switched off');
        StudioPlatforms::forApp('tiktok')->connect('code', self::REDIRECT);
    }

    // ------------------------------------------------------------------
    // TikTok
    // ------------------------------------------------------------------

    public function test_a_tiktok_title_is_cut_as_tiktok_counts_never_inside_an_emoji(): void
    {
        $title = TiktokPlatform::utf16Cut(str_repeat('a', 2199) . '😀 the end', 2200);
        $this->assertSame(str_repeat('a', 2199), $title, 'the emoji takes 2 units: it would go over');
        $this->assertSame('Short 😀', TiktokPlatform::utf16Cut('Short 😀', 2200));
    }

    public function test_an_unaudited_tiktok_app_says_the_account_itself_must_be_private(): void
    {
        $tt = $this->account('tiktok', ['accessToken' => 'act.1', 'tokenExpiresAt' => now('Asia/Manila')->addHour()]);
        $post = $this->schedulePost($this->media('video', 1200), $tt, ['privacy' => 'SELF_ONLY']);
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['creator_username' => 'aneeio', 'privacy_level_options' => ['SELF_ONLY'],
                'max_video_post_duration_sec' => 600], 'error' => ['code' => 'ok']]),
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['error' => ['code' => 'unaudited_client_can_only_post_to_private_accounts', 'message' => 'Please review our integration guidelines']], 403),
        ]);

        StudioPublisher::publishDue();

        $target = $this->target($post);
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('Private account', $target->lastError);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/video/init/') && $r->header('Content-Type')[0] === 'application/json; charset=UTF-8');
    }

    // ------------------------------------------------------------------
    // LinkedIn
    // ------------------------------------------------------------------

    public function test_a_webp_photo_goes_to_linkedin_as_a_png(): void
    {
        $img = imagecreatetruecolor(40, 30);
        ob_start();
        imagewebp($img);
        $webp = (string) ob_get_clean();
        $media = $this->media('image', 10, ['mime' => 'image/webp', 'name' => 'card.webp', 'sizeBytes' => strlen($webp)]);
        Storage::disk('public')->put($media->path, $webp);
        $li = $this->account('linkedin', ['externalId' => 'abc123', 'tokenExpiresAt' => now('Asia/Manila')->addDays(30)]);
        $post = $this->schedulePost($media, $li);
        Http::fake([
            'api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/img', 'image' => 'urn:li:image:D1']]),
            'www.linkedin.com/dms-uploads/*' => Http::response('', 201),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:share:9']),
        ]);

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($post)->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/img') && $r->header('Content-Type')[0] === 'image/png'
            && str_starts_with($r->body(), "\x89PNG") && $r->hasHeader('Authorization'));
        // hashtags keep their underscores
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts') && $r['commentary'] === 'Grow with {hashtag|\\#|dragon\\_scale}');
    }

    public function test_a_linkedin_video_goes_out_even_when_a_share_only_token_cannot_read_it_back(): void
    {
        $li = $this->account('linkedin', ['externalId' => 'abc123', 'accessToken' => 'li-token', 'tokenExpiresAt' => now('Asia/Manila')->addDays(30)]);
        $post = $this->schedulePost($this->media('video', 1500), $li);
        Http::fake([
            'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => ['video' => 'urn:li:video:C5', 'uploadToken' => '',
                'uploadInstructions' => [['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part1', 'firstByte' => 0, 'lastByte' => 1499]]]]),
            'www.linkedin.com/dms-uploads/*' => Http::response('', 200, ['etag' => '"etag-1"']),
            'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
            'api.linkedin.com/rest/videos/*' => Http::response(['status' => 403, 'message' => 'Not enough permissions to access: videos.GET.20261101'], 403),
            'api.linkedin.com/rest/posts' => Http::sequence()
                ->push(['status' => 400, 'message' => 'Media asset urn:li:video:C5 is still processing'], 400)
                ->push('', 201, ['x-restli-id' => 'urn:li:ugcPost:42']),
        ]);

        StudioPublisher::publishDue();
        $this->assertSame('processing', $this->target($post)->status);
        // the video's upload link carries its own signature: no token on it
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'part1') && ! $r->hasHeader('Authorization'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'finalizeUpload') && data_get($r->data(), 'finalizeUploadRequest.uploadedPartIds') === ['etag-1']);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $this->target($post)->status, 'LinkedIn said it is still processing');

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $target = $this->target($post);
        $this->assertSame(['published', 'urn:li:ugcPost:42'], [$target->status, $target->externalId]);
    }

    public function test_an_old_linkedin_api_version_says_what_to_save(): void
    {
        $li = $this->account('linkedin', ['externalId' => 'abc123', 'tokenExpiresAt' => now('Asia/Manila')->addDays(30)]);
        $post = $this->schedulePost($this->media('image', 600), $li);
        Http::fake(['api.linkedin.com/rest/images*' => Http::response(['status' => 426, 'code' => 'NONEXISTENT_VERSION', 'message' => 'Requested version 20250101 is not active'], 426)]);

        StudioPublisher::publishDue();

        $this->assertStringContainsString('save a newer month', $this->target($post)->lastError);
        $this->actingAs($this->admin())->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'linkedin', 'clientId' => 'li', 'version' => '202612'])
            ->assertStatus(422)->assertJsonPath('message', 'The LinkedIn API version is a month, like 202611 (LinkedIn makes none in December).');
        $this->actingAs($this->admin())->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'linkedin', 'clientId' => 'li', 'version' => '202611'])->assertOk();
    }

    // ------------------------------------------------------------------
    // Facebook
    // ------------------------------------------------------------------

    /** Facebook's sign-in page answers a wrong App ID only with "This content isn't available". */
    public function test_connect_stays_on_settings_and_says_so_when_facebook_does_not_know_the_app(): void
    {
        $this->app('meta', '1234567890123456', 'm-secret');
        Http::fake(['graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['error' => ['message' => 'Invalid Client ID', 'type' => 'OAuthException', 'code' => 101]], 400)]);

        $this->actingAs($this->admin())->get(route('studio-oauth.start', ['app' => 'meta', 'brand' => $this->brand()->id]))
            ->assertRedirect(route('studio-settings.index') . '#apps')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'Facebook does not know the saved App ID (1234567890123456)') && str_contains($m, 'App settings > Basic'));
        $this->assertNull(session('studio_oauth'));
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'client_credentials' && $r['client_id'] === '1234567890123456' && $r['client_secret'] === 'm-secret');
    }

    public function test_connect_says_so_when_the_app_secret_belongs_to_another_app(): void
    {
        $this->app('meta', '1234567890123456', 'wrong-secret');
        Http::fake(['graph.facebook.com/v27.0/oauth/access_token*' => Http::response(['error' => ['message' => 'Error validating client secret.', 'type' => 'OAuthException', 'code' => 1]], 400)]);

        $this->actingAs($this->admin())->get(route('studio-oauth.start', ['app' => 'meta', 'brand' => $this->brand()->id]))
            ->assertRedirect(route('studio-settings.index') . '#apps')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'The saved App Secret does not belong to App ID 1234567890123456'));
    }

    public function test_connect_goes_on_to_facebook_when_the_app_is_right_or_facebook_is_busy(): void
    {
        $this->app('meta', '1234567890123456', 'm-secret');
        Http::fake(['graph.facebook.com/v27.0/oauth/access_token*' => Http::sequence()
            ->push(['access_token' => '1234567890123456|app-token', 'token_type' => 'bearer'])
            ->push(['error' => ['message' => 'An unknown error occurred', 'type' => 'OAuthException', 'code' => 2, 'is_transient' => true]], 500)]);

        foreach ([1, 2] as $round) {
            $start = $this->actingAs($this->admin())->get(route('studio-oauth.start', ['app' => 'meta', 'brand' => $this->brand()->id]));
            $this->assertStringStartsWith('https://www.facebook.com/v27.0/dialog/oauth?', (string) $start->headers->get('Location'), 'round ' . $round);
            $this->assertNotEmpty(session('studio_oauth.state'));
        }
    }

    public function test_a_saved_login_configuration_signs_in_with_it_instead_of_the_permission_list(): void
    {
        $this->app('meta', '1234567890123456', 'm-secret');
        $meta = StudioPlatforms::forApp('meta');
        $this->assertStringContainsString('scope=pages_show_list', $meta->authorizeUrl('st', self::REDIRECT));

        $this->actingAs($this->admin())->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'meta', 'clientId' => '1234567890123456', 'configId' => 'abc'])
            ->assertStatus(422)->assertJsonPath('message', 'The configuration ID is only numbers (Facebook Login for Business > Configurations).');
        $this->actingAs($this->admin())->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'meta', 'clientId' => '1234567890123456', 'configId' => ' 987654321012345 '])->assertOk();

        $url = StudioPlatforms::forApp('meta')->authorizeUrl('st', self::REDIRECT);
        $this->assertStringContainsString('config_id=987654321012345', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertStringNotContainsString('scope=', $url);
        $this->actingAs($this->admin())->get(route('studio-settings.index'))->assertOk()->assertSee('value="987654321012345"', false);

        // emptied again: back to the permission list
        $this->actingAs($this->admin())->postJson(route('studio-settings.save'), ['section' => 'apps', 'app' => 'meta', 'clientId' => '1234567890123456', 'configId' => ''])->assertOk();
        $this->assertStringContainsString('scope=pages_show_list', StudioPlatforms::forApp('meta')->authorizeUrl('st', self::REDIRECT));
    }

    public function test_a_facebook_reel_marked_completed_is_seen_as_published(): void
    {
        $fb = $this->account('facebook', ['externalId' => '111', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
        $post = $this->schedulePost($this->media('video', 900), $fb);
        Http::fake([
            'graph.facebook.com/v27.0/111/video_reels' => fn (Request $r) => $r['upload_phase'] === 'start'
                ? Http::response(['video_id' => 'vid-9', 'upload_url' => 'https://rupload.facebook.com/video-upload/v27.0/vid-9'])
                : Http::response(['success' => true]),
            'rupload.facebook.com/*' => Http::response(['success' => true]),
            // Meta's guide writes "completed" in its table and "complete" in its examples
            'graph.facebook.com/v27.0/vid-9*' => Http::response(['status' => ['video_status' => 'ready', 'publishing_phase' => ['status' => 'completed']], 'permalink_url' => '/reel/vid-9/', 'id' => 'vid-9']),
        ]);

        StudioPublisher::publishDue();
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();

        $this->assertSame(['published', 'https://www.facebook.com/reel/vid-9/'], [$this->target($post)->status, $this->target($post)->externalUrl]);
    }

    // ------------------------------------------------------------------
    // Rotating refresh tokens (X, TikTok)
    // ------------------------------------------------------------------

    public function test_a_renewal_another_run_already_made_is_not_made_again(): void
    {
        $this->app('x', 'x-client', 'x-secret');
        $account = $this->account('x', ['refreshToken' => 'old-refresh', 'tokenExpiresAt' => now('Asia/Manila')->addMinutes(2)]);
        $stale = $account->fresh();
        // the other run renewed it meanwhile (and X's old refresh token stopped working)
        $account->forceFill(['accessToken' => 'new-access', 'refreshToken' => 'new-refresh', 'tokenExpiresAt' => now('Asia/Manila')->addHours(2)])->save();
        Http::fake(['api.x.com/2/oauth2/token' => Http::response(['error' => 'invalid_request', 'error_description' => 'Value passed for the token was invalid.'], 400)]);

        (new XPlatform())->refreshIfNeeded($stale);

        Http::assertNothingSent();
        $this->assertSame(['connected', 'new-access'], [$stale->status, $stale->accessToken]);
    }
}
