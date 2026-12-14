<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\Flows\LinkedinFlowConversion;
use App\Services\Linkedin\Flows\LinkedinFlows;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;

/**
 * 2026-12-15: "in linkedin, looks like campaign and engage is redundante with the idea of flows
 * so put all of these process in flows and make sure it still works". The move
 * (LinkedinFlowConversion, run by the 2026_12_14_170200 migration and by linkedin:run for
 * anything left over): every campaign a flow with the same settings and on/off, each of its
 * people carried on at the matching step, Engage's settings the comment flow. Nothing sent
 * twice, nothing dropped, and running it again changes nothing.
 */
class LinkedinFlowConversionTest extends LinkedinTestCase
{
    private int $n = 0;

    private function person(LinkedinCampaign $c, string $status, array $over = []): LinkedinProspect
    {
        $n = ++$this->n;

        return LinkedinProspect::create(array_merge([
            'usersId' => $this->admin()->id, 'campaignId' => $c->id, 'profileId' => 'ACoAAMove' . str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'publicId' => 'person-' . $n, 'firstName' => 'Person', 'lastName' => (string) $n, 'headline' => 'Owner at Shop ' . $n,
            'status' => $status, 'delete_status' => 'active',
        ], $over));
    }

    private function runOf(LinkedinProspect $p): ?LinkedinFlowRun
    {
        return LinkedinFlowRun::where('prospectId', $p->id)->first();
    }

    private function flowOf(LinkedinCampaign $c): LinkedinFlow
    {
        return LinkedinFlow::findOrFail((int) $c->fresh()->flowId);
    }

    /** What the extension is handed until it has nothing more: [type, profileId or nodeId], each reported done. */
    private function drain(int $max = 30): array
    {
        $out = [];
        for ($i = 0; $i < $max; $i++) {
            $this->runFlows();
            LinkedinSetting::query()->update(['nextActionAt' => null]);
            $task = $this->nextTask();
            if (! $task) {
                break;
            }
            $out[] = [$task['type'], $task['payload']['profileId'] ?? null];
            $this->report($task['id'], true, match ($task['type']) {
                'whoami' => ['profileId' => 'ACoAAMeMeMeMeMe1', 'publicId' => 'test-admin', 'firstName' => 'Rey', 'lastName' => 'Admin'],
                'invite' => ['invitationId' => '9' . $i],
                'message' => ['conversationUrn' => 'urn:li:msg_conversation:(x,' . $i . ')'],
                default => ['items' => []],
            });
        }

        return $out;
    }

    public function test_a_running_campaign_becomes_a_flow_with_the_same_steps_and_settings(): void
    {
        $this->settings(['withdrawAfterDays' => 21]);
        $note = $this->template('invite_note', 'Hi {first_name}, fellow grill fan here.');
        $welcome = $this->template('message', 'Thanks for connecting, {first_name}!');
        $followup = $this->template('message', 'Just checking in, {first_name}.');
        $c = $this->campaign(['name' => 'Grill owners', 'inviteTemplateId' => $note->id, 'sendWithoutNote' => false, 'messageTemplateId' => $welcome->id,
            'followupTemplateId' => $followup->id, 'messageDelayHours' => 6, 'followupDelayDays' => 4, 'engageMode' => 'both', 'maxProspects' => 250,
            'excludeKeywords' => 'recruiter, student', 'notes' => 'Small grills in Cebu.', 'searchKeywords' => null, 'searchTitle' => null]);

        $out = LinkedinFlowConversion::run();
        $this->assertSame(['admins' => 1, 'flows' => 2, 'people' => 0], $out, 'the campaign and the comment flow');

        $flow = $this->flowOf($c);
        $this->assertSame(['Grill owners', 'people', 'on', 'campaign'], [$flow->name, $flow->kind, $flow->status, $flow->source]);
        $g = json_decode($flow->graph, true);
        $start = $g['steps'][0]['data'];
        $this->assertSame([true, $c->id, 'url', $c->searchUrl, 250, 'both', false, 'recruiter, student', 'Small grills in Cebu.'],
            [$start['search'], $start['searchId'], $start['searchMode'], $start['searchUrl'], $start['maxProspects'], $start['engageMode'], $start['engageWhileOff'],
                $start['exclude'], $start['searchNotes']]);
        $this->assertSame(['connect', ['note' => 'template', 'templateId' => $note->id, 'withoutNote' => 'wait']], [$g['steps'][1]['kind'], $g['steps'][1]['data']]);
        $this->assertSame(['wait_accept', 21, true], [$g['steps'][2]['kind'], $g['steps'][2]['data']['days'], $g['steps'][2]['data']['withdraw']]);
        [$accepted, $not] = $g['steps'][2]['branches'];
        $this->assertSame(['message', 'template', $welcome->id, 6], [$accepted['steps'][0]['kind'], $accepted['steps'][0]['data']['mode'],
            $accepted['steps'][0]['data']['templateId'], $accepted['steps'][0]['data']['delayHours']]);
        $this->assertSame(['wait_reply', 4, 'days'], [$accepted['steps'][1]['kind'], $accepted['steps'][1]['data']['amount'], $accepted['steps'][1]['data']['unit']]);
        $nudge = $accepted['steps'][1]['branches'][1]['steps'][0];
        $this->assertSame(['message', 'template', $followup->id, true], [$nudge['kind'], $nudge['data']['mode'], $nudge['data']['templateId'], $nudge['data']['onlyAfterSent']]);
        $this->assertSame('end', $not['steps'][0]['kind']);

        // It checks clean (it could be switched on), and the campaign row is its search record.
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.get', ['id' => $flow->id]))->assertOk()->assertJsonPath('data.errors', []);
        $c->refresh();
        $this->assertSame([$flow->id, 'active', 'active'], [(int) $c->flowId, $c->status, $c->delete_status]);
    }

