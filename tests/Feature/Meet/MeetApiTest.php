<?php

namespace Tests\Feature\Meet;

use App\Models\MeetCaption;
use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\MeetSignal;
use App\Models\StudioSetting;
use App\Services\Meet\MeetRooms;
use Illuminate\Support\Facades\Http;

/** The meeting page's live calls (/api/meet/v1): join, lobby, poll, signals, chat, stage, host controls, captions, leave, ICE. */
class MeetApiTest extends MeetTestCase
{
    private function room(array $settings = [], array $over = []): MeetRoom
    {
        return MeetRoom::create(array_merge([
            'usersId' => $this->admin()->id,
            'code' => MeetRoom::newCode(),
            'title' => 'Friday Tech Talks',
            'settings' => array_merge(MeetRoom::DEFAULT_SETTINGS, $settings),
            'delete_status' => 'active',
        ], $over));
    }

    private function join(MeetRoom $room, string $name, array $extra = [])
    {
        return $this->postJson('/api/meet/v1/join', array_merge(['code' => $room->code, 'name' => $name], $extra));
    }

    /** The owner joins with the ticket their room page carries. */
    private function host(MeetRoom $room, ?string $email = null): array
    {
        $user = $email ? $this->admin($email) : $this->admin();
        $res = $this->join($room, '', ['ticket' => MeetRooms::ticket($room, $user->id)])->assertOk();

        return $res->json('data');
    }

    private function guest(MeetRoom $room, string $name = 'Ana'): array
    {
        return $this->join($room, $name)->assertOk()->json('data');
    }

    private function h(array $peer): array
    {
        return ['X-Meet-Peer' => $peer['peerId'], 'X-Meet-Secret' => $peer['secret']];
    }

    private function poll(array $peer, array $body = [])
    {
        return $this->postJson('/api/meet/v1/poll', $body, $this->h($peer));
    }

    private function hostDo(array $peer, string $action, array $body = [])
    {
        return $this->postJson('/api/meet/v1/host', ['action' => $action] + $body, $this->h($peer));
    }

    // ------------------------------------------------------------------

    public function test_a_guest_waits_in_the_lobby_until_the_host_lets_them_in(): void
    {
        $room = $this->room();
        $host = $this->host($room);
        $this->assertSame('host', $host['role']);
        $this->assertSame('in', $host['status']);
        $this->assertSame('Test Admin', MeetParticipant::where('peerId', $host['peerId'])->value('name'));
        $this->assertSame('live', $host['room']['status']);
        $this->assertArrayHasKey('iceServers', $host['ice']);
        $this->assertSame(0, $host['sceneVersion']);
        $this->assertNull($host['scene']);

        $guest = $this->guest($room, '<b>Ana</b> Cruz');
        $this->assertSame('guest', $guest['role']);
        $this->assertSame('waiting', $guest['status']);
        $this->assertSame('Ana Cruz', MeetParticipant::where('peerId', $guest['peerId'])->value('name'));
        $this->assertSame(64, strlen(MeetParticipant::where('peerId', $guest['peerId'])->value('secretHash')));

        $this->poll($guest)->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.room.title', 'Friday Tech Talks')
            ->assertJsonMissingPath('data.participants');
        // a waiting guest cannot talk to the room yet
        $this->postJson('/api/meet/v1/chat', ['body' => 'hi'], $this->h($guest))->assertStatus(403);

        $hp = $this->poll($host)->assertOk()->json('data');
        $this->assertSame('in', $hp['status']);
        $this->assertSame([$guest['peerId']], array_column($hp['waiting'], 'peerId'));
        $this->assertSame([$host['peerId']], array_column($hp['participants'], 'peerId'));

        // guests never see the waiting list
        $this->hostDo($host, 'admit', ['peerId' => $guest['peerId']])->assertOk();
        $gp = $this->poll($guest)->assertOk()->json('data');
        $this->assertSame('in', $gp['status']);
        $this->assertSame([], $gp['waiting']);
        $this->assertEqualsCanonicalizing([$host['peerId'], $guest['peerId']], array_column($gp['participants'], 'peerId'));
        $this->assertContains('Ana Cruz joined', array_column($gp['chat'], 'body'));

        // a guest cannot use the host's controls
        $this->hostDo($guest, 'lock')->assertStatus(403);
        // no headers, a wrong secret: 401
        $this->postJson('/api/meet/v1/poll', [])->assertStatus(401);
        $this->postJson('/api/meet/v1/poll', [], ['X-Meet-Peer' => $guest['peerId'], 'X-Meet-Secret' => 'nope'])->assertStatus(401);
    }

