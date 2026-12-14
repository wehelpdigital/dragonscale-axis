<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;

/**
 * "Check who accepted" (Flows, Prospects; asked for on 2026-12-02 on Campaigns): the
 * extension reads the newest connections at once, whatever the hours, page
 * after page while they are newer than the oldest invite still waiting, and
 * marks everyone who accepted. The page shows how it went.
 */
class LinkedinCheckAcceptedTest extends LinkedinTestCase
{
    private int $n = 0;

    private function invited(int $daysAgo): LinkedinProspect
    {
        $n = ++$this->n;

        return LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $this->campaign()->id, 'profileId' => 'ACoAAWait' . str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'firstName' => 'Person', 'lastName' => (string) $n, 'status' => 'invited', 'invitedAt' => LinkedinSetting::now()->subDays($daysAgo), 'delete_status' => 'active']);
    }

    /** A page of connections as the extension sends it: $who accepted first, then others, the oldest connected $oldestDaysAgo days ago. */
    private function page(array $who, int $size, int $oldestDaysAgo): array
    {
        $items = [];
        foreach ($who as $p) {
            $items[] = ['profileId' => $p->profileId, 'firstName' => 'Person', 'connectedAt' => LinkedinSetting::now()->subHour()->getTimestampMs()];
        }
        for ($i = count($items); $i < $size; $i++) {
            $items[] = ['profileId' => 'ACoAAOther' . $size . 'x' . $i, 'firstName' => 'Someone', 'connectedAt' => LinkedinSetting::now()->subDays($i === $size - 1 ? $oldestDaysAgo : 1)->getTimestampMs()];
        }

        return ['items' => $items];
    }

    public function test_it_reads_page_after_page_until_older_than_the_oldest_waiting_invite(): void
    {
        $this->settings(['outreachEnabled' => false, 'activeFrom' => '00:00', 'activeTo' => '00:01']); // switched off and outside the hours: it still checks
        $a = $this->invited(2);
        $b = $this->invited(10);
        $c = $this->invited(20);

        $this->actingAs($this->admin())->postJson(route('linkedin-check-accepted'))->assertOk()->assertJsonPath('data.waiting', 3);
        $this->actingAs($this->admin())->getJson(route('linkedin-check-accepted.status'))->assertOk()->assertJsonPath('data.running', true);

        $task = $this->nextTask();
        $this->assertSame(['check_connections', 0, true, 5], [$task['type'], $task['payload']['start'], $task['payload']['manual'], $task['payload']['pagesLeft']]);
        // a full page, all newer than the oldest invite (20 days): the next page is read too
        $this->report($task['id'], true, $this->page([$a], 40, 5));
        $this->assertSame('connected', $a->fresh()->status);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame(['check_connections', 40, 4], [$task['type'], $task['payload']['start'], $task['payload']['pagesLeft']]);
        // older than the oldest invite: nobody further back can have accepted, so it stops
        $this->report($task['id'], true, $this->page([$b], 40, 30));
        $this->skipPause();
        $this->assertNotSame('check_connections', $this->nextTask()['type'] ?? null);

        $this->actingAs($this->admin())->getJson(route('linkedin-check-accepted.status'))->assertOk()
            ->assertJsonPath('data.running', false)
            ->assertJsonPath('data.result.found', 2)
            ->assertJsonPath('data.result.read', 80)
            ->assertJsonPath('data.result.waiting', 1);
        $this->assertSame(['connected', 'connected', 'invited'], [$a->fresh()->status, $b->fresh()->status, $c->fresh()->status]);
    }

    public function test_a_short_page_is_the_last_and_a_failure_is_shown(): void
    {
        $this->settings();
        $this->invited(3);
        $this->actingAs($this->admin())->postJson(route('linkedin-check-accepted'))->assertOk();
        $task = $this->nextTask();
        $this->report($task['id'], true, $this->page([], 12, 1));
        $this->actingAs($this->admin())->getJson(route('linkedin-check-accepted.status'))->assertOk()
            ->assertJsonPath('data.running', false)->assertJsonPath('data.result.found', 0)->assertJsonPath('data.result.read', 12);

        $this->actingAs($this->admin())->postJson(route('linkedin-check-accepted'))->assertOk();
        $this->skipPause();
        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'bad_query', 'message' => 'Connections could not be read.']);
        $this->actingAs($this->admin())->getJson(route('linkedin-check-accepted.status'))->assertOk()
            ->assertJsonPath('data.running', false)->assertJsonPath('data.result.error', 'Connections could not be read.');
    }

    public function test_it_says_why_when_there_is_nothing_to_check(): void
    {
        $this->settings(['agentTokenHash' => null]);
        $this->actingAs($this->admin())->postJson(route('linkedin-check-accepted'))->assertStatus(422)->assertSee('Connect the Chrome extension first');

        $this->settings();
        $this->actingAs($this->admin())->postJson(route('linkedin-check-accepted'))->assertStatus(422)->assertSee('Nobody invited in the last 60 days is still waiting');
    }

    public function test_people_waiting_in_a_flow_move_on_when_the_check_finds_them(): void
    {
        $this->settings(['commentsEnabled' => false]);
        // One waiting from a flow's LinkedIn search (in Prospects) and one a flow invited from the contacts (not in Prospects).
        $campaign = $this->campaign(['searchExhausted' => true]);
        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id,
            'profileId' => 'ACoAAWaitFlow01', 'firstName' => 'Maria', 'status' => 'invited', 'invitedAt' => LinkedinSetting::now()->subDays(4), 'delete_status' => 'active']);
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
        $flow = \App\Models\LinkedinFlow::findOrFail($campaign->fresh()->flowId);
        $run = \App\Models\LinkedinFlowRun::where('prospectId', $p->id)->sole();
        $this->assertSame('a1', $run->currentNodeId);
        $contact = \App\Models\LinkedinFlowRun::create(['usersId' => $this->admin()->id, 'flowId' => $flow->id, 'profileId' => 'ACoAAWaitFlow02',
            'activeKey' => \App\Models\LinkedinFlowRun::key($this->admin()->id, 'ACoAAWaitFlow02'), 'source' => 'contacts', 'name' => 'Ana Cruz',
            'status' => 'active', 'currentNodeId' => 'a1', 'currentKind' => 'wait_accept', 'nodeEnteredAt' => LinkedinSetting::now()->subDays(2),
            'nextAt' => LinkedinSetting::now()->addDays(5), 'invitedAt' => LinkedinSetting::now()->subDays(2), 'startedAt' => LinkedinSetting::now()->subDays(2),
            'delete_status' => 'active']);

        $this->actingAs($this->admin())->postJson(route('linkedin-check-accepted'))->assertOk()->assertJsonPath('data.waiting', 2);
        $task = $this->nextTask();
        $this->assertSame('check_connections', $task['type']);
        $items = [['profileId' => 'ACoAAWaitFlow01', 'firstName' => 'Maria', 'connectedAt' => LinkedinSetting::now()->subHour()->getTimestampMs()],
            ['profileId' => 'ACoAAWaitFlow02', 'firstName' => 'Ana', 'connectedAt' => LinkedinSetting::now()->subHour()->getTimestampMs()]];
        $this->report($task['id'], true, ['items' => $items]);
        $this->actingAs($this->admin())->getJson(route('linkedin-check-accepted.status'))->assertOk()
            ->assertJsonPath('data.result.found', 2)->assertJsonPath('data.result.waiting', 0);

        $this->runFlows();
        foreach ([$run, $contact] as $r) {
            $r->refresh();
            $this->assertNotNull($r->connectedAt);
            $this->assertNotSame('a1', $r->currentNodeId, 'past "wait until they accept"');
        }
        $this->assertSame('connected', $p->fresh()->status);
    }

    public function test_flows_and_prospects_have_the_button(): void
    {
        $this->settings();
        // the buttons sit on the left, in one row under the page's heading; the last check's note goes under the row
        // (2026-12-02: a long note under a right-aligned button left a big gap on its left)
        foreach (['linkedin-flows.index' => 'id="newFlow"', 'linkedin-prospects.index' => 'id="liExport"'] as $page => $other) {
            $this->actingAs($this->admin())->get(route($page))->assertOk()
                ->assertSee('id="liCheckAccepted"', false)->assertSee(json_encode(route('linkedin-check-accepted')), false)->assertSee("on('li:accepted'", false)
                ->assertSeeInOrder(['card-title', 'id="liCheckAccepted"', $other, 'id="liAcceptedNote"'], false)
                ->assertDontSee('justify-content-between align-items-start gap-2 mb-3', false);
        }
    }
}
