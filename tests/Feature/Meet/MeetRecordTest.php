<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\MeetSignal;
use App\Models\StudioSetting;

/** The host's browser records: begin / update / attach (+ transcription queued), and meet:run's housekeeping. */
class MeetRecordTest extends MeetTestCase
{
    private function room(array $settings = []): MeetRoom
    {
        return MeetRoom::create([
            'usersId' => $this->admin()->id,
            'code' => MeetRoom::newCode(),
            'title' => 'Friday Tech Talks',
            'settings' => array_merge(MeetRoom::DEFAULT_SETTINGS, $settings),
            'delete_status' => 'active',
        ]);
    }

    private function as(?string $email = null)
    {
        return $this->actingAs($email ? $this->admin($email) : $this->admin());
    }

    private function begin(MeetRoom $room, array $over = []): MeetRecording
    {
        $id = $this->as()->postJson(route('meet-rec.begin'), array_merge(['code' => $room->code, 'startedAtMs' => 1764036000000, 'width' => 1920, 'height' => 1080], $over))
            ->assertOk()->json('data.id');

        return MeetRecording::findOrFail($id);
    }

    public function test_begin_update_and_attach_a_recording(): void
    {
        $room = $this->room();
        $this->postJson(route('meet-rec.begin'), ['code' => $room->code])->assertStatus(401);

        $res = $this->as()->postJson(route('meet-rec.begin'), ['code' => $room->code, 'startedAtMs' => 1764036000000, 'width' => 1920, 'height' => 1080])->assertOk();
        $rec = MeetRecording::findOrFail($res->json('data.id'));
        $res->assertJsonPath('data.status', 'recording')->assertJsonPath('data.url', route('meet-recording.show', ['id' => $rec->id]));
        $this->assertSame($this->admin()->id, (int) $rec->usersId);
        $this->assertSame($room->id, $rec->roomId);
        $this->assertSame('Friday Tech Talks · Nov 25, 2026', $rec->title);
        $this->assertSame(1764036000000, $rec->startedAtMs);
        $this->assertSame('none', $rec->transcriptStatus);
        $this->as()->postJson(route('meet-rec.begin'), ['code' => 'nothere'])->assertStatus(404);

        $speakers = ['names' => ['p1' => 'Ana', 'p2' => 'Ben'], 'track' => [[0, 'p1'], [4200, 'p2'], [9000, null]]];
        $layout = [[0, ['p1' => [0, 0, 0.5, 1], 'p2' => [0.5, 0, 0.5, 1]]]];
        $this->as()->postJson(route('meet-rec.update'), ['id' => $rec->id, 'status' => 'uploading', 'durationMs' => 61500, 'speakers' => $speakers, 'layout' => $layout])
            ->assertOk()->assertJsonPath('data.status', 'uploading');
        $rec->refresh();
        $this->assertSame(61500, $rec->durationMs);
        $this->assertSame($speakers, $rec->json('speakers'));
        $this->assertSame($layout, $rec->json('layout'));
        $this->as()->postJson(route('meet-rec.update'), ['id' => $rec->id, 'status' => 'ready'])->assertStatus(422);
        $this->as()->postJson(route('meet-rec.update'), ['id' => $rec->id, 'status' => 'party'])->assertStatus(422);
        $this->as('other@example.test')->postJson(route('meet-rec.update'), ['id' => $rec->id, 'status' => 'failed'])->assertStatus(404);

        // the video arrives first: no audio file yet, so it is transcribed from the video
        $video = $this->media('video', 2000, ['source' => 'meet', 'width' => 1920, 'height' => 1080, 'durationMs' => 61000]);
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'video', 'mediaId' => $video->id])
            ->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.transcriptStatus', 'queued')->assertJsonPath('data.id', $rec->id);
        $rec->refresh();
        $this->assertSame($video->id, $rec->mediaId);
        $this->assertSame(61500, $rec->durationMs, 'the browser\'s own length is kept');
        $this->assertSame('queued', $rec->transcriptStatus);

        $audio = $this->media('audio', 800, ['source' => 'meet']);
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'audio', 'mediaId' => $audio->id])->assertOk();
        $this->assertSame($audio->id, $rec->fresh()->audioMediaId);

        // already transcribed: a new audio file does not queue it again
        $rec->forceFill(['transcriptStatus' => 'done'])->save();
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'audio', 'mediaId' => $audio->id])->assertOk()->assertJsonPath('data.transcriptStatus', 'done');

        // not mine, not ready, not a video
        $theirs = $this->media('video', 100, ['usersId' => $this->admin('other@example.test')->id]);
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'video', 'mediaId' => $theirs->id])->assertStatus(404);
        $busy = $this->media('video', 100, ['status' => 'uploading']);
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'video', 'mediaId' => $busy->id])->assertStatus(404);
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'video', 'mediaId' => $audio->id])->assertStatus(422);
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'gif', 'mediaId' => $video->id])->assertStatus(422);
    }

    public function test_the_size_and_length_come_from_the_video_when_the_browser_gave_none(): void
    {
        $rec = $this->begin($this->room(), ['width' => null, 'height' => null]);
        $video = $this->media('video', 2000, ['width' => 1280, 'height' => 720, 'durationMs' => 45000]);
        $audio = $this->media('audio', 500);
        // the audio arrives first: queued from it
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'audio', 'mediaId' => $audio->id])->assertOk()->assertJsonPath('data.transcriptStatus', 'queued')->assertJsonPath('data.status', 'recording');
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'video', 'mediaId' => $video->id])->assertOk();
        $rec->refresh();
        $this->assertSame([1280, 720, 45000], [$rec->width, $rec->height, $rec->durationMs]);
        $this->assertSame('ready', $rec->status);
    }

    public function test_no_automatic_transcription_when_auto_clips_is_off(): void
    {
        $rec = $this->begin($this->room(['autoClips' => false]));
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec->id, 'kind' => 'video', 'mediaId' => $this->media('video')->id])->assertOk()->assertJsonPath('data.transcriptStatus', 'none');

        StudioSetting::put('meet.ai.autoClips', '0');
        $rec2 = $this->begin($this->room());
        $this->as()->postJson(route('meet-rec.attach'), ['id' => $rec2->id, 'kind' => 'video', 'mediaId' => $this->media('video')->id])->assertOk()->assertJsonPath('data.transcriptStatus', 'none');
    }

    public function test_meet_run_prunes_signals_marks_people_gone_and_idles_empty_rooms(): void
    {
        $room = $this->room();
        $room->forceFill(['status' => 'live', 'lastActiveAt' => now()])->save();
        $quiet = $this->room();
        $quiet->forceFill(['status' => 'live', 'lastActiveAt' => now()])->save();

        MeetSignal::create(['roomId' => $room->id, 'fromPeer' => 'a', 'toPeer' => null, 'kind' => 'ice', 'payload' => '{}', 'createdAt' => now()->subMinutes(11)]);
        $fresh = MeetSignal::create(['roomId' => $room->id, 'fromPeer' => 'a', 'toPeer' => null, 'kind' => 'ice', 'payload' => '{}', 'createdAt' => now()->subMinutes(2)]);

        $p = fn ($roomId, $peer, $name, $status, $seen) => MeetParticipant::create(['roomId' => $roomId, 'peerId' => $peer, 'secretHash' => str_repeat('a', 64), 'name' => $name,
            'role' => 'guest', 'status' => $status, 'lastSeenAt' => $seen, 'joinedAt' => now()->subHour()]);
        $p($room->id, 'p-here', 'Ana', 'in', now()->subSeconds(10));
        $p($room->id, 'p-gone', 'Ben', 'in', now()->subMinutes(3));
        $p($room->id, 'p-door', 'Cy', 'waiting', now()->subMinutes(5));
        $p($quiet->id, 'p-old', 'Dee', 'left', now()->subMinutes(15));
        MeetRecording::create(['roomId' => $quiet->id, 'usersId' => $this->admin()->id, 'title' => 'Lost', 'status' => 'recording', 'delete_status' => 'active']);
        MeetRecording::create(['roomId' => $room->id, 'usersId' => $this->admin()->id, 'title' => 'Going on', 'status' => 'recording', 'delete_status' => 'active']);

        $this->artisan('meet:run')->assertExitCode(0);

        $this->assertSame([$fresh->id], MeetSignal::pluck('id')->all());
        $this->assertSame('in', MeetParticipant::where('peerId', 'p-here')->value('status'));
        $this->assertSame('left', MeetParticipant::where('peerId', 'p-gone')->value('status'));
        $this->assertNotNull(MeetParticipant::where('peerId', 'p-gone')->value('leftAt'));
        $this->assertSame('left', MeetParticipant::where('peerId', 'p-door')->value('status'));
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('kind', 'system')->where('body', 'Ben left')->exists());
        $this->assertFalse(MeetMessage::where('body', 'Cy left')->exists(), 'someone who never came in did not leave');

        $this->assertSame('live', $room->fresh()->status, 'Ana is still there');
        $this->assertSame('idle', $quiet->fresh()->status, 'nobody for 15 minutes');
        $this->assertSame('failed', MeetRecording::where('title', 'Lost')->value('status'));
        $this->assertSame('recording', MeetRecording::where('title', 'Going on')->value('status'));
    }

    public function test_a_room_nobody_ever_joined_goes_idle_and_a_recent_one_stays_live(): void
    {
        $never = $this->room();
        $never->forceFill(['status' => 'live'])->save();
        $recent = $this->room();
        $recent->forceFill(['status' => 'live'])->save();
        MeetParticipant::create(['roomId' => $recent->id, 'peerId' => 'p-1', 'secretHash' => str_repeat('a', 64), 'name' => 'Ana', 'role' => 'guest', 'status' => 'left', 'lastSeenAt' => now()->subMinutes(4)]);

        $this->artisan('meet:run')->assertExitCode(0);
        $this->assertSame('idle', $never->fresh()->status);
        $this->assertSame('live', $recent->fresh()->status, 'seen 4 minutes ago: not yet');
    }
}