    public function test_ai_notes_and_ai_welcomes_move_as_ai_steps(): void
    {
        $this->settings(['withdrawAfterDays' => 0]);
        $c = $this->campaign(['inviteAi' => true, 'messageAi' => true, 'messageDelayHours' => 0, 'searchKeywords' => 'bakery', 'searchTitle' => 'Owner',
            'searchNetwork' => 'S', 'searchUrl' => LinkedinCampaign::buildSearchUrl('bakery', 'Owner', ['S'])]);
        LinkedinFlowConversion::run();

        $g = json_decode($this->flowOf($c)->graph, true);
        $this->assertSame(['builder', 'bakery', 'Owner', ['S']], [$g['steps'][0]['data']['searchMode'], $g['steps'][0]['data']['searchKeywords'],
            $g['steps'][0]['data']['searchTitle'], $g['steps'][0]['data']['searchNetwork']]);
        $this->assertSame(['note' => 'ai', 'templateId' => null, 'withoutNote' => 'send'], $g['steps'][1]['data']);
        $this->assertSame([90, false], [$g['steps'][2]['data']['days'], $g['steps'][2]['data']['withdraw']], 'withdrawing was off: the longest wait, no withdraw');
        $m1 = $g['steps'][2]['branches'][0]['steps'][0];
        $this->assertSame(['welcome', 'auto'], [$m1['data']['mode'], $m1['data']['approval']], 'the campaigns sent AI welcomes on their own');
        $this->assertSame('wait_reply', $g['steps'][2]['branches'][0]['steps'][1]['kind'], 'no follow-up message set: none');
        $this->assertCount(1, $g['steps'][2]['branches'][0]['steps'][1]['branches'][1]['steps'], 'no reply: the end, no follow-up');
    }

    public function test_on_and_off_carry_over_and_deleted_campaigns_are_left(): void
    {
        $this->settings();
        $running = $this->campaign(['name' => 'Running']);
        $paused = $this->campaign(['name' => 'Paused', 'status' => 'paused']);
        $draft = $this->campaign(['name' => 'Draft', 'status' => 'draft']);
        $done = $this->campaign(['name' => 'Done', 'status' => 'done']);
        $deleted = $this->campaign(['name' => 'Deleted', 'delete_status' => 'deleted']);
        LinkedinFlowConversion::run();

        $this->assertSame(['on', 'off', 'off', 'off'], [$this->flowOf($running)->status, $this->flowOf($paused)->status, $this->flowOf($draft)->status, $this->flowOf($done)->status]);
        $this->assertSame(['active', 'paused', 'paused', 'done'], [$running->fresh()->status, $paused->fresh()->status, $draft->fresh()->status, $done->fresh()->status]);
        $this->assertNull($deleted->fresh()->flowId);
        $this->assertSame(0, LinkedinFlow::where('name', 'Deleted')->count());

        // Outreach was off: a running campaign moves as a flow that is off.
        LinkedinFlow::query()->delete();
        LinkedinCampaign::query()->update(['flowId' => null]);
        LinkedinSetting::query()->update(['flowsConvertedAt' => null, 'outreachEnabled' => false]);
        $running->update(['status' => 'active']);
        LinkedinFlowConversion::run();
        $this->assertSame('off', $this->flowOf($running)->status);
        $this->assertFalse(LinkedinFlows::peopleOn($this->admin()->id));
    }

