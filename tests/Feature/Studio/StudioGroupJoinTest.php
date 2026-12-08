<?php

namespace Tests\Feature\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupSearch;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupFinder;
use App\Services\Studio\StudioGroupShares;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 2026-12-08: "using the fb extension, and settings setup in the mother app ...
 * automate joining of fb groups using my personal profile, and add it to the fb
 * group list in studio ... a setting for the search terms ... requirements like
 * the # of members ... if joining has a form to join, let ai answer it ... random
 * interval ... limits per day ... if checker tried to join but checked not yet
 * joined more than 30 days of joining, then tag it as unjoinable".
 * The extension (1.2.0) searches Facebook (group_search) and joins (group_join)
 * in the admin's own Chrome; DS AXIS decides what, when, and writes the answers.
 */
class StudioGroupJoinTest extends StudioTestCase
{
    private string $key = '';

    private string $version = '1.2.0';

    private int $n = 0;

    private function paired(array $over = []): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(array_merge(['voice' => 'I am Ana, founder of anee.io. I write in Taglish.', 'dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false], $over));
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));

        return $s->fresh();
    }

    private function at(string $when): Carbon
    {
        return Carbon::parse($when, 'Asia/Manila');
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

    private function term(string $words = 'rice farming', array $over = []): StudioGroupSearch
    {
        return StudioGroupSearch::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'term' => $words, 'status' => 'active', 'delete_status' => 'active'], $over));
    }

    private function group(array $over = []): StudioFbGroup
    {
        $id = (string) (800100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'not_member', 'checkedAt' => now('Asia/Manila'), 'source' => 'finder',
            'joinStatus' => 'queued', 'delete_status' => 'active',
        ], $over));
    }

    /** Past the random wait before the next join or search (and the 5 minutes between steps); the day's first wait is skipped (tested on its own). */
    private function pastTheWait(): void
    {
        $s = StudioShareSetting::for($this->admin()->id);
        if (! $s->joinNextAt || $s->joinNextAt->lt(now('Asia/Manila')->setTime(8, 0))) {
            $s->forceFill(['joinNextAt' => now()])->save();
        }
        $next = $s->joinNextAt;
        $this->travelTo($next->gt(now()) ? $next->copy()->addMinutes(6) : now()->addMinutes(6));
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

    private function hit(string $url, ?string $name, ?int $members, array $over = []): array
    {
        return array_merge(['url' => $url, 'name' => $name, 'privacy' => 'public', 'memberCount' => $members, 'postsWeek' => 20, 'joined' => false, 'requested' => false, 'about' => ''], $over);
    }

    // ------------------------------------------------------------------

    public function test_the_settings_have_safe_defaults_and_search_words_are_per_company(): void
    {
        $s = $this->paired();
        $c = StudioGroupFinder::cfg($s);
        $this->assertSame([true, 3, 2, 45, 150, 1000, null, 'any', 1, true], [$c['enabled'], $c['dailyMax'], $c['searchesPerDay'], $c['gapMin'], $c['gapMax'], $c['minMembers'], $c['maxMembers'], $c['privacy'], $c['minPostsWeek'], $c['answer']]);

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('studio-groups.index', ['brand' => $this->brand()->id]))->assertOk()
            ->assertSee('Find and join groups for')->assertSee('unjoinable')->assertSee('Save joining settings')->assertSee('"finder":true', false);

        $terms = fn (array $body) => $this->actingAs($admin)->postJson(route('studio-groups.terms'), $body);
        $terms(['brandId' => $this->brand()->id, 'term' => 'x'])->assertStatus(422)->assertJsonFragment(['message' => 'Use at least 2 letters.']);
        $terms(['brandId' => 99999, 'term' => 'rice farming'])->assertStatus(422);
        $terms(['brandId' => $this->brand()->id, 'term' => '  rice   farming '])->assertOk();
        $terms(['brandId' => $this->brand()->id, 'term' => 'Rice Farming'])->assertStatus(422)->assertJsonFragment(['message' => '"Rice Farming" is already on anee.io\'s search words.']);
        $terms(['brandId' => $this->brand('johntugare')->id, 'term' => 'rice farming'])->assertOk();
        $t = StudioGroupSearch::where('brandId', $this->brand()->id)->sole();
        $this->assertSame(['rice farming', 'active'], [$t->term, $t->status]);

        $terms(['id' => $t->id, 'action' => 'pause'])->assertOk();
        $this->assertSame('paused', $t->fresh()->status);
        $this->actingAs($this->admin('other@example.test'))->postJson(route('studio-groups.terms'), ['id' => $t->id, 'action' => 'delete'])->assertStatus(404);
        $terms(['id' => $t->id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $t->fresh()->delete_status);

        $data = $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk();
        $data->assertJsonPath('data.join.cfg.dailyMax', 3)->assertJsonPath('data.join.minAgent', '1.2.0')->assertJsonCount(1, 'data.join.terms')
            ->assertJsonPath('data.join.terms.0.brandId', $this->brand('johntugare')->id);

        $save = fn (array $over) => $this->actingAs($admin)->postJson(route('studio-groups.join-settings'), array_merge([
            'joinEnabled' => 1, 'joinDailyMax' => 2, 'joinSearchesPerDay' => 1, 'joinGapMin' => 60, 'joinGapMax' => 240, 'joinMinMembers' => 5000,
            'joinMaxMembers' => '', 'joinPrivacy' => 'public', 'joinMinPostsWeek' => 3, 'joinSkipWords' => 'Buy and Sell, loan,, casino', 'joinAnswer' => 1,
            'joinAbout' => 'I run anee.io, an AI farming app.',
        ], $over));
        $save(['joinDailyMax' => 11])->assertStatus(422)->assertJsonFragment(['message' => 'Ten joins a day is the most (3 or fewer is safer).']);
        $save(['joinGapMin' => 10])->assertStatus(422)->assertJsonFragment(['message' => 'Wait at least 20 minutes between joins.']);
        $save(['joinGapMax' => 50])->assertStatus(422)->assertJsonFragment(['message' => 'The longest wait between joins must be at least the shortest.']);
        $save(['joinMaxMembers' => 4000])->assertStatus(422)->assertJsonFragment(['message' => '"At most" members must be more than "at least".']);
        $save([])->assertOk()->assertJsonPath('data.skipWords', ['buy and sell', 'loan', 'casino']);
        $c = StudioGroupFinder::cfg($s->fresh());
        $this->assertSame([2, 1, 60, 240, 5000, null, 'public', 3, 'I run anee.io, an AI farming app.'], [$c['dailyMax'], $c['searchesPerDay'], $c['gapMin'], $c['gapMax'], $c['minMembers'], $c['maxMembers'], $c['privacy'], $c['minPostsWeek'], $c['about']]);
    }

    public function test_searches_need_the_new_extension_wait_a_random_while_and_add_the_groups_that_fit(): void
    {
        $this->paired();
        $t = $this->term('rice farming');
        // already on a list (one removed): never added again
        $this->group(['fbGroupId' => 'oldfarmers', 'url' => 'https://www.facebook.com/groups/oldfarmers/', 'delete_status' => 'deleted', 'joinStatus' => null, 'source' => 'manual']);
        $this->group(['fbGroupId' => '555', 'url' => 'https://www.facebook.com/groups/555/', 'brandId' => $this->brand('johntugare')->id, 'joinStatus' => null, 'membership' => 'member', 'source' => 'manual']);

        $this->version = '1.1.0';
        $d = $this->next();
        $this->assertNull($d['task']);
        $this->assertStringContainsString('version 1.2.0 is needed to find and join groups', $d['message']);

        $this->version = '1.2.0';
        $d = $this->next();
        $this->assertNull($d['task'], 'the first search of the day comes a random while into the hours');
        $wait = StudioShareSetting::for($this->admin()->id)->joinNextAt;
        $this->assertTrue($wait->between($this->at('2026-11-25 10:05:00'), $this->at('2026-11-25 10:45:00')), (string) $wait);

        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame(['gf-' . $t->id, 'group_search', 'https://www.facebook.com/search/groups/?q=rice%20farming', 'rice farming'], [$task['id'], $task['type'], $task['url'], $task['term']]);
        $this->assertSame(1, $t->fresh()->searches);
        $paced = StudioShareSetting::for($this->admin()->id)->joinNextAt;
        $minutes = now()->diffInMinutes($paced);
        $this->assertTrue($minutes >= 45 && $minutes <= 150, 'a random 45–150 minutes until the next join or search: ' . $minutes);

        $groups = [
            $this->hit('https://www.facebook.com/groups/ricefarmersph/?ref=search', 'Rice Farmers PH', 52000),
            $this->hit('https://www.facebook.com/groups/tiny/', 'Tiny farm club', 300),                                   // too few members
            $this->hit('https://www.facebook.com/groups/oldfarmers/', 'Old farmers', 90000),                              // removed before
            $this->hit('https://www.facebook.com/groups/555/', 'On another company\'s list', 90000),
            $this->hit('https://www.facebook.com/groups/quiet/', 'Quiet farmers', 9000, ['postsWeek' => 0.2]),            // quiet
            $this->hit('https://www.facebook.com/groups/palay/', 'Palay growers', 8000, ['requested' => true]),
            $this->hit('https://www.facebook.com/groups/mine/', 'Already mine', 4000, ['joined' => true]),
            $this->hit('https://www.facebook.com/groups/unknownsize/', 'Size not shown', null),
            $this->hit('https://www.facebook.com/groups/feed/', 'Facebook feed', 999999),                                 // not a group
            $this->hit('https://www.facebook.com/groups/ricefarmersph/', 'Rice Farmers PH again', 52000),                 // twice in the results
        ];
        $this->report($task['id'], true, ['groups' => $groups, 'steps' => ['Read 10 groups']])->assertOk();

        $added = StudioFbGroup::active()->where('source', 'finder')->orderBy('id')->get();
        $this->assertSame(['ricefarmersph', 'palay', 'mine', 'unknownsize'], $added->pluck('fbGroupId')->all(), 'the biggest first; size unknown last');
        $first = $added[0];
        $this->assertSame([$this->brand()->id, 'Rice Farmers PH', 52000, 20, 'not_member', 'queued', $t->id, 'https://www.facebook.com/groups/ricefarmersph/'],
            [$first->brandId, $first->name, $first->memberCount, $first->postsWeek, $first->membership, $first->joinStatus, $first->searchId, $first->url]);
        $this->assertSame(['requested', 'requested'], [$added[1]->membership, $added[1]->joinStatus]);
        $this->assertNotNull($added[1]->joinRequestedAt);
        $this->assertSame(['unknown', 'joined', null], [$added[2]->membership, $added[2]->joinStatus, $added[2]->checkedAt], 'already in it: checked at the next turn');
        $t->refresh();
        $this->assertSame([4, 4, 10, null], [$t->found, $t->lastFound, $t->lastSeen, $t->lastError]);

        // not searched again for a week; a failed search again in about 3 hours
        $this->assertSame(0, StudioGroupSearch::where('lastSearchedAt', '<', now()->subDays(StudioGroupFinder::SEARCH_AGAIN_DAYS))->count());
        $t2 = $this->term('palay growers');
        $this->travel(4)->hours();
        $task = $this->next()['task'];
        $this->assertSame('gv-' . $added[2]->id, $task['id'], 'the membership check of a group found already joined goes first');
        $this->report($task['id'], true, ['member' => true, 'canPost' => true])->assertOk();
        $this->assertSame(['member', 'joined'], [$added[2]->fresh()->membership, $added[2]->fresh()->joinStatus]);
    }

    public function test_joins_keep_to_the_day_limit_the_waiting_requests_and_report_what_facebook_did(): void
    {
        $this->paired(['joinDailyMax' => 2]);
        $this->claude('[{"i": 0, "text": "Nagtatanim po ako ng palay sa Nueva Ecija at gusto kong matuto pa."}, {"i": 1, "choose": [1]}]');
        $a = $this->group(['name' => 'Rice Farmers PH', 'memberCount' => 52000]);
        $b = $this->group(['name' => 'Palay growers']);
        $c = $this->group(['name' => 'Third group']);

        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame(['gj-' . $a->id, 'group_join', 'https://www.facebook.com/groups/' . $a->fbGroupId . '/', 1000, null, 'any', 1, true],
            [$task['id'], $task['type'], $task['url'], $task['minMembers'], $task['maxMembers'], $task['privacy'], $task['minPostsWeek'], $task['answer']]);
        $a->refresh();
        $this->assertSame(['joining', 1], [$a->joinStatus, $a->joinAttempts]);
        $this->assertSame('A group join is still going.', $this->next()['message']);

        // the group's questions: the AI answers them as the admin
        $asked = ['taskId' => $task['id'], 'questions' => [
            ['i' => 0, 'type' => 'text', 'q' => 'Bakit gusto mong sumali?', 'options' => []],
            ['i' => 1, 'type' => 'choice', 'q' => 'Are you a farmer?', 'options' => ['No', 'Yes', 'Student']],
            ['i' => 2, 'type' => 'multi', 'q' => 'Nothing to pick from', 'options' => []],
        ]];
        $this->api('POST', '/answers', array_merge($asked, ['taskId' => 'gj-' . $b->id]))->assertStatus(404);
        $this->api('POST', '/answers', $asked)->assertOk()
            ->assertJsonPath('data.answers', [['i' => 0, 'text' => 'Nagtatanim po ako ng palay sa Nueva Ecija at gusto kong matuto pa.'], ['i' => 1, 'choose' => [1]]]);
        Http::assertSent(function (Request $r) {
            $system = (string) $r['system'];

            return str_contains($system, 'I am Ana, founder of anee.io') && str_contains($system, 'Never invent facts') && str_contains($r['messages'][0]['content'], 'Are you a farmer?');
        });
        $this->assertSame([['q' => 'Bakit gusto mong sumali?', 'a' => 'Nagtatanim po ako ng palay sa Nueva Ecija at gusto kong matuto pa.'], ['q' => 'Are you a farmer?', 'a' => 'Yes']], $a->fresh()->joinAnswers);

        $this->report($task['id'], true, ['requested' => true, 'joined' => false, 'memberCount' => 52500, 'privacy' => 'private', 'answered' => 2])->assertOk();
        $a->refresh();
        $this->assertSame(['requested', 'requested', 52500, 'private'], [$a->joinStatus, $a->membership, $a->memberCount, $a->privacy]);
        $this->assertNotNull($a->joinRequestedAt);

        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame('gj-' . $b->id, $task['id']);
        $this->report($task['id'], true, ['joined' => true])->assertOk();
        $this->assertSame(['joined', 'member', null], [$b->fresh()->joinStatus, $b->fresh()->membership, $b->fresh()->checkedAt]);

        // two joins today: the third waits for tomorrow (after the new member's check)
        $this->pastTheWait();
        $d = $this->next();
        $this->assertSame('gv-' . $b->id, $d['task']['id'] ?? null, (string) $d['message']);
        $this->report('gv-' . $b->id, true, ['member' => true, 'canPost' => true])->assertOk();
        $this->pastTheWait();
        $d = $this->next();
        $this->assertNull($d['task']);
        $this->assertSame('Today\'s 2 group join(s) are done; more tomorrow.', $d['message']);
        $this->assertSame('queued', $c->fresh()->joinStatus);

        // tomorrow, but 20 requests are still waiting for their admins: no new ones
        for ($i = 0; $i < 19; $i++) {
            $this->group(['joinStatus' => 'requested', 'membership' => 'requested', 'joinRequestedAt' => now(), 'checkedAt' => now()->addDays(5)]);
        }
        $this->travelTo($this->at('2026-11-26 12:00:00'));
        $d = $this->next();
        $this->assertNull($d['task']);
        $this->assertStringContainsString('20 join requests are still waiting', $d['message']);
    }

    public function test_each_failed_join_is_handled_safely(): void
    {
        $s = $this->paired(['joinDailyMax' => 10, 'joinGapMin' => 20, 'joinGapMax' => 20]);
        $run = function (StudioFbGroup $g, string $code, string $message = 'Something.') {
            $this->pastTheWait();
            $task = $this->next()['task'];
            $this->assertSame('gj-' . $g->id, $task['id'] ?? null, $code);
            $this->report($task['id'], false, ['steps' => []], ['code' => $code, 'message' => $message])->assertOk();

            return $g->fresh();
        };

        $g = $run($this->group(), 'requirements', '300 members (fewer than 1,000).');
        $this->assertSame(['skipped', 'Not joined: 300 members (fewer than 1,000).'], [$g->joinStatus, $g->joinError]);

        $g = $run($this->group(), 'questions', 'AI answers to join questions are off.');
        $this->assertSame('skipped', $g->joinStatus);
        $this->assertStringContainsString('asks questions', $g->joinError);

        $g = $run($this->group(), 'group_missing');
        $this->assertSame(['failed', 'paused'], [$g->joinStatus, $g->status]);

        // nothing was pressed: tried again, at most 3 times
        $flaky = $this->group();
        for ($i = 1; $i <= 2; $i++) {
            $flaky = $run($flaky, 'page_not_loaded', 'The page did not load.');
            $this->assertSame(['queued', $i], [$flaky->joinStatus, $flaky->joinAttempts]);
        }
        $flaky = $run($flaky, 'page_not_loaded', 'The page did not load.');
        $this->assertSame(['failed', 3], [$flaky->joinStatus, $flaky->joinAttempts]);

        // Join may have been pressed: the membership check finds out (and it is tried again when it did not go through)
        $g = $run($this->group(), 'unsure', 'Join was pressed but Facebook did not show "Joined".');
        $this->assertSame(['unsure', 'unknown', null], [$g->joinStatus, $g->membership, $g->checkedAt]);
        $this->pastTheWait();
        $this->assertSame('gv-' . $g->id, $this->next()['task']['id']);
        $this->report('gv-' . $g->id, true, ['member' => false, 'requested' => false])->assertOk();
        $this->assertSame(['queued', 'not_member'], [$g->fresh()->joinStatus, $g->fresh()->membership]);
        $g->update(['joinStatus' => 'skipped']);

        // Facebook's limits: joining pauses for a day
        $g = $run($this->group(), 'fb_refused', 'You can\'t join more groups right now.');
        $this->assertSame('queued', $g->joinStatus);
        $this->assertTrue($s->fresh()->joinNextAt->gte(now()->addHours(23)));
        $this->travel(2)->hours();
        $this->assertNotSame('group_join', $this->next()['task']['type'] ?? null);

        // a step handed out and never reported: unsure after 12 minutes, then checked
        $this->travelTo($this->at('2026-11-27 10:00:00'));
        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame('gj-' . $g->id, $task['id']);
        $this->travel(13)->minutes();
        $this->next();
        $this->assertSame(['unsure', 'unknown'], [$g->fresh()->joinStatus, $g->fresh()->membership]);
    }

    public function test_a_request_not_let_in_after_30_days_is_unjoinable_never_joined_again_or_shared_to(): void
    {
        $this->paired();
        $asked = $this->at('2026-10-20 11:00:00');
        $old = $this->group(['name' => 'Strict admins', 'joinStatus' => 'requested', 'membership' => 'requested', 'joinRequestedAt' => $asked, 'checkedAt' => now()->subDays(4)]);
        $recent = $this->group(['name' => 'Slow admins', 'joinStatus' => 'requested', 'membership' => 'requested', 'joinRequestedAt' => now()->subDays(10), 'checkedAt' => now()->subDays(4)]);
        $let = $this->group(['name' => 'Let in', 'joinStatus' => 'requested', 'membership' => 'requested', 'joinRequestedAt' => now()->subDays(40), 'checkedAt' => now()->subDays(4)]);
        $manual = $this->group(['source' => 'manual', 'joinStatus' => null, 'membership' => 'requested', 'checkedAt' => now()->subDay()]);

        $seen = [];
        for ($i = 0; $i < 3; $i++) {
            $this->pastTheWait();
            $task = $this->next()['task'];
            $this->assertSame('group_verify', $task['type']);
            $id = (int) substr($task['id'], 3);
            $seen[] = $id;
            $this->report($task['id'], true, $id === $let->id ? ['member' => true, 'canPost' => true] : ['member' => false, 'requested' => true])->assertOk();
        }
        sort($seen);
        $this->assertSame([$old->id, $recent->id, $let->id], $seen, 'the extension\'s requests every 3 days; a request added by hand every 2');

        $old->refresh();
        $this->assertSame(['unjoinable', 'paused'], [$old->joinStatus, $old->status]);
        $this->assertNotNull($old->unjoinableAt);
        $this->assertStringContainsString('Oct 20, 2026', $old->joinError);
        $this->assertSame('requested', $recent->fresh()->joinStatus);
        $this->assertSame(['joined', 'member'], [$let->fresh()->joinStatus, $let->fresh()->membership], 'let in late: joined, not unjoinable');

        // never joined again, never checked again, never shared to
        $this->actingAs($this->admin())->postJson(route('studio-groups.action'), ['id' => $old->id, 'action' => 'join'])->assertStatus(422);
        $this->travel(5)->days();
        for ($i = 0; $i < 4; $i++) {
            $this->pastTheWait();
            $task = $this->next()['task'];
            $this->assertNotSame('gv-' . $old->id, $task['id'] ?? null);
            if ($task) {
                $this->report($task['id'], true, ['member' => false, 'requested' => true])->assertOk();
            }
        }
        $account = $this->account('facebook', ['brandId' => $this->brand()->id]);
        $post = StudioPost::create(['usersId' => $this->admin()->id, 'brandId' => $this->brand()->id, 'mediaId' => $this->media('image')->id, 'caption' => 'New!',
            'scheduledAt' => now()->subHour(), 'status' => 'published', 'publishedAt' => now()->subMinutes(30), 'delete_status' => 'active']);
        StudioPostTarget::create(['postId' => $post->id, 'accountId' => $account->id, 'platform' => 'facebook', 'status' => 'published', 'externalId' => '1_2',
            'externalUrl' => 'https://www.facebook.com/1_2', 'publishedAt' => now()->subMinutes(30), 'delete_status' => 'active']);
        $old->update(['status' => 'active', 'membership' => 'member']); // even if someone switched it back on
        StudioGroupShares::plan();
        $this->assertSame(0, StudioGroupShare::whereIn('groupId', [$old->id, $recent->id])->count());
        $this->assertSame([$let->id], StudioGroupShare::pluck('groupId')->all());
    }

    public function test_the_page_actions_queue_and_unqueue_joins(): void
    {
        $this->paired();
        $admin = $this->admin();
        $act = fn (StudioFbGroup $g, string $action) => $this->actingAs($admin)->postJson(route('studio-groups.action'), ['id' => $g->id, 'action' => $action]);
        $queued = $this->group();
        $act($queued, 'nojoin')->assertOk();
        $this->assertSame('skipped', $queued->fresh()->joinStatus);
        $act($queued, 'join')->assertOk();
        $this->assertSame(['queued', 0], [$queued->fresh()->joinStatus, $queued->fresh()->joinAttempts]);

        $manual = $this->group(['source' => 'manual', 'joinStatus' => null, 'membership' => 'not_member']);
        $act($manual, 'join')->assertOk();
        $this->assertSame('queued', $manual->fresh()->joinStatus);
        $member = $this->group(['source' => 'manual', 'joinStatus' => null, 'membership' => 'member']);
        $act($member, 'join')->assertStatus(422);

        $data = $this->actingAs($admin)->getJson(route('studio-groups.data'))->assertOk();
        $row = collect($data->json('data.groups'))->firstWhere('id', $queued->id);
        $this->assertSame(['finder', 'queued', 'Waiting to join', 'bg-info text-white'], [$row['source'], $row['joinStatus'], $row['joinLabel'], $row['joinClass']]);
        $this->assertSame(2, $data->json('data.join.queued'));
    }

    public function test_switched_off_nothing_is_searched_or_joined_and_group_sharing_off_still_follows_requests(): void
    {
        $s = $this->paired(['groupsEnabled' => false]);
        $this->term();
        $q = $this->group();
        $manual = $this->group(['source' => 'manual', 'joinStatus' => null, 'membership' => 'unknown', 'checkedAt' => null]);
        $asked = $this->group(['joinStatus' => 'unsure', 'membership' => 'unknown', 'checkedAt' => null, 'joinRequestedAt' => now()]);

        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame('gv-' . $asked->id, $task['id'], 'group sharing off: only the groups the extension asked to join are checked');
        $this->report($task['id'], true, ['member' => true, 'canPost' => true])->assertOk();

        $s->update(['joinEnabled' => false]);
        $this->pastTheWait();
        $d = $this->next();
        $this->assertNull($d['task']);
        $this->assertSame(['queued', null], [$q->fresh()->joinStatus, $manual->fresh()->checkedAt]);
        $this->assertSame(0, StudioGroupSearch::whereNotNull('lastSearchedAt')->count());
    }
}
