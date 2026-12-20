<?php

namespace Tests\Feature\Studio;

use App\Models\FbfBatch;
use App\Models\FbfFriend;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSetting;
use App\Services\FbFriends\FbFriendPace;
use App\Services\FbFriends\FbFriendRules;
use App\Services\FbFriends\FbFriends;
use App\Services\FbFriends\FbFriendScore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Facebook > Friend finder in two divisions (2026-12-20): "we need to search for influencers
 * so it should be a professional account with high number of followers - more than 15k, and
 * have an active facebook with average posts every week for the last 2 months. but make these
 * settings updatable" and "a new division with its own flow ... checks friend of friends ...
 * if it has high number of friends or followers and has high interest or relationship (AI
 * checks) on (related things you set like agriculture, tec.) try to recommend and also send
 * request. make sure that both of these process don't conflict with each other ... do not
 * conflict on the # of requests per day and removal of requests as well".
 */
class FbFriendsDivisionsTest extends FbFriendsTestCase
{
    /** Posts this many days ago, as the extension reports them. */
    private function activity(array $daysAgo, bool $complete = true): array
    {
        return ['dates' => array_map(fn ($d) => now()->getTimestamp() - (int) ($d * 86400), $daysAgo), 'complete' => $complete, 'weeks' => 8];
    }

    /** A friends of friends batch, running beside whatever else runs. */
    private function friendsBatch(array $over = []): FbfBatch
    {
        return FbfBatch::create(array_merge([
            'usersId' => $this->uid(), 'source' => 'friends', 'name' => 'Agri friends', 'goalKind' => 'none', 'topics' => ['Agriculture', 'Beekeeping'], 'groupIds' => [],
            'status' => 'running', 'startedAt' => now('Asia/Manila'), 'lastRunAt' => now('Asia/Manila'), 'delete_status' => 'active',
        ], $over))->fresh();
    }

    private function friend(string $key, array $over = []): FbfFriend
    {
        return FbfFriend::create(array_merge(['usersId' => $this->uid(), 'fbKey' => $key, 'profileUrl' => FbFriends::profileUrl($key), 'name' => ucfirst($key),
            'seenAt' => now('Asia/Manila'), 'delete_status' => 'active'], $over));
    }

    /** The next step reads this person's profile, with this result. */
    private function read(FbfPerson $p, array $result): FbfPerson
    {
        $task = $this->next()['task'];
        $this->assertSame(['friend_look', 'fl-' . $p->id], [$task['type'] ?? null, $task['id'] ?? null]);
        $this->report($task['id'], true, $result + ['relation' => 'none'])->assertOk();
        $this->later();

        return $p->fresh();
    }

    private function saveSettings(array $over = [])
    {
        return $this->actingAs($this->admin())->postJson(route('fb-friends.settings-save'), array_merge([
            'dailyMin' => 8, 'dailyMax' => 15, 'dayStart' => '08:30', 'dayEnd' => '21:30', 'gapMin' => 7, 'gapMax' => 28, 'restDays' => 1, 'warmupDays' => 14, 'cancelAfterDays' => 15,
            'pendingMax' => 50, 'scoreMin' => 70, 'minFollowers' => 15000, 'needPro' => 1, 'minPostsWeek' => 1, 'activeWeeks' => 8, 'scansPerDay' => 3, 'looksPerDay' => 30, 'checksPerDay' => 25,
            'fofMinFollowers' => 5000, 'fofMinFriends' => 3000, 'fofMinPostsWeek' => 0, 'fofScoreMin' => 70, 'listsPerDay' => 2,
        ], $over));
    }

    // ------------------------------------------------------------------
    // Influencers: who gets a request
    // ------------------------------------------------------------------