    public function test_every_person_carries_on_at_the_matching_step(): void
    {
        $this->settings(['withdrawAfterDays' => 21]);
        $welcome = $this->template('message', 'Thanks for connecting, {first_name}!');
        $followup = $this->template('message', 'Just checking in, {first_name}.');
        $c = $this->campaign(['messageTemplateId' => $welcome->id, 'followupTemplateId' => $followup->id, 'messageDelayHours' => 4, 'followupDelayDays' => 5]);
        $now = LinkedinSetting::now();

        $new = $this->person($c, 'new');
        $sending = $this->person($c, 'new', ['lockedUntil' => $now->copy()->addMinutes(5)]);
        LinkedinAgentTask::create(['usersId' => $this->admin()->id, 'type' => 'invite', 'subjectType' => 'prospect', 'subjectId' => $sending->id,
            'payload' => [], 'status' => 'leased', 'leasedAt' => $now, 'delete_status' => 'active']);
        $readingPosts = $this->person($c, 'new', ['lockedUntil' => $now->copy()->addMinutes(5)]);
        $invited = $this->person($c, 'invited', ['invitedAt' => $now->copy()->subDays(3), 'inviteNote' => 'Hi!']);
        $withdrawn = $this->person($c, 'withdrawn', ['invitedAt' => $now->copy()->subDays(30)]);
        $accepted = $this->person($c, 'connected', ['invitedAt' => $now->copy()->subDays(2), 'connectedAt' => $now->copy()->subHours(2)]);
        $messaged = $this->person($c, 'messaged', ['invitedAt' => $now->copy()->subDays(6), 'connectedAt' => $now->copy()->subDays(5), 'messagedAt' => $now->copy()->subDays(2),
            'conversationUrn' => 'urn:li:msg_conversation:(me,abc)']);
        $nudged = $this->person($c, 'followed_up', ['invitedAt' => $now->copy()->subDays(20), 'connectedAt' => $now->copy()->subDays(19),
            'messagedAt' => $now->copy()->subDays(18), 'followedUpAt' => $now->copy()->subDays(10)]);
        $replied = $this->person($c, 'replied', ['messagedAt' => $now->copy()->subDays(4), 'repliedAt' => $now->copy()->subDay(), 'replyText' => 'Sure, tell me more.']);
        $skipped = $this->person($c, 'skipped');
        $failed = $this->person($c, 'failed');

        LinkedinFlowConversion::run();
        $flow = $this->flowOf($c);

        $this->assertNull($this->runOf($new), 'not reached yet: the Start takes them in their turn');
        $this->assertNull($this->runOf($readingPosts), 'locked only while their posts were read');
        $this->assertNull($this->runOf($skipped));
        $this->assertNull($this->runOf($failed));

        $r = $this->runOf($sending);
        $this->assertSame(['c1', 'active'], [$r->currentNodeId, $r->status]);
        $this->assertTrue($r->nextAt->gt($now->copy()->addMinutes(5)), 'looked at only once the request on its way has had its answer');

        $r = $this->runOf($invited);
        $this->assertSame(['a1', 'active'], [$r->currentNodeId, $r->status]);
        $this->assertSame($invited->invitedAt->toDateTimeString(), $r->invitedAt->toDateTimeString());
        $this->assertSame($invited->invitedAt->toDateTimeString(), $r->nodeEnteredAt->toDateTimeString(), 'the 21 days count from the request');

        $r = $this->runOf($withdrawn);
        $this->assertSame(['done', null], [$r->status, $r->activeKey]);

        $r = $this->runOf($accepted);
        $this->assertSame(['m1', 'active'], [$r->currentNodeId, $r->status]);
        $this->assertSame($accepted->connectedAt->toDateTimeString(), $r->nodeEnteredAt->toDateTimeString(), 'the 4 hours count from when they accepted');

        $r = $this->runOf($messaged);
        $this->assertSame(['r1', 1, 'urn:li:msg_conversation:(me,abc)'], [$r->currentNodeId, (int) $r->sentCount, $r->conversationUrn]);
        $this->assertSame($messaged->messagedAt->toDateTimeString(), $r->lastSentAt->toDateTimeString());
        $this->assertSame($messaged->messagedAt->toDateTimeString(), $r->nodeEnteredAt->toDateTimeString(), 'the 5 days count from the welcome');

        $r = $this->runOf($nudged);
        $this->assertSame(['r2', 2], [$r->currentNodeId, (int) $r->sentCount]);

        $r = $this->runOf($replied);
        $this->assertSame(['done', null, 'Sure, tell me more.'], [$r->status, $r->activeKey, $r->replyText]);

        // Every moved person points at their run, and the flow's page counts them.
        foreach ([$sending, $invited, $withdrawn, $accepted, $messaged, $nudged, $replied] as $p) {
            $this->assertSame($this->runOf($p)->id, (int) $p->fresh()->flowRunId);
            $this->assertSame($flow->id, (int) $this->runOf($p)->flowId);
        }
        $this->assertSame(5, LinkedinFlowRun::where('flowId', $flow->id)->live()->count());
        $this->assertSame(1, LinkedinFlowRun::where('flowId', $flow->id)->live()->where('profileId', $accepted->profileId)->count());
        // Prospects keeps them as they were (status, dates, notes).
        $this->assertSame(['invited', 'Hi!'], [$invited->fresh()->status, $invited->fresh()->inviteNote]);
        $this->assertSame('replied', $replied->fresh()->status);
    }

