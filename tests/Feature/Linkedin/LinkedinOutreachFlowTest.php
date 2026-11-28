<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Carbon\Carbon;

class LinkedinOutreachFlowTest extends LinkedinTestCase
{
    private function people(): array
    {
        return [
            ['profileId' => 'ACoAAAaaaaaaaaa1', 'publicId' => 'maria-santos', 'name' => 'Maria Santos', 'headline' => 'Owner at Santos Grill', 'location' => 'Makati', 'distance' => 'DISTANCE_2'],
            ['profileId' => 'ACoAAAbbbbbbbbb2', 'publicId' => 'pedro-r', 'name' => 'Pedro Reyes', 'headline' => 'Recruiter at Big Staffing', 'distance' => 'DISTANCE_3'],
            ['profileId' => 'ACoAAAccccccccc3', 'publicId' => 'already-friend', 'name' => 'Friend Already', 'headline' => 'CEO', 'distance' => 'DISTANCE_1'],
            ['profileId' => 'not a profile id', 'name' => 'Broken'],
        ];
    }

    public function test_the_extension_needs_a_valid_key(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $this->postJson('/api/linkedin/v1/next', [], ['Authorization' => 'Bearer lia_wrong', 'Accept' => 'application/json'])
            ->assertStatus(401)->assertJsonPath('error.code', 'unauthorized');
        $this->agent('GET', '/api/linkedin/v1/ping')->assertOk()->assertJsonPath('data.outreachEnabled', true);
        $this->assertNotNull(LinkedinSetting::first()->agentLastSeenAt);
    }

    public function test_whoami_comes_first_when_my_profile_is_unknown(): void
    {
        $this->settings(['commentsEnabled' => false, 'meProfileId' => null, 'meSyncedAt' => null]);
        $task = $this->nextTask();
        $this->assertSame('whoami', $task['type']);

        $this->report($task['id'], true, ['profileId' => 'urn:li:fsd_profile:ACoAAMeMeMeMeMe1', 'publicId' => 'rey', 'firstName' => 'Rey', 'lastName' => 'Cruz', 'headline' => 'Founder']);
        $s = LinkedinSetting::first();
        $this->assertSame('ACoAAMeMeMeMeMe1', $s->meProfileId);
        $this->assertSame('Rey Cruz', $s->myName());
    }

    public function test_search_then_invite_with_a_personal_note(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $note = $this->template('invite_note', 'Hi {first_name|there}, fellow {job_title|business owner} here. Let\'s connect!');
        $campaign = $this->campaign(['inviteTemplateId' => $note->id, 'excludeKeywords' => 'recruiter, student']);

        $task = $this->nextTask();
        $this->assertSame('search', $task['type']);
        $this->assertSame(1, $task['payload']['page']);
        $this->report($task['id'], true, ['items' => $this->people(), 'hasMore' => true]);

        $this->assertSame(2, LinkedinProspect::count(), '1st-degree and broken rows are not added');
        $this->assertSame('new', LinkedinProspect::where('publicId', 'maria-santos')->value('status'));
        $this->assertSame('skipped', LinkedinProspect::where('publicId', 'pedro-r')->value('status'));
        $this->assertSame(2, $campaign->fresh()->nextSearchPage);

        // The pause after a step holds the next one back.
        $wait = $this->agent('POST', '/api/linkedin/v1/next')->json('data');
        $this->assertNull($wait['task']);
        $this->assertGreaterThanOrEqual(30, $wait['wait']);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('invite', $task['type']);
        $this->assertSame('ACoAAAaaaaaaaaa1', $task['payload']['profileId']);
        $this->assertSame('Hi Maria, fellow Owner here. Let\'s connect!', $task['payload']['note']);

        $this->report($task['id'], true, ['invitationId' => '7123']);
        $p = LinkedinProspect::where('publicId', 'maria-santos')->first();
        $this->assertSame('invited', $p->status);
        $this->assertSame('7123', $p->invitationId);
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_sent')->count());
        $s = LinkedinSetting::first();
        $this->assertTrue($s->nextActionAt->gte(LinkedinSetting::now()->addSeconds((int) $s->minDelaySeconds - 1)), 'a write step waits the admin\'s pause');
    }

    public function test_daily_invite_limit_and_active_hours_are_respected(): void
    {
        $this->settings(['commentsEnabled' => false, 'dailyInviteLimit' => 1]);
        $campaign = $this->campaign();
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAzzzzzzzz01', 'fullName' => 'Zed One', 'status' => 'new', 'delete_status' => 'active']);
        LinkedinActivity::log($this->admin()->id, 'invite_sent', 'earlier today');
        // Enough people waiting, so no search either.
        for ($i = 2; $i <= 11; $i++) {
            LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAzzzzzzzz' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'status' => 'new', 'delete_status' => 'active']);
        }

        $answer = $this->agent('POST', '/api/linkedin/v1/next')->json('data');
        $this->assertNull($answer['task']);
        $this->assertSame('Nothing to do right now.', $answer['message']);

        // Saturday is outside the default Monday-to-Friday hours.
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Manila'));
        $answer = $this->agent('POST', '/api/linkedin/v1/next')->json('data');
        $this->assertNull($answer['task']);
        $this->assertSame('Outside your active hours.', $answer['message']);
    }

