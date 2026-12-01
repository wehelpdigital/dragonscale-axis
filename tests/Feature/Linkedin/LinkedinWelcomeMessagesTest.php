<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinWelcomeMessages;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: "yes add the ai welcome message". The AI writes the first
 * message to each person who accepted, ahead of time; it goes out after the
 * campaign's wait, like a saved message did.
 */
class LinkedinWelcomeMessagesTest extends LinkedinTestCase
{
    private function aiCampaign(array $over = []): LinkedinCampaign
    {
        $this->settings(['commentsEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageServices' => 'We build websites for restaurants.']);

        return $this->campaign(array_merge(['messageAi' => true, 'messageDelayHours' => 4, 'searchExhausted' => true, 'notes' => 'Restaurant owners in Cebu who are growing.'], $over));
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

        // Not written yet: nothing goes out in its place.
        $this->assertNotSame('message', $this->nextTask()['type'] ?? null);
        LinkedinSetting::query()->update(['nextActionAt' => null, 'lastConnectionsCheckAt' => LinkedinSetting::now()]);
        \App\Models\LinkedinAgentTask::query()->update(['status' => 'done']);

        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame($text, $p->fresh()->welcomeDraft);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, 'just accepted their connection request') && str_contains($system, 'thank them by first name')
                && str_contains($system, 'one easy, genuine question') && str_contains($system, 'No selling') && str_contains($system, 'At most 600 characters')
                && str_contains($user, '- First name: Maria') && str_contains($user, "Their recent LinkedIn post:\nSecond branch open in Mandaue!")
                && str_contains($user, "do not repeat it):\nHi Maria, congrats on the second branch!") && str_contains($user, 'never an offer');
        });

        $task = $this->nextTask();
        $this->assertSame(['message', 'welcome', $text], [$task['type'], $task['payload']['step'], $task['payload']['text']]);
        $this->report($task['id'], true, ['conversationUrn' => 'urn:li:msg_conversation:1']);
        $this->assertSame(['messaged', $text], [$p->fresh()->status, $p->fresh()->messageText]);
    }

    public function test_not_before_the_wait_not_weeks_later_and_not_when_the_ai_fails(): void
    {
        $c = $this->aiCampaign();
        $early = $this->accepted($c, '1', 1);
        $old = $this->accepted($c, '2', 24 * 10, ['firstName' => 'Old']);
        $this->claude('Thanks for connecting, Maria! How is the new branch going?');
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertNotNull($early->fresh()->welcomeDraft, 'written ahead');
        $this->assertNull($old->fresh()->welcomeDraft, 'accepted 10 days ago: no welcome');
        LinkedinSetting::query()->update(['lastConnectionsCheckAt' => LinkedinSetting::now()]);
        $this->assertNotSame('message', $this->nextTask()['type'] ?? null, 'the 4-hour wait has not passed, and the old one gets none');

        $failing = $this->accepted($c, '3', 6, ['firstName' => 'Ben']);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 529)]);
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertStringStartsWith('ai_message_failed:', (string) $failing->fresh()->lastError);
        $this->assertSame(0, LinkedinWelcomeMessages::waiting($c, LinkedinSetting::now())->count(), 'not tried again and again');
    }

    public function test_the_campaign_editor_offers_it_and_writes_an_example(): void
    {
        $c = $this->aiCampaign(['messageAi' => false]);
        $this->accepted($c, '1', 2);
        $this->actingAs($this->admin())->get(route('linkedin-campaigns.index'))->assertOk()
            ->assertSee('A personal message by the AI for each person')->assertDontSee('You have no saved messages yet');

        $save = fn (array $over = []) => $this->actingAs($this->admin())->postJson(route('linkedin-campaigns.save'), array_merge([
            'id' => $c->id, 'name' => $c->name, 'searchMode' => 'url', 'searchUrl' => $c->searchUrl, 'maxProspects' => 300,
            'inviteTemplateId' => '', 'sendWithoutNote' => 1, 'messageTemplateId' => 'ai', 'messageDelayHours' => 4, 'followupDelayDays' => 5, 'engageMode' => 'both',
        ], $over));
        $save()->assertOk();
        $this->assertTrue((bool) $c->fresh()->messageAi);
        $this->assertNull($c->fresh()->messageTemplateId);
        $this->actingAs($this->admin())->getJson(route('linkedin-campaigns.data'))->assertOk()
            ->assertJsonPath('data.0.messageAi', true)->assertJsonPath('data.0.messageTemplate', 'Personal message by the AI');

        $this->claude('Thanks for connecting, Maria! What made you open a second branch?');
        $this->actingAs($this->admin())->postJson(route('linkedin-campaigns.ai-note'), ['id' => $c->id, 'kind' => 'message'])->assertOk()
            ->assertJsonPath('data.who', 'Maria Santos')->assertJsonPath('data.max', 600)
            ->assertJsonPath('data.note', 'Thanks for connecting, Maria! What made you open a second branch?');
        $this->assertNull(LinkedinProspect::first()->welcomeDraft, 'an example is not saved');

        LinkedinSetting::query()->update(['aiProvider' => null, 'aiApiKey' => null]);
        $save()->assertStatus(422)->assertSee('so it can write the messages');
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
