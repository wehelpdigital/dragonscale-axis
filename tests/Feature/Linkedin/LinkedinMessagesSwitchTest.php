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
 */
class LinkedinMessagesSwitchTest extends LinkedinTestCase
{
    private function person(LinkedinCampaign $c, string $id, array $over = []): LinkedinProspect
    {
        return LinkedinProspect::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $c->id, 'profileId' => 'ACoAAMsg' . $id,
            'firstName' => 'Ana', 'lastName' => 'Cruz', 'status' => 'connected', 'invitedAt' => LinkedinSetting::now()->subDays(4),
            'connectedAt' => LinkedinSetting::now()->subHours(6), 'delete_status' => 'active'], $over));
    }

    /** Every task the planner hands out until it has nothing more (pauses skipped, each one reported done). */
    private function drain(int $max = 12): array
    {
        $types = [];
        for ($i = 0; $i < $max; $i++) {
            LinkedinSetting::query()->update(['nextActionAt' => null]);
            $task = $this->nextTask();
            if (! $task) {
                break;
            }
            $types[] = $task['type'] . ':' . ($task['payload']['step'] ?? '');
            LinkedinAgentTask::where('id', $task['id'])->update(['status' => 'done']);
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

        $types = $this->drain();
        $this->assertNotEmpty(array_filter($types, fn ($t) => str_starts_with($t, 'invite')), 'connect requests still go out: ' . implode(', ', $types));
        $this->assertEmpty(array_filter($types, fn ($t) => str_starts_with($t, 'message')), 'nobody is messaged while paused: ' . implode(', ', $types));

        LinkedinSetting::query()->update(['messagesEnabled' => true]);
        $types = $this->drain();
        $this->assertContains('message:welcome', $types);
        $this->assertContains('message:followup', $types);
    }

    public function test_ai_welcomes_wait_while_paused_and_are_rewritten_when_switched_back_on(): void
    {
        Http::fake();
        $this->settings(['commentsEnabled' => false, 'messagesEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test']);
        $c = $this->campaign(['messageAi' => true, 'messageDelayHours' => 0, 'searchExhausted' => true]);
        $old = $this->person($c, '4', ['welcomeDraft' => 'Old wording the admin wants to change.']);
        $blank = $this->person($c, '5');
        $sent = $this->person($c, '6', ['status' => 'messaged', 'messagedAt' => LinkedinSetting::now()->subHour(), 'welcomeDraft' => 'Already sent.']);

        $this->artisan('linkedin:run')->assertSuccessful();
        Http::assertNothingSent(); // no AI welcome is written while messages are paused
        $this->assertNull($blank->fresh()->welcomeDraft);
        $this->assertNotContains('message:welcome', $this->drain(), 'the old draft is not sent either');

        // Back on from Settings > What runs: unsent drafts are dropped, so they are written again.
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), [
            'section' => 'switches', 'outreachEnabled' => 1, 'messagesEnabled' => 1, 'commentsEnabled' => 0, 'engageEnabled' => 0,
        ])->assertOk();
        $this->assertTrue(LinkedinSetting::forAdmin($this->admin()->id)->messagesEnabled);
        $this->assertNull($old->fresh()->welcomeDraft);
        $this->assertSame('Already sent.', $sent->fresh()->welcomeDraft);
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

    public function test_settings_and_campaigns_pages_show_the_pause(): void
    {
        $this->settings(['messagesEnabled' => false]);
        $this->actingAs($this->admin());
        $this->get(route('linkedin-settings.index'))->assertOk()->assertSee('id="messagesEnabled"', false)->assertSee('Paused');
        $this->get(route('linkedin-campaigns.index'))->assertOk()->assertSee('Messages are paused.');
        $this->get(route('linkedin.index'))->assertOk()->assertSee('Messages paused');
    }
}