    public function test_an_ai_welcome_written_ahead_is_kept_and_a_late_one_is_not_sent(): void
    {
        $this->settings();
        $c = $this->campaign(['messageAi' => true, 'messageDelayHours' => 3]);
        $now = LinkedinSetting::now();
        $drafted = $this->person($c, 'connected', ['connectedAt' => $now->copy()->subHour(), 'welcomeDraft' => 'Hi Person, thanks for connecting!']);
        $late = $this->person($c, 'connected', ['connectedAt' => $now->copy()->subDays(10)]);
        LinkedinFlowConversion::run();

        $a = LinkedinFlowAction::sole();
        $this->assertSame(['message', 'ready', 'Hi Person, thanks for connecting!', true, 'm1'], [$a->kind, $a->status, $a->text, (bool) $a->aiWritten, $a->nodeId]);
        $this->assertSame($drafted->connectedAt->copy()->addHours(3)->toDateTimeString(), $a->dueAt->toDateTimeString(), 'it still waits its 3 hours');
        $this->assertSame((int) $this->runOf($drafted)->id, (int) $a->runId);
        $this->assertSame(['done', 'Accepted (no message to send)'], [$this->runOf($late)->status, $this->runOf($late)->endReason],
            'more than 7 days after accepting: a thank-you that late reads oddly');
    }

    public function test_someone_already_in_a_flow_stays_there(): void
    {
        $this->settings();
        $c = $this->campaign();
        $p = $this->person($c, 'invited', ['invitedAt' => LinkedinSetting::now()->subDay()]);
        $other = LinkedinFlow::create(['usersId' => $this->admin()->id, 'name' => 'Warm up', 'kind' => 'people', 'status' => 'on', 'replyRule' => 'continue',
            'graph' => json_encode(['version' => 1, 'steps' => [['id' => 's1', 'kind' => 'start', 'data' => ['contacts' => true]], ['id' => 'w1', 'kind' => 'view_profile', 'data' => []]]]),
            'delete_status' => 'active']);
        LinkedinFlowRun::create(['usersId' => $this->admin()->id, 'flowId' => $other->id, 'profileId' => $p->profileId, 'activeKey' => LinkedinFlowRun::key($this->admin()->id, $p->profileId),
            'source' => 'contact', 'status' => 'active', 'currentNodeId' => 'w1', 'currentKind' => 'view_profile', 'nodeEnteredAt' => LinkedinSetting::now(),
            'nextAt' => LinkedinSetting::now()->addDay(), 'startedAt' => LinkedinSetting::now(), 'delete_status' => 'active']);

        $out = LinkedinFlowConversion::run();
        $this->assertSame(0, $out['people']);
        $this->assertSame(1, LinkedinFlowRun::where('profileId', $p->profileId)->count(), 'one flow at a time');
        $this->assertSame($other->id, (int) LinkedinFlowRun::where('profileId', $p->profileId)->value('flowId'));
    }

