<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;

/**
 * "Why is nothing happening?" on screen, and "Search now" to try a flow's LinkedIn search at once
 * (a campaign's Search now before 2026-12-15).
 */
class LinkedinStatusAndSearchNowTest extends LinkedinTestCase
{
    private function statusOf(): array
    {
        return LinkedinPlanner::status(LinkedinSetting::first()->fresh());
    }

    public function test_the_status_names_what_stops_the_outreach(): void
    {
        $admin = $this->admin();
        $s = LinkedinSetting::forAdmin($admin->id);
        $this->assertSame('The Chrome extension is not connected yet', LinkedinPlanner::status($s)['title']);

        $this->settings(['agentLastSeenAt' => null]);
        $this->assertSame('The Chrome extension has not checked in yet', $this->statusOf()['title']);

        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now()->subMinutes(30)]);
        $this->assertStringStartsWith('The extension last checked in', $this->statusOf()['title']);

        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now()]);
        $this->assertSame('No flow is on', $this->statusOf()['title']);
        $this->assertSame('flows', $this->statusOf()['link']);

        $flow = $this->searchFlow(['status' => 'paused']);
        $this->assertSame('No flow is on', $this->statusOf()['title'], 'a paused campaign became a flow that is off');
        $flow->update(['status' => 'on']);
        $this->assertSame('Running', $this->statusOf()['title']);
        // The comment flow alone also runs (the move made it off, as Engage was).
        $flow->update(['status' => 'off']);
        $this->postsFlow()->update(['status' => 'on']);
        $this->assertSame('Running', $this->statusOf()['title']);

        // Saturday: outside Monday-to-Friday, and it says when it starts again.
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Manila'));
        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now()]);
        $status = $this->statusOf();
        $this->assertSame('Outside your active hours', $status['title']);
        $this->assertStringContainsString('Mon–Fri, 08:30–18:00', $status['detail']);
        $this->assertStringContainsString('Monday, Nov 30 at 8:30 AM', $status['detail']);
    }

    public function test_the_banner_shows_on_flows_and_the_dashboard(): void
    {
        $this->settings(['agentLastSeenAt' => LinkedinSetting::now()]);
        foreach (['linkedin-flows.index', 'linkedin.index'] as $route) {
            $this->actingAs($this->admin())->get(route($route))->assertOk()->assertSee('No flow is on')->assertSee('Switch a flow on there');
        }
    }

    public function test_search_now_runs_one_page_at_once_even_outside_hours_and_switched_off(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $flow = $this->searchFlow(['status' => 'draft']);
        $this->assertFalse($flow->isOn());
        $search = LinkedinCampaign::where('flowId', $flow->id)->sole();
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Manila'));
        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now(), 'meSyncedAt' => LinkedinSetting::now()]);

        $this->assertNull($this->nextTask(), 'nothing on its own');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.search-now'), ['id' => $flow->id])
            ->assertOk()->assertJsonPath('success', true);

        $task = $this->nextTask();
        $this->assertSame('search', $task['type']);
        $this->assertSame($search->id, $task['payload']['campaignId']);
        $this->assertTrue($task['payload']['test']);
        $this->report($task['id'], true, ['items' => [['profileId' => 'ACoAAAaaaaaaaaa1', 'name' => 'Maria Santos', 'headline' => 'Owner', 'distance' => 'DISTANCE_2']], 'hasMore' => true]);
        $this->assertSame(1, LinkedinProspect::count());

        $this->skipPause();
        $this->assertNull($this->nextTask(), 'only the one page asked for');
    }

    public function test_search_now_restarts_a_search_that_ended_with_nobody(): void
    {
        $this->settings();
        $flow = $this->searchFlow(['searchExhausted' => true, 'nextSearchPage' => 2]);
        $campaign = LinkedinCampaign::where('flowId', $flow->id)->sole();
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.search-now'), ['id' => $flow->id])->assertOk();
        $task = $this->taskOf('search');
        $this->assertSame('search', $task['type']);
        $this->assertSame(1, $task['payload']['page']);
        $this->assertFalse($campaign->fresh()->searchExhausted);
    }

    public function test_search_now_is_refused_without_the_extension_or_past_the_daily_limit(): void
    {
        $admin = $this->admin();
        LinkedinSetting::forAdmin($admin->id);
        $flow = $this->searchFlow();
        $this->actingAs($admin)->postJson(route('linkedin-flows.search-now'), ['id' => $flow->id])->assertStatus(422)
            ->assertJsonPath('message', 'Connect the Chrome extension first (Settings > Chrome extension): it is what reads LinkedIn.');

        $this->settings(['dailySearchLimit' => 1]);
        \App\Models\LinkedinAgentTask::create(['usersId' => $admin->id, 'type' => 'search', 'status' => 'failed', 'leasedAt' => LinkedinSetting::now(), 'delete_status' => 'active']);
        $this->actingAs($admin)->postJson(route('linkedin-flows.search-now'), ['id' => $flow->id])
            ->assertStatus(422)->assertJsonPath('success', false);

        // Not for a flow without a search, nor the comment flow, nor someone else's flow.
        $this->actingAs($admin)->postJson(route('linkedin-flows.search-now'), ['id' => $this->postsFlow()->id])->assertNotFound();
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->postJson(route('linkedin-flows.search-now'), ['id' => $flow->id])->assertNotFound();
    }

    public function test_an_unreadable_search_does_not_end_the_flows_search(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $flow = $this->searchFlow();
        $campaign = LinkedinCampaign::where('flowId', $flow->id)->sole();
        $task = $this->taskOf('search');
        $this->assertSame('search', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'search_unreadable', 'message' => 'LinkedIn\'s search could not be read']);

        $campaign->refresh();
        $this->assertFalse($campaign->searchExhausted);
        $this->assertSame(1, $campaign->nextSearchPage, 'the same page is tried again later');
        $this->assertSame('The last step failed', $this->statusOf()['title']);
        $this->assertStringContainsString('could not be read', $this->statusOf()['detail']);
        $this->assertTrue($flow->fresh()->isOn(), 'the flow stays on');
    }
}
