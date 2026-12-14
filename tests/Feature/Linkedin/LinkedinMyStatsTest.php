<?php

namespace Tests\Feature\Linkedin;

use App\Models\LinkedinAgentTask;
use App\Models\LinkedinMyStat;
use App\Models\LinkedinSetting;
use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Services\Linkedin\LinkedinMyStats;
use App\Services\Studio\StudioAccountStats;

/**
 * My own LinkedIn follower and connection counts (extension 1.8.0, read_my_stats): read once a
 * day inside the active hours, even with everything else switched off, kept a day at a time,
 * and given to Studio > Page growth for the admin's LinkedIn profile.
 */
class LinkedinMyStatsTest extends LinkedinTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Studio's tables, for Page growth (only the two it needs).
        (require base_path('database/migrations/2026_11_29_100000_create_studio_module_tables.php'))->up();
        (require base_path('database/migrations/2026_12_09_100000_create_studio_account_stats.php'))->up();
    }

    private function studioLinkedin(): StudioAccount
    {
        return StudioAccount::create(['usersId' => $this->admin()->id, 'brandId' => 1, 'platform' => 'linkedin', 'externalId' => 'li-member',
            'name' => 'John Tugare', 'status' => 'connected', 'delete_status' => 'active']);
    }

    private function off(): array
    {
        return ['outreachEnabled' => false, 'commentsEnabled' => false];
    }

    public function test_an_older_extension_is_never_asked_and_page_growth_says_what_is_needed(): void
    {
        $this->agentVersion = '1.7.1';
        $this->settings($this->off());
        $account = $this->studioLinkedin();

        $this->assertNull($this->nextTask());
        $this->assertSame(0, LinkedinAgentTask::where('type', 'read_my_stats')->count());
        [$values, $note] = StudioAccountStats::read($account);
        $this->assertSame([], $values);
        $this->assertStringContainsString('Needs the LinkedIn extension 1.8.0 (connected: 1.7.1)', $note);
    }

    public function test_read_once_a_day_with_everything_off_and_kept_for_page_growth(): void
    {
        $this->agentVersion = '1.8.0';
        $this->settings($this->off() + ['agentVersion' => '1.8.0']);
        $account = $this->studioLinkedin();
        // Page growth's own daily read came first today: it says the count is on its way.
        $early = StudioAccountStats::snapshot($account);
        $this->assertFalse($early->hasNumbers());
        $this->assertStringContainsString('Read once a day by the LinkedIn extension', $early->note);

        $task = $this->nextTask();
        $this->assertSame('read_my_stats', $task['type']);
        $this->assertSame('test-admin', $task['payload']['mePublicId']);
        $this->report($task['id'], true, ['followers' => 1234, 'connections' => 567, 'via' => 'api']);

        $s = LinkedinSetting::forAdmin($this->admin()->id);
        $this->assertSame([1234, 567], [$s->myFollowers, $s->myConnections]);
        $day = LinkedinMyStat::firstOrFail();
        $this->assertSame([1234, 567, 'api', '2026-11-25'], [$day->followers, $day->connections, $day->via, $day->statDate->toDateString()]);
        $row = StudioAccountStat::where('accountId', $account->id)->firstOrFail();
        $this->assertSame([1234, null], [$row->followers, $row->note]);
        $this->assertSame(1, StudioAccountStat::count(), 'the same day row, not a second one');
        [$values, $note] = StudioAccountStats::read($account);
        $this->assertSame([['followers' => 1234], null], [$values, $note]);

        // Not again today.
        $this->skipPause();
        $this->travel(4)->hours();
        $this->assertNull($this->nextTask());

        // Tomorrow, a new day row: the history grows a day at a time.
        $this->travel(20)->hours();
        $this->skipPause();
        $task = $this->nextTask();
        $this->assertSame('read_my_stats', $task['type'] ?? null);
        $this->report($task['id'], true, ['followers' => 1240, 'connections' => null, 'via' => 'page']);
        $this->assertSame([1234, 1240], LinkedinMyStat::orderBy('statDate')->pluck('followers')->all());
        $this->assertSame(567, LinkedinSetting::forAdmin($this->admin()->id)->myConnections, 'a count LinkedIn did not show keeps the last one');
        $this->assertSame(2, StudioAccountStat::where('accountId', $account->id)->count());
    }

    public function test_a_failed_read_is_tried_again_three_hours_later_and_says_why(): void
    {
        $this->agentVersion = '1.8.0';
        $this->settings($this->off());
        $account = $this->studioLinkedin();

        $task = $this->nextTask();
        $this->report($task['id'], false, [], ['code' => 'stats_unreadable', 'message' => 'No follower or connection count was found on your profile page (/in/test-admin/).']);
        $s = LinkedinSetting::forAdmin($this->admin()->id);
        $this->assertStringContainsString('No follower or connection count', (string) $s->myStatsNote);
        [, $note] = LinkedinMyStats::forStudio($account, LinkedinSetting::now());
        $this->assertStringContainsString('Last try: No follower or connection count', $note);

        $this->skipPause();
        $this->travel(1)->hours();
        $this->assertNull($this->nextTask());
        $this->travel(150)->minutes();
        $this->skipPause();
        $this->assertSame('read_my_stats', $this->nextTask()['type'] ?? null);
    }

    public function test_outside_the_active_hours_it_waits(): void
    {
        $this->agentVersion = '1.8.0';
        $this->settings($this->off());
        $this->travelTo(\Carbon\Carbon::parse('2026-11-25 23:30:00', 'Asia/Manila'));

        $this->assertNull($this->nextTask());
        $this->assertSame(0, LinkedinAgentTask::where('type', 'read_my_stats')->count());
    }
}
