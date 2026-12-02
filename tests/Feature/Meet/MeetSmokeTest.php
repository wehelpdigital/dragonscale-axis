<?php

namespace Tests\Feature\Meet;

use App\Models\MeetRoom;

class MeetSmokeTest extends MeetTestCase
{
    public function test_tables_exist_and_a_room_saves(): void
    {
        $room = MeetRoom::create(['usersId' => $this->admin()->id, 'code' => MeetRoom::newCode(), 'title' => 'Friday Tech Talks', 'delete_status' => 'active']);
        $this->assertSame(10, strlen($room->code));
        $this->assertTrue($room->settingsArray()['lobby']);
    }
}