    public function test_an_influencer_is_a_professional_account_with_15k_followers_that_posts_every_week(): void
    {
        $this->paired();
        $this->readLately($this->group());
        $this->on(['looksPerDay' => 60]);
        $weekly = [2, 9, 16, 23, 30, 37, 44, 51];
        // the most active is read first
        [$good, $personal, $few, $hidden, $quiet, $stopped, $undated] = array_map(fn (int $i) => $this->person(['postsSeen' => 20 - $i]), range(0, 6));
        $pro = ['creator' => true, 'followers' => 22000];

        // what the extension is asked: posts of the last 8 weeks, as many as the average needs
        $task = $this->next()['task'];
        $this->assertSame(['fl-' . $good->id, 8, 8], [$task['id'], $task['weeks'], $task['posts']]);
        $this->report($task['id'], true, $pro + ['relation' => 'none', 'activity' => $this->activity($weekly), 'mutual' => 12])->assertOk()
            ->assertJsonPath('data.message', 'Read ' . $good->name . ': 22,000 followers, 1 posts a week; the AI scores them next.');
        $this->later();
        $good = $good->fresh();
        $this->assertSame(['looked', null, 1.0, 8, 12], [$good->status, $good->skipCode, $good->postsWeek, $good->weeksPosted, $good->mutualFriends]);

        $left = fn (FbfPerson $p) => [$p->status, $p->skipCode, $p->skipReason];
        $this->assertSame(['skipped', 'pro', 'Not a professional account: a personal profile.'],
            $left($this->read($personal, ['creator' => false, 'followers' => 90000, 'activity' => $this->activity($weekly)])));
        $this->assertSame(['skipped', 'reach', '14,999 followers (fewer than 15,000).'],
            $left($this->read($few, ['creator' => true, 'followers' => 14999, 'activity' => $this->activity($weekly)])));
        $this->assertSame(['skipped', 'unread', 'Their followers are not shown (needs 15,000).'],
            $left($this->read($hidden, ['creator' => true, 'followers' => null, 'activity' => $this->activity($weekly)])));
        // four posts in eight weeks
        $this->assertSame(['skipped', 'posts', '0.5 posts a week over the last 8 weeks (fewer than 1).'],
            $left($this->read($quiet, $pro + ['activity' => $this->activity([3, 20, 33, 50])])));
        // nothing in the window, read through to older posts
        $this->assertSame(['skipped', 'posts', '0 posts a week over the last 8 weeks (fewer than 1).'],
            $left($this->read($stopped, $pro + ['activity' => $this->activity([90, 120])])));
        // no date could be read: said so, not guessed
        $this->assertSame(['skipped', 'unread', 'When they posted could not be read (needs 1 a week).'],
            $left($this->read($undated, $pro + ['activity' => $this->activity([], false)])));

        // the pages say why, by reason
        $flow = $this->actingAs($this->admin())->getJson(route('fb-friends.batch-data', ['id' => $this->batch()->id]))->assertOk()->json('data.flow');
        $this->assertSame([7, 1, 6, 0], [$flow['read'], $flow['passed'], $flow['skippedBeforeAi'], $flow['aiLow']]);
        $this->assertEqualsCanonicalizing([['pro', 1], ['reach', 1], ['unread', 2], ['posts', 2]], array_map(fn ($w) => [$w['code'], $w['n']], $flow['why']));
        $this->assertSame(2, $this->actingAs($this->admin())->getJson(route('fb-friends.people-data', ['why' => 'posts']))->json('data.total'));
        $this->assertSame(6, array_sum(array_column($this->actingAs($this->admin())->getJson(route('fb-friends.reports-data'))->json('data.why'), 'n')));
    }

    public function test_posts_a_week_are_counted_over_the_window_or_over_the_days_that_were_read(): void
    {
        $now = now('Asia/Manila');
        $rate = fn (array $days, bool $complete) => array_slice(array_values(FbFriendRules::activity(array_map(fn ($d) => $now->getTimestamp() - $d * 86400, $days), $complete, 8, $now)), 0, 2);
        $this->assertSame([2.0, 8], $rate([1, 2, 8, 9, 15, 16, 22, 23, 29, 30, 36, 37, 43, 44, 50, 51], true));
        $this->assertSame([0.1, 1], $rate([1], true));
        $this->assertSame([0.0, 0], $rate([], true)); // read through: they really posted nothing
        $this->assertSame([null, null], $rate([], false)); // not known
        $this->assertSame([5.0, 3], $rate([1, 2, 3, 4, 5, 8, 9, 10, 11, 14], false)); // ten posts over two weeks, then the reading stopped
        $this->assertSame([3.0, 1], $rate([1, 2, 3], false)); // part of a week counts as one week
        // dates that cannot be are dropped
        $this->assertNull(FbFriendRules::activity([0, 5, 99999999999], false, 8, $now)['postsWeek']);
        $want = fn (float $perWeek) => FbFriendRules::postsToRead(['minPostsWeek' => $perWeek, 'weeks' => 8]);
        $this->assertSame([6, 24, 40], [$want(0), $want(3), $want(10)]);
    }