    public function test_accepted_then_welcome_message_then_reply_stops_the_follow_up(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $welcome = $this->template('message', '{Hi|Hello} {first_name}, thanks for connecting!');
        $followup = $this->template('message', 'Just checking in, {first_name}.');
        $campaign = $this->campaign(['messageTemplateId' => $welcome->id, 'followupTemplateId' => $followup->id, 'messageDelayHours' => 2, 'searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria',
            'status' => 'invited', 'invitedAt' => LinkedinSetting::now()->subDay(), 'delete_status' => 'active']);

        $task = $this->nextTask();
        $this->assertSame('check_connections', $task['type']);
        $this->report($task['id'], true, ['items' => [['profileId' => 'ACoAAAaaaaaaaaa1', 'connectedAt' => LinkedinSetting::now()->getTimestampMs()]]]);
        $this->assertSame('connected', $p->fresh()->status);
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_accepted')->count());

        // Not before the campaign's delay.
        $this->skipPause();
        $this->assertNull($this->nextTask());

        $this->travel(3)->hours();
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('message', $task['type']);
        $this->assertSame('welcome', $task['payload']['step']);
        $this->assertContains($task['payload']['text'], ['Hi Maria, thanks for connecting!', 'Hello Maria, thanks for connecting!']);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:(urn:li:fsd_profile:ACoAAMeMeMeMeMe1,2-abc)']);
        $this->assertSame('messaged', $p->fresh()->status);

        // Two hours later the reply check finds an answer.
        $this->travel(2)->hours();
        LinkedinSetting::query()->update(['lastRepliesCheckAt' => null, 'lastConnectionsCheckAt' => LinkedinSetting::now()]);
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('check_replies', $task['type']);
        $this->assertSame($p->id, $task['payload']['people'][0]['prospectId']);
        $this->report($task['id'], true, ['items' => [['prospectId' => $p->id, 'replied' => true, 'text' => 'Thanks! Let\'s talk.']]]);
        $this->assertSame('replied', $p->fresh()->status);
        $this->assertSame('Thanks! Let\'s talk.', $p->fresh()->replyText);

        // No follow-up ever goes to someone who replied.
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00', 'Asia/Manila'));
        // (A week on, the extension would first re-read my profile; that is not what this test is about.)
        LinkedinSetting::query()->update(['lastRepliesCheckAt' => LinkedinSetting::now(), 'lastConnectionsCheckAt' => LinkedinSetting::now(), 'meSyncedAt' => LinkedinSetting::now()]);
        $this->skipPause();
        $this->assertNull($this->nextTask());
    }

    public function test_weekly_limit_and_security_check_pause_the_work(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $campaign = $this->campaign(['searchExhausted' => true]);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'new', 'delete_status' => 'active']);

        $task = $this->nextTask();
        $this->assertSame('invite', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'invite_limit', 'message' => 'You have reached the weekly invitation limit']);
        $this->assertTrue(LinkedinSetting::first()->invitesPausedUntil->gt(LinkedinSetting::now()->addDays(2)));
        $this->assertSame('new', LinkedinProspect::first()->status, 'the person waits, untouched');
        $this->skipPause();
        $this->assertNull($this->nextTask(), 'no invites while paused');

        LinkedinSetting::query()->update(['invitesPausedUntil' => null]);
        $this->skipPause();
        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'challenge', 'message' => 'Security verification']);
        $s = LinkedinSetting::first();
        $this->assertSame('challenge', $s->agentState);
        $this->assertTrue($s->pausedUntil->gt(LinkedinSetting::now()->addHours(11)));
        $this->assertStringStartsWith('Paused until', $this->agent('POST', '/api/linkedin/v1/next')->json('data.message'));
    }

    public function test_a_refused_note_is_resent_without_one(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $note = $this->template('invite_note', 'Hi {first_name}!');
        $campaign = $this->campaign(['inviteTemplateId' => $note->id, 'searchExhausted' => true]);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria', 'status' => 'new', 'delete_status' => 'active']);

        $task = $this->nextTask();
        $this->assertSame('Hi Maria!', $task['payload']['note']);
        $this->report($task['id'], false, [], ['code' => 'note_not_allowed', 'message' => 'Free accounts have a monthly limit']);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('invite', $task['type']);
        $this->assertSame('', $task['payload']['note']);
        $this->report($task['id'], true);
        $this->assertSame('Sent without a note', LinkedinProspect::first()->statusNote);
    }

    public function test_a_step_nobody_reports_expires_and_frees_the_person(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $campaign = $this->campaign(['searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'new', 'delete_status' => 'active']);

        $first = $this->nextTask();
        $this->assertSame('invite', $first['type']);
        $this->assertNull($this->nextTask(), 'one step at a time');

        $this->travel(LinkedinAgentTask::LEASE_MINUTES + 3)->minutes();
        $again = $this->nextTask();
        $this->assertSame('invite', $again['type']);
        $this->assertSame('expired', LinkedinAgentTask::find($first['id'])->status);

        // A late report of the expired step still counts (the extension resends what it did).
        $this->report($first['id'], true);
        $this->assertSame('invited', $p->fresh()->status);
    }
}
