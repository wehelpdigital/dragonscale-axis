<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;

/** The rules that keep a write from ever going out twice, and stuck work from looping. */
class LinkedinSafetyRulesTest extends LinkedinTestCase
{
    private function messagedProspect(LinkedinCampaign $campaign, array $over = []): LinkedinProspect
    {
        return LinkedinProspect::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria',
            'status' => 'connected', 'invitedAt' => LinkedinSetting::now()->subDays(3), 'connectedAt' => LinkedinSetting::now()->subDay(), 'delete_status' => 'active'], $over));
    }

    public function test_an_unclear_message_is_recorded_as_sent_and_never_repeated(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $welcome = $this->template('message', 'Hi {first_name}!');
        $campaign = $this->campaign(['messageTemplateId' => $welcome->id, 'messageDelayHours' => 0, 'searchExhausted' => true]);
        $p = $this->messagedProspect($campaign);

        $task = $this->nextTask();
        $this->assertSame('message', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'write_unknown', 'message' => 'LinkedIn answered 502']);

        $p->refresh();
        $this->assertSame('messaged', $p->status);
        $this->assertStringContainsString('most likely went through', $p->statusNote);
        $this->assertSame(1, LinkedinActivity::where('type', 'message_sent')->count());
        $this->skipPause();
        // The next step is checking for their reply, never a second copy of the message.
        $this->assertSame('check_replies', $this->nextTask()['type'] ?? null);
    }

    public function test_a_follow_up_that_cannot_be_checked_is_given_up_after_three_tries(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $followup = $this->template('message', 'Checking in, {first_name}.');
        $campaign = $this->campaign(['followupTemplateId' => $followup->id, 'followupDelayDays' => 2, 'searchExhausted' => true]);
        $p = $this->messagedProspect($campaign, ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subDays(3), 'conversationUrn' => 'urn:li:msg_conversation:x']);
        LinkedinSetting::query()->update(['lastRepliesCheckAt' => LinkedinSetting::now()]);

        for ($i = 1; $i <= 3; $i++) {
            $this->skipPause();
            $task = $this->nextTask();
            $this->assertSame('message', $task['type'], 'try ' . $i);
            $this->assertSame('followup', $task['payload']['step']);
            $this->assertNotEmpty($task['payload']['onlyIfNoReplySince']);
            $this->report($task['id'], false, [], ['code' => 'reply_check_failed', 'message' => 'Could not check the conversation']);
        }
        $p->refresh();
        $this->assertSame('messaged', $p->status, 'still a messaged person, not "failed"');
        $this->assertNotNull($p->followedUpAt);
        $this->assertStringStartsWith('Follow-up not sent', $p->statusNote);
        $this->skipPause();
        $this->assertNull($this->nextTask());
    }

    public function test_a_follow_up_finds_their_reply_and_sends_nothing(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $followup = $this->template('message', 'Checking in.');
        $campaign = $this->campaign(['followupTemplateId' => $followup->id, 'followupDelayDays' => 2, 'searchExhausted' => true]);
        $p = $this->messagedProspect($campaign, ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subDays(3)]);
        LinkedinSetting::query()->update(['lastRepliesCheckAt' => LinkedinSetting::now()]);

        $task = $this->nextTask();
        $this->report($task['id'], true, ['skipped' => 'replied', 'replyText' => 'Yes, let\'s talk', 'replyAt' => LinkedinSetting::now()->subHour()->getTimestampMs()]);
        $this->assertSame('replied', $p->fresh()->status);
        $this->assertSame(0, LinkedinActivity::where('type', 'followup_sent')->count());
        $this->assertSame(1, LinkedinActivity::where('type', 'reply_received')->count());
    }

    public function test_a_withdraw_that_finds_them_connected_marks_the_acceptance(): void
    {
        $this->settings(['commentsEnabled' => false, 'withdrawAfterDays' => 14]);
        $campaign = $this->campaign(['searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'invited',
            'invitedAt' => LinkedinSetting::now()->subDays(20), 'delete_status' => 'active']);
        LinkedinSetting::query()->update(['lastConnectionsCheckAt' => LinkedinSetting::now()]);

        $task = $this->nextTask();
        $this->assertSame('withdraw', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'already_connected', 'message' => 'They accepted.']);
        $this->assertSame('connected', $p->fresh()->status);
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_accepted')->count());
    }

    public function test_withdrawing_is_off_by_default_and_stops_after_three_failures(): void
    {
        $s = $this->settings(['commentsEnabled' => false]);
        $this->assertSame(0, (int) LinkedinSetting::first()->withdrawAfterDays, 'off by default');
        $campaign = $this->campaign(['searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'invited',
            'invitedAt' => LinkedinSetting::now()->subDays(40), 'delete_status' => 'active']);
        LinkedinSetting::query()->update(['lastConnectionsCheckAt' => LinkedinSetting::now()]);
        $this->assertNull($this->nextTask());

        LinkedinSetting::query()->update(['withdrawAfterDays' => 21]);
        for ($i = 0; $i < 3; $i++) {
            $this->skipPause();
            $task = $this->nextTask();
            $this->assertSame('withdraw', $task['type']);
            $this->report($task['id'], false, [], ['code' => 'withdraw_failed', 'message' => 'LinkedIn kept the request pending.']);
        }
        $this->skipPause();
        $this->assertNull($this->nextTask());
        $this->assertSame('invited', $p->fresh()->status);
        $this->assertStringStartsWith('Could not withdraw', $p->fresh()->statusNote);
    }

    public function test_an_unsupported_search_pauses_its_campaign(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $campaign = $this->campaign(['searchUrl' => 'https://www.linkedin.com/search/results/people/?keywords=x']);
        $task = $this->nextTask();
        $this->assertSame('search', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'unsupported_search', 'message' => 'This is not a LinkedIn people search.']);
        $this->assertSame('paused', $campaign->fresh()->status);
    }

    public function test_an_unclear_comment_reply_counts_as_replied(): void
    {
        $this->settings(['outreachEnabled' => false]);
        $post = LinkedinPost::create(['usersId' => $this->admin()->id, 'source' => 'linkedin', 'body' => 'x', 'status' => 'published', 'publishedAt' => LinkedinSetting::now(),
            'activityUrn' => 'urn:li:activity:1', 'autoReply' => true, 'delete_status' => 'active']);
        $c = LinkedinComment::create(['usersId' => $this->admin()->id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(activity:1,2)', 'authorName' => 'Ana',
            'authorProfileId' => 'ACoAAAana0000001', 'body' => 'Nice', 'status' => 'queued', 'replyText' => 'Thanks!', 'dmText' => 'Here you go', 'delete_status' => 'active']);
        LinkedinSetting::query()->update(['lastPostsSyncAt' => LinkedinSetting::now()]);

        $task = $this->nextTask();
        $this->assertSame('reply_comment', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'write_unknown', 'message' => 'LinkedIn answered 500']);
        $c->refresh();
        $this->assertSame('replied', $c->status);
        $this->assertSame('queued', $c->dmStatus, 'the promised message still follows');
        $this->assertStringContainsString('most likely went through', $c->lastError);
    }
}
