<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;

/** The rules that keep a write from ever going out twice, and stuck work from looping (through flows since 2026-12-15). */
class LinkedinSafetyRulesTest extends LinkedinTestCase
{
    private function messagedProspect(LinkedinCampaign $campaign, array $over = []): LinkedinProspect
    {
        return LinkedinProspect::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria',
            'status' => 'connected', 'invitedAt' => LinkedinSetting::now()->subDays(3), 'connectedAt' => LinkedinSetting::now()->subDay(), 'delete_status' => 'active'], $over));
    }

    /** The campaign and its people moved into Flows, as the migration does; returns the person's run. */
    private function move(LinkedinProspect $p): LinkedinFlowRun
    {
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();

        return LinkedinFlowRun::where('prospectId', $p->id)->firstOrFail();
    }

    public function test_an_unclear_message_is_recorded_as_sent_and_never_repeated(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $welcome = $this->template('message', 'Hi {first_name}!');
        $campaign = $this->campaign(['messageTemplateId' => $welcome->id, 'messageDelayHours' => 0, 'searchExhausted' => true]);
        $p = $this->messagedProspect($campaign);
        $run = $this->move($p);

        $task = $this->taskOf('message');
        $this->report($task['id'], false, [], ['code' => 'write_unknown', 'message' => 'LinkedIn answered 502']);

        $this->assertSame('messaged', $p->fresh()->status);
        $this->assertSame('unknown', LinkedinFlowAction::where('runId', $run->id)->value('status'));
        $this->assertStringContainsString('most likely went through', (string) LinkedinFlowAction::where('runId', $run->id)->value('note'));
        $this->assertSame(1, LinkedinActivity::where('type', 'message_sent')->count());
        // Next: waiting for their reply, never a second copy of the message.
        $this->runFlows();
        $this->assertSame('r1', $run->fresh()->currentNodeId);
        $this->travel(2)->hours();
        $this->assertNull($this->taskOf('message'));
        $this->assertSame(1, LinkedinFlowAction::where('runId', $run->id)->count());
    }

    public function test_a_follow_up_that_cannot_be_checked_is_given_up_after_three_tries(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $followup = $this->template('message', 'Checking in, {first_name}.');
        $campaign = $this->campaign(['messageTemplateId' => $this->template('message', 'Hi!')->id, 'followupTemplateId' => $followup->id, 'followupDelayDays' => 2, 'searchExhausted' => true]);
        $p = $this->messagedProspect($campaign, ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subDays(3), 'conversationUrn' => 'urn:li:msg_conversation:x']);
        $run = $this->move($p);

        for ($i = 1; $i <= 3; $i++) {
            $task = $this->taskOf('message');
            $this->assertNotNull($task, 'try ' . $i);
            $this->assertSame('Checking in, Maria.', $task['payload']['text']);
            $this->assertNotEmpty($task['payload']['onlyIfNoReplySince'], 'sent only if they have not replied since my message');
            $this->report($task['id'], false, [], ['code' => 'reply_check_failed', 'message' => 'Could not check the conversation']);
            $this->travel(20 * $i + 1)->minutes();
        }
        $this->runFlows();
        $this->assertSame('messaged', $p->fresh()->status, 'still a messaged person, not "failed"');
        $this->assertNull($p->fresh()->followedUpAt);
        $this->assertSame('needs_you', $run->fresh()->status, 'given up: it waits for me on the Review page');
        $this->assertNull($this->taskOf('message'));
    }

    public function test_a_follow_up_finds_their_reply_and_sends_nothing(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $followup = $this->template('message', 'Checking in.');
        $campaign = $this->campaign(['messageTemplateId' => $this->template('message', 'Hi!')->id, 'followupTemplateId' => $followup->id, 'followupDelayDays' => 2, 'searchExhausted' => true]);
        $p = $this->messagedProspect($campaign, ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subDays(3)]);
        $run = $this->move($p);

        $task = $this->taskOf('message');
        $this->report($task['id'], true, ['skipped' => 'replied', 'replyText' => 'Yes, let\'s talk', 'replyAt' => LinkedinSetting::now()->subHour()->getTimestampMs()]);
        $this->assertSame('replied', $p->fresh()->status);
        $this->assertSame(0, LinkedinActivity::where('type', 'followup_sent')->count());
        $this->assertSame(1, LinkedinActivity::where('type', 'reply_received')->count());
        $this->assertSame('cancelled', LinkedinFlowAction::where('runId', $run->id)->value('status'));
    }

    public function test_a_withdraw_that_finds_them_connected_marks_the_acceptance(): void
    {
        $this->settings(['commentsEnabled' => false, 'withdrawAfterDays' => 14]);
        $campaign = $this->campaign(['searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'invited',
            'invitedAt' => LinkedinSetting::now()->subDays(20), 'delete_status' => 'active']);
        $this->move($p);

        $task = $this->taskOf('withdraw');
        $this->report($task['id'], false, [], ['code' => 'already_connected', 'message' => 'They accepted.']);
        $this->assertSame('connected', $p->fresh()->status);
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_accepted')->count());
    }

    public function test_withdrawing_is_off_by_default_and_stops_after_three_failures(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $this->assertSame(0, (int) LinkedinSetting::first()->withdrawAfterDays, 'off by default');
        $off = $this->campaign(['searchExhausted' => true, 'name' => 'Never withdraws']);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $off->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'invited',
            'invitedAt' => LinkedinSetting::now()->subDays(40), 'delete_status' => 'active']);
        $run = $this->move($p);
        $this->assertNull($this->taskOf('withdraw'));
        $this->assertSame('a1', $run->fresh()->currentNodeId);

        // A campaign set to take unanswered requests back after 21 days becomes a flow whose wait ends in a withdraw.
        LinkedinSetting::query()->update(['withdrawAfterDays' => 21]);
        $on = $this->campaign(['searchExhausted' => true, 'name' => 'Withdraws']);
        $q = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $on->id, 'profileId' => 'ACoAAAqqqqqqqqq2', 'status' => 'invited',
            'invitedAt' => LinkedinSetting::now()->subDays(40), 'delete_status' => 'active']);
        $this->move($q);
        for ($i = 1; $i <= 3; $i++) {
            $task = $this->taskOf('withdraw');
            $this->assertNotNull($task, 'try ' . $i);
            $this->report($task['id'], false, [], ['code' => 'withdraw_failed', 'message' => 'LinkedIn kept the request pending.']);
            $this->travel(20 * $i + 1)->minutes();
        }
        $this->assertNull($this->taskOf('withdraw'));
        $this->assertSame(['invited', 'invited'], [$p->fresh()->status, $q->fresh()->status]);
        $this->assertSame('failed', LinkedinFlowAction::where('kind', 'withdraw')->value('status'));
        $this->assertSame(1, LinkedinFlowAction::where('kind', 'withdraw')->count(), 'only the flow set to withdraw');
    }

    public function test_an_unsupported_search_stops_that_search(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $flow = $this->searchFlow(['searchUrl' => 'https://www.linkedin.com/search/results/people/?keywords=x']);
        $search = LinkedinCampaign::where('flowId', $flow->id)->firstOrFail();
        $task = $this->taskOf('search');
        $this->report($task['id'], false, [], ['code' => 'unsupported_search', 'message' => 'This is not a LinkedIn people search.']);
        $this->assertSame('paused', $search->fresh()->status);
        $this->assertNull($this->taskOf('search'));
        $this->assertStringContainsString('The LinkedIn search of the flow', (string) LinkedinActivity::where('type', 'error')->value('summary'));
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
