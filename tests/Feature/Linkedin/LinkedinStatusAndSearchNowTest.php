<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinCampaign;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;

/** "Why is nothing happening?" on screen, and "Search now" to try a campaign at once. */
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

        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now(), 'outreachEnabled' => false]);
        $this->assertSame('Outreach is switched off', $this->statusOf()['title']);

        LinkedinSetting::query()->update(['outreachEnabled' => true]);
        $this->assertSame('No campaign is running', $this->statusOf()['title']);

        $this->campaign();
        $this->assertSame('Running', $this->statusOf()['title']);

        // Saturday: outside Monday-to-Friday, and it says when it starts again.
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Manila'));
        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now()]);
        $status = $this->statusOf();
        $this->assertSame('Outside your active hours', $status['title']);
        $this->assertStringContainsString('Mon–Fri, 08:30–18:00', $status['detail']);
        $this->assertStringContainsString('Monday, Nov 30 at 8:30 AM', $status['detail']);
    }

    public function test_the_banner_shows_on_campaigns_and_the_dashboard(): void
    {
        $this->settings(['outreachEnabled' => false, 'agentLastSeenAt' => LinkedinSetting::now()]);
        foreach (['linkedin-campaigns.index', 'linkedin.index'] as $route) {
            $this->actingAs($this->admin())->get(route($route))->assertOk()->assertSee('Outreach is switched off');
        }
    }

    public function test_search_now_runs_one_page_at_once_even_outside_hours_and_switched_off(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false]);
        $campaign = $this->campaign(['status' => 'draft']);
        $this->travelTo(Carbon::parse('2026-11-28 10:00:00', 'Asia/Manila'));
        LinkedinSetting::query()->update(['agentLastSeenAt' => LinkedinSetting::now(), 'meSyncedAt' => LinkedinSetting::now()]);

        $this->assertNull($this->nextTask(), 'nothing on its own');
        $this->actingAs($this->admin())->postJson(route('linkedin-campaigns.search-now'), ['id' => $campaign->id])
            ->assertOk()->assertJsonPath('success', true);

        $task = $this->nextTask();
        $this->assertSame('search', $task['type']);
        $this->assertSame($campaign->id, $task['payload']['campaignId']);
        $this->report($task['id'], true, ['items' => [['profileId' => 'ACoAAAaaaaaaaaa1', 'name' => 'Maria Santos', 'headline' => 'Owner', 'distance' => 'DISTANCE_2']], 'hasMore' => true]);
        $this->assertSame(1, LinkedinProspect::count());

        $this->skipPause();
        $this->assertNull($this->nextTask(), 'only the one page asked for');
    }

    public function test_search_now_restarts_a_search_that_ended_with_nobody(): void
    {
        $this->settings();
        $campaign = $this->campaign(['searchExhausted' => true, 'nextSearchPage' => 2]);
        $this->actingAs($this->admin())->postJson(route('linkedin-campaigns.search-now'), ['id' => $campaign->id])->assertOk();
        $task = $this->nextTask();
        $this->assertSame('search', $task['type']);
        $this->assertSame(1, $task['payload']['page']);
        $this->assertFalse($campaign->fresh()->searchExhausted);
    }

    public function test_search_now_is_refused_without_the_extension_or_past_the_daily_limit(): void
    {
        $admin = $this->admin();
        LinkedinSetting::forAdmin($admin->id);
        $campaign = $this->campaign();
        $this->actingAs($admin)->postJson(route('linkedin-campaigns.search-now'), ['id' => $campaign->id])->assertStatus(422);

        $this->settings(['dailySearchLimit' => 1]);
        \App\Models\LinkedinAgentTask::create(['usersId' => $admin->id, 'type' => 'search', 'status' => 'failed', 'leasedAt' => LinkedinSetting::now(), 'delete_status' => 'active']);
        $this->actingAs($admin)->postJson(route('linkedin-campaigns.search-now'), ['id' => $campaign->id])
            ->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_an_unreadable_search_does_not_end_the_campaign(): void
    {
        $this->settings(['commentsEnabled' => false]);
        $campaign = $this->campaign();
        $task = $this->nextTask();
        $this->assertSame('search', $task['type']);
        $this->report($task['id'], false, [], ['code' => 'search_unreadable', 'message' => 'LinkedIn\'s search could not be read']);

        $campaign->refresh();
        $this->assertFalse($campaign->searchExhausted);
        $this->assertSame(1, $campaign->nextSearchPage, 'the same page is tried again later');
        $this->assertSame('The last step failed', $this->statusOf()['title']);
        $this->assertStringContainsString('could not be read', $this->statusOf()['detail']);
    }
}
