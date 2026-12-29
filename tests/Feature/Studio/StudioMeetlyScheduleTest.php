<?php

namespace Tests\Feature\Studio;

use App\Http\Controllers\Api\MeetlyStudioApiController;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\User;
use App\Services\Meetly\MeetlySignature;
use App\Services\Studio\StudioStorage;
use Illuminate\Testing\TestResponse;

/**
 * 2026-12-30, the user: "if you are an admin i want to have a direct connection to axis meaning once i finish
 * editing a video i want a feature to schedule it to axis studio -> scheduler with the usual options that it has
 * so that i don't need to download stuff, and reupload it in studio just to post it. this is only available in
 * admin." LemonJuice's video editor sends the video into Studio in chunks through these signed calls
 * (MeetlyStudioApiController), then schedules it with the Scheduler's own save.
 *
 * The clock stands at Wednesday 2026-11-25 10:00 (Philippine time).
 */
class StudioMeetlyScheduleTest extends StudioTestCase
{
    private const SECRET = 'test-meetly-secret';

    private const BASE = '/api/meetly/v1/admin/studio';

    private const BY = ['name' => 'Lia Admin', 'email' => 'lia@lemonjuice.test'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['meetly.api_token' => self::SECRET, 'studio.upload.chunk_bytes' => 8]);
    }

    public function test_it_lists_whose_studio_and_the_accounts_a_video_can_go_to(): void
    {
        $owner = $this->admin('owner@axis.test');
        $lia = $this->admin('lia@lemonjuice.test');
        $fb = $this->account('facebook');
        $this->account('youtube', ['status' => 'expired', 'lastError' => 'Sign in again']);
        // Reddit takes no video, so it is not offered
        $this->account('reddit');

        $res = $this->signedGet(self::BASE, ['email' => 'LIA@lemonjuice.test'])->assertOk();
        $res->assertJsonPath('data.owner.email', $lia->email);
        $accounts = collect($res->json('data.brands'))->flatMap(fn ($b) => $b['accounts']);
        $this->assertSame(['facebook', 'youtube'], $accounts->pluck('platform')->sort()->values()->all());
        $this->assertSame($fb->id, $accounts->firstWhere('platform', 'facebook')['id']);
        $this->assertSame('expired', $accounts->firstWhere('platform', 'youtube')['status']);
        $this->assertArrayNotHasKey('reddit', $res->json('data.platforms'));
        $this->assertSame(5000, $res->json('data.platforms.facebook.captionMax'));

        // no DS AXIS user with that address: the first user's Studio (the owner)
        $this->signedGet(self::BASE, ['email' => 'someone@else.test'])->assertOk()->assertJsonPath('data.owner.email', $owner->email);
    }

    public function test_only_a_signed_call_gets_in(): void
    {
        $this->getJson(self::BASE)->assertStatus(401);
        $this->signedGet(self::BASE, [], self::SECRET.'x')->assertStatus(401);
    }

    public function test_the_video_arrives_in_chunks_and_becomes_a_ready_export(): void
    {
        $lia = $this->admin('lia@lemonjuice.test');
        $bytes = 'abcdefgh'.'ijklmnop'.'qrs';

        $start = $this->signedJson('POST', self::BASE.'/uploads', ['email' => $lia->email, 'name' => 'Launch reel.mp4', 'mime' => 'video/mp4', 'size' => strlen($bytes), 'by' => self::BY])->assertOk();
        $key = (string) $start->json('data.uploadKey');
        $this->assertSame(8, $start->json('data.chunkSize'));
        $media = StudioMedia::findOrFail($start->json('data.media.id'));
        $this->assertSame([$lia->id, 'export', 'uploading', 'lemonjuice', 'Lia Admin'], [$media->usersId, $media->source, $media->status, $media->meta['from'], $media->meta['by']]);

        // the key and number are signed apart from the body: a chunk sent with another number is refused
        $this->chunk($key, 0, 'abcdefgh', 1)->assertStatus(401);
        foreach (str_split($bytes, 8) as $i => $piece) {
            $this->chunk($key, $i, $piece)->assertOk()->assertJsonPath('data.received', min(strlen($bytes), ($i + 1) * 8));
        }

        $this->signedJson('POST', self::BASE.'/uploads/finish', ['key' => $key, 'width' => 1080, 'height' => 1920, 'duration' => 12.5])->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.composer', route('studio-scheduler.index', ['media' => $media->id]));
        $media->refresh();
        $this->assertSame(['ready', 1080, 1920, 12500], [$media->status, $media->width, $media->height, $media->durationMs]);
        $this->assertSame($bytes, file_get_contents(StudioStorage::localPath($media->path)));
    }

    public function test_these_calls_touch_no_upload_of_studio_itself(): void
    {
        $this->admin();
        $own = StudioMedia::create(['usersId' => $this->admin()->id, 'kind' => 'video', 'source' => 'upload', 'name' => 'mine.mp4', 'mime' => 'video/mp4',
            'sizeBytes' => 4, 'status' => 'uploading', 'meta' => [], 'delete_status' => 'active']);
        $upload = \App\Services\Studio\StudioUploads::begin($own, 4, 'mp4');

        $this->chunk($upload->uploadKey, 0, 'abcd')->assertStatus(404);
        $this->signedJson('POST', self::BASE.'/uploads/finish', ['key' => $upload->uploadKey])->assertStatus(404);
    }

    public function test_it_schedules_with_the_schedulers_own_save_and_options(): void
    {
        $lia = $this->admin('lia@lemonjuice.test');
        $fb = $this->account('facebook');
        $yt = $this->account('youtube');
        $video = $this->media('video', 1500, ['usersId' => $lia->id, 'meta' => ['from' => 'lemonjuice']]);

        $res = $this->schedule($lia, $video, [
            'title' => 'Launch day', 'caption' => 'Bagong labas!', 'when' => 'later', 'scheduledAt' => '2026-11-26 19:00',
            'targets' => [
                ['accountId' => $fb->id, 'options' => ['as' => 'reel']],
                ['accountId' => $yt->id, 'options' => ['title' => 'Launch day on YouTube', 'privacy' => 'unlisted', 'madeForKids' => false, 'nonsense' => 'x']],
            ],
        ])->assertOk();

        $post = StudioPost::findOrFail($res->json('data.id'));
        $this->assertSame([$lia->id, 'scheduled', [$video->id], 'Launch day', 'Bagong labas!'], [$post->usersId, $post->status, $post->mediaIdList(), $post->title, $post->caption]);
        $this->assertSame('2026-11-26 19:00', $post->targets->first()->scheduledAt->format('Y-m-d H:i'));
        $this->assertSame('reel', $post->targets->firstWhere('platform', 'facebook')->options['as']);
        $tube = $post->targets->firstWhere('platform', 'youtube')->options;
        $this->assertSame(['Launch day on YouTube', 'unlisted'], [$tube['title'], $tube['privacy']]);
        $this->assertArrayNotHasKey('nonsense', $tube);
        $this->assertStringStartsWith('Scheduled for Thu, Nov 26, 7:00 PM', $res->json('data.message'));
        $res->assertJsonPath('data.url', route('studio-scheduler.index', ['post' => $post->id]));
    }

    public function test_the_schedulers_refusals_come_back_in_its_own_words(): void
    {
        $lia = $this->admin('lia@lemonjuice.test');
        $fb = $this->account('facebook');
        $video = $this->media('video', 1500, ['usersId' => $lia->id, 'meta' => ['from' => 'lemonjuice']]);

        $this->schedule($lia, $video, ['when' => 'later', 'scheduledAt' => '2026-11-24 19:00', 'targets' => [['accountId' => $fb->id]]])
            ->assertStatus(422)->assertJsonPath('message', 'That time has already passed. Pick a time ahead, or "Post now".');
        $this->schedule($lia, $video, ['when' => 'later', 'scheduledAt' => '2026-11-26 19:00', 'targets' => []])
            ->assertStatus(422)->assertJsonPath('message', 'Tick at least one account to post to.');
        $this->assertSame(0, StudioPost::count());
    }

    public function test_a_draft_waits_in_studio_and_a_file_of_studio_itself_cannot_be_scheduled_from_here(): void
    {
        $lia = $this->admin('lia@lemonjuice.test');
        $fb = $this->account('facebook');
        $video = $this->media('video', 1500, ['usersId' => $lia->id, 'meta' => ['from' => 'lemonjuice']]);

        $res = $this->schedule($lia, $video, ['when' => 'draft', 'targets' => [['accountId' => $fb->id]]])->assertOk();
        $this->assertSame('draft', StudioPost::findOrFail($res->json('data.id'))->status);
        $res->assertJsonPath('data.url', route('studio-scheduler.index', ['draft' => $res->json('data.id')]));

        $own = $this->media('video', 1500, ['usersId' => $lia->id]);
        $this->schedule($lia, $own, ['when' => 'draft', 'targets' => [['accountId' => $fb->id]]])->assertStatus(404);
    }

    // ------------------------------------------------------------------

    private function schedule(User $who, StudioMedia $video, array $body): TestResponse
    {
        return $this->signedJson('POST', self::BASE.'/posts', array_merge(['email' => $who->email, 'mediaId' => $video->id, 'by' => self::BY], $body));
    }

    private function chunk(string $key, int $index, string $bytes, ?int $signedIndex = null): TestResponse
    {
        $ts = time();
        $headers = $this->headers('POST', self::BASE.'/uploads/chunk', $bytes, [], $ts) + [
            MeetlyStudioApiController::HEADER_PART => MeetlyStudioApiController::part(self::SECRET, $ts, $key, $signedIndex ?? $index),
            'Content-Type' => 'application/octet-stream',
        ];

        return $this->call('POST', self::BASE.'/uploads/chunk?'.http_build_query(['key' => $key, 'index' => $index]), [], [], [], $this->transformHeadersToServerVars($headers), $bytes);
    }

    private function signedJson(string $method, string $uri, array $body): TestResponse
    {
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($this->headers($method, $uri, $json) + ['Content-Type' => 'application/json']), $json);
    }

    private function signedGet(string $path, array $query = [], string $secret = self::SECRET): TestResponse
    {
        $uri = $path.($query === [] ? '' : '?'.MeetlySignature::query($query));

        return $this->call('GET', $uri, [], [], [], $this->transformHeadersToServerVars($this->headers('GET', $path, '', $query, null, $secret)));
    }

    private function headers(string $method, string $path, string $body, array $query = [], ?int $ts = null, string $secret = self::SECRET): array
    {
        $ts ??= time();
        $canonical = $method === 'GET' ? MeetlySignature::requestLine('GET', $path, $query) : $body;

        return [
            'Authorization' => 'Bearer '.$secret,
            'X-Meetly-Timestamp' => (string) $ts,
            'X-Meetly-Signature' => MeetlySignature::sign($secret, $ts, $canonical),
            'Accept' => 'application/json',
        ];
    }
}
