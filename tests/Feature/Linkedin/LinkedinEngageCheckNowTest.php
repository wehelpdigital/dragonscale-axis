<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinPlanner;
use Carbon\Carbon;

/**
 * 2026-12-02: "Check posts now" on LinkedIn > Engage (the comment flow since
 * 2026-12-15) looks at a few target customers' recent posts at once, whatever
 * the hours and today's plan; the comments written for them still wait for
 * today's planned times.
 */
class LinkedinEngageCheckNowTest extends LinkedinTestCase
{
    /** A campaign's people who accepted, moved into a search flow (as the 2026-12-15 migration does). */
    private function people(int $count, string $mode = 'after'): void
    {
        $campaign = $this->campaign(['engageMode' => $mode]);
        for ($i = 1; $i <= $count; $i++) {
            LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAddddddddd' . $i, 'firstName' => 'Person',
                'lastName' => (string) $i, 'status' => 'connected', 'connectedAt' => LinkedinSetting::now()->subDays(3), 'delete_status' => 'active']);
        }
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
    }

    private function checkNow()
    {
        return $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-now'));
    }

    public function test_it_looks_now_even_at_night_with_nothing_planned_and_stops_after_the_asked_number(): void
    {
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true, 'dailyPostChecks' => 30]);
        $this->openPlan(0, 0);
        $this->people(7);
        $this->travelTo(Carbon::parse('2026-11-25 22:30:00', 'Asia/Manila')); // outside the active hours

        $this->checkNow()->assertOk()->assertJsonPath('data.count', LinkedinPlanner::ENGAGE_NOW_PROFILES)->assertSee('Comments still go out at today');
        $this->checkNow()->assertOk()->assertSee('Still on your last \"Check posts now\". Done 0 of 5 so far (nothing read yet), found 0 posts to comment on.', false);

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

    public function test_the_list_shows_how_the_check_is_going_and_how_it_ended(): void
    {
        // 2026-12-02: the admin pressed it and only saw "3 people to look at", with no sign of what happened next.
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true, 'dailyPostChecks' => 30]);
        $this->people(3);
        $this->checkNow()->assertOk()->assertJsonPath('data.count', 3);
        $round = fn () => $this->actingAs($this->admin())->getJson(route('linkedin-flows.comments-data'))->assertOk()->json('data.round');

        // Not picked up yet, and the extension has never checked in: it says why.
        $r = $round();
        $this->assertSame([3, 3, 0, false], [$r['asked'], $r['left'], $r['looked'], $r['done']]);
        $this->assertStringContainsString('has not checked in', (string) $r['stuck']);

        $post = fn ($n) => [['activityUrn' => 'urn:li:activity:' . (700 + $n), 'text' => 'We just opened our second branch in Cebu after three years of saving up. Thank you!',
            'postedAt' => LinkedinSetting::now()->subDay()->getTimestampMs()]];
        $task = $this->nextTask();
        $this->report($task['id'], true, ['items' => $post(1)]);
        $r = $round();
        $this->assertNull($r['stuck'], 'the extension is here now');
        $this->assertSame('Done 1 of 3 so far (looked at 1 person), found 1 post to comment on.', $r['text']);

        foreach ([2, 3] as $n) {
            $this->skipPause();
            $task = $this->nextTask();
            $this->report($task['id'], true, ['items' => $n === 2 ? [] : $post($n)]);
        }
        $r = $round();
        $this->assertTrue($r['done']);
        $this->assertSame('Looked at 3 people, and found 2 posts to comment on. They are in the list below.', $r['text']);

        // Pressed and never picked up within the hour: it says so.
        $this->skipPause();
        LinkedinProspect::query()->update(['postsCheckedAt' => null]);
        $this->travel(2)->minutes();
        $this->checkNow()->assertOk();
        \Illuminate\Support\Facades\Cache::forget(LinkedinPlanner::engageNowKey($this->admin()->id));
        $this->assertStringStartsWith('Nobody was looked at', $round()['text']);
    }

    public function test_a_running_check_can_be_stopped(): void
    {
        // 2026-12-02: "can you have a button to stop or pause this process".
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => false, 'dailyPostChecks' => 30]);
        $this->people(4);
        $stop = fn () => $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-stop'));
        $stop()->assertOk()->assertSee('Nothing is running.');

        $this->checkNow()->assertOk()->assertJsonPath('data.count', 4);
        $task = $this->nextTask();
        $this->assertSame('fetch_profile_posts', $task['type']);
        $this->actingAs($this->admin())->get($this->postsFlowUrl())->assertOk()->assertSee('liCheckStop', false);

        $round = $stop()->assertOk()->assertSee('Stopped.')->json('data.round');
        $this->assertSame([true, true, 0], [$round['done'], $round['stopped'], $round['left']]);
        $this->assertStringStartsWith('Stopped by you at 10:00 AM (nothing read yet)', $round['text']);

        // The step under way finishes; nothing more is asked for.
        $this->report($task['id'], true, ['items' => []]);
        $this->skipPause();
        $this->assertNull($this->nextTask());
        $this->assertStringStartsWith('Stopped by you at 10:00 AM (looked at 1 person)', $this->actingAs($this->admin())->getJson(route('linkedin-flows.comments-data'))->json('data.round.text'));
    }

    public function test_comment_now_posts_one_comment_at_once_to_try_it(): void
    {
        // 2026-12-02: "for queued comment have a button to comment now to test it".
        $this->settings(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true]);
        $this->openPlan(0, 0); // no comment planned today
        $this->travelTo(Carbon::parse('2026-11-25 22:30:00', 'Asia/Manila')); // outside the active hours
        $make = fn (string $status, string $urn) => LinkedinEngagement::create(['usersId' => $this->admin()->id, 'activityUrn' => $urn, 'postText' => 'Our new branch is open!',
            'authorName' => 'Maria Santos', 'postedAt' => LinkedinSetting::now()->subHours(3), 'status' => $status, 'commentText' => 'Congrats, Maria!', 'delete_status' => 'active']);
        $queued = $make('queued', 'urn:li:activity:801');
        $held = $make('held', 'urn:li:activity:802');
        $this->assertNull($this->nextTask(), 'nothing goes out at night by itself');

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $queued->id, 'action' => 'now', 'commentText' => 'Congrats on the new branch, Maria!', 'like' => 0])
            ->assertOk()->assertSee('Commenting at the extension');
        $task = $this->nextTask();
        $this->assertSame(['comment_post', $queued->id, 'Congrats on the new branch, Maria!', false],
            [$task['type'], $task['payload']['engagementId'], $task['payload']['text'], $task['payload']['like']]);
        $this->report($task['id'], true, ['commentUrn' => 'urn:li:comment:(activity:801,1)']);
        $this->assertSame('commented', $queued->fresh()->status);

        // One waiting for approval: approved and sent the same way; only the one asked for goes.
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $held->id, 'action' => 'now'])->assertOk();
        $this->assertSame('queued', $held->fresh()->status);
        $this->assertNull($this->nextTask(), 'the pause after a comment comes first');
        $this->skipPause();
        $this->assertSame($held->id, $this->nextTask()['payload']['engagementId']);
        $this->skipPause();
        $this->assertNull($this->nextTask());

        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-action'), ['id' => $queued->id, 'action' => 'now'])->assertStatus(422)->assertSee('already commented');
        $this->actingAs($this->admin())->get($this->postsFlowUrl())->assertOk()->assertSee('data-now', false);
    }

    public function test_it_never_goes_past_the_profiles_a_day_or_the_people_there_are(): void
    {
        $this->settings(['engageEnabled' => false, 'dailyPostChecks' => 2]);
        $this->people(3);
        $this->checkNow()->assertOk()->assertJsonPath('data.count', 2)->assertSee('The comment flow is off, so no comment goes out until you switch it on.');
    }

    public function test_it_says_what_is_missing(): void
    {
        $this->settings(['engageEnabled' => true]);
        $this->checkNow()->assertStatus(422)->assertSee('No search flow is set to comment on its people\'s posts, or the ones that are are off.', false);

        $this->people(1);
        LinkedinProspect::query()->update(['postsCheckedAt' => LinkedinSetting::now()->subDay()]);
        // Everyone looked at: information, not an error.
        $message = $this->checkNow()->assertOk()->assertJsonPath('data.count', 0)->json('message');
        foreach (['Nothing is wrong: the comment flow has already looked at all 1 person your search flows have found so far',
            'In the last 5 days it found 0 fresh posts (from the last 7 days) worth a comment', 'The next person can be looked at from Nov 29, 10:00 AM',
            'raise "Only posts from the last" in this flow\'s first step to 14 days', 'set "Comment on their posts" to "Before and after connecting" in each search flow\'s Start step'] as $part) {
            $this->assertStringContainsString($part, $message);
        }

        LinkedinProspect::query()->update(['postsCheckedAt' => null]);
        LinkedinSetting::query()->update(['dailyPostChecks' => 0]);
        // The profile limit is information, with what finds more: the feed (extension 1.3.0).
        $this->checkNow()->assertOk()->assertJsonPath('data.count', 0)->assertSee('profile checks are used up')->assertSee('update the Chrome extension to version 1.3.1');

        LinkedinSetting::query()->update(['agentTokenHash' => null]);
        $this->checkNow()->assertStatus(422)->assertSee('Connect the Chrome extension first');
    }

    public function test_nobody_connected_yet_says_so_and_how_to_comment_before(): void
    {
        // 2026-12-02: the admin got "everyone was looked at" when really nobody had accepted yet.
        $this->settings(['engageEnabled' => true]);
        $campaign = $this->campaign(['engageMode' => 'after']);
        foreach (['new', 'invited', 'invited'] as $i => $status) {
            LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAAeeeeeeeee' . $i, 'status' => $status, 'delete_status' => 'active']);
        }
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $this->checkNow()->assertStatus(422)->assertSee('Nobody in your search flows has accepted a connect request yet')
            ->assertSee('3 people are still waiting or invited')->assertSee('Before and after connecting');

        // "Before and after connecting" in the search flow's Start step.
        $flow = \App\Models\LinkedinFlow::findOrFail($campaign->fresh()->flowId);
        $graph = json_decode($flow->graph, true);
        $graph['steps'][0]['data']['engageMode'] = 'both';
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.save'), ['id' => $flow->id, 'name' => $flow->name, 'graph' => json_encode($graph)])->assertOk();
        $this->assertSame('both', $campaign->fresh()->engageMode);
        $this->checkNow()->assertOk()->assertJsonPath('data.count', 3);
    }

    public function test_campaigns_comment_before_connecting_too(): void
    {
        // 2026-12-02: "even if not yet connected, i should be able to auto comment on my prospects."
        $this->settings(['engageEnabled' => true]);
        $after = $this->campaign(['name' => 'After', 'engageMode' => 'after']);
        $off = $this->campaign(['name' => 'Off', 'engageMode' => 'off']);
        $before = $this->campaign(['name' => 'Before', 'engageMode' => 'before']);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $after->id, 'profileId' => 'ACoAAAfffffffff1', 'status' => 'invited', 'delete_status' => 'active']);
        $this->checkNow()->assertStatus(422);

        (require base_path('database/migrations/2026_12_02_200000_linkedin_campaigns_engage_before_connecting.php'))->up();
        $this->assertSame(['both', 'off', 'before'], [$after->fresh()->engageMode, $off->fresh()->engageMode, $before->fresh()->engageMode]);
        $this->checkNow()->assertOk()->assertJsonPath('data.count', 1);

        // Moved into flows, each keeps its choice; a new search flow starts on "Don't comment" (the search starter).
        \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        $modes = collect(\App\Models\LinkedinFlow::where('kind', 'people')->orderBy('id')->get())
            ->map(fn ($f) => json_decode($f->graph, true)['steps'][0]['data']['engageMode'])->all();
        $this->assertSame(['both', 'off', 'before'], $modes);
        $this->assertSame(['active', 'active', 'active'], \App\Models\LinkedinCampaign::orderBy('id')->pluck('status')->all(), 'running, so their flows are on');
    }

    public function test_post_checks_that_all_failed_are_named(): void
    {
        $this->settings(['engageEnabled' => true]);
        $this->people(2);
        LinkedinProspect::query()->update(['postsCheckedAt' => LinkedinSetting::now()->subHours(3)]);
        foreach ([1, 2] as $id) {
            \App\Models\LinkedinAgentTask::create(['usersId' => $this->admin()->id, 'type' => 'fetch_profile_posts', 'subjectType' => 'prospect', 'subjectId' => $id,
                'payload' => [], 'status' => 'failed', 'leasedAt' => LinkedinSetting::now()->subHours(3), 'errorCode' => 'error',
                'error' => 'LinkedIn answered 400 to the posts query.', 'delete_status' => 'active']);
        }
        $this->checkNow()->assertStatus(422)->assertSee('Every post check in the last 5 days failed (2)')->assertSee('LinkedIn answered 400 to the posts query.');
    }

    public function test_the_comment_flow_page_has_the_button(): void
    {
        $this->settings();
        $this->actingAs($this->admin())->get($this->postsFlowUrl())->assertOk()
            ->assertSee('Check posts now')->assertSee(json_encode(route('linkedin-flows.comments-check-now')), false);
        // A search flow's page does not.
        $this->actingAs($this->admin())->get(route('linkedin-flows.edit', ['id' => $this->searchFlow()->id]))->assertOk()->assertDontSee('id="liCheckNow"', false);
    }
}
