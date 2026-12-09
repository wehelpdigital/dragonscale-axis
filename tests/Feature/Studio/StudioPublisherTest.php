<?php

namespace Tests\Feature\Studio;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\MetaPlatform;
use App\Services\Studio\Platforms\TiktokPlatform;
use App\Services\Studio\Platforms\XPlatform;
use App\Services\Studio\Platforms\YoutubePlatform;
use App\Services\Studio\StudioPublisher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * Scheduled posts going out: claim, upload, processing, published; retries,
 * refusals, runs that died half-way, and the post's status summing up its
 * targets. Uploads use tiny pieces so every chunked path is exercised.
 */
class StudioPublisherTest extends StudioTestCase
{
    private const CAPTION = 'Plant before the rains (and water at dusk) #anee';

    protected function setUp(): void
    {
        parent::setUp();

        // Meta pulls photos from a signed link; the real route lives in routes/web.php.
        if (! Route::has('studio-public-media')) {
            Route::get('/studio-public-media/{id}/{name}', fn () => 'file')->name('studio-public-media');
            Route::getRoutes()->refreshNameLookups();
        }

        MetaPlatform::$pieceBytes = 1000;
        YoutubePlatform::$chunkBytes = 1000;
        TiktokPlatform::$chunkBytes = 1000;
        XPlatform::$chunkBytes = 1000;
    }

    protected function tearDown(): void
    {
        MetaPlatform::$pieceBytes = MetaPlatform::PIECE_BYTES;
        YoutubePlatform::$chunkBytes = YoutubePlatform::CHUNK_BYTES;
        TiktokPlatform::$chunkBytes = TiktokPlatform::CHUNK_BYTES;
        XPlatform::$chunkBytes = XPlatform::CHUNK_BYTES;

        parent::tearDown();
    }

    /** A post due a minute ago, going to each [account, options]. */
    private function schedule(StudioMedia $media, array $targets, string $caption = self::CAPTION): StudioPost
    {
        $post = StudioPost::create([
            'usersId' => $this->admin()->id,
            'brandId' => $this->brand()->id,
            'mediaId' => $media->id,
            'caption' => $caption,
            'scheduledAt' => now('Asia/Manila')->subMinute(),
            'status' => 'scheduled',
            'delete_status' => 'active',
        ]);
        foreach ($targets as [$account, $options]) {
            StudioPostTarget::create([
                'postId' => $post->id,
                'accountId' => $account->id,
                'platform' => $account->platform,
                'status' => 'scheduled',
                'options' => $options,
                'scheduledAt' => now('Asia/Manila')->subMinute(),
                'delete_status' => 'active',
            ]);
        }

        return $post;
    }

    private function target(StudioPost $post, string $platform): StudioPostTarget
    {
        return StudioPostTarget::where('postId', $post->id)->where('platform', $platform)->firstOrFail();
    }

