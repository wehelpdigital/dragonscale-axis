<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinPost;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinDailyPlan;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class LinkedinEngageAndPlanTest extends LinkedinTestCase
{
    // ------------------------------------------------------------------
    // The random daily plan
    // ------------------------------------------------------------------

    public function test_the_daily_plan_is_random_but_inside_the_limits_and_hours(): void
    {
        $s = $this->settings(['dailyInviteLimit' => 20, 'dailyCommentMin' => 2, 'dailyCommentMax' => 6]);
        // A search flow and the comment flow on (connect requests and comments are planned only for flows that are on).
        $this->searchFlow();
        $this->postsFlow()->update(['status' => 'on']);
        \App\Services\Linkedin\Flows\LinkedinFlows::syncEngage($s->usersId);
        $s = $s->fresh();
        $s->forceFill(['dailyPlan' => null])->save();
        $this->travelTo(Carbon::parse('2026-11-25 06:00:00', 'Asia/Manila'));

        $seenCounts = [];
        for ($i = 0; $i < 25; $i++) {
            LinkedinSetting::query()->update(['dailyPlan' => null]);
            $plan = LinkedinDailyPlan::today($s->fresh());
            $this->assertFalse($plan['rest']);
            $this->assertGreaterThanOrEqual('08:30', $plan['start']);
            $this->assertLessThanOrEqual('09:15', $plan['start'], 'starts at most 45 minutes late');
            $this->assertLessThanOrEqual('18:00', $plan['end']);
            $this->assertGreaterThanOrEqual('17:30', $plan['end'], 'stops at most 30 minutes early');
            $this->assertGreaterThanOrEqual(16, count($plan['invites']), '80% of 20 at least');
            $this->assertLessThanOrEqual(20, count($plan['invites']));
            $this->assertGreaterThanOrEqual(2, count($plan['comments']));
            $this->assertLessThanOrEqual(6, count($plan['comments']));
            $sorted = $plan['invites'];
            sort($sorted);
            $this->assertSame($sorted, $plan['invites']);
            foreach ($plan['invites'] as $time) {
                $this->assertTrue($time >= $plan['start'] && $time <= $plan['end'], $time . ' inside ' . $plan['start'] . '-' . $plan['end']);
            }
            $seenCounts[count($plan['invites'])] = true;
        }
        $this->assertGreaterThan(1, count($seenCounts), 'the amount changes from day to day');

        // The same day keeps its plan.
        $first = LinkedinDailyPlan::today($s->fresh());
        $this->assertSame($first, LinkedinDailyPlan::today($s->fresh()));
    }

    public function test_days_off_and_inactive_days_plan_nothing(): void
    {
        $s = $this->settings();
        $s->forceFill(['dailyPlan' => null, 'dayOffChance' => 100])->save();
        $plan = LinkedinDailyPlan::today($s->fresh());
        $this->assertTrue($plan['rest']);
        $this->assertSame('A random day off', $plan['reason']);
        $this->assertSame([], $plan['invites']);

        $this->travelTo(Carbon::parse('2026-11-29 10:00:00', 'Asia/Manila')); // a Sunday
        $plan = LinkedinDailyPlan::today($s->fresh());
        $this->assertTrue($plan['rest']);
        $this->assertSame('Not one of your active days', $plan['reason']);
    }

    public function test_connect_requests_wait_for_their_planned_time(): void
    {
        $s = $this->settings(['commentsEnabled' => false]);
        $campaign = $this->campaign(['searchExhausted' => true]);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'status' => 'new', 'delete_status' => 'active']);
        $this->move();
        $plan = $s->fresh()->dailyPlan;
        $plan['invites'] = ['10:20', '14:05'];
        $s->forceFill(['dailyPlan' => $plan])->save();

        $this->runFlows();
        $this->assertNull($this->nextTask(), 'not before 10:20');
        $this->travelTo(Carbon::parse('2026-11-25 10:21:00', 'Asia/Manila'));
        $this->runFlows();
        $this->assertSame('invite', $this->nextTask()['type']);
    }

    public function test_a_late_start_drops_the_missed_requests_instead_of_bunching_them(): void
    {
        $s = $this->settings(['commentsEnabled' => false]);
        $campaign = $this->campaign(['searchExhausted' => true]);
        for ($i = 1; $i <= 12; $i++) {
            LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAzzzzzzzz' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'status' => 'new', 'delete_status' => 'active']);
        }
        $this->move();
        // Nine requests planned through the day; the computer comes on at 15:10.
        $plan = $s->fresh()->dailyPlan;
        $plan['invites'] = ['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00'];
        $s->forceFill(['dailyPlan' => $plan])->save();
        $this->travelTo(Carbon::parse('2026-11-25 15:10:00', 'Asia/Manila'));

        $this->runFlows();
        $task = $this->nextTask();
        $this->assertSame('invite', $task['type'], 'the 15:00 one, ten minutes late, still goes');
        $this->report($task['id'], true);
        $plan = LinkedinSetting::first()->dailyPlan;
        $this->assertSame(['15:00', '16:00', '17:00'], $plan['invites'], 'the six missed this morning are dropped');
        $this->assertSame(6, $plan['missed']['invites']);

        LinkedinSetting::query()->update(['lastConnectionsCheckAt' => LinkedinSetting::now()->addHours(2)]);
        $this->skipPause();
        $this->runFlows();
        $this->assertNull($this->nextTask(), 'nothing more until 16:00');
        $this->travelTo(Carbon::parse('2026-11-25 16:02:00', 'Asia/Manila'));
        $this->skipPause();
        $this->runFlows();
        $this->assertSame('invite', $this->nextTask()['type']);
        $this->assertStringContainsString('6 planned earlier today were left out', LinkedinPlanner::status(LinkedinSetting::first()->fresh())['detail'] ?? '');
    }

    public function test_three_busy_days_a_week_fill_the_weekly_limit_every_week(): void
    {
        $s = $this->settings(['activeDays' => '2,3,4', 'dailyInviteLimit' => 40, 'weeklyInviteLimit' => 120, 'commentsEnabled' => false]);
        $this->searchFlow();
        $s = $s->fresh();
        $sendDay = function (string $date) use ($s): int {
            // The plan is made in the morning; the day's requests then go out between 09:00 and 17:00.
            $this->travelTo(Carbon::parse($date . ' 07:30:00', 'Asia/Manila'));
            LinkedinSetting::query()->update(['dailyPlan' => null]);
            $count = count(LinkedinDailyPlan::today($s->fresh())['invites']);
            for ($i = 0; $i < $count; $i++) {
                \App\Models\LinkedinActivity::create(['usersId' => $s->usersId, 'type' => 'invite_sent', 'summary' => 'sent', 'delete_status' => 'active',
                    'occurredAt' => Carbon::parse($date . ' 09:00:00', 'Asia/Manila')->addMinutes(intdiv(480 * ($i + 1), $count + 1))]);
            }

            return $count;
        };

        foreach ([['2026-12-01', '2026-12-02', '2026-12-03'], ['2026-12-08', '2026-12-09', '2026-12-10'], ['2026-12-15', '2026-12-16', '2026-12-17']] as $week) {
            $tue = $sendDay($week[0]);
            $wed = $sendDay($week[1]);
            $thu = $sendDay($week[2]);
            $this->assertGreaterThanOrEqual(32, $tue, 'Tuesday ' . $week[0] . ' is not starved by last Tuesday');
            $this->assertGreaterThanOrEqual(32, $wed);
            $this->assertSame(min(40, 120 - $tue - $wed), $thu, 'Thursday takes what is left of the week');
            $this->assertLessThanOrEqual(120, $tue + $wed + $thu);
        }
    }

    public function test_a_short_hold_up_while_online_loses_nothing(): void
    {
        [$kept, $dropped] = LinkedinDailyPlan::withoutMissed(['10:00', '10:01', '10:20'], 1, Carbon::parse('2026-11-25 10:07', 'Asia/Manila'), '2026-11-25');
        $this->assertSame(['10:00', '10:01', '10:20'], $kept);
        $this->assertSame(0, $dropped);
    }

    public function test_changing_the_limits_replans_the_rest_of_the_day(): void
    {
        $s = $this->settings(['dailyInviteLimit' => 10]);
        $this->searchFlow();
        $s = $s->fresh();
        $s->forceFill(['dailyPlan' => null])->save();
        $this->travelTo(Carbon::parse('2026-11-25 13:00:00', 'Asia/Manila'));
        LinkedinActivity::log($this->admin()->id, 'invite_sent', 'earlier');
        LinkedinActivity::log($this->admin()->id, 'invite_sent', 'earlier');
        LinkedinDailyPlan::today($s->fresh());

        $s->fresh()->forceFill(['dailyInviteLimit' => 30])->save();
        $plan = LinkedinDailyPlan::today($s->fresh());
        $this->assertSame(['00:00', '00:00'], array_slice($plan['invites'], 0, 2), 'the two already sent stay counted');
        foreach (array_slice($plan['invites'], 2) as $time) {
            $this->assertGreaterThanOrEqual('13:00', $time, 'the rest are later today');
        }
    }

    // ------------------------------------------------------------------
    // Engage: comments on target customers' posts
    // ------------------------------------------------------------------

    /** Campaigns (and Engage's settings) moved into flows, as the 2026-12-15 migration does. */
    private function move(): void
    {
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->openPlan();
    }

    /**
     * Engage on (now: the comment flow on, "send by itself") and a campaign set to comment on
     * its people's posts after they accept (now: a search flow, off, whose people the comment
     * flow comments on).
     */
    private function engageSetup(array $settings = []): LinkedinProspect
    {
        $this->settings(array_merge(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true,
            'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageApproval' => 'auto'], $settings));
        $campaign = $this->campaign(['engageMode' => 'after']);

        $p = LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAaaaaaaaaa1', 'firstName' => 'Maria',
            'lastName' => 'Santos', 'headline' => 'Owner at Santos Grill', 'status' => 'connected', 'connectedAt' => LinkedinSetting::now()->subDays(3), 'delete_status' => 'active']);
        $this->move();
        $this->assertTrue(\App\Services\Linkedin\Flows\LinkedinFlows::postsFlow($this->admin()->id)->isOn(), 'Engage on: the comment flow is on');
        $this->assertTrue((bool) LinkedinSetting::first()->engageEnabled);

        return $p;
    }

    private function theirPosts(): array
    {
        $now = LinkedinSetting::now();

        return [
            ['activityUrn' => 'urn:li:activity:111', 'text' => 'We just opened our second branch in Cebu after three years of saving up. Thank you to everyone!', 'postedAt' => $now->copy()->subDay()->getTimestampMs()],
            ['activityUrn' => 'urn:li:activity:222', 'text' => 'Short one.', 'postedAt' => $now->copy()->subHours(3)->getTimestampMs()],
            ['activityUrn' => 'urn:li:activity:333', 'text' => 'An older post about our menu, long enough to be worth a comment but too old now.', 'postedAt' => $now->copy()->subDays(30)->getTimestampMs()],
        ];
    }

    public function test_a_prospects_fresh_post_gets_an_ai_comment_at_a_planned_time(): void
    {
        $p = $this->engageSetup();

        $task = $this->nextTask();
        $this->assertSame('fetch_profile_posts', $task['type']);
        $this->assertSame('ACoAAAaaaaaaaaa1', $task['payload']['profileId']);
        $this->report($task['id'], true, ['items' => $this->theirPosts()]);

        $this->assertSame(1, LinkedinEngagement::count(), 'only the fresh post with enough text');
        $e = LinkedinEngagement::first();
        $this->assertSame(['urn:li:activity:111', 'queued', null], [$e->activityUrn, $e->status, $e->commentText]);
        $this->assertNotNull($p->fresh()->postsCheckedAt);

        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Congratulations on the Cebu branch, Maria! Three years of saving shows real discipline.']]])]);
        $this->artisan('linkedin:run')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['content'], 'second branch in Cebu'));
        $this->assertStringStartsWith('Congratulations on the Cebu branch', $e->fresh()->commentText);

        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('comment_post', $task['type']);
        $this->assertSame('urn:li:activity:111', $task['payload']['activityUrn']);
        $this->assertTrue($task['payload']['like']);
        $this->report($task['id'], true, ['commentUrn' => 'urn:li:comment:(activity:111,9)', 'liked' => true]);

        $e->refresh();
        $this->assertSame('commented', $e->status);
        $this->assertTrue($e->liked);
        $this->assertNotNull($p->fresh()->lastEngagedAt);
        $this->assertSame(1, LinkedinActivity::where('type', 'post_commented')->count());

        // Commented on in the last ten days: not looked at again.
        $this->skipPause();
        $this->assertNull($this->nextTask());
    }

    public function test_comments_stop_at_the_number_planned_for_today(): void
    {
        $this->engageSetup();
        $this->openPlan(40, 1);
        LinkedinActivity::log($this->admin()->id, 'post_commented', 'one already today');
        $this->assertNull($this->nextTask(), 'today\'s one comment is done, so nobody is looked at');
    }

    public function test_the_ai_can_decline_a_post(): void
    {
        $p = $this->engageSetup();
        LinkedinEngagement::create(['usersId' => $this->admin()->id, 'prospectId' => $p->id, 'activityUrn' => 'urn:li:activity:444', 'postText' => 'Rest in peace, dad.',
            'postedAt' => LinkedinSetting::now()->subHour(), 'status' => 'queued', 'delete_status' => 'active']);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'SKIP']]])]);
        $this->artisan('linkedin:run');
        $this->assertSame('skipped', LinkedinEngagement::first()->status);
    }

    public function test_without_ai_a_saved_comment_waits_for_approval(): void
    {
        $p = $this->engageSetup(['aiProvider' => null]);
        $this->template('post_comment', '{Love this|Great news}, {first_name}!');
        $task = $this->nextTask();
        $this->report($task['id'], true, ['items' => $this->theirPosts()]);

        $e = LinkedinEngagement::first();
        $this->assertSame('held', $e->status, 'never sent unseen');
        $this->assertContains($e->commentText, ['Love this, Maria!', 'Great news, Maria!']);

        $this->skipPause();
        $this->assertNull($this->nextTask(), 'held comments do not go out');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $e->id, 'action' => 'approve', 'commentText' => 'Congrats on the new branch, Maria!'])
            ->assertOk();
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('comment_post', $task['type']);
        $this->assertSame('Congrats on the new branch, Maria!', $task['payload']['text']);
    }

    public function test_an_unclear_comment_counts_as_made_and_a_closed_post_is_skipped(): void
    {
        $p = $this->engageSetup();
        $make = fn ($urn) => LinkedinEngagement::create(['usersId' => $this->admin()->id, 'prospectId' => $p->id, 'activityUrn' => $urn, 'postText' => str_repeat('text ', 20),
            'postedAt' => LinkedinSetting::now()->subHour(), 'status' => 'queued', 'commentText' => 'Nice!', 'delete_status' => 'active']);
        $a = $make('urn:li:activity:501');
        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'write_unknown', 'message' => 'LinkedIn answered 503']);
        $this->assertSame('commented', $a->fresh()->status);

        $b = $make('urn:li:activity:502');
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame($b->id, $task['payload']['engagementId']);
        // 2026-12-02: LinkedIn refused it on every thread ("Couldn't comment on this post"): skipped with the reason, not tried again.
        $this->report($task['id'], false, [], ['code' => 'cannot_comment', 'message' => "LinkedIn would not take a comment on this post (Couldn't comment on this post. Please try again.)."]);
        $this->assertSame('skipped', $b->fresh()->status);
        $this->assertStringStartsWith('LinkedIn would not take a comment on this post', $b->fresh()->statusNote);
        // 2026-12-02, again: the admin could comment on it by hand. 1.5.0 types it into LinkedIn's own comment box.
        $this->assertStringContainsString("types comments into LinkedIn's own comment box", $b->fresh()->statusNote);
        $this->assertStringContainsString('press Comment now', $b->fresh()->statusNote);
        $this->assertStringContainsString("Couldn't comment on this post", (string) $b->fresh()->lastError);
    }

    public function test_engage_settings_and_page(): void
    {
        $this->settings();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson(route('linkedin-settings.save'), ['section' => 'engage', 'dailyCommentMin' => 6, 'dailyCommentMax' => 3])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('linkedin-settings.save'), ['section' => 'engage', 'engageEnabled' => 1, 'dailyCommentMin' => 1, 'dailyCommentMax' => 4,
            'engageApproval' => 'review', 'engageLike' => 0, 'engageInstructions' => 'Share a farming tip.'])->assertOk();
        $s = LinkedinSetting::first();
        // Engage's switch is the comment flow's own switch now (LinkedIn > Flows): Settings no longer turns it on.
        $this->assertSame([false, 1, 4, 'review', false], [(bool) $s->engageEnabled, (int) $s->dailyCommentMin, (int) $s->dailyCommentMax, $s->engageApproval, $s->engageLike]);
        $flow = $this->postsFlow();
        $this->actingAs($admin)->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 1])->assertOk();
        $this->assertTrue((bool) LinkedinSetting::first()->engageEnabled, 'the comment flow on is Engage on');
        $this->actingAs($admin)->postJson(route('linkedin-flows.switch'), ['id' => $flow->id, 'on' => 0])->assertOk();
        $this->assertFalse((bool) LinkedinSetting::first()->engageEnabled);
        // The limits form may send only some of the limits.
        $this->actingAs($admin)->postJson(route('linkedin-settings.save'), ['section' => 'limits', 'dailyInviteLimit' => 12])->assertOk();
        $this->assertSame(12, (int) LinkedinSetting::first()->dailyInviteLimit);
        $this->actingAs($admin)->postJson(route('linkedin-settings.save'), ['section' => 'hours', 'activeDays' => [1, 2, 3, 4, 5], 'activeFrom' => '09:00', 'activeTo' => '17:00', 'dayOffChance' => 15])->assertOk();
        $this->assertSame(15, (int) LinkedinSetting::first()->dayOffChance);

        $this->actingAs($admin)->getJson(route('linkedin-flows.comments-data'))->assertOk()->assertJsonPath('data.counts.review', 0);
    }
}
