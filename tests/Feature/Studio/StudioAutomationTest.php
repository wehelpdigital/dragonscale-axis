<?php

namespace Tests\Feature\Studio;

use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Services\Studio\Platforms\MetaPlatform;
use App\Services\Studio\Platforms\TiktokPlatform;
use App\Services\Studio\Platforms\XPlatform;
use App\Services\Studio\Platforms\YoutubePlatform;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Posting with nobody at the keyboard: a post scheduled days ahead on the
 * scheduler page goes out on all six platforms by itself, with only the
 * server's every-minute `studio:run` (App\Console\Kernel) doing the work:
 * sign-ins renewed when they ran out in the meantime, uploads, and the
 * platforms' processing followed up minute by minute until each is live.
 */
class StudioAutomationTest extends StudioTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_the_server_runs_the_studio_every_minute(): void
    {
        $this->app->make(Kernel::class)->bootstrap();
        $events = collect($this->app->make(Schedule::class)->events());
        $studio = $events->filter(fn ($e) => str_contains((string) $e->command, 'studio:run'));

        $this->assertCount(2, $studio, 'studio:run (posts) and studio:run --ai (AI media) are both on the schedule');
        foreach ($studio as $event) {
            $this->assertSame('* * * * *', $event->expression, $event->command . ' runs every minute');
            $this->assertTrue($event->withoutOverlapping, $event->command . ' never runs twice at once');
            $this->assertTrue($event->runInBackground, $event->command . ' does not hold up the minute\'s other commands');
        }
        $this->assertTrue($studio->contains(fn ($e) => str_contains((string) $e->command, '--ai')));
    }

    public function test_a_post_scheduled_days_ahead_goes_out_everywhere_on_its_own(): void
    {
        $this->app('google', 'g-client', 'g-secret');
        $this->app('tiktok', 'tt-key', 'tt-secret');
        $this->app('x', 'x-client', 'x-secret');
        $this->xOn(); // the X driver still works when turned back on
        $now = now('Asia/Manila');
        $accounts = [
            'facebook' => $this->account('facebook', ['externalId' => '111', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]),
            'instagram' => $this->account('instagram', ['externalId' => '1789', 'accessToken' => 'page-token', 'meta' => ['pageId' => '111']]),
            // these run out long before the post's time and have to be renewed then
            'youtube' => $this->account('youtube', ['accessToken' => 'ya29.old', 'tokenExpiresAt' => $now->copy()->addHour(), 'refreshToken' => '1//r']),
            'tiktok' => $this->account('tiktok', ['externalId' => 'open-1', 'accessToken' => 'act.old', 'tokenExpiresAt' => $now->copy()->addDay(),
                'refreshToken' => 'rft.old', 'refreshExpiresAt' => $now->copy()->addDays(300)]),
            'x' => $this->account('x', ['accessToken' => 'x-old-token', 'tokenExpiresAt' => $now->copy()->addHours(2), 'refreshToken' => 'x-old']),
            'linkedin' => $this->account('linkedin', ['externalId' => 'abc123', 'accessToken' => 'li-token', 'tokenExpiresAt' => $now->copy()->addDays(50)]),
        ];
        $video = $this->media('video', 2500);
        $at = $now->copy()->addDays(3)->setTime(9, 0);

        // 1. The admin schedules it on the scheduler page, then leaves.
        $id = $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), [
            'brandId' => $this->brand()->id, 'mediaId' => $video->id, 'caption' => 'Rice facts!', 'when' => 'later', 'scheduledAt' => $at->format('Y-m-d H:i'),
            'targets' => [
                ['accountId' => $accounts['facebook']->id],
                ['accountId' => $accounts['instagram']->id],
                ['accountId' => $accounts['youtube']->id],
                ['accountId' => $accounts['tiktok']->id, 'options' => ['mode' => 'direct', 'privacy' => 'PUBLIC_TO_EVERYONE', 'consent' => true]],
                ['accountId' => $accounts['x']->id],
                ['accountId' => $accounts['linkedin']->id],
            ],
        ])->assertOk()->assertJsonFragment(['message' => 'Scheduled for Sat, Nov 28, 9:00 AM.'])->json('data.id');
        $post = StudioPost::findOrFail($id);
        $this->assertSame(6, $post->targets()->where('status', 'scheduled')->count());

        // 2. Until then, the every-minute run leaves it alone.
        Http::fake($this->platforms());
        $this->artisan('studio:run')->assertSuccessful();
        $this->travelTo($at->copy()->subMinute());
        $this->artisan('studio:run')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertSame('scheduled', $post->fresh()->status);

        // 3. At its time, the run sends it; later runs follow the processing up.
        $this->travelTo($at->copy()->addSeconds(20));
        $this->artisan('studio:run')->assertSuccessful();
        $this->assertSame('publishing', $post->fresh()->status, 'some platforms are still processing the video: ' . StudioPostTarget::where('postId', $post->id)->get()->map(fn ($t) => $t->platform . '=' . $t->status . ' ' . $t->lastError)->implode(' | '));
        for ($minute = 1; $minute <= 6 && $post->fresh()->status !== 'published'; $minute++) {
            $this->travel(1)->minutes();
            $this->artisan('studio:run')->assertSuccessful();
        }

        $targets = StudioPostTarget::where('postId', $post->id)->get()->keyBy('platform');
        $this->assertSame([
            'facebook' => ['published', 'https://www.facebook.com/reel/vid-9/'],
            'instagram' => ['published', 'https://www.instagram.com/reel/Cabc/'],
            'youtube' => ['published', 'https://www.youtube.com/shorts/yt-77'],
            'tiktok' => ['published', 'https://www.tiktok.com/@aneefarms/video/7400000000000000001'],
            'x' => ['published', 'https://x.com/i/status/1888'],
            'linkedin' => ['published', 'https://www.linkedin.com/feed/update/urn:li:ugcPost:42/'],
        ], collect(array_keys($accounts))->mapWithKeys(fn ($p) => [$p => [$targets[$p]->status, $targets[$p]->externalUrl]])->all(),
            collect($targets)->map(fn ($t) => $t->lastError)->filter()->implode(' | '));
        $this->assertSame('published', $post->fresh()->status);
        $this->assertLessThanOrEqual(4, $minute, 'everything is live within a few minutes of its time');

        // the sign-ins that ran out were renewed on the way, and used
        $this->assertSame(['ya29.fresh', 'act.new', 'x-new'], [$accounts['youtube']->fresh()->accessToken, $accounts['tiktok']->fresh()->accessToken, $accounts['x']->fresh()->accessToken]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'upload/youtube') && $r->hasHeader('Authorization', 'Bearer ya29.fresh'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/video/init/') && $r->hasHeader('Authorization', 'Bearer act.new'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/2/tweets') && $r->hasHeader('Authorization', 'Bearer x-new'));
        // and each platform got it once
        $sent = fn (string $part) => collect(Http::recorded())->filter(fn ($pair) => $pair[0]->method() === 'POST' && str_contains($pair[0]->url(), $part))->count();
        $this->assertSame([1, 1, 1, 1, 1, 1], [
            collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'video_reels') && ($pair[0]['upload_phase'] ?? '') === 'finish')->count(),
            $sent('/1789/media_publish'), $sent('upload/youtube/v3/videos'), $sent('/video/init/'), $sent('/2/tweets'), $sent('/rest/posts'),
        ]);
        $this->assertTrue(collect($accounts)->every(fn ($a) => $a->fresh()->status === 'connected' && $a->fresh()->lastUsedAt));
    }

    public function test_a_time_after_a_sign_in_runs_out_is_refused_when_scheduling(): void
    {
        $li = $this->account('linkedin', ['tokenExpiresAt' => now('Asia/Manila')->addDays(5)]);
        $tiktok = $this->account('tiktok', ['tokenExpiresAt' => now('Asia/Manila')->addDay(), 'refreshToken' => 'rft', 'refreshExpiresAt' => now('Asia/Manila')->addDays(200)]);
        $video = $this->media('video');
        $save = fn (int $days, array $targets) => $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), [
            'brandId' => $this->brand()->id, 'mediaId' => $video->id, 'caption' => 'Hello', 'when' => 'later',
            'scheduledAt' => now('Asia/Manila')->addDays($days)->format('Y-m-d H:i'), 'targets' => $targets,
        ]);
        $tt = ['accountId' => $tiktok->id, 'options' => ['mode' => 'direct', 'privacy' => 'SELF_ONLY', 'consent' => true]];

        // LinkedIn cannot renew: a post after its 60 days would fail with nobody there
        $save(7, [['accountId' => $li->id], $tt])->assertStatus(422)
            ->assertSee('its sign-in runs out on Nov 30, 10:00 AM, before this post goes out')->assertDontSee('TikTok');
        // TikTok renews its access token by itself until the refresh token's end
        $save(4, [['accountId' => $li->id], $tt])->assertOk();
        $save(201, [$tt])->assertStatus(422)->assertSee('TikTok');
        $this->assertSame(1, StudioPost::count());
    }

    /** Every platform's answers, from upload to live. */
    private function platforms(): array
    {
        return [
            // sign-ins renewed
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.fresh', 'expires_in' => 3599]),
            'open.tiktokapis.com/v2/oauth/token/' => Http::response(['access_token' => 'act.new', 'expires_in' => 86400, 'refresh_token' => 'rft.new',
                'refresh_expires_in' => 31536000, 'open_id' => 'open-1']),
            'api.x.com/2/oauth2/token' => Http::response(['access_token' => 'x-new', 'refresh_token' => 'x-rotated', 'expires_in' => 7200]),
            // Facebook Reel
            'graph.facebook.com/v27.0/111/video_reels' => fn (Request $r) => $r['upload_phase'] === 'start'
                ? Http::response(['video_id' => 'vid-9', 'upload_url' => 'https://rupload.facebook.com/video-upload/v27.0/vid-9'])
                : Http::response(['success' => true]),
            'rupload.facebook.com/video-upload/*' => Http::response(['success' => true]),
            'graph.facebook.com/v27.0/vid-9*' => Http::sequence()
                ->push(['status' => ['video_status' => 'processing', 'publishing_phase' => ['status' => 'not_started']], 'id' => 'vid-9'])
                ->whenEmpty(Http::response(['status' => ['video_status' => 'ready', 'publishing_phase' => ['status' => 'complete']], 'permalink_url' => '/reel/vid-9/', 'id' => 'vid-9'])),
            // Instagram Reel
            'graph.facebook.com/v27.0/1789/media_publish' => Http::response(['id' => 'ig-media-5']),
            'graph.facebook.com/v27.0/1789/media' => Http::response(['id' => 'cont-1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v27.0/cont-1']),
            'rupload.facebook.com/ig-api-upload/*' => Http::response(['success' => true, 'message' => 'Upload successful.']),
            'graph.facebook.com/v27.0/cont-1*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->whenEmpty(Http::response(['status_code' => 'FINISHED'])),
            'graph.facebook.com/v27.0/ig-media-5*' => Http::response(['permalink' => 'https://www.instagram.com/reel/Cabc/', 'id' => 'ig-media-5']),
            // YouTube Short, resumable upload
            'www.googleapis.com/upload/youtube/v3/videos*' => function (Request $r) {
                if ($r->method() === 'POST') {
                    return Http::response('', 200, ['Location' => 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=sess-1']);
                }
                preg_match('#bytes (\d+)-(\d+)/(\d+)#', $r->header('Content-Range')[0], $m);

                return (int) $m[2] + 1 === (int) $m[3]
                    ? Http::response(['id' => 'yt-77', 'status' => ['uploadStatus' => 'uploaded']], 200)
                    : Http::response('', 308, ['Range' => 'bytes=0-' . $m[2]]);
            },
            // TikTok direct post
            'open.tiktokapis.com/v2/post/publish/creator_info/query/' => Http::response(['data' => [
                'creator_username' => 'aneefarms', 'creator_nickname' => 'anee', 'max_video_post_duration_sec' => 600,
                'privacy_level_options' => ['PUBLIC_TO_EVERYONE', 'MUTUAL_FOLLOW_FRIENDS', 'SELF_ONLY'],
            ], 'error' => ['code' => 'ok', 'message' => '']]),
            'open.tiktokapis.com/v2/post/publish/video/init/' => Http::response(['data' => ['publish_id' => 'v_pub_1', 'upload_url' => 'https://open-upload.tiktokapis.com/video/?upload_id=u1'],
                'error' => ['code' => 'ok']]),
            'open-upload.tiktokapis.com/*' => fn (Request $r) => Http::response('', str_ends_with($r->header('Content-Range')[0], '-2499/2500') ? 201 : 206),
            'open.tiktokapis.com/v2/post/publish/status/fetch/' => Http::sequence()
                ->push(['data' => ['status' => 'PROCESSING_UPLOAD'], 'error' => ['code' => 'ok']])
                ->whenEmpty(Http::response(['data' => ['status' => 'PUBLISH_COMPLETE', 'publicaly_available_post_id' => [7400000000000000001]], 'error' => ['code' => 'ok']])),
            // X video
            'api.x.com/2/media/upload/initialize' => Http::response(['data' => ['id' => 'm-1', 'media_key' => '7_m-1', 'expires_after_secs' => 86400]]),
            'api.x.com/2/media/upload/m-1/append' => Http::response('', 204),
            'api.x.com/2/media/upload/m-1/finalize' => Http::response(['data' => ['id' => 'm-1', 'processing_info' => ['state' => 'pending', 'check_after_secs' => 3]]]),
            'api.x.com/2/media/upload?*' => Http::sequence()
                ->push(['data' => ['id' => 'm-1', 'processing_info' => ['state' => 'in_progress', 'check_after_secs' => 5, 'progress_percent' => 40]]])
                ->whenEmpty(Http::response(['data' => ['id' => 'm-1', 'processing_info' => ['state' => 'succeeded', 'progress_percent' => 100]]])),
            'api.x.com/2/tweets' => Http::response(['data' => ['id' => '1888', 'text' => 'Rice facts!']], 201),
            // LinkedIn video
            'api.linkedin.com/rest/videos?action=initializeUpload' => Http::response(['value' => [
                'video' => 'urn:li:video:C5', 'uploadToken' => 'tok',
                'uploadInstructions' => [
                    ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part1', 'firstByte' => 0, 'lastByte' => 999],
                    ['uploadUrl' => 'https://www.linkedin.com/dms-uploads/part2', 'firstByte' => 1000, 'lastByte' => 2499],
                ],
            ]]),
            'www.linkedin.com/dms-uploads/*' => fn (Request $r) => Http::response('', 200, ['etag' => str_ends_with($r->url(), 'part1') ? 'etag-1' : 'etag-2']),
            'api.linkedin.com/rest/videos?action=finalizeUpload' => Http::response('', 200),
            'api.linkedin.com/rest/videos/*' => Http::sequence()->push(['status' => 'PROCESSING', 'id' => 'urn:li:video:C5'])
                ->whenEmpty(Http::response(['status' => 'AVAILABLE', 'id' => 'urn:li:video:C5'])),
            'api.linkedin.com/rest/posts' => Http::response('', 201, ['x-restli-id' => 'urn:li:ugcPost:42']),
        ];
    }
}