    public function test_the_numbers_can_be_changed_and_people_already_read_are_judged_again(): void
    {
        $this->group();
        $this->on();
        $batch = $this->batch(['name' => 'Influencers']);
        $now = now('Asia/Manila');
        $base = ['lookedAt' => $now, 'creator' => true, 'postsWeek' => 2];
        $queued = $this->person($base + ['status' => 'queued', 'score' => 80, 'scoredAt' => $now, 'followers' => 16000]);
        $forced = $this->person($base + ['status' => 'skipped', 'skipCode' => 'reach', 'followers' => 900]);
        $ten = $this->person($base + ['status' => 'skipped', 'skipCode' => 'reach', 'followers' => 10000]);
        $scored = $this->person($base + ['status' => 'skipped', 'skipCode' => 'score', 'score' => 60, 'scoredAt' => $now, 'followers' => 30000]);
        $friend = $this->person($base + ['status' => 'skipped', 'skipCode' => 'relation', 'followers' => 99000]);
        $mine = $this->person($base + ['status' => 'skipped', 'skipCode' => 'admin', 'followers' => 99000]);
        $undated = $this->person(['lookedAt' => $now, 'creator' => true, 'followers' => 40000, 'postsWeek' => null, 'status' => 'queued', 'score' => 90, 'scoredAt' => $now]);
        // "send a request anyway" stays in line whatever the numbers say
        $this->actingAs($this->admin())->postJson(route('fb-friends.people-action'), ['action' => 'send', 'ids' => [$forced->id]])->assertOk();

        // 10,000 is enough now: the one with 10,000 goes to the AI
        $this->saveSettings(['minFollowers' => 10000])->assertOk()->assertJsonPath('message', 'Settings saved. 1 person already read fits now.')->assertJsonPath('data.settings.minFollowers', 10000);
        $this->assertSame(['looked', 'queued', 'skipped', 'skipped', 'skipped', 'queued'], array_map(fn ($p) => $p->fresh()->status, [$ten, $queued, $scored, $friend, $mine, $forced]));
        // when their posts were never read, the profile is read again rather than guessed
        $this->assertSame('found', $undated->fresh()->status);

        // a score of 60 and 20,000 followers in this batch only: one goes in line, two out
        $same = ['id' => $batch->id, 'name' => 'Influencers', 'goalKind' => 'none', 'goalTarget' => null, 'groupIds' => $batch->groupIds];
        $this->saveBatch($same + ['scoreMin' => 60, 'minFollowers' => 20000])->assertOk()
            ->assertJsonPath('message', 'Saved Influencers. 1 person already read fits now, 2 waiting people are left out now.');
        $this->assertSame([60, 20000, null, null], array_values($batch->fresh()->only(['scoreMin', 'minFollowers', 'needPro', 'minPostsWeek'])));
        $this->assertSame(['queued', 'skipped', 'queued'], [$scored->fresh()->status, $queued->fresh()->status, $forced->fresh()->status]);
        // scored before, but under the number now: not "scored high enough" any more
        $flow = $this->getJson(route('fb-friends.batch-data', ['id' => $batch->id]))->assertOk()->json('data.flow');
        $this->assertGreaterThanOrEqual($flow['high'], $flow['passed']);
        $this->assertSame(1, $flow['high']);

        // personal accounts allowed and the posts not asked, as the batch's own rules
        $this->saveBatch($same + ['needPro' => 0, 'minPostsWeek' => 0])->assertOk();
        $this->assertSame([false, 0.0], array_values($batch->fresh()->only(['needPro', 'minPostsWeek'])));
        $c = FbFriendPace::cfg(FbfSetting::for($this->uid()));
        $this->assertSame(['10,000+ followers', 'AI score 70+'], FbFriendRules::words(FbFriendRules::needs($batch->fresh(), $c)));
        $this->assertSame(['5,000+ followers or 3,000+ friends', 'AI score 70+'], FbFriendRules::words(FbFriendRules::needs(new FbfBatch(['source' => 'friends']), $c)));
        // switched off in the Settings: a box left out means no
        $this->saveSettings(['needPro' => 0])->assertOk()->assertJsonPath('data.settings.needPro', false);
        $this->saveSettings(['activeWeeks' => 40])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Friends of friends
    // ------------------------------------------------------------------

    public function test_friends_of_friends_reads_the_admins_friends_then_their_lists_then_the_people_in_them(): void
    {
        $this->paired();
        $this->on(['selfKey' => 'john.tugare']);
        FbfBatch::query()->update(['status' => 'paused']);
        $b = $this->friendsBatch();

        // first his own friends list
        $task = $this->next()['task'];
        $this->assertSame(['friend_mine', 'https://www.facebook.com/me/friends', 500], [$task['type'], $task['url'], $task['max']]);
        $this->assertStringStartsWith('fw-', $task['id']);
        $this->report($task['id'], true, ['people' => [
            ['url' => 'https://www.facebook.com/plain.friend', 'name' => 'Plain Friend', 'text' => '3 mutual friends'],
            ['url' => 'https://www.facebook.com/farm.friend', 'name' => 'Farm Friend', 'text' => 'Works at Nueva Ecija Farmers Cooperative'],
            ['url' => 'https://www.facebook.com/john.tugare', 'name' => 'John Tugare'],
            ['url' => 'https://www.facebook.com/groups/123', 'name' => 'A group'],
        ]])->assertOk()->assertJsonPath('data.message', 'Read your friends list: 2 friends, 2 new here.');
        $this->assertSame(['plain.friend', 'farm.friend'], FbfFriend::orderBy('id')->pluck('fbKey')->all());
        $this->assertNotNull(FbfSetting::for($this->uid())->myFriendsReadAt);

        // then the friend in the topic
        $this->later();
        $task = $this->next()['task'];
        $farm = FbfFriend::where('fbKey', 'farm.friend')->first();
        $this->assertSame(['friend_list', 'https://www.facebook.com/farm.friend/friends', 'Farm Friend'], [$task['type'], $task['url'], $task['name']]);
        $scan = FbfScan::latest('id')->first();
        $this->assertSame([$farm->id, 'friend', $b->id], [$scan->friendId, $scan->kind, $scan->batchId]);
        $this->report($task['id'], true, ['people' => [
            ['url' => 'https://www.facebook.com/no.hint', 'name' => 'No Hint', 'text' => '', 'mutual' => 2],
            ['url' => 'https://www.facebook.com/many.mutual', 'name' => 'Many Mutual', 'text' => '40 mutual friends', 'mutual' => 40],
            ['url' => 'https://www.facebook.com/bee.keeper', 'name' => 'Bee Keeper', 'text' => 'Beekeeping at Rizal farm', 'mutual' => 1],
            ['url' => 'https://www.facebook.com/plain.friend', 'name' => 'Plain Friend'],
            ['url' => 'https://www.facebook.com/both.know', 'name' => 'Both Know', 'friend' => true],
            ['url' => 'https://www.facebook.com/john.tugare', 'name' => 'John Tugare'],
        ]])->assertOk()->assertJsonPath('data.message', 'Read the friends of Farm Friend: 5 people, 3 new to look at.');
        // a friend of both is his friend, not someone to ask; the rest wait, the topic first, then the most mutual friends
        $this->assertSame(1, FbfFriend::where('fbKey', 'both.know')->count());
        $this->assertSame(['bee.keeper', 'many.mutual', 'no.hint'], FbfPerson::orderByDesc('hint')->pluck('fbKey')->all());
        $many = FbfPerson::where('fbKey', 'many.mutual')->first();
        $this->assertSame([$farm->id, $b->id, 40, null], [$many->friendId, $many->batchId, $many->mutualFriends, $many->groupId]);
        $this->assertSame(['open', 5], [$farm->fresh()->listState, $farm->fresh()->listPeople]);

        // the day's two lists are done (his own counts): the people are read next
        $this->later();
        // enough friends OR followers; personal accounts are fine, the posts are not asked
        $bee = $this->read(FbfPerson::where('fbKey', 'bee.keeper')->first(), ['creator' => false, 'followers' => null, 'friends' => 3400, 'work' => 'Beekeeper', 'mutual' => 6]);
        $this->assertSame(['looked', 6], [$bee->status, $bee->mutualFriends]);
        $many = $this->read($many, ['creator' => false, 'followers' => 1200, 'friends' => 900]);
        $this->assertSame(['skipped', 'reach', '1,200 followers, 900 friends (needs 5,000 followers or 3,000 friends).'], [$many->status, $many->skipCode, $many->skipReason]);
        $none = $this->read(FbfPerson::where('fbKey', 'no.hint')->first(), ['creator' => false]);
        $this->assertSame(['skipped', 'unread'], [$none->status, $none->skipCode]);

        // the AI: interest in or connection to the topics counts most (35 / 65), the topics matched are kept
        $this->claude(json_encode([['id' => $bee->id, 'influence' => 60, 'fit' => 90, 'topics' => ['beekeeping', 'Fishing'], 'reason' => 'Runs a bee farm in Rizal.']]));
        $this->assertSame(1, FbFriendScore::run());
        $bee = $bee->fresh();
        $this->assertSame(['queued', 80, ['Beekeeping']], [$bee->status, $bee->score, $bee->topics]); // 60*.35 + 90*.65 = 79.5
        Http::assertSent(function (Request $r) {
            $body = json_encode($r->data());

            return str_contains($body, 'Topics: Agriculture; Beekeeping') && str_contains($body, 'Farm Friend') && str_contains($body, 'mutualFriends');
        });

        // recommended on the batch's page, with the reason and who they come through
        $one = $this->actingAs($this->admin())->getJson(route('fb-friends.batch-data', ['id' => $b->id]))->assertOk()->json('data');
        $next = $one['next']['rows'][0];
        $this->assertSame([1, 'Bee Keeper', 'Farm Friend', ['Beekeeping'], 'Runs a bee farm in Rizal.'], [$one['next']['total'], $next['name'], $next['friendOf'], $next['topics'], $next['reason']]);
        $this->assertSame(['friends', 'Friends of friends', ['Agriculture', 'Beekeeping']], [$one['batch']['source'], $one['batch']['sourceLabel'], $one['batch']['topics']]);
        $this->assertSame([3, 2, 'Farm Friend', 3], [$one['lists']['known'], $one['lists']['left'], $one['lists']['rows'][0]['name'], $one['lists']['rows'][0]['found']]);
        $this->assertSame([1, 0, 3], [$one['flow']['listsRead'], $one['flow']['groupsRead'], $one['flow']['read']]);
        // and asked
        FbfSetting::for($this->uid())->forceFill(['nextRequestAt' => now('Asia/Manila')->subMinute()])->save();
        $this->assertSame('fa-' . $bee->id, $this->next()['task']['id']);
    }

    public function test_hidden_lists_are_kept_and_the_batch_ends_when_every_list_was_read(): void
    {
        $this->paired();
        $this->on(['myFriendsReadAt' => now('Asia/Manila')->subDay(), 'listsPerDay' => 2]);
        FbfBatch::query()->update(['status' => 'paused']);
        $b = $this->friendsBatch();
        foreach (['a.one.x', 'b.two.x', 'c.three.x'] as $key) {
            $this->friend($key);
        }
        $this->friend('made.by.finder', ['personId' => 99, 'score' => 88]);

        // the friend the finder made comes first; a hidden list is kept as hidden and does not use up the day's reads
        for ($i = 0; $i < 4; $i++) {
            $task = $this->next()['task'];
            $this->assertSame('friend_list', $task['type'] ?? null, 'list ' . $i);
            if ($i === 0) {
                $this->assertStringContainsString('made.by.finder', $task['url']);
            }
            $this->report($task['id'], true, ['people' => [], 'hidden' => true])->assertOk();
            $this->later();
        }
        $this->assertSame(['hidden' => 4], FbfFriend::pluck('listState')->countBy()->all());
        $this->assertNull($this->next()['task']);
        $this->assertSame('done', $b->fresh()->status);
        $this->assertStringStartsWith('Read through: every friends list that can be seen was read.', $b->fresh()->finishReason);

        // a friend made since: their list is read when the batch runs again
        $new = $this->person(['batchId' => $b->id, 'status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(3), 'nextCheckAt' => now('Asia/Manila')->subMinute(), 'score' => 91]);
        $this->later();
        $task = $this->next()['task'];
        $this->assertSame('fc-' . $new->id, $task['id']);
        $this->report($task['id'], true, ['relation' => 'friends', 'followers' => 12000])->assertOk();
        $made = FbfFriend::where('fbKey', $new->fbKey)->first();
        $this->assertSame([$new->id, 91], [$made->personId, $made->score]);
        $this->actingAs($this->admin())->postJson(route('fb-friends.batch-action'), ['id' => $b->id, 'action' => 'run'])->assertOk();
        $this->travelTo(now('Asia/Manila')->addDay()->setTime(10, 0));
        FbfSetting::for($this->uid())->forceFill(['selfCheckedAt' => now('Asia/Manila')])->save();
        $this->assertSame($new->profileUrl . '/friends', $this->next()['task']['url']);
    }

    // ------------------------------------------------------------------
    // Both together
    // ------------------------------------------------------------------

    public function test_both_divisions_run_at_the_same_time_and_share_the_account(): void
    {
        $this->paired();
        $g = $this->group();
        $this->on(['dailyMin' => 4, 'dailyMax' => 4, 'gapMin' => 3, 'gapMax' => 3, 'cancelAfterDays' => 15, 'myFriendsReadAt' => now('Asia/Manila')]);
        $groups = $this->batch(['name' => 'Influencers']);
        $this->readLately($g, 1, 5, $groups);

        // the friends batch runs beside it: nothing is paused, and it says so
        $res = $this->saveBatch(['source' => 'friends', 'name' => 'Agri friends', 'goalKind' => 'none', 'goalTarget' => null, 'topics' => ['Agriculture', ' agriculture ', 'Tech'], 'run' => 1])->assertOk();
        $this->assertStringContainsString('It runs beside Influencers: they share the day\'s friend requests.', $res->json('message'));
        $friends = FbfBatch::find($res->json('data.id'));
        $this->assertSame(['friends', 'running', ['Agriculture', 'Tech'], []], [$friends->source, $friends->status, $friends->topics, $friends->groupIds]);
        $this->assertSame('running', $groups->fresh()->status);
        // a second batch of the same division asks first; a batch needs a topic
        $this->saveBatch(['source' => 'friends', 'name' => 'Tech friends', 'goalKind' => 'none', 'goalTarget' => null, 'topics' => ['Technology'], 'run' => 1])
            ->assertStatus(409)->assertJsonPath('data.running.name', 'Agri friends');
        $this->saveBatch(['source' => 'friends', 'name' => 'No topic', 'goalKind' => 'none', 'goalTarget' => null])
            ->assertStatus(422)->assertJsonPath('message', 'Pick at least one topic, or type your own.');

        // four a day for the two together, in turns (the influencers' scores are higher: they do not take it all)
        foreach (range(1, 5) as $i) {
            $this->person(['batchId' => $groups->id, 'status' => 'queued', 'score' => 95]);
            $this->person(['batchId' => $friends->id, 'status' => 'queued', 'score' => 75]);
        }
        FbfSetting::for($this->uid())->forceFill(['nextRequestAt' => now('Asia/Manila')->subMinute()])->save();
        $division = fn (string $taskId) => (int) FbfPerson::find((int) substr($taskId, 3))->batchId === (int) $groups->id ? 'groups' : 'friends';
        $asked = [];
        for ($i = 0; $i < 40 && count($asked) < 5; $i++) {
            $task = $this->next()['task'];
            if (($task['type'] ?? '') === 'friend_add') {
                $asked[] = $division($task['id']);
                $this->report($task['id'], true, ['state' => 'requested'])->assertOk();
            } elseif ($task) {
                $this->report($task['id'], true, ['people' => [], 'relation' => 'none'])->assertOk();
            }
            $this->later(5);
        }
        $this->assertSame(['friends' => 2, 'groups' => 2], collect($asked)->countBy()->sortKeys()->all());
        $status = $this->actingAs($this->admin())->getJson(route('fb-friends.data'))->json('data.status');
        $this->assertSame([4, 4, 4], [$status['sentToday'], $status['todayCap'], $status['pending']]);
        $this->assertSame([['groups', 'Influencers', 2, 2], ['friends', 'Agri friends', 2, 2]], array_map(fn ($d) => [$d['key'], $d['batch']['name'], $d['sentToday'], $d['waiting']], $status['divisions']));
        $byDivision = $this->actingAs($this->admin())->getJson(route('fb-friends.reports-data'))->json('data.byDivision');
        $this->assertSame([['Influencers in groups', 2], ['Friends of friends', 2]], array_map(fn ($d) => [$d['name'], $d['sent']], $byDivision));
        $this->assertSame(2, $this->actingAs($this->admin())->getJson(route('fb-friends.reports-data', ['source' => 'friends']))->json('data.kpis.sent'));
        $this->assertSame(5, $this->actingAs($this->admin())->getJson(route('fb-friends.people-data', ['source' => 'friends']))->json('data.total'));

        // no answer after 15 days: cancelled whichever division sent it, one at a time, also with nothing running
        FbfBatch::query()->update(['status' => 'paused']);
        FbfPerson::where('status', 'requested')->update(['nextCheckAt' => now('Asia/Manila')->addDays(40)]);
        $this->travelTo(now('Asia/Manila')->addDays(14)->setTime(9, 0));
        FbfSetting::for($this->uid())->forceFill(['selfCheckedAt' => now('Asia/Manila')])->save();
        $this->assertNull($this->next()['task']);
        $this->travelTo(now('Asia/Manila')->addDays(2)->setTime(9, 0));
        FbfSetting::for($this->uid())->forceFill(['selfCheckedAt' => now('Asia/Manila')])->save();
        $g->forceFill(['checkedAt' => now('Asia/Manila')])->save(); // (the groups' own weekly check is not what is looked at here)
        $gone = [];
        for ($i = 0; $i < 8; $i++) {
            $task = $this->next()['task'];
            if ($task) {
                $this->assertSame('friend_cancel', $task['type']);
                $gone[] = $division($task['id']);
                $this->report($task['id'], true, ['state' => 'cancelled'])->assertOk();
            }
            $this->later();
        }
        $this->assertSame(['friends' => 2, 'groups' => 2], collect($gone)->countBy()->sortKeys()->all());
    }

    public function test_a_batch_with_nobody_left_to_read_is_fed_while_the_other_has_a_long_line(): void
    {
        $this->paired();
        $g = $this->group();
        $this->on(['myFriendsReadAt' => now('Asia/Manila'), 'looksPerDay' => 60]);
        $this->readLately($g);
        foreach (range(1, 30) as $i) {
            $this->person(['postsSeen' => 2]);
        }
        $friends = $this->friendsBatch();
        $this->friend('farm.friend', ['about' => 'Farmer']);
        $task = $this->next()['task'];
        $this->assertSame('friend_list', $task['type']);
        $this->report($task['id'], true, ['people' => array_map(fn ($i) => ['url' => 'https://www.facebook.com/new.face.' . $i, 'name' => 'New ' . $i], range(1, 50))])->assertOk();
        $this->assertSame(40, FbfPerson::where('batchId', $friends->id)->count()); // the closest 40 of a list

        // then both are read in turns
        $turns = [];
        for ($i = 0; $i < 6; $i++) {
            $this->later();
            $task = $this->next()['task'];
            $this->assertSame('friend_look', $task['type']);
            $turns[] = (int) FbfPerson::find((int) substr($task['id'], 3))->batchId === (int) $friends->id ? 'friends' : 'groups';
            $this->report($task['id'], true, ['relation' => 'none', 'creator' => false, 'followers' => 10])->assertOk();
        }
        $this->assertSame(['friends' => 3, 'groups' => 3], collect($turns)->countBy()->sortKeys()->all());
    }

    public function test_a_person_is_kept_once_and_may_move_once_to_the_division_they_fit(): void
    {
        $this->paired();
        $g = $this->group();
        $this->on(['myFriendsReadAt' => now('Asia/Manila')]);
        $groups = $this->batch(['name' => 'Influencers']);
        $friends = $this->friendsBatch();
        $farm = $this->friend('farm.friend', ['about' => 'Farmer']);
        $read = ['lookedAt' => now('Asia/Manila')->subDays(3), 'creator' => false, 'batchId' => $groups->id];
        $fits = $this->person($read + ['fbKey' => 'fits.here', 'status' => 'skipped', 'skipCode' => 'pro', 'friendsCount' => 4100]);
        $others = [
            $this->person($read + ['fbKey' => 'too.small', 'status' => 'skipped', 'skipCode' => 'pro', 'friendsCount' => 300]),
            $this->person($read + ['fbKey' => 'was.asked', 'status' => 'requested', 'requestedAt' => now('Asia/Manila'), 'nextCheckAt' => now('Asia/Manila')->addDays(3)]),
            $this->person($read + ['fbKey' => 'no.answer', 'status' => 'cancelled', 'requestedAt' => now('Asia/Manila')->subDays(20)]),
            $this->person($read + ['fbKey' => 'left.out', 'status' => 'skipped', 'skipCode' => 'admin', 'friendsCount' => 4100]),
            $this->person(['batchId' => $groups->id, 'fbKey' => 'theirs.still', 'status' => 'found', 'postsSeen' => 3]),
        ];

        $scan = FbfScan::create(['usersId' => $this->uid(), 'batchId' => $friends->id, 'kind' => 'friend', 'friendId' => $farm->id, 'status' => 'scanning', 'startedAt' => now('Asia/Manila'), 'delete_status' => 'active']);
        $keys = ['fits.here', 'too.small', 'was.asked', 'no.answer', 'left.out', 'theirs.still', 'brand.new'];
        $this->report('fr-' . $scan->id, true, ['people' => array_map(fn ($k) => ['url' => 'https://www.facebook.com/' . $k, 'name' => $k], $keys)])->assertOk();
        $fits = $fits->fresh();
        $this->assertSame([$friends->id, 'looked', $groups->id, $farm->id, null], [$fits->batchId, $fits->status, $fits->adoptedFrom, $fits->friendId, $fits->skipCode]);
        foreach ($others as $p) {
            $this->assertSame([$groups->id, $p->status], [$p->fresh()->batchId, $p->fresh()->status], $p->fbKey);
        }
        $this->assertSame(7, FbfPerson::count()); // nobody twice, one new
        $this->assertSame($friends->id, FbfPerson::where('fbKey', 'brand.new')->first()->batchId);

        // left out here too: they do not go round again, whatever they have now
        $fits->forceFill(['status' => 'skipped', 'skipCode' => 'score', 'score' => 20, 'creator' => true, 'followers' => 50000, 'postsWeek' => 3])->save();
        $scan = FbfScan::create(['usersId' => $this->uid(), 'batchId' => $groups->id, 'kind' => 'group', 'groupId' => $g->id, 'status' => 'scanning', 'startedAt' => now('Asia/Manila'), 'delete_status' => 'active']);
        $this->report('fs-' . $scan->id, true, ['people' => [['url' => 'https://www.facebook.com/fits.here', 'posts' => 4]]])->assertOk();
        $this->assertSame([$friends->id, 'skipped'], [$fits->fresh()->batchId, $fits->fresh()->status]);
    }

    public function test_an_older_extension_still_checks_and_cancels_but_does_not_read_or_ask(): void
    {
        $this->paired();
        $this->group();
        $this->on(['nextRequestAt' => now('Asia/Manila')->subMinute()]);
        $this->person(['status' => 'queued', 'score' => 90]);
        $open = $this->person(['status' => 'requested', 'requestedAt' => now('Asia/Manila')->subDays(16), 'nextCheckAt' => now('Asia/Manila')->addDay()]);
        $this->version = '1.9.1';
        $task = $this->next()['task'];
        $this->assertSame('fx-' . $open->id, $task['id']);
        $this->report($task['id'], true, ['state' => 'cancelled'])->assertOk();
        $this->later();
        $said = $this->next();
        $this->assertNull($said['task']);
        $this->assertStringContainsString('version 1.10.0 is needed to read profiles and send requests', $said['message']);
        $this->version = '1.10.0';
        $this->assertSame('friend_add', $this->next()['task']['type'] ?? null);
    }

    public function test_the_migration_puts_people_who_were_not_asked_yet_under_the_new_rules(): void
    {
        $migration = require base_path('database/migrations/2026_12_20_500000_fb_friend_finder_influencers_and_friends.php');
        $migration->down();
        $uid = $this->uid();
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        $at = ['created_at' => $now, 'updated_at' => $now];
        DB::table('fbf_settings')->insert($at + ['usersId' => $uid, 'minFollowers' => 1000, 'cancelAfterDays' => 14, 'scoreMin' => 70]);
        $batch = DB::table('fbf_batches')->insertGetId($at + ['usersId' => $uid, 'name' => 'Old', 'goalKind' => 'none', 'minFollowers' => 2000, 'status' => 'running']);
        $add = fn (string $key, array $f) => DB::table('fbf_people')->insertGetId($at + $f + ['usersId' => $uid, 'batchId' => $batch, 'fbKey' => $key,
            'profileUrl' => 'https://www.facebook.com/' . $key, 'status' => 'found', 'delete_status' => 'active']);
        $few = $add('few.followers', ['status' => 'queued', 'score' => 90, 'followers' => 4000]);
        $many = $add('many.followers', ['status' => 'queued', 'score' => 90, 'followers' => 40000, 'lookedAt' => $now, 'scoredAt' => $now]);
        $byHand = $add('by.hand', ['status' => 'queued', 'score' => 40, 'followers' => 500]);
        $low = $add('low.score', ['status' => 'skipped', 'score' => 30, 'scoredAt' => $now, 'skipReason' => 'AI score 30 (needs 70).']);
        $friend = $add('was.friend', ['status' => 'skipped', 'skipReason' => 'Already your friend.']);
        $sent = $add('was.sent', ['status' => 'requested', 'followers' => 900, 'requestedAt' => $now]);
        $made = $add('is.friend', ['status' => 'accepted', 'name' => 'New Friend', 'score' => 88]);

        $migration->up();
        $migration->up(); // twice is safe

        $of = function (int $id) {
            $p = FbfPerson::find($id);

            return [$p->status, $p->skipCode];
        };
        $this->assertSame([['skipped', 'reach'], ['found', null], ['queued', 'forced'], ['skipped', 'score'], ['skipped', 'relation'], ['requested', null]], array_map($of, [$few, $many, $byHand, $low, $friend, $sent]));
        $this->assertNull(FbfPerson::find($many)->lookedAt);
        $s = FbfSetting::for($uid);
        $this->assertSame([15000, 15, true, 1.0, 8, 5000, 3000, 2], [$s->minFollowers, $s->cancelAfterDays, $s->needPro, $s->minPostsWeek, $s->activeWeeks, $s->fofMinFollowers, $s->fofMinFriends, $s->listsPerDay]);
        $this->assertSame(['groups', null], [FbfBatch::find($batch)->source, FbfBatch::find($batch)->minFollowers]);
        $f = FbfFriend::sole();
        $this->assertSame(['is.friend', 'New Friend', $made, 88], [$f->fbKey, $f->name, $f->personId, $f->score]);
    }
}
