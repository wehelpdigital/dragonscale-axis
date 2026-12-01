<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;

/**
 * 2026-12-02: "Check posts now" on LinkedIn > Engage looks at a few target
 * customers' recent posts at once, whatever the hours and today's plan; the
 * comments written for them still wait for today's planned times.
 */
class LinkedinEngageCheckNowTest extends LinkedinTestCase
{
    private function people(int $count, string $mode = 'after'): void
    {
        $campaign = $this->campaign(['engageMode' => $mode]);
        for ($i = 1; $i <= $count; $i++) {
            LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAddddddddd' . $i, 'firstName' => 'Person',
                'lastName' => (string) $i, 'status' => 'connected', 'connectedAt' => LinkedinSetting::now()->subDays(3), 'delete_status' => 'active']);
        }
    }

    private function checkNow()
    {
        return $this->actingAs($this->admin())->postJson(route('linkedin-engage.check-now'));
    }

    public function test_it_looks_now_even_at_night_with_nothing_planned_and_stops_after_the_asked_number(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true, 'dailyPostChecks' => 30]);
        $this->openPlan(0, 0);
        $this->people(7);
        $this->travelTo(Carbon::parse('2026-11-25 22:30:00', 'Asia/Manila')); // outside the active hours

        $this->checkNow()->assertOk()->assertJsonPath('data.count', LinkedinPlanner::ENGAGE_NOW_PROFILES)->assertSee('Comments still go out at today');
        $this->checkNow()->assertOk()->assertSee('Already on it: 5 more people');

        $seen = [];
        for ($i = 0; $i < LinkedinPlanner::ENGAGE_NOW_PROFILES; $i++) {
            $task = $this->nextTask();
            $this->assertSame('fetch_profile_posts', $task['type'] ?? null, 'check ' . ($i + 1));
            $seen[] = $task['payload']['profileId'];
            $this->report($task['id'], true, ['items' => [['activityUrn' => 'urn:li:activity:' . (500 + $i),
                'text' => 'We just opened our second branch in Cebu after three years of saving up. Thank you to everyone!',
                'postedAt' => LinkedinSetting::now()->subDay()->getTimestampMs()]]]);
            $this->assertNull($this->nextTask(), 'the usual pause between steps');
            $this->skipPause();
        }
        $this->assertCount(5, array_unique($seen), 'a different person each time');
        $this->assertSame(5, LinkedinEngagement::count());
        $this->assertNull($this->nextTask(), 'done: back to the hours and the plan');
    }

    public function test_it_never_goes_past_the_profiles_a_day_or_the_people_there_are(): void
    {
        $this->settings(['engageEnabled' => false, 'dailyPostChecks' => 2]);
        $this->people(3);
        $this->checkNow()->assertOk()->assertJsonPath('data.count', 2)->assertSee('Engage is switched off');
    }

    public function test_it_says_what_is_missing(): void
    {
        $this->settings(['engageEnabled' => true]);
        $this->checkNow()->assertStatus(422)->assertSee('No running campaign is set to comment');

        $this->people(1);
        LinkedinProspect::query()->update(['postsCheckedAt' => LinkedinSetting::now()->subDay()]);
        $this->checkNow()->assertStatus(422)->assertSee('looked at in the last 5 days');

        LinkedinProspect::query()->update(['postsCheckedAt' => null]);
        LinkedinSetting::query()->update(['dailyPostChecks' => 0]);
        $this->checkNow()->assertStatus(422)->assertSee('profile checks are used up');

        LinkedinSetting::query()->update(['agentTokenHash' => null]);
        $this->checkNow()->assertStatus(422)->assertSee('Connect the Chrome extension first');
    }

    public function test_the_engage_page_has_the_button(): void
    {
        $this->settings();
        $this->actingAs($this->admin())->get(route('linkedin-engage.index'))->assertOk()
            ->assertSee('Check posts now')->assertSee('linkedin-engage-check-now', false);
    }
}
