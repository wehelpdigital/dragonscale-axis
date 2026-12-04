<?php

namespace Tests\Feature\Meet;

use App\Models\MeetParticipant;
use App\Models\MeetRecording;
use App\Models\MeetRoom;
use App\Models\StudioSetting;
use App\Services\Meet\MeetRooms;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Meet > Meetings (the rooms page, its actions and settings) and the room page's window.MEET (/meet-join). */
class MeetRoomsTest extends MeetTestCase
{
    private function as(?string $email = null)
    {
        return $this->actingAs($email ? $this->admin($email) : $this->admin());
    }

    private function newRoom(array $over = []): MeetRoom
    {
        $id = $this->as()->postJson(route('meet-room.save'), array_merge([
            'title' => 'Friday Tech Talks',
            'description' => 'Every Friday',
            'mode' => 'talk',
            'settings' => ['lobby' => 1, 'maxPeople' => 6],
        ], $over))->assertOk()->json('data.id');

        return MeetRoom::findOrFail($id);
    }

    public function test_the_page_needs_a_login_and_shows_the_rooms_settings_and_help(): void
    {
        $this->get(route('meet.index'))->assertRedirect();
        $this->get('/meet')->assertRedirect('/meet-rooms');

        StudioSetting::put('meet.turn.mode', 'cloudflare');
        StudioSetting::put('meet.turn.cfToken', 'abcd1234secretvalue', true);
        $page = $this->as()->get(route('meet.index'))->assertOk()
            ->assertSee('Meetings')
            ->assertSee('How it works')
            ->assertSee('MEET_ROOMS', false)
            ->assertSee('meet-app/js/meet-rooms.js', false)
            ->assertSee('anee.io')
            ->assertSee('1,000 GB');
        $page->assertDontSee('abcd1234secretvalue');
        $page->assertSee('abcd••••••••alue');
    }

    public function test_the_page_says_when_meet_is_not_installed(): void
    {
        Schema::drop('meet_recordings');
        $this->as()->get(route('meet.index'))->assertOk()->assertSee('Meet is not installed');
        $this->as()->getJson(route('meet.data'))->assertStatus(503);
    }

    public function test_create_edit_and_list_rooms(): void
    {
        $room = $this->newRoom(['brandId' => $this->brand()->id, 'scheduledAt' => '2026-11-28T19:30', 'settings' => ['maxPeople' => 40, 'captions' => 0, 'nope' => 1, 'publicSeries' => 1, 'captionLang' => 'fil-PH']]);
        $this->assertSame(10, strlen($room->code));
        $this->assertSame('talk', $room->mode);
        $this->assertSame($this->brand()->id, $room->brandId);
        $this->assertSame('idle', $room->status);
        $s = $room->settingsArray();
        $this->assertSame(16, $s['maxPeople']);
        $this->assertFalse($s['captions']);
        $this->assertTrue($s['lobby']);
        $this->assertFalse($s['publicSeries'], 'the public page has its own switch');
        $this->assertSame('fil-PH', $s['captionLang']);
        $this->assertArrayNotHasKey('nope', (array) $room->settings);
        $this->assertSame('2026-11-28 19:30', $room->scheduledAt->format('Y-m-d H:i'));

        $this->as()->postJson(route('meet-room.save'), ['id' => $room->id, 'title' => 'Tech Talks', 'mode' => 'meeting', 'settings' => ['lobby' => 0]])->assertOk();
        $room->refresh();
        $this->assertSame('Tech Talks', $room->title);
        $this->assertFalse($room->settingsArray()['lobby']);
        $this->assertSame(16, $room->settingsArray()['maxPeople'], 'keys not sent stay');
        $this->assertNull($room->scheduledAt);

        $this->as()->postJson(route('meet-room.save'), ['title' => '', 'mode' => 'meeting'])->assertStatus(422)->assertJsonPath('message', 'Give the meeting a name.');
        $this->as()->postJson(route('meet-room.save'), ['title' => 'X', 'mode' => 'party'])->assertStatus(422);
        // another admin's room is not theirs to edit
        $this->as('other@example.test')->postJson(route('meet-room.save'), ['id' => $room->id, 'title' => 'Mine', 'mode' => 'meeting'])->assertStatus(404);

        // the list: who is in now, recordings, link
        MeetParticipant::create(['roomId' => $room->id, 'peerId' => 'p-1', 'secretHash' => str_repeat('a', 64), 'name' => 'Ana', 'role' => 'guest', 'status' => 'in', 'lastSeenAt' => now(), 'joinedAt' => now()]);
        MeetParticipant::create(['roomId' => $room->id, 'peerId' => 'p-2', 'secretHash' => str_repeat('a', 64), 'name' => 'Ben', 'role' => 'guest', 'status' => 'in', 'lastSeenAt' => now()->subMinute(), 'joinedAt' => now()]);
        MeetParticipant::create(['roomId' => $room->id, 'peerId' => 'p-3', 'secretHash' => str_repeat('a', 64), 'name' => 'Cy', 'role' => 'guest', 'status' => 'waiting', 'lastSeenAt' => now(), 'joinedAt' => now()]);
        MeetRecording::create(['roomId' => $room->id, 'usersId' => $this->admin()->id, 'title' => 'Episode 1', 'status' => 'ready', 'durationMs' => 61000, 'delete_status' => 'active']);
        $data = $this->as()->getJson(route('meet.data'))->assertOk()->json('data');
        $this->assertCount(1, $data['rooms']);
        $r = $data['rooms'][0];
        $this->assertSame(1, $r['live']);
        $this->assertSame(1, $r['waiting']);
        $this->assertSame(1, $r['recordings']);
        $this->assertSame(route('meet.join', ['c' => $room->code]), $r['joinUrl']);
        $this->assertSame('Episode 1', $data['recordings'][0]['title']);
        $this->assertSame(route('meet-recording.show', ['id' => $data['recordings'][0]['id']]), $data['recordings'][0]['url']);
        $this->assertSame([], $this->as('other@example.test')->getJson(route('meet.data'))->json('data.rooms'));
    }