    private function facebook(): StudioAccount
    {
        return $this->account('facebook', ['externalId' => '111', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
    }

    private function youtubeFake(string $videoId = 'yt-77'): array
    {
        return ['www.googleapis.com/upload/youtube/v3/videos*' => function (Request $r) use ($videoId) {
            if ($r->method() === 'POST') {
                return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=sess-1']);
            }
            preg_match('#bytes (\d+)-(\d+)/(\d+)#', $r->header('Content-Range')[0], $m);

            return (int) $m[2] + 1 === (int) $m[3]
                ? Http::response(['id' => $videoId, 'status' => ['uploadStatus' => 'uploaded']], 200)
                : Http::response('', 308, ['Range' => 'bytes=0-' . $m[2]]);
        }];
    }

    // ------------------------------------------------------------------
    // Each platform, start to finish

    public function test_a_facebook_reel_uploads_in_pieces_then_publishes_when_ready(): void
    {
        $post = $this->schedule($this->media('video', 2500), [[$this->facebook(), []]]);
        Http::fake([
            'graph.facebook.com/v27.0/111/video_reels' => fn (Request $r) => $r['upload_phase'] === 'start'
                ? Http::response(['video_id' => 'vid-9', 'upload_url' => 'https://rupload.facebook.com/video-upload/v27.0/vid-9'])
                : Http::response(['success' => true]),
            'rupload.facebook.com/*' => Http::response(['success' => true]),
            'graph.facebook.com/v27.0/vid-9*' => Http::sequence()
                ->push(['status' => ['video_status' => 'processing', 'publishing_phase' => ['status' => 'not_started']], 'id' => 'vid-9'])
                ->push(['status' => ['video_status' => 'ready', 'publishing_phase' => ['status' => 'complete']], 'permalink_url' => '/reel/vid-9/', 'id' => 'vid-9']),
        ]);

        $this->assertSame(1, StudioPublisher::publishDue());
        $target = $this->target($post, 'facebook');
        $this->assertSame('processing', $target->status);
        $this->assertSame('vid-9', $target->processing['videoId']);
        $this->assertSame('publishing', $post->fresh()->status);

        foreach ([0, 1000, 2000] as $offset) {
            Http::assertSent(fn (Request $r) => str_contains($r->url(), 'rupload.facebook.com') && $r->hasHeader('offset', (string) $offset)
                && $r->hasHeader('file_size', '2500') && $r->hasHeader('Authorization', 'OAuth page-token')
                && strlen($r->body()) === ($offset === 2000 ? 500 : 1000));
        }
        Http::assertSent(fn (Request $r) => ($r['upload_phase'] ?? null) === 'finish' && $r['video_state'] === 'PUBLISHED'
            && $r['description'] === self::CAPTION && $r['video_id'] === 'vid-9');

        $this->assertSame(0, StudioPublisher::checkProcessing(), 'not due yet');
        $this->travel(1)->minutes();
        $this->assertSame(0, StudioPublisher::checkProcessing());
        $this->assertSame('processing', $target->fresh()->status);

        $this->travel(1)->minutes();
        $this->assertSame(1, StudioPublisher::checkProcessing());
        $target = $target->fresh();
        $this->assertSame(['published', 'vid-9', 'https://www.facebook.com/reel/vid-9/'], [$target->status, $target->externalId, $target->externalUrl]);
        $this->assertNull($target->processing);
        $this->assertSame('published', $post->fresh()->status);
        $this->assertNotNull($target->account->fresh()->lastUsedAt);
    }

    public function test_a_facebook_reel_fails_at_once_with_facebooks_reason_when_processing_has_an_error(): void
    {
        // 2026-12-09: Facebook reports it in processing_phase.error while video_status still says "processing"
        $post = $this->schedule($this->media('video', 900), [[$this->facebook(), []]]);
        Http::fake([
            'graph.facebook.com/v27.0/111/video_reels' => fn (Request $r) => $r['upload_phase'] === 'start'
                ? Http::response(['video_id' => 'vid-7', 'upload_url' => 'https://rupload.facebook.com/video-upload/v27.0/vid-7'])
                : Http::response(['success' => true]),
            'rupload.facebook.com/*' => Http::response(['success' => true]),
            'graph.facebook.com/v27.0/vid-7*' => Http::response(['status' => [
                'video_status' => 'processing',
                'uploading_phase' => ['status' => 'complete', 'bytes_transfered' => 900],
                'processing_phase' => ['status' => 'not_started', 'error' => ['message' => 'Resolution too low. Video must have a minimum resolution of 540p.']],
                'publishing_phase' => ['status' => 'not_started'],
            ], 'id' => 'vid-7']),
        ]);

        StudioPublisher::publishDue();
        $target = $this->target($post, 'facebook');
        $this->assertSame('processing', $target->status);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $target = $target->fresh();
        $this->assertSame('failed', $target->status, 'not two hours of "Processing"');
        $this->assertStringContainsString('Resolution too low. Video must have a minimum resolution of 540p.', (string) $target->lastError);
        $this->assertSame('failed', $post->fresh()->status);
    }

    public function test_an_instagram_reel_is_published_once_its_container_is_finished(): void
    {
        $ig = $this->account('instagram', ['externalId' => '1789', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]);
        $post = $this->schedule($this->media('video', 1500), [[$ig, ['shareToFeed' => false]]]);
        Http::fake([
            'graph.facebook.com/v27.0/1789/media_publish' => Http::response(['id' => 'ig-media-5']),
            'graph.facebook.com/v27.0/1789/media' => Http::response(['id' => 'cont-1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v27.0/cont-1']),
            'rupload.facebook.com/ig-api-upload/*' => Http::response(['success' => true, 'message' => 'Upload successful.']),
            'graph.facebook.com/v27.0/cont-1*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
            'graph.facebook.com/v27.0/ig-media-5*' => Http::response(['permalink' => 'https://www.instagram.com/reel/Cabc/', 'id' => 'ig-media-5']),
        ]);

        StudioPublisher::publishDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1789/media') && $r['media_type'] === 'REELS'
            && $r['upload_type'] === 'resumable' && $r['share_to_feed'] === 'false' && $r['caption'] === self::CAPTION);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'ig-api-upload/v27.0/cont-1') && $r->hasHeader('offset', '0')
            && $r->hasHeader('file_size', '1500') && strlen($r->body()) === 1000);
        $target = $this->target($post, 'instagram');
        $this->assertSame(['processing', 'cont-1'], [$target->status, $target->processing['containerId']]);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $target->fresh()->status);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'media_publish'));

        $this->travel(1)->minutes();
        $this->assertSame(1, StudioPublisher::checkProcessing());
        $target = $target->fresh();
        $this->assertSame(['published', 'ig-media-5', 'https://www.instagram.com/reel/Cabc/'], [$target->status, $target->externalId, $target->externalUrl]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'media_publish') && $r['creation_id'] === 'cont-1');
    }

    public function test_instagram_only_takes_jpeg_photos(): void
    {
        $ig = $this->account('instagram', ['externalId' => '1789', 'meta' => ['pageId' => '111']]);
        $png = $this->schedule($this->media('image', 800, ['mime' => 'image/png', 'name' => 'card.png']), [[$ig, []]]);
        Http::fake(['graph.facebook.com/v27.0/1789/media' => Http::response(['id' => 'cont-photo'])]);

        StudioPublisher::publishDue();

        $target = $this->target($png, 'instagram');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('JPEG', $target->lastError);
        Http::assertNothingSent();

        $jpeg = $this->schedule($this->media('image', 800), [[$ig, []]]);
        StudioPublisher::publishDue();

        $this->assertSame('processing', $this->target($jpeg, 'instagram')->status);
        $link = route('studio-public-media', ['id' => $jpeg->mediaId, 'name' => 'clip.jpg']);
        Http::assertSent(fn (Request $r) => str_starts_with((string) ($r['image_url'] ?? ''), $link . '?') && str_contains($r['image_url'], 'signature='));
    }

    public function test_a_youtube_video_uploads_in_resumable_chunks_and_a_vertical_one_is_a_short(): void
    {
        $post = $this->schedule($this->media('video', 2500), [[$this->account('youtube'), ['privacy' => 'unlisted', 'aiGenerated' => true]]],
            "Rice terraces at dawn\nShot in Banaue <3");
        Http::fake($this->youtubeFake());

        $this->assertSame(1, StudioPublisher::publishDue());

        $target = $this->target($post, 'youtube');
        $this->assertSame(['published', 'yt-77', 'https://www.youtube.com/shorts/yt-77'], [$target->status, $target->externalId, $target->externalUrl]);
        $this->assertSame('published', $post->fresh()->status);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->hasHeader('X-Upload-Content-Length', '2500')
            && str_contains($r->url(), 'uploadType=resumable')
            && data_get($r->data(), 'snippet.title') === 'Rice terraces at dawn'
            && data_get($r->data(), 'snippet.description') === "Rice terraces at dawn\nShot in Banaue ‹3"
            && data_get($r->data(), 'status.privacyStatus') === 'unlisted'
            && data_get($r->data(), 'status.containsSyntheticMedia') === true
            && data_get($r->data(), 'status.selfDeclaredMadeForKids') === false
            && data_get($r->data(), 'paidProductPlacementDetails.hasPaidProductPlacement') === false);
        foreach (['bytes 0-999/2500', 'bytes 1000-1999/2500', 'bytes 2000-2499/2500'] as $range) {
            Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('Content-Range', $range) && str_contains($r->url(), 'upload_id=sess-1'));
        }
    }

    public function test_a_tiktok_video_goes_up_in_chunks_and_links_to_the_post(): void
    {
        $tiktok = $this->account('tiktok', ['externalId' => 'open-1']);
        $post = $this->schedule($this->media('video', 2500), [[$tiktok, ['privacy' => 'PUBLIC_TO_EVERYONE', 'disableDuet' => true]]]);
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => [
                'creator_username' => 'aneefarms', 'creator_nickname' => 'anee', 'max_video_post_duration_sec' => 600,
                'privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY'],
            ], 'error' => ['code' => 'ok', 'message' => '']]),
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'v_pub_1', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=u1'],
                'error' => ['code' => 'ok']]),
            'open-upload.tiktokapis.com/*' => fn (Request $r) => Http::response('', str_ends_with($r->header('Content-Range')[0], '-2499/2500') ? 201 : 206),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::sequence()
                ->push(['data' => ['status' => 'PROCESSING_UPLOAD'], 'error' => ['code' => 'ok']])
                ->push(['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [7400000000000000001]], 'error' => ['code' => 'ok']]),
        ]);

        StudioPublisher::publishDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/video/init/')
            && data_get($r->data(), 'post_info.privacy_level') === 'PUBLIC_TO_EVERYONE'
            && data_get($r->data(), 'post_info.title') === self::CAPTION
            && data_get($r->data(), 'post_info.disable_duet') === true
            && data_get($r->data(), 'post_info.is_aigc') === false
            && data_get($r->data(), 'source_info') === ['source' => 'FILE_UPLOAD', 'video_size' => 2500, 'chunk_size' => 1000, 'total_chunk_count' => 2]);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('Content-Range', 'bytes 0-999/2500') && strlen($r->body()) === 1000);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('Content-Range', 'bytes 1000-2499/2500') && strlen($r->body()) === 1500);
        $target = $this->target($post, 'tiktok');
        $this->assertSame(['processing', 'v_pub_1'], [$target->status, $target->processing['publishId']]);
        $this->assertSame('aneefarms', $tiktok->fresh()->username, 'the handle TikTok gave is kept for links');

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $target->fresh()->status);
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();

        $target = $target->fresh();
        $this->assertSame('published', $target->status);
        $this->assertSame('https://www.tiktok.com/@aneefarms/video/7400000000000000001', $target->externalUrl);
    }

    public function test_tiktok_privacy_must_be_one_the_account_is_offered(): void
    {
        $post = $this->schedule($this->media('video', 1500), [[$this->account('tiktok'), ['privacy' => 'PUBLIC_TO_EVERYONE']]]);
        Http::fake(['open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => [
            'creator_username' => 'aneefarms', 'privacy_level_options' => ['SELF_ONLY'], 'max_video_post_duration_sec' => 300,
        ], 'error' => ['code' => 'ok']])]);

        StudioPublisher::publishDue();

        $target = $this->target($post, 'tiktok');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('SELF_ONLY', $target->lastError);
        $this->assertStringContainsString('"PUBLIC_TO_EVERYONE" is not one of them', $target->lastError);
        $this->assertStringContainsString('audited', $target->lastError);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/init/'));
    }

    public function test_a_linkedin_video_is_posted_once_linkedin_has_processed_it(): void
    {
        $li = $this->account('linkedin', ['externalId' => 'abc123', 'accessToken' => 'li-token']);
        $post = $this->schedule($this->media('video', 2500), [[$li, ['title' => 'Planting guide']]]);
        Http::fake([
            'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => [
                'video' => 'urn:li:video:C5', 'uploadToken' => 'tok',
                'uploadInstructions' => [
                    ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part1', 'firstByte' => 0, 'lastByte' => 999],
                    ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part2', 'firstByte' => 1000, 'lastByte' => 2499],
                ],
            ]]),
            'www.linkedin.com/dms-uploads/*' => fn (Request $r) => Http::response('', 200, ['etag' => str_ends_with($r->url(), 'part1') ? 'etag-1' : 'etag-2']),
            'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
            'api.linkedin.com/rest/videos/*' => Http::sequence()->push(['status' => 'PROCESSING', 'id' => 'urn:li:video:C5'])->push(['status' => 'AVAILABLE', 'id' => 'urn:li:video:C5']),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:ugcPost:42']),
        ]);

        StudioPublisher::publishDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'part2') && strlen($r->body()) === 1500);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'finalizeUpload')
            && data_get($r->data(), 'finalizeUploadRequest.uploadedPartIds') === ['etag-1', 'etag-2']
            && data_get($r->data(), 'finalizeUploadRequest.video') === 'urn:li:video:C5');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'initializeUpload') && $r->hasHeader('LinkedIn-Version', '202611')
            && data_get($r->data(), 'initializeUploadRequest.owner') === 'urn:li:person:abc123'
            && data_get($r->data(), 'initializeUploadRequest.fileSizeBytes') === 2500);
        $target = $this->target($post, 'linkedin');
        $this->assertSame('processing', $target->status);

        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts'));
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'urn%3Ali%3Avideo%3AC5'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rest/posts')
            && $r['commentary'] === 'Plant before the rains \(and water at dusk\) {hashtag|\#|anee}'
            && data_get($r->data(), 'content.media') === ['title' => 'Planting guide', 'id' => 'urn:li:video:C5']
            && $r['author'] === 'urn:li:person:abc123');
        $target = $target->fresh();
        $this->assertSame(['published', 'urn:li:ugcPost:42', 'https://www.linkedin.com/feed/update/urn:li:ugcPost:42/'],
            [$target->status, $target->externalId, $target->externalUrl]);
    }

    public function test_an_x_video_is_appended_in_segments_and_posted_after_processing(): void
    {
        $this->xOn();
        $x = $this->account('x', ['accessToken' => 'x-token']);
        $post = $this->schedule($this->media('video', 2500), [[$x, []]], 'Salpakan Tactics! is out');
        Http::fake([
            'api.x.com/2/media/upload/initialize' => Http::response(['data' => ['id' => 'm-1', 'media_key' => '7_m-1', 'expires_after_secs' => 86400]]),
            'api.x.com/2/media/upload/m-1/append' => Http::response('', 204),
            'api.x.com/2/media/upload/m-1/finalize' => Http::response(['data' => ['id' => 'm-1', 'processing_info' => ['state' => 'pending', 'check_after_secs' => 3]]]),
            'api.x.com/2/media/upload?*' => Http::sequence()
                ->push(['data' => ['id' => 'm-1', 'processing_info' => ['state' => 'in_progress', 'check_after_secs' => 5, 'progress_percent' => 40]]])
                ->push(['data' => ['id' => 'm-1', 'processing_info' => ['state' => 'succeeded', 'progress_percent' => 100]]]),
            'api.x.com/2/tweets' => Http::response(['data' => ['id' => '1888', 'text' => 'Salpakan Tactics! is out']], 201),
        ]);

        StudioPublisher::publishDue();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/initialize') && $r['media_category'] === 'tweet_video'
            && $r['total_bytes'] === 2500 && $r['media_type'] === 'video/mp4');
        foreach (['0', '1', '2'] as $segment) {
            Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/append') && $r->hasFile('media') && $r->hasFile('segment_index', $segment));
        }
        $target = $this->target($post, 'x');
        $this->assertSame(['processing', 'm-1'], [$target->status, $target->processing['mediaId']]);

        $this->travel(10)->seconds();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $target->fresh()->status);
        $this->travel(10)->seconds();
        StudioPublisher::checkProcessing();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'command=STATUS') && str_contains($r->url(), 'media_id=m-1'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/tweets') && $r['text'] === 'Salpakan Tactics! is out'
            && data_get($r->data(), 'media.media_ids') === ['m-1']);
        $target = $target->fresh();
        $this->assertSame(['published', '1888', 'https://x.com/i/status/1888'], [$target->status, $target->externalId, $target->externalUrl]);
    }

    public function test_x_without_credits_says_so_in_plain_words(): void
    {
        $this->xOn();
        $x = $this->account('x');
        $post = $this->schedule($this->media('image', 600), [[$x, []]], 'New card');
        Http::fake([
            // a photo goes up in one request, as X's docs say for images
            'api.x.com/2/media/upload' => Http::response(['data' => ['id' => 'm-2', 'media_key' => '3_m-2']]),
            'api.x.com/2/tweets' => Http::response(['title' => 'CreditsDepleted', 'detail' => 'Your enrolled account does not have any credits to fulfill this request.', 'status' => 402], 402),
        ]);

        StudioPublisher::publishDue();

        $target = $this->target($post, 'x');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('no credits', $target->lastError);
        $this->assertStringContainsString('$0.015', $target->lastError);
        $this->assertStringContainsString('does not have any credits', $target->lastError);
        $part = fn (Request $r, string $name) => collect($r->data())->firstWhere('name', $name)['contents'] ?? null;
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.x.com/2/media/upload' && $r->isMultipart()
            && $part($r, 'media_category') === 'tweet_image' && $part($r, 'media_type') === 'image/jpeg' && $part($r, 'media') !== null);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/initialize'));
    }

    // ------------------------------------------------------------------
    // Retries, refusals, claiming, recovery

    public function test_a_platform_that_is_down_is_retried_then_the_post_goes_out(): void
    {
        $post = $this->schedule($this->media('image', 600), [[$this->facebook(), []]]);
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::sequence()
            ->push(['error' => ['message' => 'Service temporarily unavailable', 'code' => 2]], 503)
            ->push(['id' => 'ph-1', 'post_id' => '111_999'])]);

        $this->assertSame(0, StudioPublisher::publishDue());
        $target = $this->target($post, 'facebook');
        $this->assertSame(['scheduled', 1], [$target->status, $target->attempts]);
        $this->assertSame('2026-11-25 10:05:00', $target->scheduledAt->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('Service temporarily unavailable', $target->lastError);
        $this->assertStringContainsString('Trying again at 10:05 AM', $target->lastError);
        $this->assertSame('scheduled', $post->fresh()->status);

        $this->assertSame(0, StudioPublisher::publishDue(), 'not due again yet');
        Http::assertSentCount(1);

        $this->travel(6)->minutes();
        $this->assertSame(1, StudioPublisher::publishDue());
        $target = $target->fresh();
        $this->assertSame(['published', '111_999', 'https://www.facebook.com/111_999', null], [$target->status, $target->externalId, $target->externalUrl, $target->lastError]);
        Http::assertSent(fn (Request $r) => $r['caption'] === self::CAPTION && $r['access_token'] === 'page-token' && str_contains($r['url'], 'signature='));
    }

    public function test_a_platform_that_keeps_failing_gives_up_after_three_tries(): void
    {
        $post = $this->schedule($this->media('image', 600), [[$this->facebook(), []]]);
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Please reduce the amount of calls', 'code' => 4]], 400)]);

        StudioPublisher::publishDue();
        $this->travel(6)->minutes();
        StudioPublisher::publishDue();
        $this->travel(11)->minutes();
        StudioPublisher::publishDue();

        $target = $this->target($post, 'facebook');
        $this->assertSame(['failed', 3], [$target->status, $target->attempts]);
        $this->assertStringNotContainsString('Trying again', $target->lastError);
        Http::assertSentCount(3);
    }

    public function test_a_refusal_fails_at_once_with_the_platforms_own_words(): void
    {
        $post = $this->schedule($this->media('image', 600), [[$this->facebook(), []]]);
        Http::fake(['graph.facebook.com/v27.0/111/photos' => Http::response(['error' => ['message' => '(#100) Invalid parameter', 'type' => 'OAuthException', 'code' => 100]], 400)]);

        StudioPublisher::publishDue();

        $target = $this->target($post, 'facebook');
        $this->assertSame(['failed', 1], [$target->status, $target->attempts]);
        $this->assertStringContainsString('(#100) Invalid parameter', $target->lastError);
        $this->assertSame('failed', $post->fresh()->status);
        $this->assertStringContainsString('Invalid parameter', $target->account->fresh()->lastError);
    }

    public function test_a_refused_token_marks_the_account_expired(): void
    {
        $li = $this->account('linkedin', ['externalId' => 'abc123']);
        $post = $this->schedule($this->media('image', 600), [[$li, []]]);
        Http::fake(['api.linkedin.com/rest/images*' => Http::response(['message' => 'Invalid access token', 'status' => 401], 401)]);

        StudioPublisher::publishDue();

        $this->assertSame('failed', $this->target($post, 'linkedin')->status);
        $this->assertStringContainsString('Invalid access token', $this->target($post, 'linkedin')->lastError);
        $this->assertSame('expired', $li->fresh()->status);
    }

    public function test_two_runs_never_publish_a_target_twice(): void
    {
        $post = $this->schedule($this->media('video', 800), [[$this->account('youtube'), []]]);
        Http::fake($this->youtubeFake());

        $this->assertSame(1, StudioPublisher::publishDue());
        $this->assertSame(0, StudioPublisher::publishDue());

        Http::assertSentCount(2); // one session start, one chunk
        $this->assertSame('published', $this->target($post, 'youtube')->status);

        // A target another run already holds is left alone.
        $held = $this->schedule($this->media('video', 800), [[$this->account('youtube', ['externalId' => 'UC-2']), []]]);
        $target = $this->target($held, 'youtube');
        StudioPostTarget::whereKey($target->id)->update(['status' => 'publishing']);
        $this->assertSame(0, StudioPublisher::publishDue());
        $this->assertFalse(StudioPublisher::publishTarget($target->fresh()->forceFill(['status' => 'scheduled'])));
        Http::assertSentCount(2);
    }

    public function test_a_target_stuck_publishing_is_failed_after_twenty_minutes(): void
    {
        $post = $this->schedule($this->media('video', 800), [[$this->account('youtube'), []], [$this->account('tiktok'), []]]);
        StudioPostTarget::where('postId', $post->id)->update(['status' => 'publishing']);
        Http::fake();

        $this->travel(10)->minutes();
        StudioPublisher::publishDue();
        $this->assertSame('publishing', $this->target($post, 'youtube')->status);

        $this->travel(11)->minutes();
        StudioPublisher::publishDue();
        $target = $this->target($post, 'youtube');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('stopped half-way', $target->lastError);
        $this->assertStringContainsString('Check YouTube before retrying', $target->lastError);
        $this->assertSame('failed', $post->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_one_published_and_one_failed_target_make_the_post_partial(): void
    {
        $post = $this->schedule($this->media('video', 800), [[$this->account('youtube'), []], [$this->account('tiktok'), []]]);
        Http::fake($this->youtubeFake() + ['open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => [
            'privacy_level_options' => ['SELF_ONLY'],
        ], 'error' => ['code' => 'ok']])]);

        $this->assertSame(1, StudioPublisher::publishDue());

        $this->assertSame('published', $this->target($post, 'youtube')->status);
        $tiktok = $this->target($post, 'tiktok');
        $this->assertSame('failed', $tiktok->status);
        $this->assertStringContainsString('Choose who can see this TikTok', $tiktok->lastError);
        $post = $post->fresh();
        $this->assertSame('partial', $post->status);
        $this->assertNotNull($post->publishedAt);

        // Retrying the failed one puts it back in the queue, due now.
        $this->assertTrue(StudioPublisher::retry($tiktok));
        $tiktok = $tiktok->fresh();
        $this->assertSame(['scheduled', 0, null], [$tiktok->status, $tiktok->attempts, $tiktok->lastError]);
        $this->assertSame('publishing', $post->fresh()->status);
        $this->assertFalse(StudioPublisher::retry($tiktok), 'only a failed target can be retried');
    }

    public function test_processing_that_never_finishes_is_given_up_after_two_hours(): void
    {
        $post = $this->schedule($this->media('video', 800), [[$this->account('tiktok'), ['privacy' => 'SELF_ONLY']]]);
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY']], 'error' => ['code' => 'ok']]),
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'v_pub_2', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=u2'], 'error' => ['code' => 'ok']]),
            'open-upload.tiktokapis.com/*' => Http::response('', 201),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PROCESSING_DOWNLOAD'], 'error' => ['code' => 'ok']]),
        ]);

        StudioPublisher::publishDue();
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();
        $this->assertSame('processing', $this->target($post, 'tiktok')->status);

        $this->travel(121)->minutes();
        StudioPublisher::checkProcessing();

        $target = $this->target($post, 'tiktok');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('still processing the video after 2 hours', $target->lastError);
        $this->assertSame('failed', $post->fresh()->status);
    }

    public function test_a_private_tiktok_without_a_public_id_is_still_published(): void
    {
        $post = $this->schedule($this->media('video', 800), [[$this->account('tiktok'), ['privacy' => 'SELF_ONLY']]]);
        Http::fake([
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => ['privacy_level_options' => ['SELF_ONLY']], 'error' => ['code' => 'ok']]),
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'v_pub_3', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=u3'], 'error' => ['code' => 'ok']]),
            'open-upload.tiktokapis.com/*' => Http::response('', 201),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::response(['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => []], 'error' => ['code' => 'ok']]),
        ]);

        StudioPublisher::publishDue();
        $this->travel(1)->minutes();
        StudioPublisher::checkProcessing();

        $target = $this->target($post, 'tiktok');
        $this->assertSame(['published', 'v_pub_3', null], [$target->status, $target->externalId, $target->externalUrl]);
    }

    public function test_a_caption_over_the_platform_limit_fails_before_anything_is_sent(): void
    {
        $this->xOn();
        $post = $this->schedule($this->media('video', 800), [[$this->account('x'), []]], str_repeat('Long caption. ', 25));
        Http::fake();

        StudioPublisher::publishDue();

        $target = $this->target($post, 'x');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('X (Twitter) takes at most 280', $target->lastError);
        Http::assertNothingSent();
    }

    /** 2026-12-09: "we can remove X or twitter on all": a post still due to X is not sent. */
    public function test_x_is_turned_off_so_a_post_due_to_it_is_not_sent(): void
    {
        $this->app('x');
        $post = $this->schedule($this->media('image', 600), [[$this->account('x'), []]], 'New card');
        Http::fake();

        StudioPublisher::publishDue();

        $target = $this->target($post, 'x');
        $this->assertSame('failed', $target->status);
        $this->assertStringContainsString('turned off in Studio', $target->lastError);
        Http::assertNothingSent();
    }

    public function test_a_platform_that_takes_no_photos_fails_clearly(): void
    {
        $post = $this->schedule($this->media('image', 600), [[$this->account('youtube'), []]]);
        Http::fake();

        StudioPublisher::publishDue();

        $this->assertStringContainsString('YouTube does not take photos', $this->target($post, 'youtube')->lastError);
        Http::assertNothingSent();
    }

    public function test_drafts_canceled_posts_and_future_targets_are_not_sent(): void
    {
        $media = $this->media('video', 800);
        $draft = $this->schedule($media, [[$this->account('youtube'), []]]);
        $draft->forceFill(['status' => 'draft'])->save();
        $canceled = $this->schedule($media, [[$this->account('youtube', ['externalId' => 'UC-2']), []]]);
        $canceled->forceFill(['status' => 'canceled'])->save();
        $later = $this->schedule($media, [[$this->account('youtube', ['externalId' => 'UC-3']), []]]);
        StudioPostTarget::where('postId', $later->id)->update(['scheduledAt' => now('Asia/Manila')->addHour()]);
        Http::fake();

        $this->assertSame(0, StudioPublisher::publishDue());

        Http::assertNothingSent();
        $this->assertSame(3, StudioPostTarget::where('status', 'scheduled')->count());
    }

    public function test_an_expiring_token_is_renewed_before_publishing(): void
    {
        $this->app('google', 'g-client', 'g-secret');
        $yt = $this->account('youtube', ['tokenExpiresAt' => now('Asia/Manila')->addMinutes(2), 'refreshToken' => '1//r']);
        $post = $this->schedule($this->media('video', 800), [[$yt, []]]);
        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3599])] + $this->youtubeFake());

        StudioPublisher::publishDue();

        $this->assertSame('published', $this->target($post, 'youtube')->status);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'upload/youtube') && $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer ya29.fresh'));
        $this->assertSame('ya29.fresh', $yt->fresh()->accessToken);
    }
}
