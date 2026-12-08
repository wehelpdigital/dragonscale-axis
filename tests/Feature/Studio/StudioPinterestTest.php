<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\Platforms\PinterestPlatform;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * Pinterest (2026-12-09): signing in lists every board as a candidate,
 * tokens are renewed for all boards of one Pinterest user, photo pins are
 * pulled from a signed link, video pins go up to Pinterest's upload address
 * and are pinned once processed, Trial access works in Pinterest's sandbox,
 * and the board's and pin's numbers are read for Page growth and Results.
 */
class StudioPinterestTest extends StudioTestCase
{
    private const REDIRECT = 'https://axis.test/studio-oauth/callback';

    protected function setUp(): void
    {
        parent::setUp();

        // Pinterest pulls photos from a signed link; the real route lives in routes/web.php.
        if (! Route::has('studio-public-media')) {
            Route::get('/studio-public-media/{id}/{name}', fn () => 'file')->name('studio-public-media');
            Route::getRoutes()->refreshNameLookups();
        }
        StudioSetting::put('links.enabled', '0'); // captions go out as written
        PinterestPlatform::$pieceBytes = 1000;
    }

    protected function tearDown(): void
    {
        PinterestPlatform::$pieceBytes = PinterestPlatform::PIECE_BYTES;

        parent::tearDown();
    }

    private function board(array $over = []): StudioAccount
    {
        return $this->account('pinterest', array_merge([
            'externalId' => '5551',
            'name' => 'Farm tips',
            'username' => 'aneeio',
            'accessToken' => 'pina-token',
            'refreshToken' => 'pinr-token',
            'tokenExpiresAt' => now('Asia/Manila')->addDays(20),
            'refreshExpiresAt' => now('Asia/Manila')->addDays(50),
            'meta' => ['boardName' => 'Farm tips', 'privacy' => 'PUBLIC', 'public' => true, 'userId' => '99', 'sandbox' => false],
        ], $over));
    }

    /** A target of a post (not saved through the scheduler) for calling the platform directly. */
    private function target(StudioAccount $a, StudioMedia $m, string $caption, array $options = [], ?string $title = null): StudioPostTarget
    {
        $post = StudioPost::create([
            'usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $m->id, 'title' => $title,
            'caption' => $caption, 'scheduledAt' => now('Asia/Manila')->subMinute(), 'status' => 'scheduled', 'delete_status' => 'active',
        ]);

        return StudioPostTarget::create([
            'postId' => $post->id, 'accountId' => $a->id, 'platform' => 'pinterest', 'status' => 'scheduled', 'options' => $options,
            'scheduledAt' => now('Asia/Manila')->subMinute(), 'delete_status' => 'active',
        ]);
    }

    private function tokenResponse(string $access = 'pina-new', string $refresh = 'pinr-new'): array
    {
        return ['access_token' => $access, 'refresh_token' => $refresh, 'token_type' => 'bearer', 'expires_in' => 2592000,
            'refresh_token_expires_in' => 5184000, 'scope' => PinterestPlatform::SCOPES, 'response_type' => 'authorization_code'];
    }

