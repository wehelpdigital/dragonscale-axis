<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinWelcomeMessages;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: "yes add the ai welcome message". The AI writes the first
 * message to each person who accepted, ahead of time; it goes out after the
 * step's wait, like a saved message did (since 2026-12-15 a flow's message step
 * set to "The AI's welcome after they accept").
 */
class LinkedinWelcomeMessagesTest extends LinkedinTestCase
{
    private function aiCampaign(array $over = []): LinkedinCampaign
    {
        $this->settings(['commentsEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageServices' => 'We build websites for restaurants.']);

        return $this->campaign(array_merge(['messageAi' => true, 'messageDelayHours' => 4, 'searchExhausted' => true, 'notes' => 'Restaurant owners in Cebu who are growing.'], $over));
    }

    /** The campaign and the people in it moved into Flows, as the migration does. */
    private function move(): void
    {
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
    }

    private function accepted(LinkedinCampaign $c, string $id, int $hoursAgo, array $over = []): LinkedinProspect
    {
        return LinkedinProspect::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $c->id, 'profileId' => 'ACoAAWelc' . $id,
            'firstName' => 'Maria', 'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill', 'companyName' => 'Santos Grill', 'location' => 'Cebu City',
            'status' => 'connected', 'invitedAt' => LinkedinSetting::now()->subDays(3), 'connectedAt' => LinkedinSetting::now()->subHours($hoursAgo),
            'inviteNote' => 'Hi Maria, congrats on the second branch!', 'delete_status' => 'active'], $over));
    }

    private function claude(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    public function test_the_welcome_is_written_for_the_person_and_sent_after_the_wait(): void
    {
        $c = $this->aiCampaign();
        $p = $this->accepted($c, '1', 5);
        LinkedinEngagement::create(['usersId' => $this->admin()->id, 'campaignId' => $c->id, 'prospectId' => $p->id, 'activityUrn' => 'urn:li:activity:1',
            'postText' => 'Second branch open in Mandaue!', 'postedAt' => LinkedinSetting::now()->subDay(), 'status' => 'skipped', 'delete_status' => 'active']);
        $text = 'Thanks for connecting, Maria! The Mandaue branch looks great. How did you pick the spot?';
        $this->claude($text);
        $this->move();
        $run = LinkedinFlowRun::where('prospectId', $p->id)->firstOrFail();
        $this->assertSame('m1', $run->currentNodeId, 'accepted: at the welcome, counted from accepting');

        // Not written yet: nothing goes out in its place.
        $this->assertNotSame('message', $this->nextTask()['type'] ?? null);
        LinkedinSetting::query()->update(['nextActionAt' => null]);
        \App\Models\LinkedinAgentTask::query()->update(['status' => 'done']);

        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame($text, LinkedinFlowAction::where('runId', $run->id)->where('kind', 'message')->value('text'));
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, 'just accepted their connection request') && str_contains($system, 'thank them by first name')
                && str_contains($system, 'one easy, genuine question') && str_contains($system, 'No selling') && str_contains($system, 'At most 600 characters')
                && str_contains($user, '- First name: Maria') && str_contains($user, "Their recent LinkedIn post:\nSecond branch open in Mandaue!")
                && str_contains($user, "do not repeat it):\nHi Maria, congrats on the second branch!") && str_contains($user, 'never an offer');
        });

        $task = $this->taskOf('message');
        $this->assertSame(['flow', $text], [$task['payload']['kind'], $task['payload']['text']]);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:1']);
        $this->assertSame(['messaged', $text], [$p->fresh()->status, $p->fresh()->messageText]);
    }

    public function test_not_before_the_wait_not_weeks_later_and_not_when_the_ai_fails(): void
    {
        $c = $this->aiCampaign();
        $early = $this->accepted($c, '1', 1);
        $old = $this->accepted($c, '2', 24 * 10, ['firstName' => 'Old']);
        $this->claude('Thanks for connecting, Maria! How is the new branch going?');
        $this->move();
        $this->artisan('linkedin:run')->assertSuccessful();
        $earlyRun = LinkedinFlowRun::where('prospectId', $early->id)->firstOrFail();
        $this->assertNotNull(LinkedinFlowAction::where('runId', $earlyRun->id)->where('kind', 'message')->value('text'), 'written ahead');
        $oldRun = LinkedinFlowRun::where('prospectId', $old->id)->firstOrFail();
        $this->assertSame('done', $oldRun->status, 'accepted 10 days ago: no welcome');
        $this->assertSame(0, LinkedinFlowAction::where('runId', $oldRun->id)->count());
        $this->assertNull($this->taskOf('message'), 'the 4-hour wait has not passed, and the old one gets none');

        $failing = $this->accepted($c, '3', 6, ['firstName' => 'Ben', 'campaignId' => $c->id]);
        // (accepted after the move: the flow takes them at the welcome, as the campaign would have)
        $run = \App\Models\LinkedinFlowRun::create(['usersId' => $this->admin()->id, 'flowId' => $c->fresh()->flowId, 'profileId' => $failing->profileId,
            'activeKey' => LinkedinFlowRun::key($this->admin()->id, $failing->profileId), 'source' => 'search', 'prospectId' => $failing->id, 'name' => 'Ben Santos',
            'status' => 'active', 'currentNodeId' => 'm1', 'currentKind' => 'message', 'nodeEnteredAt' => $failing->connectedAt, 'nextAt' => LinkedinSetting::now(),
            'invitedAt' => $failing->invitedAt, 'connectedAt' => $failing->connectedAt, 'visits' => 1, 'startedAt' => $failing->invitedAt, 'delete_status' => 'active']);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 529)]);
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame(0, LinkedinFlowAction::where('runId', $run->id)->count(), 'nothing goes out in its place');
        $this->assertTrue($run->fresh()->nextAt->gt(LinkedinSetting::now()), 'tried again later, not again and again');
        $this->assertTrue(\App\Models\LinkedinFlowEvent::where('runId', $run->id)->where('type', 'error')->exists());
    }

    public function test_the_flow_editor_offers_it_and_writes_an_example(): void
    {
        $c = $this->aiCampaign(['messageAi' => false]);
        $this->accepted($c, '1', 2);
        $this->move();
        $flowId = (int) $c->fresh()->flowId;
        $this->actingAs($this->admin())->get(route('linkedin-flows.edit', ['id' => $flowId]))->assertOk()
            ->assertSee('welcome after they accept')->assertSee('Try it');

        $this->claude('Thanks for connecting, Maria! What made you open a second branch?');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.try-ai'), ['id' => $flowId, 'kind' => 'welcome'])->assertOk()
            ->assertJsonPath('data.who', 'Maria Santos')->assertJsonPath('data.max', 600)
            ->assertJsonPath('data.text', 'Thanks for connecting, Maria! What made you open a second branch?');
        $this->assertNull(LinkedinProspect::first()->welcomeDraft, 'an example is not saved');

        LinkedinSetting::query()->update(['aiProvider' => null, 'aiApiKey' => null]);
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.try-ai'), ['id' => $flowId, 'kind' => 'welcome'])->assertStatus(422)->assertSee('so it can write the messages');
    }

    public function test_campaigns_without_a_saved_message_move_to_ai_welcomes(): void
    {
        $this->settings();
        $plain = $this->campaign(['name' => 'No message']);
        $withMessage = $this->campaign(['name' => 'Saved message', 'messageTemplateId' => $this->template('message', 'Hi {first_name}!')->id]);
        LinkedinCampaign::query()->update(['messageAi' => false]);
        $migration = require base_path('database/migrations/2026_12_02_700000_add_message_ai_to_linkedin_campaigns.php');
        $migration->down();
        $migration->up();
        $this->assertSame([1, 0], [(int) $plain->fresh()->messageAi, (int) $withMessage->fresh()->messageAi]);
        $this->assertSame(0, LinkedinWelcomeMessages::draftPending(), 'no AI set up: nothing written');
    }
}
