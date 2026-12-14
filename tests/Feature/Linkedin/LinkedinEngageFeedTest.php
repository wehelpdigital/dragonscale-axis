<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinContact;
use App\Models\LinkedinEngagement;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;

/**
 * 2026-12-02: "the goal is to do a comment for at least 8-10 per day. so its
 * not the limit on profiles to look at." Looking at people one by one finds
 * few posts (most rarely post), so Engage also reads the home feed, where the
 * connections' fresh posts are, and plans 8 to 10 comments a day.
 */
class LinkedinEngageFeedTest extends LinkedinTestCase
{
    private function engageOn(array $over = []): void
    {
        $this->agentVersion = '1.3.1';
        $this->settings(array_merge(['outreachEnabled' => false, 'commentsEnabled' => false, 'engageEnabled' => true,
            'aiProvider' => 'claude', 'aiApiKey' => 'sk-ant-test', 'engageApproval' => 'review', 'dailyPostChecks' => 25, 'agentVersion' => '1.3.1',
            // The connections list was read to the end yesterday: no read_contacts in the way.
            'contactsStart' => 0, 'contactsSyncedAt' => LinkedinSetting::now()->subDay()], $over));
    }

    private function feedPost(int $n, string $profileId, string $name = 'Liza Reyes'): array
    {
        return ['activityUrn' => 'urn:li:activity:' . (9000 + $n), 'text' => 'Our bakery turns ten this week. Ten years of 4 AM starts and the best regulars in Pasig!',
            'postedAt' => LinkedinSetting::now()->subHours(3 + $n)->getTimestampMs(), 'url' => 'https://www.linkedin.com/feed/update/urn:li:activity:' . (9000 + $n) . '/',
            'authorName' => $name, 'authorHeadline' => 'Founder at Reyes Bakery', 'publicId' => 'p' . $n, 'profileId' => $profileId, 'distance' => '1st'];
    }

    public function test_with_profile_checks_used_up_the_feed_still_finds_posts_from_connections(): void
    {
        $this->engageOn(['dailyPostChecks' => 0]);
        $campaign = $this->campaign(['engageMode' => 'both']);
        $off = $this->campaign(['name' => 'No comments', 'engageMode' => 'off']);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $campaign->id, 'profileId' => 'ACoAAProspectA1', 'firstName' => 'Maria',
            'status' => 'connected', 'delete_status' => 'active']);
        LinkedinProspect::create(['usersId' => $this->admin()->id, 'campaignId' => $off->id, 'profileId' => 'ACoAAProspectB1', 'firstName' => 'Ben',
            'status' => 'connected', 'delete_status' => 'active']);
        $rested = LinkedinContact::create(['usersId' => $this->admin()->id, 'profileId' => 'ACoAAContactR1', 'firstName' => 'Rita',
            'lastEngagedAt' => LinkedinSetting::now()->subDays(2), 'delete_status' => 'active']);

        $task = $this->nextTask();
        $this->assertSame('read_feed', $task['type']);
        $this->assertSame([4, 6], [$task['payload']['scrolls'], $task['payload']['max']]);
        $this->report($task['id'], true, ['items' => [
            $this->feedPost(1, 'ACoAAContactN1'),                       // a connection: kept and commented on
            $this->feedPost(2, 'ACoAAProspectA1', 'Maria Santos'),      // a campaign person: follows the campaign
            $this->feedPost(3, 'ACoAAProspectB1', 'Ben Cruz'),          // a campaign that does not comment
            $this->feedPost(4, 'ACoAAContactR1', 'Rita Lim'),           // commented on two days ago: rests
            $this->feedPost(5, 'ACoAAMeMeMeMeMe1', 'Rey Admin'),        // me
        ], 'seen' => 18]);

        $rows = LinkedinEngagement::orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['Liza Reyes', null], [$rows[0]->authorName, $rows[0]->prospectId]);
        $this->assertNotNull($rows[0]->contactId);
        $this->assertSame(LinkedinProspect::where('firstName', 'Maria')->value('id'), $rows[1]->prospectId);
        $this->assertSame('Founder at Reyes Bakery', LinkedinContact::where('profileId', 'ACoAAContactN1')->value('headline'));
        $this->assertNotNull($rested->fresh());

        // The same feed again within half an hour: nothing new yet.
        $this->skipPause();
        $this->assertNull($this->nextTask());
        $this->travel(31)->minutes();
        $this->openPlan(); // today's comment times again (those over 30 minutes old count as missed)
        $this->skipPause();
        $this->assertSame('read_feed', $this->nextTask()['type'] ?? null);
    }

    public function test_feed_reads_have_their_own_daily_limit_and_need_the_new_extension(): void
    {
        $this->engageOn(['dailyPostChecks' => 0]);
        for ($i = 0; $i < 8; $i++) {
            LinkedinAgentTask::create(['usersId' => $this->admin()->id, 'type' => 'read_feed', 'payload' => [], 'status' => 'done',
                'leasedAt' => LinkedinSetting::now()->subHours(1 + $i), 'delete_status' => 'active']);
        }
        $this->assertNull($this->nextTask(), 'eight reads today already');
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-now'))->assertOk()->assertJsonPath('data.count', 0)
            ->assertSee('Your feed was also read 8 times today');

        LinkedinAgentTask::query()->delete();
        $this->agentVersion = '1.2.0';
        LinkedinSetting::query()->update(['agentVersion' => '1.2.0']);
        $this->assertNull($this->nextTask(), 'version 1.2.0 cannot read the feed');
    }

    public function test_check_posts_now_reads_the_feed_when_profile_checks_are_used_up(): void
    {
        $this->engageOn(['dailyPostChecks' => 0]);
        $this->actingAs($this->admin())->postJson(route('linkedin-flows.comments-check-now'))->assertOk()->assertJsonPath('data.count', 5)
            ->assertSee('then your feed and your connections');
        $task = $this->nextTask();
        $this->assertSame('read_feed', $task['type']);
        $this->report($task['id'], true, ['items' => [$this->feedPost(1, 'ACoAAContactN1')]]);
        $round = $this->actingAs($this->admin())->getJson(route('linkedin-flows.comments-data'))->json('data.round');
        $this->assertSame('Done 1 of 5 so far (read your feed), found 1 post to comment on.', $round['text']);
    }

    public function test_the_day_plans_eight_to_ten_comments(): void
    {
        $this->engageOn(['dailyCommentMin' => 2, 'dailyCommentMax' => 5]);
        $custom = LinkedinSetting::forAdmin($this->admin('other@example.test')->id);
        $custom->forceFill(['dailyCommentMin' => 10, 'dailyCommentMax' => 15])->save();

        (require base_path('database/migrations/2026_12_02_400000_linkedin_engage_eight_to_ten_comments.php'))->up();

        $s = LinkedinSetting::forAdmin($this->admin()->id);
        $this->assertSame([8, 10], [(int) $s->dailyCommentMin, (int) $s->dailyCommentMax]);
        $this->assertSame([10, 15], [(int) $custom->fresh()->dailyCommentMin, (int) $custom->fresh()->dailyCommentMax], 'more than that is kept');
        LinkedinSetting::query()->update(['dailyPlan' => null]);
        $planned = count(\App\Services\Linkedin\LinkedinDailyPlan::today($s->fresh())['comments']);
        $this->assertGreaterThanOrEqual(1, $planned, 'later in the day only the rest of it is planned');
    }
}