    public function test_engage_becomes_the_comment_flow_with_its_settings_and_switch(): void
    {
        $this->settings(['engageEnabled' => true, 'dailyCommentMin' => 3, 'dailyCommentMax' => 7, 'engageApproval' => 'auto', 'engageMention' => 'always',
            'engageServices' => 'Websites for small shops.', 'engageInstructions' => 'Ask a question.', 'engageLike' => false, 'engageContacts' => true,
            'engageMaxPostAgeDays' => 10, 'dailyPostChecks' => 20, 'engageReplies' => false]);
        LinkedinFlowConversion::run();

        $flow = LinkedinFlows::postsFlow($this->admin()->id);
        $this->assertSame(['posts', 'on'], [$flow->kind, $flow->status]);
        $g = $this->actingAs($this->admin())->getJson(route('linkedin-flows.get', ['id' => $flow->id]))->assertOk()->json('data.graph');
        $this->assertSame(['contacts' => true, 'maxAgeDays' => 10, 'checksPerDay' => 20], $g['steps'][0]['data']);
        $this->assertSame([3, 7, 'Ask a question.', 'Websites for small shops.', 'always', false, 'auto'], array_values($g['steps'][1]['data']));
        $this->assertSame(['on' => false], $g['steps'][2]['data']);
        $this->assertTrue((bool) LinkedinSetting::first()->engageEnabled, 'the planner\'s switch follows the flow');

        // Engage off moves as a comment flow that is off.
        $this->settings(['engageEnabled' => false]);
        $other = $this->admin('other@example.test');
        LinkedinSetting::forAdmin($other->id);
        LinkedinFlowConversion::run();
        $this->assertSame('off', LinkedinFlows::postsFlow($other->id)->status);
        $this->assertSame(1, LinkedinFlow::where('usersId', $this->admin()->id)->where('kind', 'posts')->count(), 'still one each');
    }

