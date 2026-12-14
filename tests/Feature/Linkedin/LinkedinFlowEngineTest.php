<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinComment;
use App\Models\LinkedinContact;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\Flows\LinkedinFlowEngine;
use App\Services\Linkedin\Flows\LinkedinFlowGraph;
use App\Services\Linkedin\Flows\LinkedinFlows;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * The LinkedIn flows' engine with the extension and the AI faked: who goes in (once, ever),
 * connect / accepted / not accepted, a message waiting for the admin's OK, their reply read
 * by an AI decision and answered by an AI reply, the Messages switch, a lost write never sent
 * again, the extension 1.8.0 steps (view, follow, like) and their daily caps, comments.
 */
class LinkedinFlowEngineTest extends LinkedinTestCase
{
    private int $n = 0;

    private function on(array $steps, array $over = []): LinkedinFlow
    {
        $flow = LinkedinFlow::create(array_merge([
            'usersId' => $this->admin()->id,
            'name' => 'Flow ' . (++$this->n),
            'status' => 'on',
            'graph' => LinkedinFlowGraph::from(['version' => 1, 'steps' => $steps])->toJson(),
            'replyRule' => 'continue',
            'delete_status' => 'active',
        ], $over));
        // Today's plan knows the flows want connect requests (its basis changes with them).
        $this->openPlan();

        return $flow;
    }

    private function prospect(LinkedinCampaign $c, array $over = []): LinkedinProspect
    {
        $n = ++$this->n;

        return LinkedinProspect::create(array_merge([
            'usersId' => $this->admin()->id, 'campaignId' => $c->id, 'profileId' => 'ACoAAAflowpers' . str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'publicId' => 'maria-santos-' . $n, 'firstName' => 'Maria', 'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill',
            'status' => 'new', 'delete_status' => 'active',
        ], $over));
    }

    private function contact(array $over = []): LinkedinContact
    {
        $n = ++$this->n;

        return LinkedinContact::create(array_merge([
            'usersId' => $this->admin()->id, 'profileId' => 'ACoAAAcontact' . str_pad((string) $n, 3, '0', STR_PAD_LEFT), 'publicId' => 'ana-cruz-' . $n,
            'firstName' => 'Ana', 'lastName' => 'Cruz', 'headline' => 'Founder at Cruz Bakery', 'connectedAt' => LinkedinSetting::now()->subMonth(),
            'delete_status' => 'active',
        ], $over));
    }

    private function tick(): array
    {
        return (new LinkedinFlowEngine(LinkedinSetting::forAdmin($this->admin()->id)))->tick();
    }

    /** The next step of this type the extension gets; other steps on the way are answered "nothing found". */
    private function flowTask(string $type, int $tries = 8): ?array
    {
        for ($i = 0; $i < $tries; $i++) {
            $this->skipPause();
            $task = $this->nextTask();
            if (! $task) {
                return null;
            }
            if ($task['type'] === $type) {
                return $task;
            }
            $this->answer($task);
        }

        return null;
    }

    /** A step the test does not look at: answered "nothing found" (who I am, for whoami). */
    private function answer(array $task): void
    {
        $this->report($task['id'], true, $task['type'] === 'whoami'
            ? ['profileId' => 'ACoAAMeMeMeMeMe1', 'publicId' => 'test-admin', 'firstName' => 'Rey', 'lastName' => 'Admin']
            : ['items' => []]);
    }

    /** The extension asks for its next step (it says its version); whatever it gets is answered. */
    private function poke(): void
    {
        $this->skipPause();
        if ($task = $this->nextTask()) {
            $this->answer($task);
        }
    }

