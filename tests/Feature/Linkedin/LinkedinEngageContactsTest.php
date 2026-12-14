<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinContact;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-02: "if post can't find anything to comment on in the prospect list,
 * then next step is to search for current contacts just to increase
 * engagement", and "make sure that ai personalizes the user".
 */
class LinkedinEngageContactsTest extends LinkedinTestCase
{
    private function engageOn(array $over = []): void
    {
        $this->settings(array_merge(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true,
            'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageApproval' => 'review', 'dailyPostChecks' => 30], $over));
    }

    private function contact(string $id, string $first, array $over = []): LinkedinContact
    {
        return LinkedinContact::create(array_merge(['usersId' => $this->admin()->id, 'profileId' => 'ACoAAContact' . $id, 'publicId' => 'contact-' . $id,
            'firstName' => $first, 'lastName' => 'Reyes', 'headline' => 'Founder at Reyes Bakery', 'delete_status' => 'active'], $over));
    }

    private function freshPost(string $urn): array
    {
        return ['activityUrn' => $urn, 'text' => 'Our bakery turns ten this week. Ten years of 4 AM starts and the best regulars in Pasig!',
            'postedAt' => LinkedinSetting::now()->subDay()->getTimestampMs()];
    }

    public function test_the_connection_check_keeps_the_newest_connections(): void
    {
        $this->engageOn(['outreachEnabled' => true]);
        $campaign = $this->campaign();
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAwaiting1', 'status' => 'invited',
            'invitedAt' => LinkedinSetting::now()->subDay(), 'delete_status' => 'active']);
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run(); // its flow waits for them to accept
        LinkedinSetting::query()->update(['lastConnectionsCheckAt' => null]);

        $task = $this->taskOf('check_connections');
        $this->assertSame('check_connections', $task['type']);
        $this->report($task['id'], true, ['items' => [
            ['profileId' => 'ACoAAContactA1', 'publicId' => 'ana', 'firstName' => 'Ana', 'lastName' => 'Cruz', 'headline' => 'Owner at Cruz Cafe'],
            ['profileId' => 'ACoAAMeMeMeMeMe1', 'firstName' => 'Rey'], // me
        ]]);
        $this->assertSame(['Ana'], LinkedinContact::pluck('firstName')->all());
    }

    public function test_with_no_prospect_free_it_comments_on_a_connections_post_made_personal(): void
    {
        $this->engageOn();
        $this->contact('1', 'Liza');
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Ten years, Liza! Those 4 AM starts clearly paid off for Reyes Bakery.']], 'stop_reason' => 'end_turn'])]);

        $task = $this->nextTask();
        $this->assertSame('fetch_profile_posts', $task['type']);
        $this->assertSame('ACoAAContact1', $task['payload']['profileId']);
        $this->report($task['id'], true, ['items' => [$this->freshPost('urn:li:activity:901')]]);

        $e = LinkedinEngagement::first();
        $this->assertNotNull($e->contactId);
        $this->assertNull($e->campaignId);
        $this->assertSame('Liza Reyes', $e->authorName);
        $this->assertNotNull(LinkedinContact::first()->postsCheckedAt);

        $this->artisan('linkedin:run')->assertSuccessful();
        $this->assertStringStartsWith('Ten years, Liza!', $e->fresh()->commentText);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];
            $user = (string) $r['messages'][0]['content'];

            return str_contains($system, 'one of their own LinkedIn connections') && str_contains($system, 'Make it personal to the poster')
                && str_contains($system, 'use their first name once') && str_contains($user, '- First name: Liza')
                && str_contains($user, '- Business: Reyes Bakery') && str_contains($user, "Their post:\nOur bakery turns ten");
        });

        // Approved and posted: that connection rests 10 days.
        $e->update(['status' => 'queued']);
        $this->skipPause();
        $this->openPlan(0, 5);
        $post = $this->nextTask();
        $this->assertSame('comment_post', $post['type']);
        $this->report($post['id'], true, ['commentUrn' => 'urn:li:comment:(urn:li:activity:901,1)']);
        $this->assertNotNull(LinkedinContact::first()->lastEngagedAt);

        // The Engage list says it is a connection.
        $this->actingAs($this->admin())->getJson(route('linkedin-flows.comments-data', ['tab' => 'commented']))->assertOk()->assertJsonPath('data.engagements.0.contact', true);
    }

    public function test_prospects_come_first_and_a_connection_in_a_campaign_follows_its_campaign(): void
    {
        $this->engageOn();
        $campaign = $this->campaign(['engageMode' => 'both']);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAContact1', 'firstName' => 'Liza',
            'status' => 'invited', 'delete_status' => 'active']);
        $this->contact('1', 'Liza'); // the same person: left to the campaign
        $this->contact('2', 'Marco');

        $first = $this->nextTask();
        $this->assertSame('ACoAAContact1', $first['payload']['profileId']);
        $this->assertArrayHasKey('prospectId', $first['payload'], 'the campaign person first');
        $this->report($first['id'], true, ['items' => []]);
        $this->skipPause();

        $second = $this->nextTask();
        $this->assertSame(['ACoAAContact2', LinkedinContact::where('firstName', 'Marco')->value('id')], [$second['payload']['profileId'], $second['payload']['contactId']]);
    }

    public function test_switched_off_it_stays_with_the_campaigns(): void
    {
        $this->engageOn(['engageContacts' => false]);
        $this->contact('1', 'Liza');
        $this->assertNull($this->nextTask());
        $this->actingAs($this->admin())->postJson(route('linkedin-settings.save'), ['section' => 'engage', 'engageContacts' => 1])->assertOk();
        $this->assertTrue((bool) LinkedinSetting::first()->engageContacts);
        $this->assertSame('fetch_profile_posts', $this->nextTask()['type'] ?? null);
    }

    public function test_the_new_extension_reads_all_connections_page_by_page_and_the_old_one_does_not(): void
    {
        $this->engageOn();
        $this->assertNull($this->nextTask(), 'version 1.0.0 cannot page through the list');

        $this->agentVersion = '1.2.0';
        LinkedinSetting::query()->update(['agentVersion' => '1.2.0']);
        $page = fn (int $from, int $n) => array_map(fn ($i) => ['profileId' => 'ACoAAContactP' . $i, 'firstName' => 'Person' . $i], range($from, $from + $n - 1));

        $task = $this->nextTask();
        $this->assertSame(['read_contacts', 0, 40], [$task['type'], $task['payload']['start'], $task['payload']['count']]);
        // A page of connections who all already rest: the next page is read.
        $this->report($task['id'], true, ['items' => $page(1, 40), 'start' => 0]);
        LinkedinContact::query()->update(['postsCheckedAt' => LinkedinSetting::now()->subDay()]);
        $this->assertSame(40, (int) LinkedinSetting::first()->contactsStart);
        $this->skipPause();

        $task = $this->nextTask();
        $this->assertSame(['read_contacts', 40], [$task['type'], $task['payload']['start']]);
        $this->report($task['id'], true, ['items' => $page(41, 12), 'start' => 40]);
        $s = LinkedinSetting::first();
        $this->assertSame(0, (int) $s->contactsStart, 'a short page is the end of the list');
        $this->assertNotNull($s->contactsSyncedAt);
        $this->assertSame(52, LinkedinContact::count());
        $this->skipPause();

        // The new ones are looked at; once all rest and the list was read this week, nothing more.
        $this->assertSame('fetch_profile_posts', $this->nextTask()['type']);
        LinkedinContact::query()->update(['postsCheckedAt' => LinkedinSetting::now()->subDay(), 'lockedUntil' => null]);
        \App\Models\LinkedinAgentTask::query()->update(['status' => 'done']);
        $this->skipPause();
        $this->assertNull($this->nextTask());
    }

    public function test_check_posts_now_works_with_connections_alone(): void
    {
        $this->engageOn();
        $this->contact('1', 'Liza');
        $this->contact('2', 'Marco');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-now'))->assertOk()->assertJsonPath('data.count', 2)
            ->assertSee('your prospects first, then your connections');
        $this->assertSame('fetch_profile_posts', $this->nextTask()['type']);

        // The comment flow's page shows the switch and how many connections are known, and asks for the new extension.
        $flow = $this->postsFlow();
        $this->actingAs($this->admin())->get(route('linkedin-flows.edit', ['id' => $flow->id]))->assertOk()
            ->assertSee('comment on my connections', false)->assertSee('it cannot read your feed or all your connections');
        $this->assertStringContainsString('2 of your connections known so far',
            $this->actingAs($this->admin())->getJson(route('linkedin-flows.get', ['id' => $flow->id]))->assertOk()->json('data.stats.nodes.p1.text'));
    }

    public function test_campaign_comments_are_personal_too(): void
    {
        $this->engageOn();
        $campaign = $this->campaign(['engageMode' => 'both']);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAProspect1', 'firstName' => 'Maria',
            'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill', 'companyName' => 'Santos Grill', 'location' => 'Cebu City',
            'status' => 'invited', 'delete_status' => 'active']);
        LinkedinEngagement::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'prospectId' => $p->id, 'activityUrn' => 'urn:li:activity:77',
            'postText' => 'Second branch open!', 'authorName' => 'Maria Santos', 'status' => 'held', 'delete_status' => 'active']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Congratulations, Maria!']], 'stop_reason' => 'end_turn'])]);

        \App\Services\Linkedin\LinkedinEngage::draftPending();
        Http::assertSent(fn (Request $r) => str_contains((string) $r['system'], 'a potential customer they want to get to know (not connected yet)')
            && str_contains((string) $r['messages'][0]['content'], '- First name: Maria')
            && str_contains((string) $r['messages'][0]['content'], '- Location: Cebu City')
            && str_contains((string) $r['messages'][0]['content'], '- Business: Santos Grill'));
    }
}