    public function test_comments_on_a_running_campaigns_people_go_on_when_outreach_was_off(): void
    {
        // Before: Outreach off, Engage on, a running campaign set to comment: its people got comments, nobody got a request.
        $this->settings(['outreachEnabled' => false, 'engageEnabled' => true]);
        $commenting = $this->campaign(['name' => 'Commenting', 'engageMode' => 'after']);
        $quiet = $this->campaign(['name' => 'Quiet', 'engageMode' => 'off']);
        $paused = $this->campaign(['name' => 'Paused', 'engageMode' => 'after', 'status' => 'paused']);
        $p = $this->person($commenting, 'connected', ['connectedAt' => LinkedinSetting::now()->subDays(3)]);
        LinkedinFlowConversion::run();

        $this->assertSame('off', $this->flowOf($commenting)->status);
        $this->assertSame([true, false, false], [$commenting->fresh()->engageWhileOff, $quiet->fresh()->engageWhileOff, $paused->fresh()->engageWhileOff]);
        $this->assertTrue(json_decode($this->flowOf($commenting)->graph, true)['steps'][0]['data']['engageWhileOff']);
        $this->assertSame([$commenting->id], LinkedinCampaign::commentable()->pluck('id')->all(), 'only the one that was commenting');
        $this->assertSame([$p->id], LinkedinPlanner::engageProspects(LinkedinSetting::first(), LinkedinSetting::now())->pluck('id')->all());

        // Saving the flow keeps it; unticking it stops the comments there.
        $flow = $this->flowOf($commenting);
        $graph = json_decode($flow->graph, true);
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => $flow->name, 'graph' => json_encode($graph)])->assertOk();
        $this->assertTrue($commenting->fresh()->engageWhileOff);
        $graph['steps'][0]['data']['engageWhileOff'] = false;
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => $flow->name, 'graph' => json_encode($graph)])->assertOk();
        $this->assertNull(LinkedinPlanner::engageStage(LinkedinSetting::first()));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->settings(['engageEnabled' => true]);
        $c = $this->campaign(['messageAi' => true]);
        $this->person($c, 'invited', ['invitedAt' => LinkedinSetting::now()->subDay()]);
        $this->person($c, 'connected', ['connectedAt' => LinkedinSetting::now()->subHour(), 'welcomeDraft' => 'Hello!']);
        $this->person($c, 'replied', ['repliedAt' => LinkedinSetting::now()->subDay()]);

        LinkedinFlowConversion::run();
        $counts = fn () => [LinkedinFlow::count(), LinkedinFlowRun::count(), LinkedinFlowAction::count(), \App\Models\LinkedinFlowEvent::count(), LinkedinCampaign::count()];
        $before = $counts();
        $this->assertSame([2, 3, 1], array_slice($before, 0, 3));
        $this->assertFalse(LinkedinFlowConversion::needed());

        $this->assertSame(['admins' => 0, 'flows' => 0, 'people' => 0], LinkedinFlowConversion::run());
        (require base_path('database/migrations/2026_12_14_170200_fold_linkedin_campaigns_and_engage_into_flows.php'))->up();
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame($before, $counts());

        // A campaign made after the move (an old page left open): moved at the next run, on its own.
        $late = $this->campaign(['name' => 'Late']);
        $this->assertTrue(LinkedinFlowConversion::needed());
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertNotNull($late->fresh()->flowId);
        $this->assertSame(1, LinkedinFlow::where('kind', 'posts')->count(), 'the comment flow is not made twice');
    }

    public function test_nothing_is_sent_twice_after_the_move(): void
    {
        $this->settings(['commentsEnabled' => false, 'withdrawAfterDays' => 0, 'lastRepliesCheckAt' => LinkedinSetting::now()]);
        $welcome = $this->template('message', 'Thanks for connecting, {first_name}!');
        $followup = $this->template('message', 'Just checking in, {first_name}.');
        $c = $this->campaign(['messageTemplateId' => $welcome->id, 'followupTemplateId' => $followup->id, 'messageDelayHours' => 0,
            'followupDelayDays' => 5, 'searchExhausted' => true]);
        $now = LinkedinSetting::now();
        $new = $this->person($c, 'new');
        $invited = $this->person($c, 'invited', ['invitedAt' => $now->copy()->subDays(2)]);
        $accepted = $this->person($c, 'connected', ['invitedAt' => $now->copy()->subDays(2), 'connectedAt' => $now->copy()->subHour()]);
        $messaged = $this->person($c, 'messaged', ['connectedAt' => $now->copy()->subDays(3), 'messagedAt' => $now->copy()->subDays(2)]);
        $nudged = $this->person($c, 'followed_up', ['connectedAt' => $now->copy()->subDays(20), 'messagedAt' => $now->copy()->subDays(18), 'followedUpAt' => $now->copy()->subDays(10)]);
        $replied = $this->person($c, 'replied', ['messagedAt' => $now->copy()->subDays(4), 'repliedAt' => $now->copy()->subDay()]);
        LinkedinFlowConversion::run();
        $this->openPlan();

        $to = fn (array $handed, string $type) => array_values(array_map(fn ($t) => $t[1], array_filter($handed, fn ($t) => $t[0] === $type)));
        $handed = $this->drain();
        $this->assertSame([$new->profileId], $to($handed, 'invite'), 'only the one not reached yet gets a request');
        $this->assertSame([$accepted->profileId], $to($handed, 'message'), 'only the one who accepted and got nothing yet gets the welcome');

        // Monday 9:00: the one messaged before the move gets the follow-up, 5 days after their welcome.
        $this->travelTo(Carbon::parse('2026-11-30 09:00:00', 'Asia/Manila'));
        $this->openPlan();
        $handed = $this->drain();
        $this->assertSame([$messaged->profileId], $to($handed, 'message'));
        // A week on: the one welcomed after the move gets theirs; nobody else, and nobody twice.
        $this->travelTo(Carbon::parse('2026-12-07 10:30:00', 'Asia/Manila'));
        $this->openPlan();
        $handed = $this->drain();
        $this->assertSame([$accepted->profileId], $to($handed, 'message'));
        $this->travelTo(Carbon::parse('2026-12-16 10:30:00', 'Asia/Manila'));
        $this->openPlan();
        $handed = $this->drain();
        $this->assertSame([], $to($handed, 'message'));
        $this->assertSame([], $to($handed, 'invite'));
        $this->assertSame(3, LinkedinFlowAction::where('kind', 'message')->where('status', 'done')->count());
        $this->assertSame(1, LinkedinActivity::where('type', 'invite_sent')->count());
        $this->assertSame(['invited', 'replied'], [$invited->fresh()->status, $replied->fresh()->status]);
        $this->assertSame(0, LinkedinFlowAction::where('kind', 'message')->whereIn('runId', LinkedinFlowRun::whereIn('prospectId', [$nudged->id, $replied->id])->select('id'))->count());
    }
}