    private function claude(string ...$texts): array
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }

        return ['api.anthropic.com/*' => $sequence];
    }

    private function conversationFlow(): array
    {
        return [
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => true, 'stage' => 'new', 'perDay' => 5]],
            ['id' => 'c1', 'kind' => 'connect', 'data' => ['note' => 'none']],
            ['id' => 'c2', 'kind' => 'wait_accept', 'data' => ['days' => 7, 'withdraw' => true], 'branches' => [
                ['key' => 'accepted', 'steps' => [
                    ['id' => 'c3', 'kind' => 'message', 'data' => ['mode' => 'ai', 'instruction' => 'Thank them for connecting.', 'approval' => 'approve']],
                    ['id' => 'c4', 'kind' => 'wait_reply', 'data' => ['amount' => 3, 'unit' => 'days'], 'branches' => [
                        ['key' => 'replied', 'steps' => [
                            ['id' => 'c5', 'kind' => 'decision', 'data' => ['branches' => [
                                ['key' => 'interested', 'label' => 'Interested', 'description' => 'They want to talk or ask the price.'],
                                ['key' => 'not_now', 'label' => 'Not now', 'description' => 'Busy or not interested.'],
                            ]], 'branches' => [
                                ['key' => 'interested', 'steps' => [
                                    ['id' => 'c6', 'kind' => 'ai_reply', 'data' => ['instruction' => 'Answer them.', 'approval' => 'auto', 'delayMin' => 5, 'delayMax' => 5]],
                                ]],
                                ['key' => 'not_now', 'steps' => [['id' => 'c7', 'kind' => 'end', 'data' => ['outcome' => 'Not now']]]],
                                ['key' => 'other', 'steps' => []],
                            ]],
                        ]],
                        ['key' => 'no_reply', 'steps' => [['id' => 'c8', 'kind' => 'end', 'data' => []]]],
                    ]],
                ]],
                ['key' => 'not_accepted', 'steps' => [['id' => 'c9', 'kind' => 'end', 'data' => ['outcome' => 'Did not accept']]]],
            ]],
        ];
    }

    // ------------------------------------------------------------------

    public function test_flows_are_off_by_default_and_change_nothing_until_one_is_on(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $this->prospect($this->campaign());
        LinkedinFlow::create(['usersId' => $this->admin()->id, 'name' => 'Off', 'status' => 'off', 'graph' => json_encode(['version' => 1, 'steps' => $this->conversationFlow()]), 'delete_status' => 'active']);

        $this->assertSame(['entered' => 0, 'moved' => 0], $this->tick());
        $this->assertSame(0, LinkedinFlowRun::count());
        $this->assertNull($this->nextTask(), 'with everything off and no flow on, the extension waits');
        $this->assertFalse(LinkedinFlows::anyOn($this->admin()->id));
    }

    public function test_a_person_goes_into_one_flow_only_and_never_twice(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $c = $this->campaign();
        $people = [$this->prospect($c), $this->prospect($c), $this->prospect($c)];
        $steps = $this->conversationFlow();
        $steps[0]['data']['perDay'] = 2;
        $a = $this->on($steps);

        $this->assertSame(2, $this->tick()['entered']);
        $this->assertSame(0, $this->tick()['entered'], 'at most "New people a day"');
        $this->assertSame(2, LinkedinFlowRun::where('flowId', $a->id)->count());
        $this->assertNotNull($people[0]->fresh()->flowRunId);

        $b = $this->on($steps);
        $this->tick();
        $inB = LinkedinFlowRun::where('flowId', $b->id)->get();
        $this->assertCount(1, $inB);
        $this->assertSame($people[2]->profileId, $inB[0]->profileId);

        // Stopped in flow A: free, but never in a flow again.
        $runA = LinkedinFlowRun::where('flowId', $a->id)->first();
        (new LinkedinFlowEngine(LinkedinSetting::forAdmin($this->admin()->id)))->finish($runA, 'stopped', 'Stopped by you.');
        $this->travel(1)->days();
        $this->openPlan();
        $this->tick();
        $this->assertSame(1, LinkedinFlowRun::where('profileId', $runA->profileId)->count());
        foreach (LinkedinFlowRun::all()->groupBy('profileId') as $runs) {
            $this->assertCount(1, $runs);
        }
    }

    public function test_a_search_flow_leaves_people_live_in_another_flow_to_that_flow(): void
    {
        $this->settings(['commentsEnabled' => false]);
        // Someone in a flow from the connections already (it waits two days before its connect request)...
        $busy = $this->contact(['connectedAt' => null]);
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['contacts' => true, 'perDay' => 1]],
            ['id' => 'w1', 'kind' => 'wait', 'data' => ['min' => 2, 'max' => 2, 'unit' => 'days']],
            ['id' => 'c1', 'kind' => 'connect', 'data' => ['note' => 'none']],
        ]);
        $this->tick();
        $this->assertSame(1, LinkedinFlowRun::where('profileId', $busy->profileId)->count());

        // ...is found again by a campaign's search, now a search flow (on).
        $c = $this->campaign(['searchExhausted' => true]);
        $inFlow = $this->prospect($c, ['profileId' => $busy->profileId]);
        $other = $this->prospect($c);
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->assertTrue(LinkedinFlow::findOrFail($c->fresh()->flowId)->isOn());
        $this->openPlan();
        $this->tick();

        $invited = [];
        for ($i = 0; $i < 8 && ($task = $this->flowTask('invite', 6)); $i++) {
            $invited[] = $task['payload']['profileId'];
            $this->report($task['id'], true, ['invitationId' => 'x' . $i]);
        }
        $this->assertContains($other->profileId, $invited, 'the search flow still invites its other people');
        $this->assertNotContains($inFlow->profileId, $invited, 'the other flow waits two days; the search flow does not step in');
        $this->assertSame('skipped', $inFlow->fresh()->status);
        $this->assertSame(1, LinkedinFlowRun::where('profileId', $inFlow->profileId)->count(), 'one flow at a time');
    }

    public function test_connect_accepted_ai_message_after_my_ok_their_reply_ai_decision_and_ai_reply(): void
    {
        $this->agentVersion = '1.8.0';
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        Http::fake($this->claude(
            'Hi Maria, thanks for connecting! Your grill looks busy.',
            '{"choice": "interested", "reason": "They ask how much it costs."}',
            'Glad you asked, Maria. It depends on the size of the site; a short call is easiest. What time works?'
        ));
        $p = $this->prospect($this->campaign());
        $flow = $this->on($this->conversationFlow());

        $this->tick();
        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame('c1', $run->currentNodeId);

        // The connect request: once, through the extension.
        $task = $this->flowTask('invite');
        $this->assertNotNull($task);
        $this->assertSame($p->profileId, $task['payload']['profileId']);
        $this->assertArrayHasKey('flowActionId', $task['payload']);
        $this->report($task['id'], true, ['invitationId' => '7123']);
        $this->assertSame('invited', $p->fresh()->status);
        $this->tick();
        $this->assertSame('c2', $run->fresh()->currentNodeId);
        $this->assertNull($this->flowTask('invite'), 'never a second connect request');

        // They accept: seen in the connections list.
        $this->travel(2)->hours();
        $task = $this->flowTask('check_connections');
        $this->assertNotNull($task);
        $this->report($task['id'], true, ['items' => [['profileId' => $p->profileId, 'publicId' => $p->publicId]]]);
        $this->assertNotNull($run->fresh()->connectedAt);
        $this->tick();
        $run->refresh();
        $this->assertSame('approval', $run->status);
        $this->assertSame('c3', $run->currentNodeId);
        $msg = LinkedinFlowAction::where('runId', $run->id)->where('kind', 'message')->firstOrFail();
        $this->assertSame('approval', $msg->status);

        // The review list shows it; I edit it and say OK.
        $review = $this->actingAs($this->admin())->getJson(route('linkedin-flows.review-data'))->assertOk();
        $this->assertSame($msg->id, $review->json('data.approvals.0.id'));
        $this->assertSame('Hi Maria, thanks for connecting! Your grill looks busy.', $review->json('data.approvals.0.text'));
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.action'), ['id' => $msg->id, 'do' => 'approve', 'text' => 'Hi Maria, thanks for connecting!'])->assertOk();

        $task = $this->flowTask('message');
        $this->assertNotNull($task);
        $this->assertSame('flow', $task['payload']['kind']);
        $this->assertSame('Hi Maria, thanks for connecting!', $task['payload']['text']);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:(urn:li:fsd_profile:ACoAAMeMeMeMeMe1,2-abc)']);
        $this->assertSame('messaged', $p->fresh()->status);
        $this->tick();
        $this->assertSame('c4', $run->fresh()->currentNodeId);

        // Their reply (two messages), read by the flows' own check.
        $this->travel(40)->minutes();
        $task = $this->flowTask('check_replies');
        $this->assertNotNull($task);
        $this->assertTrue($task['payload']['flowReplies']);
        $this->assertTrue($task['payload']['all']);
        $this->assertSame($run->id, $task['payload']['people'][0]['prospectId']);
        $this->report($task['id'], true, ['items' => [['prospectId' => $run->id, 'replied' => true, 'texts' => ['Hi!', 'How much is a website?'],
            'at' => LinkedinSetting::now()->toIso8601String(), 'conversationUrn' => 'urn:li:msg_conversation:(urn:li:fsd_profile:ACoAAMeMeMeMeMe1,2-abc)']]]);
        $this->assertSame("Hi!\nHow much is a website?", $run->fresh()->replyText);
        $this->assertSame('replied', $p->fresh()->status);

        // The AI picks a path (and says why), then writes the answer, sent on its own a few minutes later.
        $this->tick();
        $run->refresh();
        $this->assertSame('c6', $run->currentNodeId);
        $choice = LinkedinFlowEvent::where('runId', $run->id)->where('type', 'branch')->where('nodeId', 'c5')->firstOrFail();
        $this->assertSame('interested', $choice->branch);
        $this->assertStringContainsString('They ask how much it costs.', $choice->summary);
        $reply = LinkedinFlowAction::where('runId', $run->id)->where('kind', 'ai_reply')->firstOrFail();
        $this->assertSame('ready', $reply->status);
        $this->assertNull($this->flowTask('message'), 'not before its human-like delay');

        $this->travel(6)->minutes();
        $task = $this->flowTask('message');
        $this->assertNotNull($task);
        $this->assertStringStartsWith('Glad you asked, Maria.', $task['payload']['text']);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:(urn:li:fsd_profile:ACoAAMeMeMeMeMe1,2-abc)']);
        $this->tick();
        $run->refresh();
        $this->assertSame('done', $run->status);
        $this->assertNull($run->activeKey);
        $this->assertSame(2, LinkedinAgentTask::where('type', 'message')->count());

        // Claude is never sent a temperature; the numbers on the builder count the path.
        Http::assertSent(fn (Request $r) => ! array_key_exists('temperature', $r->data()));
        $stats = $this->actingAs($this->admin())->getJson(route('linkedin-flows.get', ['id' => $flow->id]))->assertOk();
        $this->assertSame(1, $stats->json('data.stats.nodes.c5.branches.interested'));
    }

    public function test_not_accepted_in_time_takes_the_request_back_and_ends(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $p = $this->prospect($this->campaign());
        $this->on($this->conversationFlow());
        $this->tick();
        $task = $this->flowTask('invite');
        $this->report($task['id'], true, ['invitationId' => '7123']);
        $this->tick();

        $this->travel(8)->days();
        $this->openPlan();
        $this->tick();
        $task = $this->flowTask('withdraw');
        $this->assertNotNull($task);
        $this->assertSame($p->profileId, $task['payload']['profileId']);
        $this->report($task['id'], true, []);
        $this->tick();

        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame('done', $run->status);
        $this->assertSame('Did not accept', $run->endReason);
        $this->assertSame('withdrawn', $p->fresh()->status);
        $this->assertSame(1, LinkedinAgentTask::where('type', 'invite')->count());
    }

    public function test_flow_messages_wait_while_messages_are_switched_off(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'messagesEnabled' => false]);
        $this->contact();
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => 'Hi {first_name}, good to be connected!']],
        ]);
        $this->tick();
        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame(LinkedinFlows::messagesNote(), $run->note);
        $this->assertNull($this->flowTask('message'));
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.review-data'))->assertOk()->assertJsonPath('data.messagesOff', true);

        $this->assertSame(0, LinkedinFlowAction::count(), 'nothing is written while Messages is off');

        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), ['section' => 'switches', 'messagesEnabled' => 1, 'commentsEnabled' => 0])->assertOk();
        $this->tick();
        $task = $this->flowTask('message');
        $this->assertNotNull($task);
        $this->assertSame('Hi Ana, good to be connected!', $task['payload']['text']);
    }

    public function test_a_message_whose_answer_was_lost_is_never_sent_again(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $this->contact();
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => 'Hi {first_name}!']],
            ['id' => 'e1', 'kind' => 'end', 'data' => ['outcome' => 'Said hello']],
        ]);
        $this->tick();
        $task = $this->flowTask('message');
        $this->report($task['id'], false, [], ['code' => 'write_unknown', 'message' => 'The LinkedIn page changed while this was being sent.']);

        $a = LinkedinFlowAction::where('kind', 'message')->firstOrFail();
        $this->assertSame('unknown', $a->status);
        $this->assertNull($this->flowTask('message'), 'never sent twice');
        $this->tick();
        $this->assertSame('done', LinkedinFlowRun::firstOrFail()->status);
        $this->assertSame(1, LinkedinAgentTask::where('type', 'message')->count());
    }

    public function test_their_reply_cancels_a_nudge_still_waiting_for_my_ok(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        Http::fake($this->claude('Hi Ana, just checking in. How is the bakery?'));
        $this->contact();
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'write', 'text' => 'Hi {first_name}!']],
            ['id' => 'w1', 'kind' => 'wait_reply', 'data' => ['amount' => 1, 'unit' => 'days'], 'branches' => [
                ['key' => 'replied', 'steps' => [['id' => 'n1', 'kind' => 'notify', 'data' => ['notify' => true, 'message' => 'Ana replied']]]],
                ['key' => 'no_reply', 'steps' => [['id' => 'm2', 'kind' => 'message', 'data' => ['mode' => 'ai', 'instruction' => 'A gentle nudge.', 'approval' => 'approve']]]],
            ]],
        ]);
        $this->tick();
        $this->report($this->flowTask('message')['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:(x,2-a)']);
        $this->tick();
        $this->travel(25)->hours();
        $this->tick();
        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame('approval', $run->status);
        $nudge = LinkedinFlowAction::where('nodeId', 'm2')->firstOrFail();

        $task = $this->flowTask('check_replies');
        $this->report($task['id'], true, ['items' => [['prospectId' => $run->id, 'replied' => true, 'text' => 'Sorry for the late reply!', 'at' => LinkedinSetting::now()->toIso8601String()]]]);

        $this->assertSame('cancelled', $nudge->fresh()->status);
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.review-data'))->assertOk()->assertJsonCount(0, 'data.approvals');
        $this->tick();
        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(1, LinkedinAgentTask::where('type', 'message')->count());
    }

    public function test_view_follow_and_like_wait_for_the_extension_1_8_0_then_go_through(): void
    {
        $this->agentVersion = '1.7.1';
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $c = $this->contact();
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true]],
            ['id' => 'v1', 'kind' => 'view_profile', 'data' => []],
            ['id' => 'f1', 'kind' => 'follow', 'data' => []],
            ['id' => 'l1', 'kind' => 'like_post', 'data' => ['lookbackDays' => 14]],
        ]);
        $this->poke();
        $this->tick();
        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame('v1', $run->currentNodeId);
        $this->assertStringContainsString('1.8.0', (string) $run->note);
        $this->assertSame(0, LinkedinFlowAction::count());

        $this->agentVersion = '1.8.0';
        $this->poke();
        $this->travel(31)->minutes();
        $this->tick();
        $task = $this->flowTask('view_profile');
        $this->assertNotNull($task);
        $this->assertSame($c->profileId, $task['payload']['profileId']);
        $this->assertSame('https://www.linkedin.com/in/' . $c->publicId . '/', $task['payload']['profileUrl']);
        $this->report($task['id'], true, ['connected' => true]);
        $this->tick();

        $task = $this->flowTask('follow');
        $this->assertNotNull($task);
        $this->report($task['id'], true, ['skipped' => 'already']);
        $this->tick();

        $task = $this->flowTask('fetch_profile_posts');
        $this->assertNotNull($task);
        $this->report($task['id'], true, ['items' => [
            ['activityUrn' => 'urn:li:activity:7300000000000000001', 'text' => 'Our new branch is open!', 'postedAt' => LinkedinSetting::now()->subDays(2)->toIso8601String()],
            ['activityUrn' => 'urn:li:activity:7200000000000000001', 'text' => 'Old news', 'postedAt' => LinkedinSetting::now()->subDays(40)->toIso8601String()],
        ]]);
        $this->tick();
        $task = $this->flowTask('like_post');
        $this->assertNotNull($task);
        $this->assertSame('urn:li:activity:7300000000000000001', $task['payload']['activityUrn']);
        $this->report($task['id'], true, ['threadUrn' => 'urn:li:ugcPost:1']);
        $this->tick();

        $this->assertSame('done', $run->fresh()->status);
        $uid = $this->admin()->id;
        $today = LinkedinSetting::now()->startOfDay();
        $this->assertSame(1, LinkedinActivity::countSince($uid, ['profile_viewed'], $today));
        $this->assertSame(0, LinkedinActivity::countSince($uid, ['profile_followed'], $today), 'already following: nothing new');
        $this->assertSame(1, LinkedinActivity::countSince($uid, ['post_liked'], $today));
    }

    public function test_views_stop_at_the_daily_cap(): void
    {
        $this->agentVersion = '1.8.0';
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $this->contact();
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true]],
            ['id' => 'v1', 'kind' => 'view_profile', 'data' => []],
        ]);
        for ($i = 0; $i < LinkedinFlows::VIEWS_A_DAY; $i++) {
            LinkedinActivity::log($this->admin()->id, 'profile_viewed', 'Viewed a profile');
        }
        $this->poke();
        $this->tick();
        $this->assertNull($this->flowTask('view_profile'));
        $this->assertSame('ready', LinkedinFlowAction::firstOrFail()->status);
    }

    public function test_did_they_comment_on_my_posts_and_an_ai_reply_to_their_comment_for_my_ok(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        Http::fake($this->claude('Thanks Ana! Glad it helped.'));
        $p = $this->prospect($this->campaign(), ['status' => 'connected']);
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => true, 'stage' => 'connected']],
            ['id' => 'k1', 'kind' => 'check_comments', 'data' => ['days' => 7, 'lookbackDays' => 0], 'branches' => [
                ['key' => 'commented', 'steps' => [['id' => 'r1', 'kind' => 'reply_comment', 'data' => ['instruction' => 'Thank them.', 'approval' => 'approve']]]],
                ['key' => 'not_yet', 'steps' => [['id' => 'e1', 'kind' => 'end', 'data' => []]]],
            ]],
        ]);
        $this->tick();
        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame('k1', $run->currentNodeId);
        $this->assertSame('active', $run->status);

        $post = LinkedinPost::create(['usersId' => $this->admin()->id, 'source' => 'synced', 'body' => 'Five things I learned', 'status' => 'published',
            'activityUrn' => 'urn:li:activity:7111111111111111111', 'delete_status' => 'active']);
        LinkedinComment::create(['usersId' => $this->admin()->id, 'postId' => $post->id, 'commentUrn' => 'urn:li:comment:(activity:7111111111111111111,1)',
            'authorProfileId' => $p->profileId, 'authorName' => 'Maria Santos', 'body' => 'This helped me a lot, thank you!',
            'commentedAt' => LinkedinSetting::now()->addHour(), 'status' => 'new', 'delete_status' => 'active']);
        $this->travel(2)->hours();
        $this->tick();

        $run->refresh();
        $this->assertSame('approval', $run->status);
        $this->assertSame('r1', $run->currentNodeId);
        $review = $this->actingAs($this->admin())->getJson(route('linkedin-flows.review-data'))->assertOk();
        $this->assertSame('reply_comment', $review->json('data.approvals.0.kind'));
        $this->assertSame('This helped me a lot, thank you!', $review->json('data.approvals.0.theirComment'));
        $this->assertSame('Thanks Ana! Glad it helped.', $review->json('data.approvals.0.text'));
    }

    public function test_a_person_who_needs_me_can_be_stopped_from_the_review_list(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $this->contact();
        $this->on([
            ['id' => 's1', 'kind' => 'start', 'data' => ['campaigns' => false, 'contacts' => true]],
            ['id' => 'm1', 'kind' => 'message', 'data' => ['mode' => 'ai', 'instruction' => 'Say hello.', 'approval' => 'approve']],
        ]);
        $this->tick();
        $run = LinkedinFlowRun::firstOrFail();
        $this->assertSame('needs_you', $run->status, 'no AI set up: it waits for me, it does not guess');
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.review-data'))->assertOk()->assertJsonPath('data.needsYou.0.runId', $run->id);

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.run-action'), ['run' => $run->id, 'do' => 'stop'])->assertOk();
        $this->assertSame('stopped', $run->fresh()->status);
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.timeline', ['run' => $run->id]))->assertOk()->assertJsonPath('data.run.status', 'stopped');
    }
}