    public function test_deny_and_admit_all(): void
    {
        $room = $this->room();
        $host = $this->host($room);
        $a = $this->guest($room, 'Ana');
        $b = $this->guest($room, 'Ben');
        $c = $this->guest($room, 'Cy');
        $this->hostDo($host, 'deny', ['peerId' => $a['peerId']])->assertOk();
        $this->poll($a)->assertJsonPath('data.status', 'denied');
        // denied a moment ago: coming back with the same browser is refused
        $this->join($room, 'Ana', ['rejoin' => ['peerId' => $a['peerId'], 'secret' => $a['secret']]])->assertStatus(403);

        $this->hostDo($host, 'admitAll')->assertOk()->assertJsonPath('data.admitted', 2);
        $this->poll($b)->assertJsonPath('data.status', 'in');
        $this->poll($c)->assertJsonPath('data.status', 'in');
    }

    public function test_a_locked_room_refuses_new_guests_but_not_the_host(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $inside = $this->guest($room, 'Ana');
        $this->assertSame('in', $inside['status']);

        $this->hostDo($host, 'lock')->assertOk()->assertJsonPath('data.room.locked', true);
        $this->join($room, 'Ben')->assertStatus(423)->assertJsonPath('success', false);
        // someone already in comes back after a reload
        $this->join($room, 'Ana', ['rejoin' => ['peerId' => $inside['peerId'], 'secret' => $inside['secret']]])->assertOk()->assertJsonPath('data.status', 'in');
        // another admin (co-host) still gets in
        $co = $this->host($room, 'co@example.test');
        $this->assertSame('cohost', $co['role']);

        $this->hostDo($host, 'unlock')->assertOk()->assertJsonPath('data.room.locked', false);
        $this->join($room, 'Ben')->assertOk();
    }

    public function test_a_full_room_answers_409(): void
    {
        $room = $this->room(['lobby' => false, 'maxPeople' => 2]);
        $this->host($room);
        $this->guest($room, 'Ana');
        $this->join($room, 'Ben')->assertStatus(409);

        // someone gone quiet for 25 s no longer counts
        $this->travel(30)->seconds();
        $this->join($room, 'Ben')->assertOk();
    }

    public function test_rejoining_keeps_the_same_peer(): void
    {
        $room = $this->room(['lobby' => false]);
        $this->host($room);
        $ana = $this->guest($room, 'Ana');
        $room->forceFill(['settings' => array_merge($room->settingsArray(), ['lobby' => true])])->save();

        $again = $this->join($room, 'Ana C.', ['rejoin' => ['peerId' => $ana['peerId'], 'secret' => $ana['secret']]])->assertOk()->json('data');
        $this->assertSame($ana['peerId'], $again['peerId']);
        $this->assertSame($ana['secret'], $again['secret']);
        $this->assertSame('in', $again['status'], 'already let in: no second trip through the lobby');
        $this->assertSame(2, MeetParticipant::where('roomId', $room->id)->count());
        $this->assertSame('Ana C.', MeetParticipant::where('peerId', $ana['peerId'])->value('name'));
        $this->assertSame(1, MeetMessage::where('roomId', $room->id)->where('body', 'like', 'Ana%joined')->count());

        // a wrong secret is a new person
        $other = $this->join($room, 'Ana', ['rejoin' => ['peerId' => $ana['peerId'], 'secret' => 'guess']])->assertOk()->json('data');
        $this->assertNotSame($ana['peerId'], $other['peerId']);
        $this->assertSame('waiting', $other['status']);
    }

