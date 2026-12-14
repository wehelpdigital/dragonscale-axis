<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Carbon\Carbon;

/**
 * What a campaign did, now done by a people flow with a LinkedIn search (campaigns moved into
 * Flows on 2026-12-15): search, connect request with a saved note, accepted, the welcome after
 * its wait, a reply that stops the follow-up, the limits, the pauses, a refused note, and a
 * step nobody reports.
 */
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
        // "Outreach" for the extension = a people flow is on.
        $this->agent('GET', '/api/linkedin/v1/ping')->assertOk()->assertJsonPath('data.outreachEnabled', false);
        $this->searchFlow();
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
        $flow = $this->searchFlow(['inviteTemplateId' => $note->id, 'excludeKeywords' => 'recruiter, student']);
        $search = \App\Models\LinkedinCampaign::where('flowId', $flow->id)->firstOrFail();

        $task = $this->taskOf('search');
        $this->assertSame(1, $task['payload']['page']);
        $this->report($task['id'], true, ['items' => $this->people(), 'hasMore' => true]);

        $this->assertSame(2, LinkedinProspect::count(), '1st-degree and broken rows are not added');
        $this->assertSame('new', LinkedinProspect::where('publicId', 'maria-santos')->value('status'));
        $this->assertSame('skipped', LinkedinProspect::where('publicId', 'pedro-r')->value('status'));
        $this->assertSame(2, $search->fresh()->nextSearchPage);

        // The pause after a step holds the next one back.
        $this->runFlows();
        $wait = $this->agent('POST', '/api/linkedin/v1/next')->json('data');
        $this->assertNull($wait['task']);
        $this->assertGreaterThanOrEqual(30, $wait['wait']);

        // The flow takes Maria in (just ahead of her connect request) and sends it with the saved note.
        $task = $this->taskOf('invite');
        $this->assertSame('ACoAAAaaaaaaaaa1', $task['payload']['profileId']);
        $this->assertSame('Hi Maria, fellow Owner here. Let\'s connect!', $task['payload']['note']);
        $run = LinkedinFlowRun::where('profileId', 'ACoAAAaaaaaaaaa1')->firstOrFail();
        $this->assertSame($flow->id, $run->flowId);
        $this->assertSame('search', $run->source);
        $this->assertFalse(LinkedinFlowRun::where('profileId', 'ACoAAAbbbbbbbbb2')->exists(), 'the left-out recruiter never goes in');

        $this->report($task['id'], true, ['invitationId' => '7123']);
        $p = LinkedinProspect::where('publicId', 'maria-santos')->first();
        $this->assertSame('invited', $p->status);
        $this->assertSame('7123', $p->invitationId);
        $this->assertSame($run->id, (int) $p->flowRunId);
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_sent')->count());
        $s = LinkedinSetting::first();
        $this->assertTrue($s->nextActionAt->gte(LinkedinSetting::now()->addSeconds((int) $s->minDelaySeconds - 1)), 'a write step waits the admin\'s pause');
        $this->assertNull($this->taskOf('invite'), 'never a second connect request');
    }

    public function test_daily_invite_limit_and_active_hours_are_respected(): void
    {
        $this->settings(['commentsEnabled' => false, 'dailyInviteLimit' => 1]);
        $flow = $this->searchFlow(['searchExhausted' => true]);
        $search = \App\Models\LinkedinCampaign::where('flowId', $flow->id)->firstOrFail();
        for ($i = 1; $i <= 11; $i++) {
            LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $search->id, 'profileId' => 'ACoAAAzzzzzzzz' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'fullName' => 'Zed ' . $i, 'status' => 'new', 'delete_status' => 'active']);
        }
        LinkedinActivity::log($this->admin()->id, 'invite_sent', 'earlier today');

        $this->runFlows();
        $this->assertLessThanOrEqual(5, LinkedinFlowRun::count(), 'a search\'s people go in just ahead of their requests, not all at once');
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
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
        $run = LinkedinFlowRun::where('prospectId', $p->id)->firstOrFail();
        $this->assertSame('a1', $run->currentNodeId, 'invited: waiting for them to accept');

        $task = $this->taskOf('check_connections');
        $this->report($task['id'], true, ['items' => [['profileId' => 'ACoAAAaaaaaaaaa1', 'connectedAt' => LinkedinSetting::now()->getTimestampMs()]]]);
        $this->assertSame('connected', $p->fresh()->status);
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_accepted')->count());

        // Not before the welcome's wait.
        $this->assertNull($this->taskOf('message'));
        $this->assertSame('m1', $run->fresh()->currentNodeId);

        $this->travel(3)->hours();
        $task = $this->taskOf('message');
        $this->assertSame('flow', $task['payload']['kind']);
        $this->assertContains($task['payload']['text'], ['Hi Maria, thanks for connecting!', 'Hello Maria, thanks for connecting!']);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:(urn:li:fsd_profile:ACoAAMeMeMeMeMe1,2-abc)']);
        $this->assertSame('messaged', $p->fresh()->status);
        $this->runFlows();
        $this->assertSame('r1', $run->fresh()->currentNodeId);

        // Two hours later the reply check finds an answer.
        $this->travel(2)->hours();
        $task = $this->taskOf('check_replies');
        $this->assertSame($run->id, $task['payload']['people'][0]['prospectId']);
        $this->report($task['id'], true, ['items' => [['prospectId' => $run->id, 'replied' => true, 'texts' => ['Thanks! Let\'s talk.'],
            'at' => LinkedinSetting::now()->toIso8601String()]]]);
        $this->assertSame('replied', $p->fresh()->status);
        $this->assertSame('Thanks! Let\'s talk.', $p->fresh()->replyText);

        // No follow-up ever goes to someone who replied.
        $this->runFlows();
        $this->assertSame('done', $run->fresh()->status);
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00', 'Asia/Manila'));
        LinkedinSetting::query()->update(['meSyncedAt' => LinkedinSetting::now()]);
        $this->assertNull($this->taskOf('message'));
        $this->assertSame(1, LinkedinFlowAction::where('kind', 'message')->count());
    }

    public function test_no_reply_gets_the_follow_up_after_its_days_once(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $welcome = $this->template('message', 'Hi {first_name}, thanks for connecting!');
        $followup = $this->template('message', 'Just checking in, {first_name}.');
        $campaign = $this->campaign(['messageTemplateId' => $welcome->id, 'followupTemplateId' => $followup->id, 'followupDelayDays' => 5, 'searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria',
            'status' => 'messaged', 'invitedAt' => LinkedinSetting::now()->subDays(4), 'connectedAt' => LinkedinSetting::now()->subDays(3),
            'messagedAt' => LinkedinSetting::now()->subDays(3), 'delete_status' => 'active']);
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
        $run = LinkedinFlowRun::where('prospectId', $p->id)->firstOrFail();
        $this->assertSame('r1', $run->currentNodeId, 'messaged: waiting for a reply, counted from the message');

        $this->assertNull($this->taskOf('message'), 'not before the follow-up\'s days');
        $this->travel(5)->days(); // Monday: inside the active hours
        LinkedinSetting::query()->update(['meSyncedAt' => LinkedinSetting::now()]);
        $this->openPlan();
        $task = $this->taskOf('message');
        $this->assertNotNull($task);
        $this->assertSame('Just checking in, Maria.', $task['payload']['text']);
        $this->report($task['id'], true);
        $this->assertSame('followed_up', $p->fresh()->status);
        $this->assertNotNull($p->fresh()->followedUpAt);
        $this->assertSame(1, LinkedinActivity::where('type', 'followup_sent')->count());
        $this->runFlows();
        $this->assertSame('r2', $run->fresh()->currentNodeId);
        $this->assertNull($this->taskOf('message'), 'one follow-up only');
    }

    public function test_weekly_limit_and_security_check_pause_the_work(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $flow = $this->searchFlow(['searchExhausted' => true]);
        $search = \App\Models\LinkedinCampaign::where('flowId', $flow->id)->firstOrFail();
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $search->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'new', 'delete_status' => 'active']);

        $task = $this->taskOf('invite');
        $this->report($task['id'], false, [], ['code' => 'invite_limit', 'message' => 'You have reached the weekly invitation limit']);
        $this->assertTrue(LinkedinSetting::first()->invitesPausedUntil->gt(LinkedinSetting::now()->addDays(2)));
        $this->assertSame('new', LinkedinProspect::first()->status, 'the person waits, untouched');
        $this->assertNull($this->taskOf('invite'), 'no invites while paused');

        LinkedinSetting::query()->update(['invitesPausedUntil' => null]);
        $task = $this->taskOf('invite');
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
        $flow = $this->searchFlow(['inviteTemplateId' => $note->id, 'searchExhausted' => true]);
        $search = \App\Models\LinkedinCampaign::where('flowId', $flow->id)->firstOrFail();
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $search->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria', 'status' => 'new', 'delete_status' => 'active']);

        $task = $this->taskOf('invite');
        $this->assertSame('Hi Maria!', $task['payload']['note']);
        $this->report($task['id'], false, [], ['code' => 'note_not_allowed', 'message' => 'Free accounts have a monthly limit']);

        $task = $this->taskOf('invite');
        $this->assertSame('', $task['payload']['note']);
        $this->report($task['id'], true);
        $this->assertSame('invited', LinkedinProspect::first()->status);
        $this->assertSame('Sent without a note', LinkedinFlowAction::where('kind', 'connect')->value('note'));
    }

    public function test_a_step_nobody_reports_is_never_sent_twice(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $flow = $this->searchFlow(['searchExhausted' => true]);
        $search = \App\Models\LinkedinCampaign::where('flowId', $flow->id)->firstOrFail();
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $search->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'new', 'delete_status' => 'active']);

        $first = $this->taskOf('invite');
        $this->assertNull($this->nextTask(), 'one step at a time');

        // No report: the request may have gone out, so it is counted as sent and never handed out again.
        $this->travel(LinkedinAgentTask::LEASE_MINUTES + 3)->minutes();
        $this->assertNull($this->taskOf('invite'));
        $this->assertSame('expired', LinkedinAgentTask::find($first['id'])->status);
        $this->assertSame('invited', $p->fresh()->status);
        $this->assertSame('unknown', LinkedinFlowAction::where('kind', 'connect')->value('status'));
    }
}
