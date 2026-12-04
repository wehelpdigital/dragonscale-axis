<?php

namespace Tests\Feature\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Services\Meet\MeetRooms;

/**
 * 2026-12-04: "add option to rename joiner in meeting if already joined".
 * Anyone changes their own name and title; hosts and co-hosts rename others.
 */
class MeetRenameTest extends MeetTestCase
{
    private function room(): MeetRoom
    {
        return MeetRoom::create(['usersId' => $this->admin()->id, 'code' => MeetRoom::newCode(), 'title' => 'Friday Tech Talks',
            'settings' => array_merge(MeetRoom::DEFAULT_SETTINGS, ['lobby' => false]), 'delete_status' => 'active']);
    }

    private function h(array $peer): array
    {
        return ['X-Meet-Peer' => $peer['peerId'], 'X-Meet-Secret' => $peer['secret']];
    }

    private function host(MeetRoom $room): array
    {
        return $this->postJson('/api/meet/v1/join', ['code' => $room->code, 'name' => '', 'ticket' => MeetRooms::ticket($room, $this->admin()->id)])->assertOk()->json('data');
    }

    private function guest(MeetRoom $room, string $name): array
    {
        return $this->postJson('/api/meet/v1/join', ['code' => $room->code, 'name' => $name])->assertOk()->json('data');
    }

    public function test_a_guest_changes_their_own_name_and_title_and_everyone_sees_it(): void
    {
        $room = $this->room();
        $host = $this->host($room);
        $ana = $this->guest($room, 'ana');

        $this->postJson('/api/meet/v1/profile', ['name' => 'Ana <b>Santos</b>', 'headline' => 'CTO, Acme'], $this->h($ana))
            ->assertOk()->assertJsonPath('data.name', 'Ana Santos')->assertJsonPath('data.headline', 'CTO, Acme');

        $people = collect($this->postJson('/api/meet/v1/poll', [], $this->h($host))->assertOk()->json('data.participants'));
        $this->assertSame(['Ana Santos', 'CTO, Acme'], [$people->firstWhere('peerId', $ana['peerId'])['name'], $people->firstWhere('peerId', $ana['peerId'])['headline']]);
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'ana is now Ana Santos')->exists());

        $this->postJson('/api/meet/v1/profile', ['name' => '   '], $this->h($ana))->assertStatus(422);
        $this->postJson('/api/meet/v1/profile', ['name' => 'Ana S.'], $this->h($ana))->assertOk();
        $this->assertSame('CTO, Acme', MeetParticipant::where('peerId', $ana['peerId'])->value('headline'), 'a title left out stays');
    }

    public function test_the_host_renames_someone_but_a_guest_cannot(): void
    {
        $room = $this->room();
        $host = $this->host($room);
        $ana = $this->guest($room, 'Ana');
        $ben = $this->guest($room, 'Ben');

        $this->postJson('/api/meet/v1/host', ['action' => 'renamePerson', 'peerId' => $ben['peerId'], 'name' => 'Benjie Cruz', 'headline' => 'Founder'], $this->h($host))->assertOk();
        $this->assertSame(['Benjie Cruz', 'Founder'], MeetParticipant::where('peerId', $ben['peerId'])->first(['name', 'headline'])->only(['name', 'headline']) === ['name' => 'Benjie Cruz', 'headline' => 'Founder'] ? ['Benjie Cruz', 'Founder'] : [null, null]);
        $this->assertTrue(MeetMessage::where('roomId', $room->id)->where('body', 'like', '% renamed Ben to Benjie Cruz')->exists());

        // Ben's own page learns its new name from the poll
        $me = collect($this->postJson('/api/meet/v1/poll', [], $this->h($ben))->json('data.participants'))->firstWhere('peerId', $ben['peerId']);
        $this->assertSame('Benjie Cruz', $me['name']);

        $this->postJson('/api/meet/v1/host', ['action' => 'renamePerson', 'peerId' => $ben['peerId'], 'name' => 'Nope'], $this->h($ana))->assertStatus(403);
        $this->postJson('/api/meet/v1/host', ['action' => 'renamePerson', 'peerId' => 'no-such-peer', 'name' => 'X'], $this->h($host))->assertStatus(404);
    }

    public function test_the_room_page_knows_the_profile_call(): void
    {
        $room = $this->room();
        $this->get('/meet-join?c=' . $room->code)->assertOk()->assertSee('mtRenameModal', false);
        $this->assertSame(url('/api/meet/v1/profile'), $this->get('/meet-join?c=' . $room->code)->viewData('config')['api']['profile']);
    }
}