    public function test_unknown_or_deleted_rooms_and_missing_names(): void
    {
        $this->postJson('/api/meet/v1/join', ['code' => 'nothere', 'name' => 'Ana'])->assertStatus(404);
        $room = $this->room();
        $this->join($room, '   ')->assertStatus(422);
        // a bad ticket is just a guest
        $this->join($room, 'Ana', ['ticket' => 'not-a-ticket'])->assertOk()->assertJsonPath('data.role', 'guest');
        $room->update(['delete_status' => 'deleted']);
        $this->join($room, 'Ana')->assertStatus(404);
    }

    public function test_poll_gives_only_my_and_broadcast_signals_after_the_id_and_never_my_own(): void
    {
        $room = $this->room(['lobby' => false]);
        $a = $this->host($room);
        $b = $this->guest($room, 'Ben');
        $c = $this->guest($room, 'Cy');

        $ids = $this->postJson('/api/meet/v1/signal', ['signals' => [
            ['to' => $b['peerId'], 'kind' => 'sdp', 'data' => ['type' => 'offer', 'sdp' => 'v=0...']],
            ['to' => $c['peerId'], 'kind' => 'sdp', 'data' => ['type' => 'offer', 'sdp' => 'for-c']],
            ['to' => null, 'kind' => 'event', 'data' => ['type' => 'hand', 'up' => true]],
        ]], $this->h($a))->assertOk()->json('data.ids');
        $this->assertCount(3, $ids);
        $this->postJson('/api/meet/v1/signal', ['signals' => [['to' => $a['peerId'], 'kind' => 'ice', 'data' => ['candidate' => 'x']]]], $this->h($b))->assertOk();

        $got = $this->poll($b, ['sig' => 0])->json('data.signals');
        $this->assertSame([$ids[0], $ids[2]], array_column($got, 'id'));
        $this->assertSame($a['peerId'], $got[0]['from']);
        $this->assertSame('offer', $got[0]['data']['type']);
        $this->assertSame('event', $got[1]['kind']);

        $this->assertSame([], $this->poll($b, ['sig' => $ids[2]])->json('data.signals'), 'my own signal never comes back');
        $this->assertSame([$ids[1], $ids[2]], array_column($this->poll($c, ['sig' => 0])->json('data.signals'), 'id'));
        $this->assertSame([$ids[2]], array_column($this->poll($c, ['sig' => $ids[1]])->json('data.signals'), 'id'));
        $this->assertCount(1, $this->poll($a)->json('data.signals'));

        // only hosts send the controls' events; sizes are capped
        $this->postJson('/api/meet/v1/signal', ['signals' => [['to' => $a['peerId'], 'kind' => 'event', 'data' => ['type' => 'mute']]]], $this->h($b))->assertStatus(403);
        $this->postJson('/api/meet/v1/signal', ['signals' => [['to' => null, 'kind' => 'bogus', 'data' => 1]]], $this->h($b))->assertStatus(422);
        $this->postJson('/api/meet/v1/signal', ['signals' => [['to' => null, 'kind' => 'sdp', 'data' => str_repeat('x', 70000)]]], $this->h($b))->assertStatus(413);
        $this->postJson('/api/meet/v1/signal', ['signals' => array_fill(0, 51, ['to' => null, 'kind' => 'ice', 'data' => 1])], $this->h($b))->assertStatus(413);
    }

    public function test_a_newcomer_does_not_get_old_broadcast_events(): void
    {
        $room = $this->room(['lobby' => false]);
        $a = $this->host($room);
        $this->postJson('/api/meet/v1/signal', ['signals' => [['to' => null, 'kind' => 'event', 'data' => ['type' => 'hand']]]], $this->h($a))->assertOk();
        $this->travel(10)->seconds();
        $b = $this->guest($room, 'Ben');
        $this->assertSame([], $this->poll($b)->json('data.signals'));
    }