    public function test_room_actions(): void
    {
        $room = $this->newRoom();
        $oldCode = $room->code;

        $new = $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'newLink'])->assertOk()->json('data');
        $this->assertNotSame($oldCode, $room->fresh()->code);
        $this->assertSame($room->fresh()->joinUrl(), $new['joinUrl']);
        $this->postJson('/api/meet/v1/join', ['code' => $oldCode, 'name' => 'Ana'])->assertStatus(404);
        $this->get(route('meet.join', ['c' => $oldCode]))->assertStatus(404)->assertSee('This meeting link does not work');

        $url = $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'series'])->assertOk()->json('data.seriesUrl');
        $room->refresh();
        $this->assertNotNull($room->seriesToken);
        $this->assertTrue($room->settingsArray()['publicSeries']);
        $this->assertSame(route('meet-public.series', ['s' => $room->seriesToken]), $url);
        $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'series'])->assertOk()->assertJsonPath('data.seriesUrl', null);
        $room->refresh();
        $this->assertNull($room->seriesToken);
        $this->assertFalse($room->settingsArray()['publicSeries']);

        $room->forceFill(['status' => 'live', 'lockedAt' => now()])->save();
        MeetParticipant::create(['roomId' => $room->id, 'peerId' => 'p-1', 'secretHash' => str_repeat('a', 64), 'name' => 'Ana', 'role' => 'guest', 'status' => 'in', 'lastSeenAt' => now(), 'joinedAt' => now()]);
        $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'unlock'])->assertOk();
        $this->assertNull($room->fresh()->lockedAt);
        $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'end'])->assertOk();
        $this->assertSame('ended', $room->fresh()->status);
        $this->assertSame('left', MeetParticipant::where('peerId', 'p-1')->value('status'));

        $this->as('other@example.test')->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'delete'])->assertStatus(404);
        $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'fly'])->assertStatus(422);
        $this->as()->postJson(route('meet-room.action'), ['id' => $room->id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $room->fresh()->delete_status);
        $this->postJson('/api/meet/v1/join', ['code' => $room->code, 'name' => 'Ana'])->assertStatus(404);
        $this->assertSame([], $this->as()->getJson(route('meet.data'))->json('data.rooms'));
    }

    public function test_settings_save_turn_and_transcription(): void
    {
        Http::fake(['rtc.live.cloudflare.com/*' => Http::response(['iceServers' => [
            ['urls' => ['stun:stun.cloudflare.com:3478']],
            ['urls' => ['turn:turn.cloudflare.com:3478?transport=udp'], 'username' => 'u', 'credential' => 'c'],
        ]], 201)]);

        // Cloudflare without its secret is refused (and saved as STUN only)
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'turn', 'mode' => 'cloudflare', 'cfKeyId' => 'key-1'])->assertStatus(422);
        $this->assertSame('none', StudioSetting::get('meet.turn.mode'));

        $this->as()->postJson(route('meet-settings.save'), ['section' => 'turn', 'mode' => 'cloudflare', 'cfKeyId' => 'key-1', 'cfToken' => 'tok-secret'])
            ->assertOk()->assertJsonPath('data.turn', true);
        $this->assertSame('cloudflare', StudioSetting::get('meet.turn.mode'));
        $this->assertSame('tok-secret', StudioSetting::get('meet.turn.cfToken'));
        $this->assertNotSame('tok-secret', StudioSetting::where('settingKey', 'meet.turn.cfToken')->first()->getRawOriginal('settingValue'), 'kept encrypted');

        // blank keeps the secret; clear removes it
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'turn', 'mode' => 'cloudflare', 'cfKeyId' => 'key-1', 'cfToken' => ''])->assertOk();
        $this->assertSame('tok-secret', StudioSetting::get('meet.turn.cfToken'));

        $this->as()->postJson(route('meet-settings.save'), ['section' => 'turn', 'mode' => 'custom', 'urls' => "turn:t.example.com:3478\nhttp://nope"])->assertStatus(422);
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'turn', 'mode' => 'custom', 'urls' => "turn:t.example.com:3478\nturns:t.example.com:5349", 'username' => 'me', 'credential' => 'pw', 'clear_cfToken' => 1])->assertOk();
        $this->assertSame('custom', StudioSetting::get('meet.turn.mode'));
        $this->assertNull(StudioSetting::get('meet.turn.cfToken'));
        $this->assertSame('pw', StudioSetting::get('meet.turn.credential'));

        $this->as()->postJson(route('meet-settings.save'), ['section' => 'transcribe', 'provider' => 'gemini', 'geminiModel' => 'gemini-2.5-flash'])->assertOk();
        $this->assertSame('gemini', StudioSetting::get('meet.transcribe.provider'));
        $this->assertSame('gemini-2.5-flash', StudioSetting::get('meet.transcribe.geminiModel'));
        $this->assertSame('0', StudioSetting::get('meet.ai.autoClips'));
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'transcribe', 'provider' => 'auto', 'autoClips' => 1])->assertOk();
        $this->assertSame('1', StudioSetting::get('meet.ai.autoClips'));
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'transcribe', 'provider' => 'whisper-9'])->assertStatus(422);
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'transcribe', 'provider' => 'gemini', 'geminiModel' => 'bad model!'])->assertStatus(422);
        $this->as()->postJson(route('meet-settings.save'), ['section' => 'nope'])->assertStatus(422);
    }

    public function test_media_link_signs_only_my_own_files(): void
    {
        $mine = $this->media('video');
        $res = $this->as()->getJson(route('meet-media.link', ['id' => $mine->id]))->assertOk()->json('data');
        $this->assertStringContainsString('signature=', $res['url']);
        $this->assertStringContainsString('expires=', $res['url']);
        $this->assertSame('video', $res['kind']);
        $this->assertSame(12000, $res['durationMs']);
        $this->assertSame(1080, $res['width']);

        $this->as('other@example.test')->getJson(route('meet-media.link', ['id' => $mine->id]))->assertStatus(404);
        $this->as()->getJson(route('meet-media.link', ['id' => 999999]))->assertStatus(404);
    }

    // ------------------------------------------------------------------
    // the room page (/meet-join?c=)
    // ------------------------------------------------------------------

    public function test_a_guest_gets_the_room_page_without_a_ticket(): void
    {
        $room = MeetRoom::create([
            'usersId' => $this->admin()->id,
            'code' => MeetRoom::newCode(),
            'title' => 'Friday Tech Talks',
            'mode' => 'talk',
            'brandId' => $this->brand()->id,
            'settings' => ['maxPeople' => 6] + MeetRoom::DEFAULT_SETTINGS,
            'delete_status' => 'active',
        ]);

        $res = $this->get(route('meet.join', ['c' => $room->code]))->assertOk();
        $c = $res->viewData('config');
        $this->assertSame($room->code, $c['code']);
        $this->assertSame('Friday Tech Talks', $c['title']);
        $this->assertSame('talk', $c['mode']);
        $this->assertNull($c['ticket']);
        $this->assertFalse($c['isAdmin']);
        $this->assertFalse($c['isOwner']);
        $this->assertNull($c['me']);
        foreach (['roomId', 'studio', 'rec', 'roomsUrl'] as $adminOnly) {
            $this->assertArrayNotHasKey($adminOnly, $c);
        }
        $this->assertSame(route('meet-api.poll'), $c['api']['poll']);
        $this->assertSame(['join', 'poll', 'signal', 'chat', 'scene', 'host', 'caption', 'profile', 'leave', 'ice'], array_keys($c['api']));
        $this->assertSame($this->brand()->id, $c['brand']['id']);
        $this->assertSame('anee.io', $c['brand']['name']);
        $this->assertSame($this->brand()->themeId, $c['themeId'], 'the company\'s theme');
        $this->assertNotEmpty($c['themes']);
        $this->assertArrayHasKey('colors', $c['themes'][0]);
        $this->assertSame(config('studio.fonts'), $c['fonts']);
        $this->assertSame(6, $c['settings']['maxPeople']);
        $this->assertStringContainsString('tasks-vision@0.10.14/wasm', $c['segmenter']['wasm']);
        $this->assertStringContainsString('selfie_segmenter.tflite', $c['segmenter']['model']);

        $this->get(route('meet.join', ['c' => 'nothing123']))->assertStatus(404)->assertViewIs('meet.missing');
        $this->get(route('meet.join'))->assertStatus(404);
    }

    public function test_admins_get_a_ticket_the_owner_as_host_others_as_cohost(): void
    {
        $room = $this->newRoom();
        $room->update(['themeId' => \App\Models\StudioTheme::active()->orderByDesc('id')->value('id')]);

        $c = $this->as()->get(route('meet.join', ['c' => $room->code]))->assertOk()->viewData('config');
        $this->assertTrue($c['isAdmin']);
        $this->assertTrue($c['isOwner']);
        $this->assertSame(['name' => 'Test Admin', 'headline' => null], $c['me']);
        $this->assertSame($room->id, $c['roomId']);
        $this->assertSame($room->themeId, $c['themeId'], 'the room\'s own look first');
        $this->assertSame(route('studio-upload.start'), $c['studio']['routes']['uploadStart']);
        $this->assertSame(['uploadStart', 'uploadChunk', 'uploadFinish', 'uploadAbort', 'library', 'musicSearch', 'musicImport'], array_keys($c['studio']['routes']));
        $this->assertStringContainsString('mediabunny.min.js', $c['studio']['mediabunnyUrl']);
        $this->assertSame(['begin', 'update', 'attach', 'mediaLink', 'recordingUrl'], array_keys($c['rec']));
        $this->assertSame(route('meet-recording.show'), $c['rec']['recordingUrl']);
        $this->assertSame(route('meet.index'), $c['roomsUrl']);
        $ticket = json_decode(Crypt::decryptString($c['ticket']), true);
        $this->assertSame($room->id, $ticket['r']);
        $this->assertSame($this->admin()->id, $ticket['u']);
        $this->assertGreaterThan(now()->getTimestamp() + 11 * 3600, $ticket['exp']);

        $this->postJson(route('meet-api.join'), ['code' => $room->code, 'name' => 'John', 'ticket' => $c['ticket']])->assertOk()->assertJsonPath('data.role', 'host')->assertJsonPath('data.status', 'in');

        $other = $this->as('other@example.test')->get(route('meet.join', ['c' => $room->code]))->assertOk()->viewData('config');
        $this->assertFalse($other['isOwner']);
        $this->assertTrue($other['isAdmin']);
        $this->postJson(route('meet-api.join'), ['code' => $room->code, 'name' => 'Mara', 'ticket' => $other['ticket']])->assertOk()->assertJsonPath('data.role', 'cohost');

        // a ticket for another room, or an old one, is a guest's
        $elsewhere = $this->newRoom(['title' => 'Other']);
        $this->postJson(route('meet-api.join'), ['code' => $elsewhere->code, 'name' => 'Sneaky', 'ticket' => $c['ticket']])->assertOk()->assertJsonPath('data.role', 'guest');
        $this->travel(13)->hours();
        $this->postJson(route('meet-api.join'), ['code' => $room->code, 'name' => 'Late', 'ticket' => $c['ticket']])->assertOk()->assertJsonPath('data.role', 'guest');
        $this->assertNotSame(MeetRooms::ticket($room, 1), MeetRooms::ticket($room, 1), 'every ticket is encrypted afresh');
    }
}