    private function sent(string $part, string $method = 'POST'): ?Request
    {
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === $method && str_contains($request->url(), $part)) {
                return $request;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Sign-in

    public function test_the_sign_in_asks_for_boards_pins_and_the_account(): void
    {
        $this->app('pinterest', 'pin-app', 'pin-secret');
        $this->assertInstanceOf(PinterestPlatform::class, StudioPlatforms::forPlatform('pinterest'));

        $url = StudioPlatforms::forApp('pinterest')->authorizeUrl('st-1', self::REDIRECT);

        $this->assertStringStartsWith('https://www.pinterest.com/oauth/?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(['pin-app', self::REDIRECT, 'code', 'st-1'], [$q['client_id'], $q['redirect_uri'], $q['response_type'], $q['state']]);
        foreach (['user_accounts:read', 'boards:read', 'boards:write', 'pins:read', 'pins:write', 'boards:read_secret', 'pins:write_secret'] as $scope) {
            $this->assertContains($scope, explode(',', $q['scope']));
        }
    }

    public function test_connect_returns_one_candidate_per_board_across_pages(): void
    {
        $this->app('pinterest', 'pin-app', 'pin-secret');
        Http::fake([
            'api.pinterest.com/v5/oauth/token' => Http::response($this->tokenResponse('pina-1', 'pinr-1')),
            'api.pinterest.com/v5/user_account' => Http::response(['id' => '99', 'username' => 'aneeio', 'profile_image' => 'https://i.pinimg.com/p.jpg', 'account_type' => 'BUSINESS']),
            'api.pinterest.com/v5/boards*' => fn (Request $r) => ($r['bookmark'] ?? null) === 'page-2'
                ? Http::response(['items' => [['id' => '303', 'name' => 'Members only', 'privacy' => 'PROTECTED', 'owner' => ['username' => 'aneeio']]], 'bookmark' => null])
                : Http::response(['items' => [
                    ['id' => '101', 'name' => 'Farm tips', 'privacy' => 'PUBLIC', 'owner' => ['username' => 'aneeio'], 'follower_count' => 5],
                    ['id' => '202', 'name' => 'Drafts', 'privacy' => 'SECRET', 'owner' => ['username' => 'aneeio']],
                    ['id' => '404', 'name' => 'Group recipes', 'privacy' => 'PUBLIC', 'owner' => ['username' => 'friend']],
                ], 'bookmark' => 'page-2']),
        ]);

        $candidates = StudioPlatforms::forApp('pinterest')->connect('the-code', self::REDIRECT);

        $this->assertSame(['101', '202', '404', '303'], array_column($candidates, 'externalId'));
        $this->assertSame(['Farm tips', 'Drafts', 'Group recipes', 'Members only'], array_column($candidates, 'name'));
        $first = $candidates[0];
        $this->assertSame(['pinterest', 'aneeio', 'https://i.pinimg.com/p.jpg', 'https://www.pinterest.com/aneeio/', 'pina-1', 'pinr-1'],
            [$first['platform'], $first['username'], $first['avatarUrl'], $first['profileUrl'], $first['accessToken'], $first['refreshToken']]);
        $this->assertSame('2026-12-25 10:00:00', $first['tokenExpiresAt']->format('Y-m-d H:i:s'), '30 days');
        $this->assertSame('2027-01-24 10:00:00', $first['refreshExpiresAt']->format('Y-m-d H:i:s'), '60 days');
        $this->assertSame(['boardName' => 'Farm tips', 'privacy' => 'PUBLIC', 'public' => true, 'userId' => '99', 'sandbox' => false, 'boardOwner' => null, 'note' => null], $first['meta']);
        // a secret board is offered, and says its pins are not public
        $this->assertFalse($candidates[1]['meta']['public']);
        $this->assertStringContainsString('Secret board', $candidates[1]['meta']['note']);
        $this->assertStringContainsString('not public', $candidates[3]['meta']['note']);
        $this->assertSame('friend', $candidates[2]['meta']['boardOwner']);

        $token = $this->sent('/v5/oauth/token');
        $this->assertTrue($token->hasHeader('Authorization', 'Basic ' . base64_encode('pin-app:pin-secret')));
        $this->assertSame(['authorization_code', 'the-code', self::REDIRECT, 'true'], [$token['grant_type'], $token['code'], $token['redirect_uri'], $token['continuous_refresh']]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v5/boards') && $r->hasHeader('Authorization', 'Bearer pina-1') && (int) $r['page_size'] === 250);
        $this->assertSame(2, collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/v5/boards'))->count());

        // each ticked board becomes its own account of the company
        $saved = StudioPlatforms::saveAccount($this->brand(), $candidates[0], $this->admin()->id);
        $this->assertSame(['pinterest', '101', 'Farm tips', 'pina-1', 'pinr-1'], [$saved->platform, $saved->externalId, $saved->name, $saved->accessToken, $saved->refreshToken]);
    }

    public function test_an_account_with_no_boards_is_told_to_make_one(): void
    {
        $this->app('pinterest');
        Http::fake([
            'api.pinterest.com/v5/oauth/token' => Http::response($this->tokenResponse()),
            'api.pinterest.com/v5/user_account' => Http::response(['id' => '99', 'username' => 'aneeio']),
            'api.pinterest.com/v5/boards*' => Http::response(['items' => [], 'bookmark' => null]),
        ]);

        try {
            StudioPlatforms::forApp('pinterest')->connect('code', self::REDIRECT);
            $this->fail('No boards should stop the sign-in.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('@aneeio has no boards yet', $e->getMessage());
            $this->assertStringContainsString('Make a board on Pinterest first', $e->getMessage());
        }
        Http::assertNotSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v5/boards'));
    }

    // ------------------------------------------------------------------
    // Renewal

    public function test_renewal_saves_the_new_tokens_on_every_board_of_the_user(): void
    {
        $this->app('pinterest', 'pin-app', 'pin-secret');
        $a = $this->board(['tokenExpiresAt' => now('Asia/Manila')->addMinutes(5), 'refreshToken' => 'pinr-old']);
        $b = $this->board(['externalId' => '6662', 'name' => 'Recipes', 'tokenExpiresAt' => now('Asia/Manila')->addMinutes(5), 'refreshToken' => 'pinr-old']);
        $other = $this->board(['externalId' => '7773', 'accessToken' => 'someone-else', 'refreshToken' => 'pinr-x', 'meta' => ['userId' => '42']]);
        Http::fake(['api.pinterest.com/v5/oauth/token' => Http::response(['access_token' => 'pina-fresh', 'refresh_token' => 'pinr-fresh', 'expires_in' => 2592000,
            'refresh_token_expires_in' => 5184000, 'refresh_token_expires_at' => now('Asia/Manila')->addDays(60)->getTimestamp(), 'scope' => PinterestPlatform::SCOPES])]);

        StudioPlatforms::forAccount($a)->refreshIfNeeded($a);
        StudioPlatforms::forAccount($b->fresh())->refreshIfNeeded($b->fresh()); // already renewed through the first board

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'pinr-old'
            && $r->hasHeader('Authorization', 'Basic ' . base64_encode('pin-app:pin-secret')) && str_starts_with($r->url(), 'https://api.pinterest.com/'));
        foreach ([$a, $b] as $board) {
            $fresh = $board->fresh();
            $this->assertSame(['pina-fresh', 'pinr-fresh', 'connected'], [$fresh->accessToken, $fresh->refreshToken, $fresh->status]);
            $this->assertSame('2026-12-25 10:00:00', $fresh->tokenExpiresAt->format('Y-m-d H:i:s'));
            $this->assertSame('2027-01-24 10:00:00', $fresh->refreshExpiresAt->format('Y-m-d H:i:s'));
        }
        $this->assertSame(['someone-else', 'pinr-x'], [$other->fresh()->accessToken, $other->fresh()->refreshToken], 'another Pinterest user keeps its own tokens');
    }

    public function test_a_new_sign_in_gives_its_tokens_to_the_boards_ticked_before(): void
    {
        $old = $this->board(['externalId' => '6662', 'accessToken' => 'pina-old', 'refreshToken' => 'pinr-old', 'status' => 'expired']);
        $sandboxBoard = $this->board(['externalId' => '8881', 'accessToken' => 'pina-sbx', 'meta' => ['userId' => '99', 'sandbox' => true]]);
        $new = $this->board(['accessToken' => 'pina-new', 'refreshToken' => 'pinr-new', 'tokenExpiresAt' => now('Asia/Manila')->addDays(30)]);
        Http::fake();

        $this->assertSame(1, (new PinterestPlatform())->shareTokens($new));

        $this->assertSame(['pina-new', 'pinr-new', 'connected'], [$old->fresh()->accessToken, $old->fresh()->refreshToken, $old->fresh()->status]);
        $this->assertSame('pina-sbx', $sandboxBoard->fresh()->accessToken, 'a sandbox token and a live one never mix');
        Http::assertNothingSent();
    }

    public function test_a_refused_renewal_ends_the_sign_in_and_a_busy_one_is_retried(): void
    {
        $this->app('pinterest');
        $a = $this->board(['tokenExpiresAt' => now('Asia/Manila')->subHour()]);
        Http::fake(['api.pinterest.com/v5/oauth/token' => Http::sequence()
            ->push(['code' => 1, 'message' => 'Service unavailable'], 503)
            ->push(['code' => 283, 'message' => 'Refresh token expired'], 400)]);

        try {
            StudioPlatforms::forAccount($a)->refreshIfNeeded($a);
            $this->fail('A busy Pinterest should throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(StudioPlatform::RETRY, $e->getCode());
        }
        $this->assertSame('connected', $a->fresh()->status);

        try {
            StudioPlatforms::forAccount($a)->refreshIfNeeded($a);
            $this->fail('A refused renewal should throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertStringContainsString('Refresh token expired', $e->getMessage());
            $this->assertStringContainsString('Reconnect the board', $e->getMessage());
        }
        $this->assertSame('expired', $a->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Photo pins

    public function test_a_photo_pin_goes_out_on_the_board_from_the_scheduler_run(): void
    {
        $board = $this->board();
        $image = $this->media('image', 800);
        $t = $this->target($board, $image, "Rice planting 101\nWater at dusk. #anee", ['title' => 'Rice planting', 'alt' => 'A farmer planting rice']);
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '9001', 'board_id' => '5551'], 201)]);

        StudioPublisher::publishDue();

        $t = $t->fresh();
        $this->assertSame(['published', '9001', 'https://www.pinterest.com/pin/9001/'], [$t->status, $t->externalId, $t->externalUrl], (string) $t->lastError);
        $pin = $this->sent('/v5/pins');
        $this->assertTrue($pin->hasHeader('Authorization', 'Bearer pina-token'));
        $this->assertSame('5551', $pin['board_id']);
        $this->assertSame('Rice planting', $pin['title']);
        $this->assertSame("Rice planting 101\nWater at dusk. #anee", $pin['description']);
        $this->assertSame('https://anee.io', $pin['link'], 'no link given and none in the caption: the company website');
        $this->assertSame('A farmer planting rice', $pin['alt_text']);
        $this->assertSame('image_url', data_get($pin->data(), 'media_source.source_type'));
        $this->assertSame(route('studio-public-media', ['id' => $image->id, 'name' => 'clip.jpg']), strtok(data_get($pin->data(), 'media_source.url'), '?'));
        $this->assertStringContainsString('signature=', data_get($pin->data(), 'media_source.url'));
    }

    public function test_pin_title_description_and_alt_are_cut_and_the_link_falls_back_in_order(): void
    {
        $board = $this->board();
        $image = $this->media('image', 800);
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '9002'], 201)]);
        $words = trim(str_repeat('Palay grows best when planted early. ', 20)); // 739 characters
        $platform = new PinterestPlatform();

        // 1. the option link wins; long text is cut at a word
        $platform->publish($this->target($board, $image, $words . ' https://anee.io/caption-link', [
            'title' => str_repeat('Harvest ', 16), 'link' => 'https://anee.io/option-link', 'alt' => str_repeat('golden rice field ', 40),
        ]), $image);
        $pin = $this->sent('/v5/pins');
        $this->assertSame('https://anee.io/option-link', $pin['link']);
        $this->assertLessThanOrEqual(100, mb_strlen($pin['title']));
        $this->assertSame(trim(str_repeat('Harvest ', 12)), $pin['title'], 'cut at a word, at most 100 characters');
        $this->assertLessThanOrEqual(500, mb_strlen($pin['description']));
        $this->assertGreaterThan(450, mb_strlen($pin['description']));
        $this->assertStringEndsWith('…', $pin['description']);
        $kept = mb_substr($pin['description'], 0, -1);
        $this->assertStringStartsWith($kept, $words, 'the start of the caption, as written');
        $this->assertSame(' ', mb_substr($words, mb_strlen($kept), 1), 'cut where a word ends');
        $this->assertLessThanOrEqual(500, mb_strlen($pin['alt_text']));
        $this->assertMatchesRegularExpression('/^(?:golden rice field )*(?:golden|golden rice|golden rice field)…$/u', $pin['alt_text'], 'cut where a word ends');

        // 2. no option: the caption's first link (without the full stop after it); the post title is the pin title
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '9003'], 201)]);
        $platform->publish($this->target($board, $image, "See https://go.anee.io/r1. Also https://anee.io/second", [], 'Planting calendar'), $image);
        $pin = $this->sent('/v5/pins');
        $this->assertSame(['https://go.anee.io/r1', 'Planting calendar'], [$pin['link'], $pin['title']]);

        // 3. no title anywhere: the caption's first line without its link; no link: the company website
        Http::fake(['api.pinterest.com/v5/pins' => Http::response(['id' => '9004'], 201)]);
        $platform->publish($this->target($board, $image, "\nDry season tips\nMore below"), $image);
        $pin = $this->sent('/v5/pins');
        $this->assertSame(['Dry season tips', 'https://anee.io'], [$pin['title'], $pin['link']]);
        $this->assertArrayNotHasKey('alt_text', $pin->data());

        // 4. a link option that is not a web address is refused before anything is sent
        Http::fake();
        try {
            $platform->publish($this->target($board, $image, 'Caption', ['link' => 'anee dot io']), $image);
            $this->fail('A wrong link should be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('starting with https://', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    // ------------------------------------------------------------------
    // Video pins

    public function test_a_video_pin_is_uploaded_then_pinned_once_pinterest_has_processed_it(): void
    {
        $board = $this->board();
        $video = $this->media('video', 2500);
        $t = $this->target($board, $video, 'How we plant rice', ['title' => 'Planting video', 'link' => 'https://anee.io/rice']);
        $s3 = 'https://pinterest-media-upload.s3-accelerate.amazonaws.com/';
        Http::fake([
            'api.pinterest.com/v5/media' => Http::response(['media_id' => '777', 'media_type' => 'video', 'upload_url' => $s3, 'upload_parameters' => [
                'x-amz-date' => '20261209T020000Z', 'x-amz-signature' => 'sig', 'x-amz-security-token' => 'tok', 'x-amz-algorithm' => 'AWS4-HMAC-SHA256',
                'key' => 'uploads/aa/777', 'policy' => 'cG9saWN5', 'x-amz-credential' => 'cred', 'Content-Type' => 'multipart/form-data',
            ]], 201),
            'pinterest-media-upload.s3-accelerate.amazonaws.com/*' => Http::response('', 204),
            'api.pinterest.com/v5/media/777' => Http::sequence()->push(['media_id' => '777', 'media_type' => 'video', 'status' => 'registered'])
                ->push(['media_id' => '777', 'media_type' => 'video', 'status' => 'processing'])
                ->push(['media_id' => '777', 'media_type' => 'video', 'status' => 'succeeded']),
            'api.pinterest.com/v5/pins' => Http::response(['id' => '9100'], 201),
        ]);

        StudioPublisher::publishDue();

        $t = $t->fresh();
        $this->assertSame('processing', $t->status, (string) $t->lastError);
        $this->assertSame(['pin_video', '777'], [$t->processing['step'], $t->processing['mediaId']]);
        $this->assertSame('video', $this->sent('api.pinterest.com/v5/media')['media_type']);
        $upload = $this->sent('s3-accelerate.amazonaws.com');
        $this->assertTrue($upload->isMultipart());
        $names = array_column($upload->data(), 'name');
        $this->assertSame('file', end($names), 'the file goes last in the form');
        $this->assertSame(['x-amz-date', 'x-amz-signature', 'x-amz-security-token', 'x-amz-algorithm', 'key', 'policy', 'x-amz-credential', 'Content-Type', 'file'], $names);
        $this->assertTrue($upload->hasFile('file'));
        $this->assertSame('uploads/aa/777', collect($upload->data())->firstWhere('name', 'key')['contents']);
        $this->assertNull($this->sent('api.pinterest.com/v5/pins'), 'no pin until the video is ready');

        for ($i = 0; $i < 3 && $t->fresh()->status === 'processing'; $i++) {
            $this->travel(1)->minutes();
            StudioPublisher::checkProcessing();
        }

        $t = $t->fresh();
        $this->assertSame(['published', '9100', 'https://www.pinterest.com/pin/9100/'], [$t->status, $t->externalId, $t->externalUrl], (string) $t->lastError);
        $pin = $this->sent('api.pinterest.com/v5/pins');
        $this->assertSame(['source_type' => 'video_id', 'media_id' => '777', 'cover_image_key_frame_time' => 1], $pin['media_source']);
        $this->assertSame(['5551', 'Planting video', 'How we plant rice', 'https://anee.io/rice'], [$pin['board_id'], $pin['title'], $pin['description'], $pin['link']]);
    }

    public function test_a_video_pinterest_cannot_use_fails_with_what_it_takes(): void
    {
        $board = $this->board();
        $video = $this->media('video', 1200);
        $t = $this->target($board, $video, 'Clip');
        $t->forceFill(['status' => 'processing', 'processing' => ['step' => 'pin_video', 'mediaId' => '778'], 'nextCheckAt' => now('Asia/Manila')->subMinute(), 'publishedAt' => null])->save();
        Http::fake(['api.pinterest.com/v5/media/778' => Http::response(['media_id' => '778', 'media_type' => 'video', 'status' => 'failed'])]);

        StudioPublisher::checkProcessing();

        $t = $t->fresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('could not use the video', $t->lastError);
        $this->assertStringContainsString('4 seconds to 15 minutes', $t->lastError);
    }

    // ------------------------------------------------------------------
    // Trial access (Pinterest's sandbox)

    public function test_trial_access_signs_in_and_pins_in_the_sandbox(): void
    {
        $this->app('pinterest', 'pin-app', 'pin-secret');
        StudioSetting::put('app.pinterest.sandbox', '1');
        Http::fake([
            'api-sandbox.pinterest.com/v5/oauth/token' => Http::response($this->tokenResponse('pina-sbx', 'pinr-sbx')),
            'api-sandbox.pinterest.com/v5/user_account' => Http::response(['id' => '99', 'username' => 'aneeio']),
            // the sandbox hides the boards made on pinterest.com and can answer empty pages that still have a next one
            'api-sandbox.pinterest.com/v5/boards?*' => fn (Request $r) => ($r['bookmark'] ?? null) === null
                ? Http::response(['items' => [], 'bookmark' => 'more'])
                : Http::response(['items' => [], 'bookmark' => null]),
            'api-sandbox.pinterest.com/v5/boards' => Http::response(['id' => '8881', 'name' => PinterestPlatform::SANDBOX_BOARD, 'privacy' => 'PUBLIC', 'owner' => ['username' => 'aneeio']], 201),
            'api-sandbox.pinterest.com/v5/pins' => Http::response(['id' => '5001'], 201),
        ]);

        [$c] = StudioPlatforms::forApp('pinterest')->connect('code', self::REDIRECT);

        $this->assertSame(['8881', PinterestPlatform::SANDBOX_BOARD, 'pina-sbx'], [$c['externalId'], $c['name'], $c['accessToken']]);
        $this->assertTrue($c['meta']['sandbox']);
        $this->assertFalse($c['meta']['public']);
        $this->assertStringContainsString('seen only by you', $c['meta']['note']);
        $this->assertSame('Studio test pins', $this->sent('api-sandbox.pinterest.com/v5/boards')['name']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'https://api.pinterest.com/'));

        // the board keeps using the sandbox, even after the setting is switched off
        $account = StudioPlatforms::saveAccount($this->brand(), $c, $this->admin()->id);
        StudioSetting::put('app.pinterest.sandbox', null);
        StudioSetting::forget();
        $image = $this->media('image', 600);
        $result = (new PinterestPlatform())->publish($this->target($account, $image, 'Test pin'), $image);
        $this->assertSame('5001', $result->externalId);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api-sandbox.pinterest.com/v5/pins' && $r->hasHeader('Authorization', 'Bearer pina-sbx'));

        // the sandbox makes no video pins, and gives no numbers
        $video = $this->media('video', 1500);
        try {
            (new PinterestPlatform())->publish($this->target($account, $video, 'Clip'), $video);
            $this->fail('A video in the sandbox should be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Trial access', $e->getMessage());
            $this->assertStringContainsString('cannot make video pins', $e->getMessage());
        }
        $before = count(Http::recorded());
        [$numbers, $note] = (new PinterestPlatform())->accountStats($account);
        $this->assertSame([], $numbers);
        $this->assertStringContainsString('sandbox', $note);
        $this->assertSame($before, count(Http::recorded()), 'nothing is asked in the sandbox');
    }

    public function test_a_live_pin_refused_while_the_sign_in_still_works_says_trial_access(): void
    {
        $board = $this->board();
        $image = $this->media('image', 600);
        Http::fake([
            'api.pinterest.com/v5/pins' => Http::response(['code' => 2, 'message' => 'Authentication failed.'], 401),
            'api.pinterest.com/v5/user_account' => Http::response(['id' => '99', 'username' => 'aneeio']),
        ]);

        try {
            (new PinterestPlatform())->publish($this->target($board, $image, 'Caption'), $image);
            $this->fail('The refusal should throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode(), 'not a lost sign-in: the account is not set to expired');
            $this->assertStringStartsWith('Your Pinterest app seems to have Trial access', $e->getMessage());
            $this->assertStringContainsString('401 code 2: Authentication failed.', $e->getMessage());
            $this->assertStringContainsString('My app has Trial access', $e->getMessage());
        }
    }

    public function test_an_app_pinterest_has_not_switched_on_says_so(): void
    {
        $this->app('pinterest');
        Http::fake(['api.pinterest.com/v5/oauth/token' => Http::response(['code' => 3, 'message' => 'Your application consumer type is not supported, please contact support.'], 401)]);

        try {
            StudioPlatforms::forApp('pinterest')->connect('code', self::REDIRECT);
            $this->fail('The refusal should throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertStringContainsString('has not switched the app on yet', $e->getMessage());
            $this->assertStringContainsString('consumer type is not supported', $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Numbers

    public function test_board_and_profile_numbers_for_page_growth(): void
    {
        $board = $this->board();
        Http::fake([
            'api.pinterest.com/v5/boards/5551' => Http::response(['id' => '5551', 'name' => 'Farm tips', 'follower_count' => 120, 'pin_count' => 45]),
            'api.pinterest.com/v5/user_account' => Http::response(['id' => '99', 'username' => 'aneeio', 'follower_count' => 1900, 'monthly_views' => 15300]),
        ]);

        [$numbers, $note] = (new PinterestPlatform())->accountStats($board);

        $this->assertSame(['followers' => 120, 'posts' => 45], $numbers);
        $this->assertSame('Whole profile @aneeio: 1,900 followers, 15,300 monthly views (the numbers above are this board\'s).', $note);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v5/boards/5551') && $r->hasHeader('Authorization', 'Bearer pina-token'));

        // Page growth keeps them a day at a time
        $row = StudioAccountStats::snapshot($board);
        $this->assertSame([120, 45], [$row->followers, $row->posts]);
        $this->assertSame(1, StudioAccountStat::where('accountId', $board->id)->count());
    }

    public function test_a_refused_or_busy_board_read_is_signed_out_or_retried(): void
    {
        $board = $this->board();
        Http::fake(['api.pinterest.com/v5/boards/5551' => Http::sequence()
            ->push(['code' => 2, 'message' => 'Authentication failed.'], 401)
            ->push(['code' => 8, 'message' => 'Rate limit exceeded.'], 429)]);

        foreach ([StudioPlatform::SIGNED_OUT, StudioPlatform::RETRY] as $expected) {
            try {
                (new PinterestPlatform())->accountStats($board);
                $this->fail('The refusal should throw.');
            } catch (RuntimeException $e) {
                $this->assertSame($expected, $e->getCode(), $e->getMessage());
            }
        }
    }

    public function test_pin_numbers_for_results(): void
    {
        $board = $this->board();
        $t = $this->target($board, $this->media('image', 600), 'Caption');
        $t->forceFill(['status' => 'published', 'externalId' => '9001', 'publishedAt' => now('Asia/Manila')->subDays(3)])->save();
        Http::fake(['api.pinterest.com/v5/pins/9001/analytics*' => Http::response(['all' => [
            'daily_metrics' => [['date' => '2026-11-24', 'data_status' => 'READY', 'metrics' => ['IMPRESSION' => 100, 'SAVE' => 8]]],
            'summary_metrics' => ['IMPRESSION' => 240, 'SAVE' => 20, 'PIN_CLICK' => 37, 'OUTBOUND_CLICK' => 1],
            'lifetime_metrics' => ['TOTAL_COMMENTS' => 3, 'TOTAL_REACTIONS' => 12],
        ]])]);

        [$metrics, $note] = (new PinterestPlatform())->postMetrics($t->fresh());

        $this->assertSame(['views' => 240, 'saves' => 20, 'likes' => 12, 'comments' => 3], $metrics);
        $this->assertSame('Pinterest also counted 37 pin clicks and 1 link click.', $note);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v5/pins/9001/analytics') && $r['start_date'] === '2026-11-22'
            && $r['end_date'] === '2026-11-25' && $r['metric_types'] === 'IMPRESSION,SAVE,PIN_CLICK,OUTBOUND_CLICK,TOTAL_COMMENTS,TOTAL_REACTIONS');
    }

    public function test_an_old_pin_reads_the_last_90_days_and_never_goes_down(): void
    {
        $board = $this->board();
        $t = $this->target($board, $this->media('image', 600), 'Caption');
        $t->forceFill(['status' => 'published', 'externalId' => '9001', 'publishedAt' => now('Asia/Manila')->subDays(200),
            'metrics' => ['views' => 5000, 'saves' => 10]])->save();
        Http::fake(['api.pinterest.com/v5/pins/9001/analytics*' => Http::response(['all' => ['summary_metrics' => ['IMPRESSION' => 900, 'SAVE' => 15]]])]);

        [$metrics, $note] = (new PinterestPlatform())->postMetrics($t->fresh());

        $this->assertSame(['views' => 5000, 'saves' => 15], $metrics);
        $this->assertStringContainsString('last 90 days', $note);
        Http::assertSent(fn (Request $r) => $r['start_date'] === '2026-08-28' && $r['end_date'] === '2026-11-25');
    }

    public function test_pin_numbers_pinterest_will_not_give_are_a_note_not_an_error(): void
    {
        $board = $this->board();
        $t = $this->target($board, $this->media('image', 600), 'Caption');
        $t->forceFill(['status' => 'published', 'externalId' => '9001', 'publishedAt' => now('Asia/Manila')->subDay()])->save();
        Http::fake(['api.pinterest.com/v5/pins/9001/analytics*' => Http::sequence()
            ->push(['code' => 29, 'message' => 'You are not permitted to access that resource.'], 403)
            ->push(['code' => 8, 'message' => 'Rate limit exceeded.'], 429)]);

        [$metrics, $note] = (new PinterestPlatform())->postMetrics($t->fresh());
        $this->assertSame([], $metrics);
        $this->assertStringContainsString('You are not permitted', $note);
        $this->assertStringContainsString('Trial access', $note);

        try {
            (new PinterestPlatform())->postMetrics($t->fresh());
            $this->fail('A rate limit should throw so the read is tried again.');
        } catch (RuntimeException $e) {
            $this->assertSame(StudioPlatform::RETRY, $e->getCode());
        }
    }

    // ------------------------------------------------------------------
    // Errors through the publisher

    public function test_a_busy_pinterest_is_retried_and_a_refused_token_marks_the_board_expired(): void
    {
        $board = $this->board();
        $image = $this->media('image', 600);
        $t = $this->target($board, $image, 'Caption');
        Http::fake([
            'api.pinterest.com/v5/pins' => Http::sequence()
                ->push(['code' => 8, 'message' => 'Rate limit exceeded.'], 429)
                ->push(['code' => 2, 'message' => 'Authentication failed.'], 401),
            'api.pinterest.com/v5/user_account' => Http::response(['code' => 2, 'message' => 'Authentication failed.'], 401),
        ]);

        StudioPublisher::publishDue();
        $t = $t->fresh();
        $this->assertSame(['scheduled', 1], [$t->status, $t->attempts]);
        $this->assertStringContainsString('Rate limit exceeded', $t->lastError);
        $this->assertStringContainsString('Trying again at', $t->lastError);

        $this->travel(6)->minutes();
        StudioPublisher::publishDue();
        $t = $t->fresh();
        $this->assertSame('failed', $t->status);
        $this->assertStringContainsString('reconnect the board', $t->lastError);
        $this->assertSame('expired', $board->fresh()->status);
    }
}