    public function test_chat_is_kept_and_the_first_poll_gets_the_last_50(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');
        for ($i = 1; $i <= 55; $i++) {
            $this->postJson('/api/meet/v1/chat', ['body' => 'message ' . $i, 'uid' => 'u' . $i], $this->h($host))->assertOk();
        }
        $msg = $this->postJson('/api/meet/v1/chat', ['body' => "<script>x</script>Hello\nthere", 'uid' => 'ana-1'], $this->h($ana))->assertOk()->json('data.message');
        $this->assertSame("xHello\nthere", $msg['body']);
        $this->assertSame('Ana', $msg['name']);
        $this->assertSame('chat', $msg['kind']);
        $this->assertIsInt($msg['at']);
        // a retry with the same uid is not a second message
        $this->postJson('/api/meet/v1/chat', ['body' => 'Hello there', 'uid' => 'ana-1'], $this->h($ana))->assertOk()->assertJsonPath('data.message.id', $msg['id']);

        $chat = $this->poll($ana, ['chat' => 0])->json('data.chat');
        $this->assertCount(50, $chat);
        $this->assertSame("xHello\nthere", end($chat)['body']);
        $this->assertSame('message 7', $chat[0]['body']);
        $newer = $this->poll($ana, ['chat' => $chat[48]['id']])->json('data.chat');
        $this->assertSame([$msg['id']], array_column($newer, 'id'));

        $this->postJson('/api/meet/v1/chat', ['body' => str_repeat('a', 2001)], $this->h($ana))->assertStatus(413);
        $this->postJson('/api/meet/v1/chat', ['body' => '  '], $this->h($ana))->assertStatus(422);

        // the host turns the guests' chat off
        $this->hostDo($host, 'settings', ['settings' => ['guestsChat' => false]])->assertOk()->assertJsonPath('data.room.settings.guestsChat', false);
        $this->postJson('/api/meet/v1/chat', ['body' => 'hi'], $this->h($ana))->assertStatus(403);
        $this->postJson('/api/meet/v1/chat', ['body' => 'still me'], $this->h($host))->assertOk();
    }

    public function test_the_stage_is_for_hosts_and_polls_get_it_only_when_newer(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');

        $this->postJson('/api/meet/v1/scene', ['scene' => ['layout' => 'grid']], $this->h($ana))->assertStatus(403);
        $this->postJson('/api/meet/v1/scene', ['scene' => ['layout' => 'grid', 'items' => new \stdClass()]], $this->h($host))->assertOk()->assertJsonPath('data.sceneVersion', 1);
        $this->postJson('/api/meet/v1/scene', ['scene' => ['layout' => 'speaker', 'items' => new \stdClass()]], $this->h($host))->assertOk()->assertJsonPath('data.sceneVersion', 2);

        $res = $this->poll($ana, ['sv' => 0]);
        $res->assertJsonPath('data.scene.layout', 'speaker')->assertJsonPath('data.sceneVersion', 2);
        $this->assertStringContainsString('"items":{}', $res->getContent(), 'an empty object stays an object');
        $this->poll($ana, ['sv' => 2])->assertJsonPath('data.scene', null)->assertJsonPath('data.sceneVersion', 2);

        $this->postJson('/api/meet/v1/scene', ['scene' => ['big' => str_repeat('x', 70000)]], $this->h($host))->assertStatus(413);
        $this->postJson('/api/meet/v1/scene', ['scene' => 'text'], $this->h($host))->assertStatus(422);

        // a co-host may change it too
        $co = $this->host($room, 'co@example.test');
        $this->postJson('/api/meet/v1/scene', ['scene' => ['layout' => 'solo']], $this->h($co))->assertOk()->assertJsonPath('data.sceneVersion', 3);
        $this->assertSame(['layout' => 'solo'], $this->join($room, 'Ben')->json('data.scene'));
    }

