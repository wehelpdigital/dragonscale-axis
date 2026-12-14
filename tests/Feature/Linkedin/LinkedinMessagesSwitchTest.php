<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinCampaign;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-03: "can we stop automating the messaging for now? i need to change
 * the messages first". A Messages switch: off, nobody is messaged (welcome,
 * follow-up, DM to commenters) while connect requests keep going; back on,
 * AI welcomes written before are written again with the new instructions.
 * Since 2026-12-15 through flows: a flow's message steps wait while it is off.
 */
class LinkedinMessagesSwitchTest extends LinkedinTestCase
{
    private function person(LinkedinCampaign $c, string $id, array $over = []): LinkedinProspect
    {
        return LinkedinProspect::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $c->id, 'profileId' => 'ACoAAMsg' . $id,
            'firstName' => 'Ana', 'lastName' => 'Cruz', 'status' => 'connected', 'invitedAt' => LinkedinSetting::now()->subDays(4),
            'connectedAt' => LinkedinSetting::now()->subHours(6), 'delete_status' => 'active'], $over));
    }

    /** Moves the campaigns into flows, as the 2026-12-15 migration does. */
    private function move(): void
    {
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
    }

    /**
     * Every task handed out until there is nothing more (the flows ticking between asks, pauses
     * skipped, each one reported done): type:step, or type:flow step id for a flow's step.
     */
    private function drain(int $max = 16): array
    {
        $types = [];
        for ($i = 0; $i < $max; $i++) {
            $this->runFlows();
            LinkedinSetting::query()->update(['nextActionAt' => null]);
            $task = $this->nextTask();
            if (! $task) {
                break;
            }
            $action = isset($task['payload']['flowActionId']) ? \App\Models\LinkedinFlowAction::find($task['payload']['flowActionId']) : null;
            $types[] = $task['type'] . ':' . ($action ? $action->nodeId : ($task['payload']['step'] ?? ''));
            $this->report($task['id'], true, match ($task['type']) {
                'invite' => ['invitationId' => '7' . $i],
                'message' => ['conversationUrn' => 'urn:li:msg_conversation:(x,' . $i . ')'],
                default => ['items' => []],
            });
        }

        return $types;
    }

    public function test_paused_messages_send_nothing_while_connect_requests_go_on(): void
    {
        $this->settings(['commentsEnabled' => false, 'messagesEnabled' => false, 'lastConnectionsCheckAt' => LinkedinSetting::now(), 'lastRepliesCheckAt' => LinkedinSetting::now()]);
        $welcome = $this->template('message', 'Thanks for connecting, {first_name}!');
        $followup = $this->template('message', 'Just checking in, {first_name}.');
        $c = $this->campaign(['messageTemplateId' => $welcome->id, 'followupTemplateId' => $followup->id, 'messageDelayHours' => 2, 'searchExhausted' => true]);
        $this->person($c, '1');
        $this->person($c, '2', ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subDays(9)]);
        $this->person($c, '3', ['status' => 'new', 'invitedAt' => null, 'connectedAt' => null]);
        $this->move();

        $types = $this->drain();
        $this->assertContains('invite:c1', $types, 'connect requests still go out: ' . implode(', ', $types));
        $this->assertEmpty(array_filter($types, fn ($t) => str_starts_with($t, 'message')), 'nobody is messaged while paused: ' . implode(', ', $types));
        $this->assertSame(0, \App\Models\LinkedinFlowAction::where('kind', 'message')->count(), 'nothing is even written');
        $waiting = \App\Models\LinkedinFlowRun::whereIn('currentNodeId', ['m1', 'm2'])->get();
        $this->assertCount(2, $waiting, 'the welcome and the follow-up wait at their steps');

        // The wording changed while paused, then Messages back on (Settings > What runs): the new wording goes out.
        $welcome->update(['body' => 'New wording, {first_name}.']);
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), ['section' => 'switches', 'messagesEnabled' => 1, 'commentsEnabled' => 0])->assertOk();
        $types = $this->drain();
        $this->assertContains('message:m1', $types, 'the welcome');
        $this->assertContains('message:m2', $types, 'the follow-up');
        $this->assertSame(2, \App\Models\LinkedinFlowAction::where('kind', 'message')->where('status', 'done')->count(), 'each once');
        $this->assertSame('New wording, Ana.', \App\Models\LinkedinFlowAction::where('kind', 'message')->where('nodeId', 'm1')->value('text'));
    }

    public function test_ai_welcomes_wait_while_paused_and_are_rewritten_when_switched_back_on(): void
    {
        Http::fake();
        $this->settings(['commentsEnabled' => false, 'messagesEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        $c = $this->campaign(['messageAi' => true, 'messageDelayHours' => 0, 'searchExhausted' => true]);
        $old = $this->person($c, '4', ['welcomeDraft' => 'Old wording the admin wants to change.']);
        $blank = $this->person($c, '5');
        $sent = $this->person($c, '6', ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subHour(), 'welcomeDraft' => 'Already sent.']);
        $this->move();
        $kept = \App\Models\LinkedinFlowAction::where('kind', 'message')->sole();
        $this->assertSame(['ready', 'Old wording the admin wants to change.'], [$kept->status, $kept->text], 'the draft written ahead moved with them');

        $this->artisan('linkedin:run')->assertSuccessful();
        Http::assertNothingSent(); // no AI welcome is written while messages are paused
        $this->assertSame(1, \App\Models\LinkedinFlowAction::where('kind', 'message')->count());
        $this->assertNotContains('message:m1', $this->drain(), 'the old draft is not sent either');

        // Back on from Settings > What runs: unsent drafts are dropped, so they are written again.
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), [
            'section' => 'switches', 'messagesEnabled' => 1, 'commentsEnabled' => 0,
        ])->assertOk();
        $this->assertTrue(LinkedinSetting::forAdmin($this->admin()->id)->messagesEnabled);
        $this->assertNull($old->fresh()->welcomeDraft);
        $this->assertSame('Already sent.', $sent->fresh()->welcomeDraft);
        $this->assertSame('cancelled', $kept->fresh()->status, 'the flow\'s draft is written again too');
        $this->assertSame('m1', \App\Models\LinkedinFlowRun::find($kept->runId)->currentNodeId, 'at the welcome step still');
        $this->assertSame(['active', 'active'], \App\Models\LinkedinFlowRun::whereIn('prospectId', [$old->id, $blank->id])->pluck('status')->all());
    }

    public function test_an_older_settings_page_without_the_switch_leaves_it_as_it_is(): void
    {
        $this->settings(['messagesEnabled' => false]);
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), [
            'section' => 'switches', 'outreachEnabled' => 1, 'commentsEnabled' => 1, 'engageEnabled' => 0,
        ])->assertOk();
        $this->assertFalse(LinkedinSetting::forAdmin($this->admin()->id)->messagesEnabled);
    }

    public function test_the_migration_pauses_existing_settings_and_new_ones_start_on(): void
    {
        $migration = require base_path('database/migrations/2026_12_03_100000_add_messages_enabled_to_linkedin_settings.php');
        $migration->down();
        $this->settings(); // a row from before the switch existed
        $migration->up();
        $this->assertFalse(LinkedinSetting::forAdmin($this->admin()->id)->messagesEnabled);

        LinkedinSetting::query()->delete();
        $this->assertTrue(LinkedinSetting::forAdmin($this->admin()->id)->fresh()->messagesEnabled);
    }

    public function test_settings_flows_and_the_dashboard_show_the_pause(): void
    {
        $this->settings(['messagesEnabled' => false]);
        $flow = $this->searchFlow();
        $this->actingAs($this->admin());
        $this->get(route('linkedin-settings.index'))->assertOk()->assertSee('id="messagesEnabled"', false)->assertSee('Paused');
        // Flows and a flow's page say it (from the setup they load) and why its message steps wait.
        $this->get(route('linkedin-flows.edit', ['id' => $flow->id]))->assertOk()->assertSee('Messages are switched off');
        $this->get(route('linkedin-flows.index'))->assertOk()->assertSee('Messages are switched off');
        $this->getJson(route('linkedin-flows.get', ['id' => $flow->id]))->assertOk()->assertJsonPath('data.setup.messages', false);
        $this->getJson(route('linkedin-flows.data'))->assertOk()->assertJsonPath('data.setup.messages', false);
        $this->get(route('linkedin.index'))->assertOk()->assertSee('Messages paused');
    }
}
