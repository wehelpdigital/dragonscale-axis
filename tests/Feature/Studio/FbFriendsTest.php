<?php

namespace Tests\Feature\Studio;

use App\Models\FbfIndustry;
use App\Models\FbfLog;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSelfStat;
use App\Models\FbfSetting;
use App\Models\StudioFbGroup;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\FbFriends\FbFriendPace;
use App\Services\FbFriends\FbFriendScore;
use App\Services\FbFriends\FbFriends;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Facebook > Friend finder (2026-12-17): "target active and high (using ai analysis)
 * followers members mostly influencers to add as a friend based on target industry and
 * groups. then check these and remove request if no response after x days. have it in a
 * random AI way that we avoid getting flagged ... use the FB extension ... in the FB groups
 * john tugare joined in (separated by company type) ... per target industry one by one."
 * The Sharer extension (1.8.0) reads groups and profiles and presses Add friend / Cancel
 * request; DS AXIS decides what, when and how often (FbFriends, FbFriendPace, FbFriendScore).
 */
class FbFriendsTest extends StudioTestCase
{
    private string $key = '';

    private string $version = '1.8.0';

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path('database/migrations/2026_12_17_970000_create_fb_friend_finder.php'))->up();
        FbFriends::forget();
    }

    protected function tearDown(): void
    {
        FbFriends::forget();
        parent::tearDown();
    }

    // ------------------------------------------------------------------

    private function uid(): int
    {
        return (int) $this->admin()->id;
    }

    private function at(string $when): Carbon
    {
        return Carbon::parse($when, 'Asia/Manila');
    }

    private function paired(): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->uid());
        $s->update(['dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false]);
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo($this->at(self::NOW));

        return $s->fresh();
    }

    private function api(string $method, string $path, array $body = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => $this->version])->json($method, '/api/studio-share/v1' . $path, $body);
    }

    private function next(): array
    {
        return $this->api('POST', '/next')->assertOk()->json('data');
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->api('POST', '/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    /** The finder on, with no days off, no warm-up and its own profile read today (each test turns on what it checks). */
    private function on(array $over = []): FbfSetting
    {
        $s = FbfSetting::for($this->uid());
        $s->forceFill(array_merge(['enabled' => true, 'restDays' => 0, 'warmupDays' => 0, 'selfCheckedAt' => now('Asia/Manila'),
            'startedAt' => now('Asia/Manila')->subDays(30)], $over))->save();

        return $s->fresh();
    }

    private function group(string $brand = 'aneeio', array $over = []): StudioFbGroup
    {
        $id = (string) (700100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->uid(), 'brandId' => $this->brand($brand)->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'member', 'checkedAt' => now('Asia/Manila'), 'delete_status' => 'active',
        ], $over));
    }

    private function industry(string $brand = 'aneeio'): FbfIndustry
    {
        FbFriends::syncIndustries($this->uid());

        return FbfIndustry::where('brandId', $this->brand($brand)->id)->sole();
    }

    private function person(array $over = []): FbfPerson
    {
        $n = $this->n++;
        $industry = $over['industryId'] ?? $this->industry()->id;

        return FbfPerson::create(array_merge([
            'usersId' => $this->uid(), 'industryId' => $industry, 'fbKey' => 'person.' . $n, 'profileUrl' => 'https://www.facebook.com/person.' . $n,
            'name' => 'Person ' . $n, 'status' => 'found', 'delete_status' => 'active',
        ], $over));
    }

    private function claude(string ...$texts): void
    {
        StudioSetting::put('ai.claude.key', 'sk-ant-test', true);
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push(['content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn']);
        }
        Http::fake(['api.anthropic.com/*' => $sequence]);
    }

    /** The group was read a day ago: it is not read again for 5 days. */
    private function readLately(StudioFbGroup $g): void
    {
        FbFriends::syncIndustries($this->uid());
        FbfScan::create(['usersId' => $this->uid(), 'industryId' => FbfIndustry::where('brandId', $g->brandId)->value('id'), 'groupId' => $g->id, 'status' => 'done',
            'startedAt' => now('Asia/Manila')->subDay(), 'finishedAt' => now('Asia/Manila')->subDay(), 'delete_status' => 'active']);
    }

    /** Past the few minutes the queue keeps between any two steps. */
    private function later(int $minutes = 8): void
    {
        $this->travelTo(now('Asia/Manila')->addMinutes($minutes));
    }

    // ------------------------------------------------------------------

    public function test_a_group_of_the_current_industry_is_read_and_its_active_people_kept(): void
    {
        $this->paired();
        $g = $this->group('aneeio');
        $this->group('johntugare');
        $this->on(['selfKey' => 'john.tugare']);

        $task = $this->next()['task'];
        $this->assertSame('friend_scan', $task['type']);
        $this->assertMatchesRegularExpression('/^fs-\d+$/', $task['id']);
        $this->assertStringContainsString('/groups/' . $g->fbGroupId, $task['url']);
        $this->assertStringContainsString('sorting_setting=CHRONOLOGICAL', $task['url']);
        $scan = FbfScan::sole();
        $this->assertSame([$g->id, $this->industry('aneeio')->id, 'scanning'], [(int) $scan->groupId, (int) $scan->industryId, $scan->status]);

        // a step that is going holds the next one
        $this->later();
        $this->assertNull($this->next()['task']);

        $this->report($task['id'], true, ['people' => [
            ['url' => 'https://www.facebook.com/profile.php?id=100001', 'name' => 'Maria Santos', 'posts' => 2, 'comments' => 0, 'text' => 'Ang ganda ng ani ngayon'],
            ['url' => 'https://www.facebook.com/groups/' . $g->fbGroupId . '/user/100001/', 'name' => 'Maria Santos', 'posts' => 0, 'comments' => 3],
            ['url' => 'https://www.facebook.com/jane.doe.ph', 'name' => 'Jane Doe', 'posts' => 0, 'comments' => 4],
            ['url' => 'https://www.facebook.com/john.tugare', 'name' => 'John Tugare', 'posts' => 1],
            ['url' => 'https://www.facebook.com/groups/' . $g->fbGroupId . '/', 'name' => 'Not a person'],
            ['url' => 'https://www.facebook.com/watch/', 'name' => 'Not a person either'],
        ]])->assertOk()->assertJsonPath('data.message', 'Read the group: 3 active people, 2 new.');

        $people = FbfPerson::orderBy('id')->get();
        $this->assertSame(['100001', 'jane.doe.ph'], $people->pluck('fbKey')->all());
        $this->assertSame([2, 3], [$people[0]->postsSeen, $people[0]->commentsSeen]); // the same person twice: counted together
        $this->assertSame(['found', 'found'], $people->pluck('status')->all());
        $this->assertSame('https://www.facebook.com/profile.php?id=100001', $people[0]->profileUrl);
        $this->assertSame([$g->id, $g->id], $people->pluck('groupId')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['done', 3, 2], [$scan->fresh()->status, $scan->fresh()->peopleSeen, $scan->fresh()->peopleAdded]);

        // the same group is not read again within 5 days; with people to read, their profiles come next
        $this->travelTo(now('Asia/Manila')->addMinutes(10));
        $next = $this->next()['task'];
        $this->assertSame('friend_look', $next['type']);
        $this->assertSame('fl-' . $people[0]->id, $next['id']); // the most active first: 2 posts and 3 comments (2*2 + 3) before 4 comments
    }

    public function test_profiles_are_read_and_friends_open_requests_and_small_accounts_left_out(): void
    {
        $this->paired();
        $this->readLately($this->group());
        $this->on(['minFollowers' => 1000]);
        $big = $this->person(['postsSeen' => 5]);
        $friend = $this->person(['postsSeen' => 4]);
        $small = $this->person(['postsSeen' => 3]);
        $self = $this->person(['postsSeen' => 2]);

        $read = function (FbfPerson $p, array $result) {
            $task = $this->next()['task'];
            $this->assertSame(['friend_look', 'fl-' . $p->id], [$task['type'], $task['id']]);
            $this->assertSame('looking', $p->fresh()->status);
            $this->report($task['id'], true, $result)->assertOk();
            $this->later();
        };
        $read($big, ['relation' => 'none', 'name' => 'Big Farmer', 'followers' => 25000, 'friends' => 4800, 'creator' => true, 'category' => 'Digital creator',
            'bio' => 'Organic rice farmer and agri vlogger', 'posts' => [['text' => 'Harvest day', 'reactions' => 300, 'comments' => 40, 'shares' => 20], ['text' => 'Seeds', 'reactions' => 100, 'comments' => 0, 'shares' => 0]]]);
        $read($friend, ['relation' => 'friends', 'followers' => 50000]);
        $read($small, ['relation' => 'none', 'followers' => 300]);
        $read($self, ['self' => true, 'relation' => 'self']);

        $big = $big->fresh();
        $this->assertSame(['looked', 25000, 4800, true, 'Digital creator', 230.0], [$big->status, $big->followers, $big->friendsCount, $big->creator, $big->category, $big->avgEngagement]);
        $this->assertSame(['skipped', 'Already your friend.'], [$friend->fresh()->status, $friend->fresh()->skipReason]);
        $this->assertSame('skipped', $small->fresh()->status);
        $this->assertStringContainsString('fewer than 1,000', $small->fresh()->skipReason);
        $this->assertSame(['skipped', 'This is your own profile.'], [$self->fresh()->status, $self->fresh()->skipReason]);
        $this->assertSame($self->fbKey, FbfSetting::for($this->uid())->selfKey);

        // the day's profile reads stop at looksPerDay
        $this->on(['looksPerDay' => 5]);
        $this->person(['postsSeen' => 1]);
        $this->person();
        $task = $this->next()['task'];
        $this->assertSame('friend_look', $task['type']);
        $this->report($task['id'], true, ['relation' => 'none', 'followers' => 5000])->assertOk();
        $this->later();
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('5 profile reads are done', $said['message']);
    }

    public function test_the_ai_scores_reach_and_fit_and_only_people_at_the_threshold_go_in_line(): void
    {
        $this->group();
        $this->on(['scoreMin' => 70]);
        $industry = $this->industry();
        $industry->forceFill(['lookFor' => 'Rice farmers with a following in Nueva Ecija'])->save();
        $high = $this->person(['status' => 'looked', 'followers' => 40000, 'lookedAt' => now('Asia/Manila')]);
        $edge = $this->person(['status' => 'looked', 'followers' => 9000, 'lookedAt' => now('Asia/Manila')]);
        $low = $this->person(['status' => 'looked', 'followers' => 1200, 'lookedAt' => now('Asia/Manila')]);
        $left = $this->person(['status' => 'looked', 'followers' => 1500, 'lookedAt' => now('Asia/Manila')]);

        // no AI key: nobody is scored, nobody moves
        $this->assertSame(0, FbFriendScore::run());
        $this->assertSame('looked', $high->fresh()->status);

        $this->claude(json_encode([
            ['id' => $high->id, 'influence' => 90, 'fit' => 80, 'reason' => 'Big agri vlogger, posts daily on rice farming.'],
            ['id' => $edge->id, 'influence' => 70, 'fit' => 70, 'reason' => 'Mid-size farm page, steady engagement.'],
            ['id' => $low->id, 'influence' => 40, 'fit' => 50, 'reason' => 'Small personal account.'],
        ]));
        $this->assertSame(3, FbFriendScore::run());

        $high = $high->fresh();
        $this->assertSame(['queued', 86, 90, 80], [$high->status, $high->score, $high->scoreInfluence, $high->scoreFit]); // 90*.55 + 80*.45 = 85.5
        $this->assertSame('Big agri vlogger, posts daily on rice farming.', $high->scoreReason);
        $this->assertSame(['queued', 70], [$edge->fresh()->status, $edge->fresh()->score]); // exactly the score needed: in
        $this->assertSame(['skipped', 45, 'AI score 45 (needs 70).'], [$low->fresh()->status, $low->fresh()->score, $low->fresh()->skipReason]);
        // left out by the AI: kept for the next run
        $this->assertSame('looked', $left->fresh()->status);
        $this->assertSame('The AI left them out; scored next time.', $left->fresh()->lastError);

        Http::assertSent(function (Request $r) {
            $body = json_encode($r->data());

            return str_contains($r->url(), 'api.anthropic.com') && str_contains($body, 'Rice farmers with a following in Nueva Ecija') && str_contains($body, '40000');
        });

        // a failing AI is not asked again every 5 minutes
        $this->assertSame(0, FbFriendScore::run());
        Http::assertSentCount(1);
    }

    public function test_the_pace_keeps_a_small_random_daily_number_inside_the_hours_with_days_off_and_a_warm_up(): void
    {
        $uid = $this->uid();
        $s = FbfSetting::for($uid);
        $c = FbFriendPace::cfg($s);
        $this->assertSame([false, 8, 15, '08:30', '21:30', 7, 28, 1, 14, 14, 50, 70], [$c['enabled'], $c['dailyMin'], $c['dailyMax'], $c['dayStart'], $c['dayEnd'],
            $c['gapMin'], $c['gapMax'], $c['restDays'], $c['warmupDays'], $c['cancelAfterDays'], $c['pendingMax'], $c['scoreMin']]);

        // the hard most a day, and the hours kept between 06:00 and 22:30
        $s->forceFill(['dailyMin' => 0, 'dailyMax' => 80, 'dayStart' => '03:00', 'dayEnd' => '23:59'])->save();
        $c = FbFriendPace::cfg($s);
        $this->assertSame([1, 25, '06:00', '22:30'], [$c['dailyMin'], $c['dailyMax'], $c['dayStart'], $c['dayEnd']]);
        $this->assertSame(['09:00', '11:00'], FbFriendPace::hours('09:00', '09:30'));

        $s->forceFill(['dailyMin' => 8, 'dailyMax' => 15, 'dayStart' => '08:30', 'dayEnd' => '21:30', 'warmupDays' => 0])->save();
        $c = FbFriendPace::cfg($s);
        $this->assertFalse(FbFriendPace::inHours($c, $this->at('2026-11-25 08:00')));
        $this->assertTrue(FbFriendPace::inHours($c, $this->at('2026-11-25 10:00')));
        $this->assertFalse(FbFriendPace::inHours($c, $this->at('2026-11-25 21:45')));

        // a different number each day, always in the range, the same all day
        $caps = [];
        for ($d = 0; $d < 40; $d++) {
            $day = $this->at('2026-11-25 09:00')->addDays($d);
            $cap = FbFriendPace::todayCap($s, $c, $day);
            $this->assertGreaterThanOrEqual(8, $cap);
            $this->assertLessThanOrEqual(15, $cap);
            $this->assertSame($cap, FbFriendPace::todayCap($s, $c, $day->copy()->setTime(20, 0)));
            $caps[] = $cap;
        }
        $this->assertGreaterThan(3, count(array_unique($caps)));

        // days off: none when 0; about restDays in 7 otherwise
        $rest = fn (int $n) => count(array_filter(range(0, 139), fn ($d) => FbFriendPace::isRestDay($uid, array_merge($c, ['restDays' => $n]), $this->at('2026-11-25 10:00')->addDays($d))));
        $this->assertSame(0, $rest(0));
        $this->assertGreaterThan(8, $rest(1));
        $this->assertLessThan(32, $rest(1));
        $this->assertGreaterThan($rest(1), $rest(3));

        // the warm-up: about a third the first days, half, three quarters, then all
        $s->forceFill(['warmupDays' => 14, 'startedAt' => $this->at('2026-11-25 09:00')])->save();
        $c = FbFriendPace::cfg($s);
        $w = fn (string $day) => FbFriendPace::warmup($s, $c, $this->at($day . ' 10:00'));
        $this->assertSame([0.3, 0.3, 0.5, 0.5, 0.75, 0.75, 1.0], [$w('2026-11-25'), $w('2026-11-27'), $w('2026-11-28'), $w('2026-12-01'), $w('2026-12-02'), $w('2026-12-08'), $w('2026-12-09')]);
        $this->assertLessThanOrEqual(5, FbFriendPace::todayCap($s, $c, $this->at('2026-11-25 10:00'))); // round(15 * .3)
        $s->forceFill(['startedAt' => null])->save();
        $this->assertSame(0.3, FbFriendPace::warmup($s, $c, $this->at('2026-11-25 10:00'))); // never started: day one
    }

    public function test_friend_requests_keep_the_day_number_the_gaps_the_hours_and_the_days_off(): void
    {
        $this->paired();
        $this->readLately($this->group());
        $s = $this->on(['dailyMin' => 2, 'dailyMax' => 2, 'gapMin' => 20, 'gapMax' => 20, 'nextRequestAt' => now('Asia/Manila')->subMinute()]);
        $a = $this->person(['status' => 'queued', 'score' => 80]);
        $b = $this->person(['status' => 'queued', 'score' => 95]);
        $c = $this->person(['status' => 'queued', 'score' => 75]);

        // the highest score first
        $task = $this->next()['task'];
        $this->assertSame(['friend_add', 'fa-' . $b->id], [$task['type'], $task['id']]);
        $this->assertSame('https://www.facebook.com/' . $b->fbKey, $task['url']);
        $this->report($task['id'], true, ['state' => 'requested', 'pressed' => true])->assertOk()->assertJsonPath('data.message', 'Friend request sent to ' . $b->name . '.');
        $b = $b->fresh();
        $this->assertSame('requested', $b->status);
        $this->assertTrue($b->nextCheckAt->between(now()->addDays(2), now()->addDays(5)));
        $next = FbfSetting::for($this->uid())->nextRequestAt;
        $this->assertEqualsWithDelta(20 * 60, now('Asia/Manila')->diffInSeconds($next), 60);

        // the gap: a profile read may go in between, a request does not
        $this->later(8);
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('Next friend request around', $said['message']);

        $this->travelTo($next->copy()->addMinute());
        $task = $this->next()['task'];
        $this->assertSame('fa-' . $a->id, $task['id']);
        $this->report($task['id'], true, ['state' => 'requested'])->assertOk();

        // the day's number is reached
        $this->travelTo(now('Asia/Manila')->addMinutes(30));
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('Today\'s 2 friend request(s) are sent', $said['message']);
        $this->assertSame('queued', $c->fresh()->status);

        // outside the hours
        $this->travelTo($this->at('2026-11-25 22:00'));
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('The friend finder works 08:30–21:30', $said['message']);

        // a day off
        $uid = $this->uid();
        $cfg = FbFriendPace::cfg($s->fresh()->forceFill(['restDays' => 3]));
        $day = $this->at('2026-11-26 10:00');
        for ($i = 0; $i < 60 && ! FbFriendPace::isRestDay($uid, $cfg, $day); $i++) {
            $day->addDay();
        }
        $this->assertTrue(FbFriendPace::isRestDay($uid, $cfg, $day), 'no day off in 60 days');
        FbfSetting::for($uid)->forceFill(['restDays' => 3, 'selfCheckedAt' => $day])->save();
        $this->travelTo($day);
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('A rest day', $said['message']);

        // open requests at the most: no new one
        $this->travelTo($this->at('2026-11-26 10:00'));
        FbfSetting::for($uid)->forceFill(['restDays' => 0, 'pendingMax' => 10, 'selfCheckedAt' => now('Asia/Manila'), 'nextRequestAt' => now('Asia/Manila')->subMinute()])->save();
        for ($i = 0; $i < 8; $i++) {
            $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(2), 'nextCheckAt' => now('Asia/Manila')->addDays(3)]);
        }
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('10 friend requests are waiting for an answer', $said['message']);
    }

    public function test_a_facebook_limit_or_checkpoint_stops_everything_for_days_and_starts_the_warm_up_again(): void
    {
        $this->paired();
        $this->group();
        $this->on(['nextRequestAt' => now('Asia/Manila')->subMinute(), 'warmupDays' => 14]);
        $p = $this->person(['status' => 'queued', 'score' => 90]);

        $task = $this->next()['task'];
        $this->assertSame('fa-' . $p->id, $task['id']);
        $this->report($task['id'], false, ['pressed' => false], ['code' => 'fb_limit', 'message' => "You can't use this feature right now"])->assertOk();

        $p = $p->fresh();
        $this->assertSame(['queued', 0], [$p->status, $p->attempts]); // not pressed: in line again, the try not counted
        $s = FbfSetting::for($this->uid());
        $hours = now('Asia/Manila')->diffInHours($s->pausedUntil);
        $this->assertGreaterThanOrEqual(72, $hours);
        $this->assertLessThanOrEqual(120, $hours);
        $this->assertTrue($s->startedAt->equalTo($s->pausedUntil));
        $this->assertStringContainsString("You can't use this feature right now", $s->pauseReason);
        $this->assertSame('limit', FbfLog::latest('id')->first()->kind);

        $this->later(10);
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('paused until', $said['message']);

        // after the pause: a third of the usual number again
        $this->travelTo($s->pausedUntil->copy()->addHour());
        $this->assertSame(0.3, FbFriendPace::warmup($s, FbFriendPace::cfg($s), now('Asia/Manila')));

        // a checkpoint ("confirm it is you") stops it too, also while reading
        $this->travelTo(now('Asia/Manila')->setTime(10, 0)->addDay());
        FbfSetting::for($this->uid())->forceFill(['pausedUntil' => null, 'selfCheckedAt' => now('Asia/Manila')])->save();
        $q = $this->person(['postsSeen' => 3]);
        FbfPerson::whereKey($p->id)->update(['status' => 'requested', 'requestedAt' => now('Asia/Manila'), 'nextCheckAt' => now('Asia/Manila')->addDays(3)]);
        $task = $this->next()['task'];
        $this->assertSame('fl-' . $q->id, $task['id']);
        $this->report($task['id'], false, [], ['code' => 'challenge', 'message' => 'Facebook wants you to confirm it is you.'])->assertOk();
        $this->assertTrue(FbfSetting::for($this->uid())->pausedUntil->gt(now()->addHours(71)));

        // "Start again" from the page: the pause ends now, the warm-up counts from now
        $this->actingAs($this->admin())->postJson(route('fb-friends.switch'), ['action' => 'resume'])->assertOk()->assertJsonPath('success', true);
        $s = FbfSetting::for($this->uid());
        $this->assertNull($s->pausedUntil);
        $this->assertTrue($s->startedAt->lte(now()));
    }

    public function test_sent_requests_are_checked_and_unanswered_ones_cancelled_after_the_days_set(): void
    {
        $this->paired();
        $this->readLately($this->group());
        $this->on(['cancelAfterDays' => 14]);
        $now = now('Asia/Manila');
        $accepts = $this->person(['status' => 'requested', 'requestedAt' => $now->copy()->subDays(3), 'nextCheckAt' => $now->copy()->subMinute()]);

        $task = $this->next()['task'];
        $this->assertSame(['friend_check', 'fc-' . $accepts->id], [$task['type'], $task['id']]);
        $this->report($task['id'], true, ['relation' => 'friends', 'followers' => 31000])->assertOk();
        $accepts = $accepts->fresh();
        $this->assertSame(['accepted', 31000], [$accepts->status, $accepts->followers]);
        $this->assertNotNull($accepts->acceptedAt);

        // still waiting: looked at again in a few days
        $this->later();
        $waits = $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(4), 'nextCheckAt' => now('Asia/Manila')->subMinute()]);
        $task = $this->next()['task'];
        $this->report($task['id'], true, ['relation' => 'pending'])->assertOk();
        $this->assertSame('requested', $waits->fresh()->status);
        $this->assertTrue($waits->fresh()->nextCheckAt->gt(now()->addDays(2)));

        // 10 days without an answer is not 14: nothing to cancel yet
        $this->later();
        $young = $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(10), 'nextCheckAt' => now('Asia/Manila')->addDays(2)]);
        $said = $this->next();
        $this->assertNull($said['task']);

        // 15 days: cancelled
        $old = $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(15), 'nextCheckAt' => now('Asia/Manila')->addDays(2)]);
        $task = $this->next()['task'];
        $this->assertSame(['friend_cancel', 'fx-' . $old->id], [$task['type'], $task['id']]);
        $this->report($task['id'], true, ['state' => 'cancelled'])->assertOk();
        $old = $old->fresh();
        $this->assertSame('cancelled', $old->status);
        $this->assertNotNull($old->cancelledAt);
        $this->assertSame('requested', $young->fresh()->status);

        // a cancel that did not work waits a day
        $this->later();
        $stuck = $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(20), 'nextCheckAt' => now('Asia/Manila')->addDays(2)]);
        $task = $this->next()['task'];
        $this->assertSame('fx-' . $stuck->id, $task['id']);
        $this->report($task['id'], false, [], ['code' => 'no_button', 'message' => 'No Cancel request button.'])->assertOk();
        $this->later();
        $this->assertNull($this->next()['task']);

        // declined: the request is gone when it is checked
        $this->later();
        $gone = $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(2), 'nextCheckAt' => now('Asia/Manila')->subMinute()]);
        $task = $this->next()['task'];
        $this->assertSame('fc-' . $gone->id, $task['id']);
        $this->report($task['id'], true, ['relation' => 'none'])->assertOk();
        $this->assertSame('declined', $gone->fresh()->status);

        // many requests open: the oldest (5 days or more) are cancelled before their 14 days
        $this->later();
        FbfSetting::for($this->uid())->forceFill(['pendingMax' => 10])->save();
        for ($i = 0; $i < 8; $i++) {
            $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(1), 'nextCheckAt' => now('Asia/Manila')->addDays(2)]);
        }
        $this->assertSame(11, FbFriendPace::pending($this->uid()));
        $task = $this->next()['task'];
        $this->assertSame('fx-' . $young->id, $task['id']); // 10 days: the oldest open one the extension may cancel today
    }

    public function test_an_old_extension_is_told_to_download_again_and_the_admins_own_profile_is_read_once_a_day(): void
    {
        $this->paired();
        $this->group();
        $this->on(['selfCheckedAt' => null]);
        $this->api('GET', '/ping')->assertOk()->assertJsonPath('data.friendsEnabled', true);

        $this->version = '1.7.1';
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('version 1.8.0 is needed for the friend finder', $said['message']);
        $this->assertSame(0, FbfScan::count());

        $this->version = '1.8.0';
        $task = $this->next()['task'];
        $this->assertSame(['friend_self', 'fm-' . $this->uid(), 'https://www.facebook.com/me'], [$task['type'], $task['id'], $task['url']]);
        $this->report($task['id'], true, ['url' => 'https://www.facebook.com/john.tugare', 'name' => 'John Tugare', 'followers' => 5230, 'friends' => 1800])->assertOk();
        $s = FbfSetting::for($this->uid());
        $this->assertSame(['john.tugare', 'John Tugare'], [$s->selfKey, $s->selfName]);
        $stat = FbfSelfStat::sole();
        $this->assertSame([5230, 1800], [$stat->followers, $stat->friendsCount]);

        // once a day: next comes the group
        $this->later();
        $this->assertSame('friend_scan', $this->next()['task']['type']);

        // a task id that is not ours is refused; off means no friend steps at all
        $this->report('fa-999999', true, ['state' => 'requested'])->assertStatus(404);
        FbfSetting::for($this->uid())->forceFill(['enabled' => false])->save();
        $this->api('GET', '/ping')->assertOk()->assertJsonPath('data.friendsEnabled', false);
    }

    public function test_one_industry_at_a_time_and_on_to_the_next_when_its_groups_are_read_through(): void
    {
        $this->paired();
        $this->group('aneeio');
        $this->group('johntugare');
        $this->on();
        $this->assertStringContainsString('Agriculture', $this->industry('aneeio')->lookFor);
        $first = FbFriends::current(FbfSetting::for($this->uid()));
        $second = FbfIndustry::where('id', '!=', $first->id)->sole();
        $other = StudioFbGroup::where('brandId', $second->brandId)->sole();

        // the first industry's one group was read in the last days and nobody is left: on to the next
        $this->readLately(StudioFbGroup::where('brandId', $first->brandId)->sole());
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertSame((int) $second->id, (int) FbfSetting::for($this->uid())->currentIndustryId);
        $this->assertNotNull($first->fresh()->poolDoneAt);
        $this->assertSame('rotate', FbfLog::latest('id')->first()->kind);

        $this->later();
        $task = $this->next()['task'];
        $this->assertSame('friend_scan', $task['type']);
        $this->assertStringContainsString('/groups/' . $other->fbGroupId, $task['url']);

        // picked groups only
        $extra = StudioFbGroup::create(array_merge($other->only(['usersId', 'brandId', 'status', 'membership', 'checkedAt', 'delete_status']),
            ['name' => 'Picked', 'url' => 'https://www.facebook.com/groups/990001/', 'fbGroupId' => '990001']));
        $second->forceFill(['groupIds' => [$extra->id]])->save();
        $this->assertSame([$extra->id], FbFriends::groupsQuery($second->fresh())->pluck('id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_pages_the_numbers_and_the_reports(): void
    {
        $admin = $this->admin();
        $g = $this->group();
        $this->on();
        $industry = $this->industry();
        $now = now('Asia/Manila');
        $this->person(['status' => 'found', 'groupId' => $g->id]);
        $this->person(['status' => 'queued', 'score' => 85, 'scoredAt' => $now, 'lookedAt' => $now, 'groupId' => $g->id, 'followers' => 20000]);
        $this->person(['status' => 'skipped', 'score' => 40, 'scoredAt' => $now, 'lookedAt' => $now, 'skipReason' => 'AI score 40 (needs 70).', 'groupId' => $g->id]);
        $this->person(['status' => 'requested', 'score' => 77, 'scoredAt' => $now, 'lookedAt' => $now, 'requestedAt' => $now->copy()->subDays(2), 'groupId' => $g->id]);
        $this->person(['status' => 'accepted', 'score' => 92, 'scoredAt' => $now, 'lookedAt' => $now, 'requestedAt' => $now->copy()->subDays(5), 'acceptedAt' => $now->copy()->subDays(1), 'followers' => 30000, 'groupId' => $g->id]);
        $this->person(['status' => 'cancelled', 'score' => 71, 'scoredAt' => $now, 'lookedAt' => $now, 'requestedAt' => $now->copy()->subDays(16), 'cancelledAt' => $now->copy()->subDays(1), 'groupId' => $g->id]);
        FbfSelfStat::create(['usersId' => $admin->id, 'day' => $now->copy()->subDays(1)->format('Y-m-d'), 'followers' => 5000, 'friendsCount' => 1700]);
        FbfSelfStat::create(['usersId' => $admin->id, 'day' => $now->format('Y-m-d'), 'followers' => 5100, 'friendsCount' => 1702]);

        foreach (['fb-friends.index' => 'Friend finder', 'fb-friends.people' => 'Send a request anyway', 'fb-friends.reports' => 'Acceptance by industry', 'fb-friends.settings' => 'Facebook can still restrict the account'] as $route => $text) {
            $this->actingAs($admin)->get(route($route))->assertOk()->assertSee($text);
        }

        $data = $this->actingAs($admin)->getJson(route('fb-friends.data'))->assertOk()->json('data');
        $this->assertSame([6, 1, 1, 1, 1, 1, 1], [$data['flow']['found'], $data['flow']['toRead'], $data['flow']['queued'], $data['flow']['waiting'], $data['flow']['accepted'], $data['flow']['cancelled'], $data['flow']['aiLow']]);
        $this->assertSame(3, $data['flow']['sent']);
        $this->assertTrue($data['status']['enabled']);
        $this->assertSame('1.8.0', $data['status']['extension']['min']);
        $this->assertSame($industry->id, $data['industries'][0]['id']);

        $r = $this->actingAs($admin)->getJson(route('fb-friends.reports-data', ['days' => 30]))->assertOk()->json('data');
        $this->assertSame(30, count($r['dates']));
        $this->assertSame([3, 1, 1, 1], [$r['kpis']['sent'], $r['kpis']['accepted'], $r['kpis']['cancelled'], $r['kpis']['waiting']]);
        $this->assertEquals(33.3, $r['kpis']['rate']);
        $this->assertSame(30000, $r['kpis']['followersReached']);
        $this->assertSame([0, 0, 0, 0, 1, 0, 0, 2, 1, 1], $r['scores']['counts']);
        $this->assertSame([['name' => $industry->name, 'sent' => 3, 'accepted' => 1, 'rate' => 33.3]], $r['byIndustry']);
        $this->assertSame($g->name, $r['byGroup'][0]['name']);
        $this->assertSame([5000, 5100], array_slice($r['self']['followers'], -2));
        $this->assertSame(1, $r['series']['accepted'][28]);
        // 7 days leaves out the request sent 16 days ago
        $r7 = $this->actingAs($admin)->getJson(route('fb-friends.reports-data', ['days' => 7]))->assertOk()->json('data');
        $this->assertSame(2, $r7['kpis']['sent']);

        // people: filter, then leave out and send anyway
        $rows = $this->actingAs($admin)->getJson(route('fb-friends.people-data', ['status' => 'skipped']))->assertOk()->json('data.rows');
        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['can']['send']);
        $this->actingAs($admin)->postJson(route('fb-friends.people-action'), ['action' => 'send', 'ids' => [$rows[0]['id']]])->assertOk();
        $this->assertSame('queued', FbfPerson::find($rows[0]['id'])->status);
        $this->actingAs($admin)->postJson(route('fb-friends.people-action'), ['action' => 'skip', 'ids' => [$rows[0]['id']]])->assertOk();
        $this->assertSame('Left out by you.', FbfPerson::find($rows[0]['id'])->skipReason);
        $accepted = FbfPerson::where('status', 'accepted')->value('id');
        $this->actingAs($admin)->postJson(route('fb-friends.people-action'), ['action' => 'send', 'ids' => [$accepted]])->assertStatus(422);
        $this->assertSame(2, $this->actingAs($admin)->getJson(route('fb-friends.people-data', ['score' => 80]))->json('data.total'));

        // someone else sees none of it and cannot change it
        $other = $this->admin('other@example.test');
        $this->assertSame(0, $this->actingAs($other)->getJson(route('fb-friends.people-data'))->json('data.total'));
        $this->actingAs($other)->postJson(route('fb-friends.people-action'), ['action' => 'skip', 'ids' => [$rows[0]['id']]])->assertStatus(422);

        // settings: the hard most a day, the order of the numbers, the hours
        $save = fn (array $over) => $this->actingAs($admin)->postJson(route('fb-friends.settings-save'), array_merge([
            'dailyMin' => 6, 'dailyMax' => 12, 'dayStart' => '09:00', 'dayEnd' => '20:00', 'gapMin' => 10, 'gapMax' => 40, 'restDays' => 2, 'warmupDays' => 14,
            'cancelAfterDays' => 10, 'pendingMax' => 40, 'scoreMin' => 75, 'minFollowers' => 2000, 'scansPerDay' => 2, 'looksPerDay' => 20, 'checksPerDay' => 20,
        ], $over));
        $save(['dailyMax' => 30])->assertStatus(422)->assertJsonPath('message', 'At most 25 friend requests a day.');
        $save(['dailyMin' => 12, 'dailyMax' => 6])->assertStatus(422);
        $save(['dayStart' => '05:00'])->assertOk();
        $this->assertSame('06:00', FbfSetting::for($admin->id)->dayStart);
        $save([])->assertOk();
        $this->assertSame([6, 12, 10, 75, '09:00'], [FbfSetting::for($admin->id)->dailyMin, FbfSetting::for($admin->id)->dailyMax, FbfSetting::for($admin->id)->cancelAfterDays, FbfSetting::for($admin->id)->scoreMin, FbfSetting::for($admin->id)->dayStart]);

        // an industry's groups: only the company's own
        $theirs = $this->group('johntugare');
        $this->actingAs($admin)->postJson(route('fb-friends.industry-save'), ['id' => $industry->id, 'name' => 'Farming', 'lookFor' => 'Farmers', 'status' => 'active', 'allGroups' => 0, 'groupIds' => [$theirs->id]])
            ->assertStatus(422);
        $this->actingAs($admin)->postJson(route('fb-friends.industry-save'), ['id' => $industry->id, 'name' => 'Farming', 'lookFor' => 'Farmers', 'status' => 'active', 'allGroups' => 0, 'groupIds' => [$g->id, $theirs->id]])
            ->assertOk();
        $this->assertSame([$g->id], $industry->fresh()->groupIds);
        $this->assertSame('Farming', $industry->fresh()->name);

        // switch off and on
        $this->actingAs($admin)->postJson(route('fb-friends.switch'), ['action' => 'off'])->assertOk();
        $this->assertFalse(FbfSetting::for($admin->id)->enabled);
        $this->actingAs($admin)->postJson(route('fb-friends.switch'), ['action' => 'on'])->assertOk();
        $this->assertTrue(FbfSetting::for($admin->id)->enabled);
        $this->actingAs($admin)->postJson(route('fb-friends.switch'), ['action' => 'pause', 'days' => 3])->assertOk();
        $this->assertTrue(FbfSetting::for($admin->id)->pausedUntil->gt(now()->addDays(2)));
    }
}
