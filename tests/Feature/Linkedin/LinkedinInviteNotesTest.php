<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinInviteNotes;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: "i think its better to create a good introduction that is
 * personalized like i like your this or that using ai for each user to
 * connect." The AI writes each connect note for the person, ahead of time.
 */
class LinkedinInviteNotesTest extends LinkedinTestCase
{
    private function aiCampaign(array $over = []): LinkedinCampaign
    {
        $this->settings(['commentsEnabled' => false, 'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageServices' => 'We build websites for restaurants.']);

        // The search is done, so the planner has nothing else to do while a request waits for its note.
        return $this->campaign(array_merge(['inviteAi' => true, 'searchExhausted' => true, 'notes' => 'Restaurant owners in Cebu who are growing.'], $over));
    }

    private function prospect(LinkedinCampaign $c, string $id, array $over = []): LinkedinProspect
    {
        return LinkedinProspect::create(array_merge(['usersId' => $this->admin()->id, 'campaignId' => $c->id, 'profileId' => 'ACoAANote' . $id,
            'firstName' => 'Maria', 'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill', 'companyName' => 'Santos Grill',
            'location' => 'Cebu City', 'status' => 'new', 'delete_status' => 'active'], $over));
    }

    private function claude(string ...$texts): void
    {
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    public function test_the_note_is_written_for_the_person_ahead_and_sent_with_the_request(): void
    {
        $c = $this->aiCampaign();
        $p = $this->prospect($c, '1');
        LinkedinEngagement::create(['usersId' => $this->admin()->id, 'campaignId' => $c->id, 'prospectId' => $p->id, 'activityUrn' => 'urn:li:activity:1',
            'postText' => 'Second branch open in Mandaue!', 'postedAt' => LinkedinSetting::now()->subDay(), 'status' => 'skipped', 'delete_status' => 'active']);
        $note = 'Hi Maria, congrats on the second Santos Grill branch in Mandaue! I help Cebu restaurants online and would love to connect.';
        $this->claude($note);

        // Not written yet: the request waits instead of going without a note.
        $this->assertNull($this->nextTask());

        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertSame($note, $p->fresh()->inviteNote);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, 'At most 200 characters') && str_contains($system, 'greet them by first name') && str_contains($system, 'No selling')
                && str_contains($user, '- First name: Maria') && str_contains($user, '- Business: Santos Grill') && str_contains($user, '- Location: Cebu City')
                && str_contains($user, "Their recent LinkedIn post:\nSecond branch open in Mandaue!") && str_contains($user, 'Restaurant owners in Cebu')
                && str_contains($user, 'do not pitch it');
        });

        $task = $this->nextTask();
        $this->assertSame(['invite', $note], [$task['type'], $task['payload']['note']]);
        $this->report($task['id'], true, ['invitationId' => '123']);
        $this->assertSame(['invited', $note], [$p->fresh()->status, $p->fresh()->inviteNote]);
    }

    public function test_a_long_note_is_cut_to_whole_sentences_within_200_characters(): void
    {
        $c = $this->aiCampaign();
        $p = $this->prospect($c, '1');
        $this->claude('Hi Maria, your post about the second branch made my day. ' . str_repeat('It is clear how much care goes into Santos Grill every single day. ', 4));
        $this->artisan('linkedin:run')->assertSuccessful();
        $note = (string) $p->fresh()->inviteNote;
        $this->assertLessThanOrEqual(200, mb_strlen($note));
        $this->assertStringEndsWith('.', $note);
    }

    public function test_no_notes_are_written_while_linkedin_takes_none_and_a_failed_one_does_not_hold_the_request(): void
    {
        $c = $this->aiCampaign();
        $p = $this->prospect($c, '1');
        LinkedinSetting::query()->update(['notesBlockedUntil' => LinkedinSetting::now()->addDays(3)]);
        Http::fake();
        $this->artisan('linkedin:run')->assertSuccessful();
        Http::assertNothingSent();
        $task = $this->nextTask();
        $this->assertSame(['invite', ''], [$task['type'], $task['payload']['note']], 'notes blocked: it goes without one');
        $this->report($task['id'], true, []);

        // (The connection check the first request makes due is not what this test is about.)
        LinkedinSetting::query()->update(['notesBlockedUntil' => null, 'lastConnectionsCheckAt' => LinkedinSetting::now()]);
        $q = $this->prospect($c, '2', ['firstName' => 'Ben']);
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'overloaded']], 529)]);
        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertStringStartsWith('ai_note_failed:', (string) $q->fresh()->lastError);
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame(['invite', $q->profileId, ''], [$task['type'], $task['payload']['profileId'], $task['payload']['note']]);
    }

    public function test_the_campaign_editor_offers_it_and_writes_an_example(): void
    {
        $c = $this->aiCampaign(['inviteAi' => false]);
        $this->prospect($c, '1');
        $this->actingAs($this->admin())->get(route('linkedin-campaigns.index'))->assertOk()
            ->assertSee('A personal note by the AI for each person')->assertDontSee('You have no saved connect notes');

        $save = fn (array $over = []) => $this->actingAs($this->admin())->postJson(route('linkedin-campaigns.save'), array_merge([
            'id' => $c->id, 'name' => $c->name, 'searchMode' => 'url', 'searchUrl' => $c->searchUrl, 'maxProspects' => 300,
            'inviteTemplateId' => 'ai', 'sendWithoutNote' => 1, 'messageDelayHours' => 4, 'followupDelayDays' => 5, 'engageMode' => 'both',
        ], $over));
        $save()->assertOk();
        $this->assertTrue((bool) $c->fresh()->inviteAi);
        $this->assertNull($c->fresh()->inviteTemplateId);
        $this->actingAs($this->admin())->getJson(route('linkedin-campaigns.data'))->assertOk()
            ->assertJsonPath('data.0.inviteAi', true)->assertJsonPath('data.0.inviteTemplate', 'Personal note by the AI');

        $this->claude('Hi Maria, love what Santos Grill is doing in Cebu. Would be great to connect!');
        $this->actingAs($this->admin())->postJson(route('linkedin-campaigns.ai-note'), ['id' => $c->id])->assertOk()
            ->assertJsonPath('data.who', 'Maria Santos')->assertJsonPath('data.note', 'Hi Maria, love what Santos Grill is doing in Cebu. Would be great to connect!');
        $this->assertNull(LinkedinProspect::first()->inviteNote, 'an example is not saved');

        // Without AI it cannot be chosen.
        LinkedinSetting::query()->update(['aiProvider' => null, 'aiApiKey' => null]);
        $save()->assertStatus(422)->assertSee('Set up the AI');
    }

    public function test_campaigns_without_a_saved_note_move_to_ai_notes(): void
    {
        $this->settings();
        $plain = $this->campaign(['name' => 'No note']);
        $withNote = $this->campaign(['name' => 'Saved note', 'inviteTemplateId' => $this->template('invite_note', 'Hi {first_name}!')->id]);
        LinkedinCampaign::query()->update(['inviteAi' => false]);
        $migration = require base_path('database/migrations/2026_12_02_500000_add_invite_ai_to_linkedin_campaigns.php');
        $migration->down();
        $migration->up();
        $this->assertSame([1, 0], [(int) $plain->fresh()->inviteAi, (int) $withNote->fresh()->inviteAi]);
        $this->assertSame(0, LinkedinInviteNotes::draftPending(), 'no AI set up: nothing written');
    }
}