    public function test_host_mute_and_remove_send_events_and_remove_shuts_the_door(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');
        $ben = $this->guest($room, 'Ben');

        $this->hostDo($host, 'mute', ['peerId' => $ana['peerId']])->assertOk();
        $sig = $this->poll($ana)->json('data.signals');
        $this->assertSame([['type' => 'mute']], array_column($sig, 'data'));
        $this->assertSame($host['peerId'], $sig[0]['from']);
        $this->assertSame('event', $sig[0]['kind']);

        $this->hostDo($host, 'muteAll')->assertOk()->assertJsonPath('data.muted', 2);
        $this->assertSame(3, MeetSignal::where('kind', 'event')->where('payload', '{"type":"mute"}')->count(), 'Ana once, then Ana and Ben');
        $this->assertFalse(MeetSignal::where('toPeer', $host['peerId'])->exists(), 'never the one pressing it');

        $this->hostDo($host, 'remove', ['peerId' => $ben['peerId']])->assertOk();
        $this->assertSame('removed', MeetParticipant::where('peerId', $ben['peerId'])->value('status'));
        $this->assertTrue(MeetSignal::where('toPeer', $ben['peerId'])->where('payload', '{"type":"removed"}')->exists());
        $this->poll($ben)->assertOk()->assertJsonPath('data.status', 'removed');
        $this->join($room, 'Ben', ['rejoin' => ['peerId' => $ben['peerId'], 'secret' => $ben['secret']]])->assertStatus(403);
        $this->assertNotContains($ben['peerId'], array_column($this->poll($ana)->json('data.participants'), 'peerId'));

        // the owner cannot be removed; co-hosts are the owner's choice
        $co = $this->host($room, 'co@example.test');
        $this->hostDo($co, 'remove', ['peerId' => $host['peerId']])->assertStatus(403);
        $this->hostDo($co, 'cohost', ['peerId' => $ana['peerId']])->assertStatus(403);
        $this->hostDo($host, 'cohost', ['peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertJsonPath('data.role', 'cohost');
        $this->hostDo($host, 'uncohost', ['peerId' => $ana['peerId']])->assertOk();
        $this->poll($ana)->assertJsonPath('data.role', 'guest');

        $this->hostDo($host, 'rename', ['name' => 'Tech Talks #2'])->assertOk()->assertJsonPath('data.room.title', 'Tech Talks #2');
        $this->hostDo($host, 'settings', ['settings' => ['maxPeople' => 99, 'lobby' => 'false', 'nope' => 1, 'publicSeries' => true]])->assertOk()
            ->assertJsonPath('data.room.settings.maxPeople', 16)
            ->assertJsonPath('data.room.settings.lobby', false)
            ->assertJsonPath('data.room.settings.publicSeries', false)
            ->assertJsonMissingPath('data.room.settings.nope');
        $this->hostDo($host, 'fly')->assertStatus(422);
        $this->postJson('/api/meet/v1/host', ['action' => ['mute'], 'peerId' => ['x']], $this->h($host))->assertStatus(422);
        $this->postJson('/api/meet/v1/host', ['action' => 'mute', 'peerId' => ['x']], $this->h($host))->assertStatus(404);
        $this->postJson('/api/meet/v1/join', ['code' => ['x'], 'name' => ['y']])->assertStatus(404);
    }

    public function test_end_sends_everyone_out_and_next_week_starts_again(): void
    {
        $room = $this->room();
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');
        $this->hostDo($host, 'admit', ['peerId' => $ana['peerId']])->assertOk();
        $ben = $this->guest($room, 'Ben'); // waiting

        $this->hostDo($host, 'end')->assertOk()->assertJsonPath('data.room.status', 'ended');
        $this->assertSame('ended', $room->fresh()->status);
        $this->poll($ana)->assertJsonPath('data.status', 'ended');
        $this->poll($ben)->assertJsonPath('data.status', 'ended');
        $this->poll($host)->assertJsonPath('data.status', 'ended');

        // a week later: guests wait in the lobby, the host comes and the room is live again
        $this->travel(7)->days();
        $cy = $this->guest($room, 'Cy');
        $this->assertSame('waiting', $cy['status']);
        $again = $this->join($room, '', ['ticket' => MeetRooms::ticket($room, $this->admin()->id), 'rejoin' => ['peerId' => $host['peerId'], 'secret' => $host['secret']]])->assertOk()->json('data');
        $this->assertSame($host['peerId'], $again['peerId']);
        $this->assertSame('live', $again['room']['status']);
        $this->assertSame(MeetRooms::nowMs(), $again['epochMs']);
        // the first poll's chat is this session's only
        $this->assertNotContains('The meeting ended', array_column($this->poll($again)->json('data.chat'), 'body'));
    }

    public function test_leave_by_beacon_with_a_raw_body(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');
        $this->call('POST', '/api/meet/v1/leave', [], [], [], ['CONTENT_TYPE' => 'text/plain;charset=UTF-8'], json_encode(['peer' => $ana['peerId'], 'secret' => $ana['secret']]))
            ->assertOk()->assertJsonPath('data.status', 'left');
        $this->assertSame('left', MeetParticipant::where('peerId', $ana['peerId'])->value('status'));
        $this->assertContains('Ana left', array_column($this->poll($host)->json('data.chat'), 'body'));
        $this->poll($ana)->assertJsonPath('data.status', 'left');

        // with the headers too; a wrong secret changes nothing
        $this->postJson('/api/meet/v1/leave', [], $this->h($host))->assertOk();
        $this->call('POST', '/api/meet/v1/leave', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode(['peer' => $ana['peerId'], 'secret' => 'x']))->assertStatus(401);
    }

    public function test_captions_are_saved(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $now = MeetRooms::nowMs();
        $this->postJson('/api/meet/v1/caption', ['segments' => [
            ['text' => 'Welcome to <i>Friday</i> Tech Talks', 'startMs' => $now - 3000, 'endMs' => $now - 1000, 'lang' => 'en-US'],
            ['text' => '', 'startMs' => $now, 'endMs' => $now],
            ['text' => 'Kumusta', 'startMs' => $now, 'endMs' => $now + 900, 'lang' => 'bad lang!'],
        ]], $this->h($host))->assertOk()->assertJsonPath('data.saved', 2);
        $rows = MeetCaption::where('roomId', $room->id)->orderBy('startMs')->get();
        $this->assertSame(['Welcome to Friday Tech Talks', 'Kumusta'], $rows->pluck('text')->all());
        $this->assertSame($now - 3000, $rows[0]->startMs);
        $this->assertSame('en-US', $rows[0]->lang);
        $this->assertNull($rows[1]->lang);
        $this->assertSame('Test Admin', $rows[0]->name);
        $this->postJson('/api/meet/v1/caption', ['segments' => array_fill(0, 21, ['text' => 'a', 'startMs' => $now, 'endMs' => $now])], $this->h($host))->assertStatus(413);
    }

    public function test_the_stage_clock_starts_again_when_nobody_was_seen_for_a_minute(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $epoch = MeetRooms::nowMs();
        $this->assertSame($epoch, $host['epochMs']);
        $this->assertSame($epoch, (int) $room->fresh()->epochMs);

        $this->travel(30)->seconds();
        $ana = $this->guest($room, 'Ana');
        $this->assertSame($epoch, $ana['epochMs'], 'the host was seen 30 s ago: same clock');
        $this->poll($ana)->assertJsonPath('data.epochMs', $epoch);

        $this->travel(2)->minutes();
        $ben = $this->guest($room, 'Ben');
        $this->assertSame(MeetRooms::nowMs(), $ben['epochMs']);
        $this->assertGreaterThan($epoch, $ben['epochMs']);
        $this->assertSame('live', $room->fresh()->status);
    }

    public function test_meta_is_kept_and_capped(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');
        $this->poll($ana, ['meta' => ['cam' => true, 'mic' => false]])->assertOk();
        $people = collect($this->poll($host)->json('data.participants'))->keyBy('peerId');
        $this->assertSame(['cam' => true, 'mic' => false], $people[$ana['peerId']]['meta']);
        $this->assertSame('Ana', $people[$ana['peerId']]['name']);
        $this->assertIsInt($people[$ana['peerId']]['joinedAt']);
        $this->poll($ana, ['meta' => ['x' => str_repeat('y', 9000)]])->assertStatus(413);
    }

    public function test_recording_flag_in_poll(): void
    {
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $this->poll($host)->assertJsonPath('data.recording', false);
        \App\Models\MeetRecording::create(['roomId' => $room->id, 'usersId' => $this->admin()->id, 'title' => 'Ep 1', 'status' => 'recording', 'delete_status' => 'active']);
        $this->poll($host)->assertJsonPath('data.recording', true);
    }

    // ------------------------------------------------------------------
    // ICE
    // ------------------------------------------------------------------

    private function cloudflare(): void
    {
        StudioSetting::put('meet.turn.mode', 'cloudflare');
        StudioSetting::put('meet.turn.cfKeyId', 'key123');
        StudioSetting::put('meet.turn.cfToken', 'cf-secret-token', true);
    }

    public function test_ice_from_cloudflare_is_cached_and_trimmed(): void
    {
        $this->cloudflare();
        Http::fake(['rtc.live.cloudflare.com/*' => Http::response(['iceServers' => [
            ['urls' => ['stun:stun.cloudflare.com:3478', 'stun:stun.cloudflare.com:53']],
            ['urls' => ['turn:turn.cloudflare.com:3478?transport=udp', 'turn:turn.cloudflare.com:53?transport=udp', 'turns:turn.cloudflare.com:443?transport=tcp'],
                'username' => 'u-1', 'credential' => 'c-1'],
        ]], 201)]);

        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $ice = $host['ice'];
        $this->assertSame(['stun:stun.cloudflare.com:3478', 'stun:stun.l.google.com:19302'], $ice['iceServers'][0]['urls']);
        $this->assertSame(['turn:turn.cloudflare.com:3478?transport=udp', 'turns:turn.cloudflare.com:443?transport=tcp'], $ice['iceServers'][1]['urls']);
        $this->assertSame('u-1', $ice['iceServers'][1]['username']);
        $this->assertSame('c-1', $ice['iceServers'][1]['credential']);
        $this->assertCount(2, $ice['iceServers']);
        $this->assertSame(86400, $ice['ttl']);

        $this->getJson('/api/meet/v1/ice', $this->h($host))->assertOk()->assertJsonPath('data.iceServers.1.username', 'u-1');
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->url() === 'https://rtc.live.cloudflare.com/v1/turn/keys/key123/credentials/generate-ice-servers'
            && $req->method() === 'POST'
            && $req->hasHeader('Authorization', 'Bearer cf-secret-token')
            && $req['ttl'] === 86400);

        // nobody in a meeting gets STUN only, never the TURN credentials
        $anon = $this->getJson('/api/meet/v1/ice')->assertOk()->json('data');
        $this->assertCount(1, $anon['iceServers']);
    }

    public function test_ice_falls_back_to_stun_when_cloudflare_fails(): void
    {
        $this->cloudflare();
        Http::fake(['rtc.live.cloudflare.com/*' => Http::response(['error' => 'bad token'], 401)]);
        $room = $this->room(['lobby' => false]);
        $host = $this->host($room);
        $this->assertCount(1, $host['ice']['iceServers']);
        $this->assertSame('stun:stun.cloudflare.com:3478', $host['ice']['iceServers'][0]['urls'][0]);
        // the failure is remembered for a minute: the next join does not wait on Cloudflare again
        $this->guest($room, 'Ana');
        Http::assertSentCount(1);
    }

    public function test_ice_with_a_custom_turn_server(): void
    {
        StudioSetting::put('meet.turn.mode', 'custom');
        StudioSetting::put('meet.turn.urls', "turn:turn.example.com:3478\nturns:turn.example.com:5349");
        StudioSetting::put('meet.turn.username', 'me');
        StudioSetting::put('meet.turn.credential', 'pw', true);
        $room = $this->room(['lobby' => false]);
        $ice = $this->host($room)['ice']['iceServers'];
        $this->assertSame(['urls' => ['turn:turn.example.com:3478', 'turns:turn.example.com:5349'], 'username' => 'me', 'credential' => 'pw'], $ice[1]);
    }
}
