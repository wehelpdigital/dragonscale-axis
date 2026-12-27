<?php

namespace Tests\Feature\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupFinderBatch;
use App\Models\StudioGroupSearch;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupFinder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-27: "move that feature setting to its own page under group manager, and we
 * want that every batch is per company meaning you create a new batch with its own
 * settings, words, etc. select which company is it for, and do a search process.
 * all existing and previous batches by the way to avoid conflict goes to anee.io".
 * Facebook > Group manager > Group finder (/studio-group-finder); the extension's
 * steps themselves: StudioGroupJoinTest.
 */
class StudioGroupFinderBatchesTest extends StudioTestCase
{
    private string $key = '';

    private int $n = 0;

    private function paired(array $over = []): StudioShareSetting
    {
        $s = StudioShareSetting::for($this->admin()->id);
        $s->update(array_merge(['voice' => 'I am Ana, founder of anee.io.', 'dayStart' => '08:00', 'dayEnd' => '21:00', 'groupsLink' => false], $over));
        $this->travel(-1)->days();
        $this->key = $s->issueAgentToken();
        $this->travelBack();
        $this->travelTo(Carbon::parse(self::NOW, 'Asia/Manila'));

        return $s->fresh();
    }

    private function next(): array
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => '1.2.0'])
            ->json('POST', '/api/studio-share/v1/next')->assertOk()->json('data');
    }

    private function report(string $id, bool $ok, array $result = [], array $error = [])
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->key, 'X-Agent-Version' => '1.2.0'])
            ->json('POST', '/api/studio-share/v1/report', array_filter(['taskId' => $id, 'ok' => $ok, 'result' => $result, 'error' => $error], fn ($v) => $v !== []));
    }

    private function batch(string $brand = 'aneeio', array $over = []): StudioGroupFinderBatch
    {
        return StudioGroupFinderBatch::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $this->brand($brand)->id, 'name' => 'Batch ' . (++$this->n),
            'status' => 'running', 'startedAt' => now(), 'delete_status' => 'active'], $over));
    }

    private function term(StudioGroupFinderBatch $b, string $words, array $over = []): StudioGroupSearch
    {
        return StudioGroupSearch::create(array_merge(['usersId' => $this->admin()->id, 'brandId' => $b->brandId, 'batchId' => $b->id, 'term' => $words, 'status' => 'active', 'delete_status' => 'active'], $over));
    }

    private function group(?StudioGroupFinderBatch $b, array $over = []): StudioFbGroup
    {
        $id = (string) (900100 + $this->n++);

        return StudioFbGroup::create(array_merge([
            'usersId' => $this->admin()->id, 'brandId' => $b ? $b->brandId : $this->brand()->id, 'name' => 'Group ' . $id, 'url' => 'https://www.facebook.com/groups/' . $id . '/',
            'fbGroupId' => $id, 'status' => 'active', 'membership' => 'not_member', 'checkedAt' => now('Asia/Manila'), 'source' => 'finder',
            'joinStatus' => 'queued', 'finderBatchId' => $b ? $b->id : null, 'delete_status' => 'active',
        ], $over));
    }

    /** Past every wait (the batches' random ones, the account's gap, the 5 minutes between steps). */
    private function pastTheWait(): void
    {
        $now = now('Asia/Manila');
        $at = $now->copy();
        foreach (StudioGroupFinderBatch::where('status', 'running')->get() as $b) {
            if (! $b->nextAt || $b->nextAt->lt($now->copy()->setTime(8, 0))) {
                $b->forceFill(['nextAt' => $now])->save();
            } elseif ($b->nextAt->gt($at)) {
                $at = $b->nextAt->copy();
            }
        }
        $s = StudioShareSetting::for($this->admin()->id);
        if ($s->joinNextAt && $s->joinNextAt->gt($at)) {
            $at = $s->joinNextAt->copy();
        }
        $this->travelTo($at->addMinutes(6));
    }

    private function form(array $over = []): array
    {
        return array_merge([
            'name' => 'Rice farming groups', 'brandId' => $this->brand()->id, 'words' => "rice farming\nPalay,  rice   FARMING, organic farming",
            'dailyMax' => 2, 'searchesPerDay' => 1, 'gapMin' => 60, 'gapMax' => 240, 'minMembers' => 5000, 'maxMembers' => '', 'privacy' => 'public',
            'minPostsWeek' => 3, 'skipWords' => 'Buy and Sell, loan,, casino', 'answer' => 1, 'about' => 'I run anee.io, an AI farming app.', 'repeatDays' => 7,
        ], $over);
    }

    // ------------------------------------------------------------------

    public function test_its_own_page_where_each_batch_is_for_one_company_with_its_own_words_and_settings(): void
    {
        $admin = $this->admin();
        $this->paired();
        $this->actingAs($admin)->get(route('studio-group-finder.index'))->assertOk()
            ->assertSee('Group finder')->assertSee('New batch')->assertSee('Save &amp; start', false)->assertSee('"installed":true', false);
        // the Groups page no longer has the card: a link to the new page instead
        $this->actingAs($admin)->get(route('studio-groups.index'))->assertOk()
            ->assertDontSee('Find and join groups for')->assertDontSee('Save joining settings')->assertSee(route('studio-group-finder.index'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('studio-groups.terms'));

        $save = fn (array $over = []) => $this->actingAs($admin)->postJson(route('studio-group-finder.save'), $this->form($over));
        $save(['name' => ''])->assertStatus(422)->assertJsonFragment(['message' => 'Give the batch a name, e.g. "Rice farming groups".']);
        $save(['brandId' => 99999])->assertStatus(422)->assertJsonFragment(['message' => 'Pick the company the batch is for.']);
        $save(['dailyMax' => 11])->assertStatus(422)->assertJsonFragment(['message' => 'Ten joins a day is the most (3 or fewer is safer).']);
        $save(['gapMax' => 50])->assertStatus(422)->assertJsonFragment(['message' => 'The longest wait between joins must be at least the shortest.']);
        $save(['maxMembers' => 4000])->assertStatus(422)->assertJsonFragment(['message' => '"At most" members must be more than "at least".']);
        $save(['repeatDays' => 5])->assertStatus(422);
        $save(['words' => '', 'start' => 1])->assertStatus(422)->assertJsonFragment(['message' => 'Add the search words first: what the groups are about, like "rice farming".']);
        $this->assertSame(0, StudioGroupFinderBatch::count());

        $id = $save(['start' => 1])->assertOk()->json('data.id');
        $b = StudioGroupFinderBatch::findOrFail($id);
        $this->assertSame(['running', $this->brand()->id, 2, 1, 60, 240, 5000, null, 'public', 3, 'buy and sell, loan, casino', true, 'I run anee.io, an AI farming app.', 7],
            [$b->status, $b->brandId, $b->dailyMax, $b->searchesPerDay, $b->gapMin, $b->gapMax, $b->minMembers, $b->maxMembers, $b->privacy, $b->minPostsWeek, $b->skipWords, $b->answer, $b->about, $b->repeatDays]);
        $this->assertNotNull($b->startedAt);
        $words = StudioGroupSearch::where('batchId', $b->id)->orderBy('id')->get();
        $this->assertSame(['rice farming', 'Palay', 'organic farming'], $words->pluck('term')->all(), 'each word once');
        $this->assertSame([$this->brand()->id], $words->pluck('brandId')->unique()->values()->all());

        // a second batch, for another company, a draft
        $jt = $save(['name' => 'AI marketing groups', 'brandId' => $this->brand('johntugare')->id, 'words' => 'AI marketing Philippines', 'minMembers' => 2000])->assertOk()->json('data.id');
        $this->assertSame('draft', StudioGroupFinderBatch::find($jt)->status);

        $data = $this->actingAs($admin)->getJson(route('studio-group-finder.data', ['id' => $id]))->assertOk();
        $data->assertJsonCount(2, 'data.batches')->assertJsonPath('data.batches.0.id', $id)
            ->assertJsonPath('data.current.id', $id)->assertJsonCount(3, 'data.current.terms')->assertJsonPath('data.current.cfg.minMembers', 5000)
            ->assertJsonPath('data.current.brandName', 'anee.io')->assertJsonPath('data.account.joinsMax', StudioGroupFinder::ACCOUNT_JOINS_MAX)
            ->assertJsonPath('data.batches.1.cfg.minMembers', 2000)->assertJsonPath('data.batches.1.statusLabel', 'Not started');

        // editing: the company stays once it has started; a draft may move
        $save(['id' => $id, 'brandId' => $this->brand('johntugare')->id])->assertStatus(422)->assertJsonFragment(['message' => 'The company stays once the batch has started. Make a new batch for ' . $this->brand('johntugare')->name . '.']);
        $save(['id' => $id, 'name' => 'Rice groups', 'dailyMax' => 1, 'words' => 'ignored on edit'])->assertOk();
        $this->assertSame(['Rice groups', 1, 3], [$b->fresh()->name, $b->fresh()->dailyMax, StudioGroupSearch::where('batchId', $b->id)->count()]);
        $save(['id' => $jt, 'brandId' => $this->brand()->id, 'words' => ''])->assertOk();
        $this->assertSame([$this->brand()->id], StudioGroupSearch::where('batchId', $jt)->pluck('brandId')->unique()->values()->all(), 'a draft\'s words follow its company');

        // its words: added, once, at most 20, paused, removed; only the admin's own
        $terms = fn (array $body) => $this->actingAs($admin)->postJson(route('studio-group-finder.terms'), $body);
        $terms(['batchId' => $id, 'term' => 'x'])->assertStatus(422)->assertJsonFragment(['message' => 'Use at least 2 letters.']);
        $terms(['batchId' => $id, 'term' => 'ORGANIC farming'])->assertStatus(422)->assertJsonFragment(['message' => '"ORGANIC farming" is already in this batch.']);
        $terms(['batchId' => $jt, 'term' => 'organic farming'])->assertOk();
        $t = StudioGroupSearch::where('batchId', $id)->where('term', 'Palay')->sole();
        $terms(['id' => $t->id, 'action' => 'pause'])->assertOk();
        $this->assertSame('paused', $t->fresh()->status);
        $other = $this->admin('other@example.test');
        $this->actingAs($other)->postJson(route('studio-group-finder.terms'), ['id' => $t->id, 'action' => 'delete'])->assertStatus(404);
        $this->actingAs($other)->postJson(route('studio-group-finder.terms'), ['batchId' => $id, 'term' => 'their words'])->assertStatus(404);
        $this->actingAs($other)->getJson(route('studio-group-finder.data'))->assertOk()->assertJsonCount(0, 'data.batches');
        $terms(['id' => $t->id, 'action' => 'delete'])->assertOk();
        $this->assertSame('deleted', $t->fresh()->delete_status);
        for ($i = StudioGroupSearch::active()->where('batchId', $jt)->count(); $i < StudioGroupFinder::TERMS_MAX; $i++) {
            $this->term(StudioGroupFinderBatch::find($jt), 'words ' . $i);
        }
        $terms(['batchId' => $jt, 'term' => 'one too many'])->assertStatus(422)->assertJsonFragment(['message' => 'At most 20 search words per batch. Remove one first.']);
    }

    public function test_the_earlier_search_words_and_settings_go_to_one_aneeio_batch(): void
    {
        $admin = $this->admin();
        $other = $this->admin('other@example.test');
        StudioShareSetting::for($admin->id)->update(['joinEnabled' => true, 'joinDailyMax' => 2, 'joinSearchesPerDay' => 1, 'joinGapMin' => 60, 'joinGapMax' => 200,
            'joinMinMembers' => 3000, 'joinPrivacy' => 'public', 'joinSkipWords' => 'loan', 'joinAnswer' => false, 'joinAbout' => 'I farm rice.', 'joinNextAt' => now()->addHour()]);
        StudioShareSetting::for($other->id)->update(['joinEnabled' => false]);
        $make = fn (int $uid, string $brand, string $term, array $over = []) => DB::table('studio_group_searches')->insertGetId(array_merge([
            'usersId' => $uid, 'brandId' => $this->brand($brand)->id, 'term' => $term, 'status' => 'active', 'delete_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ], $over));
        $a = $make($admin->id, 'aneeio', 'rice farming');
        $j = $make($admin->id, 'johntugare', 'AI marketing');
        $gone = $make($admin->id, 'johntugare', 'old words', ['delete_status' => 'deleted']);
        $o = $make($other->id, 'johntugare', 'their words');
        $waiting = $this->group(null, ['brandId' => $this->brand('johntugare')->id, 'searchId' => $j]);
        $joined = $this->group(null, ['joinStatus' => 'joined', 'membership' => 'member']);
        $manual = $this->group(null, ['source' => 'manual', 'joinStatus' => null, 'membership' => 'member']);

        $migration = require base_path('database/migrations/2026_12_27_100000_studio_group_finder_batches.php');
        $migration->up();
        $migration->up(); // once only

        $mine = StudioGroupFinderBatch::where('usersId', $admin->id)->sole();
        $this->assertSame(['Earlier search words', $this->brand()->id, 'running', 2, 1, 60, 200, 3000, 'public', 'loan', false, 'I farm rice.', 7],
            [$mine->name, $mine->brandId, $mine->status, $mine->dailyMax, $mine->searchesPerDay, $mine->gapMin, $mine->gapMax, $mine->minMembers, $mine->privacy,
                $mine->skipWords, $mine->answer, $mine->about, $mine->repeatDays]);
        foreach ([$a, $j, $gone] as $id) {
            $row = StudioGroupSearch::find($id);
            $this->assertSame([$mine->id, $this->brand()->id], [$row->batchId, $row->brandId], 'every word of every company is anee.io\'s now');
        }
        $this->assertSame([$mine->id, $mine->id, null], [$waiting->fresh()->finderBatchId, $joined->fresh()->finderBatchId, $manual->fresh()->finderBatchId]);
        $this->assertSame($this->brand('johntugare')->id, $waiting->fresh()->brandId, 'the groups stay on the lists they are on');

        $theirs = StudioGroupFinderBatch::where('usersId', $other->id)->sole();
        $this->assertSame(['paused', $this->brand()->id], [$theirs->status, $theirs->brandId], 'switched off before: paused');
        $this->assertSame($theirs->id, StudioGroupSearch::find($o)->batchId);

        // and it goes on where it was: the waiting group is joined, with its settings
        $this->paired();
        $this->travelTo(now()->addHours(2));
        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame(['gj-' . $waiting->id, 3000, 'public', false], [$task['id'], $task['minMembers'], $task['privacy'], $task['answer']]);
    }

    public function test_batches_take_turns_each_with_its_own_settings_within_the_account_ceilings(): void
    {
        $this->paired();
        $anee = $this->batch('aneeio', ['name' => 'Farm groups', 'dailyMax' => 1, 'minMembers' => 1000, 'gapMin' => 20, 'gapMax' => 30]);
        $jt = $this->batch('johntugare', ['name' => 'Marketing groups', 'dailyMax' => 2, 'minMembers' => 50000, 'privacy' => 'private', 'gapMin' => 20, 'gapMax' => 30]);
        $a1 = $this->group($anee);
        $a2 = $this->group($anee);
        $j1 = $this->group($jt);
        $j2 = $this->group($jt);
        $paused = $this->batch('aneeio', ['status' => 'paused']);
        $this->group($paused);

        $order = [];
        for ($i = 0; $i < 3; $i++) {
            $this->pastTheWait();
            $task = $this->next()['task'];
            $this->assertSame('group_join', $task['type'] ?? null);
            $order[] = $task['id'];
            $mine = $task['id'] === 'gj-' . $a1->id;
            $this->assertSame($mine ? [1000, 'any'] : [50000, 'private'], [$task['minMembers'], $task['privacy']], 'each batch\'s own requirements');
            $this->report($task['id'], true, ['requested' => true])->assertOk();
        }
        $this->assertSame(['gj-' . $a1->id, 'gj-' . $j1->id, 'gj-' . $j2->id], $order, 'they take turns; anee.io\'s 1 join a day is done after the first');
        $this->assertSame('queued', $a2->fresh()->joinStatus);
        $this->pastTheWait();
        $d = $this->next();
        $this->assertNull($d['task']);
        $this->assertStringContainsString('today\'s', $d['message']);

        // tomorrow: the account's ceiling holds whatever the batches allow
        $this->travelTo(Carbon::parse('2026-11-26 09:00:00', 'Asia/Manila'));
        $big = $this->batch('aneeio', ['dailyMax' => 10]);
        for ($i = 0; $i < StudioGroupFinder::ACCOUNT_JOINS_MAX; $i++) {
            $this->group($big, ['joinStatus' => 'requested', 'membership' => 'requested', 'joinStartedAt' => now(), 'joinRequestedAt' => now(), 'checkedAt' => now()->addDays(5)]);
        }
        $this->pastTheWait();
        $d = $this->next();
        $this->assertNull($d['task']);
        $this->assertSame('Today\'s 10 group joins (all Group finder batches together) are done; more tomorrow.', $d['message']);
    }

    public function test_a_search_adds_to_the_batchs_company_with_the_batchs_requirements(): void
    {
        $this->paired();
        $jt = $this->batch('johntugare', ['minMembers' => 50000]);
        $t = $this->term($jt, 'AI marketing');
        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame('gf-' . $t->id, $task['id']);
        $hit = fn (string $id, int $members) => ['url' => 'https://www.facebook.com/groups/' . $id . '/', 'name' => 'Group ' . $id, 'privacy' => 'public', 'memberCount' => $members, 'postsWeek' => 20];
        $this->report($task['id'], true, ['groups' => [$hit('big', 90000), $hit('small', 9000)]])->assertOk();
        $added = StudioFbGroup::where('source', 'finder')->get();
        $this->assertSame(['big'], $added->pluck('fbGroupId')->all(), 'fewer than this batch\'s 50,000 members: not added');
        $this->assertSame([$this->brand('johntugare')->id, $jt->id, 'queued'], [$added[0]->brandId, $added[0]->finderBatchId, $added[0]->joinStatus]);
    }

    public function test_a_batch_that_searches_once_finishes_and_can_run_again(): void
    {
        $admin = $this->admin();
        $this->paired();
        $b = $this->batch('aneeio', ['repeatDays' => 0, 'gapMin' => 20, 'gapMax' => 20]);
        $t = $this->term($b, 'rice farming');

        // a failed search is tried again first
        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->report($task['id'], false, [], ['code' => 'page_not_loaded', 'message' => 'The page did not load.'])->assertOk();
        $this->pastTheWait();
        $this->assertNull($this->next()['task'], 'not before 3 hours');
        $this->assertSame('running', $b->fresh()->status);
        $this->actingAs($admin)->getJson(route('studio-group-finder.data'))->assertJsonPath('data.current.terms.0.retrying', true);
        $this->travel(3)->hours();
        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame('gf-' . $t->id, $task['id']);
        $this->report($task['id'], true, ['groups' => [['url' => 'https://www.facebook.com/groups/ricefarmers/', 'name' => 'Rice farmers', 'privacy' => 'public', 'memberCount' => 9000, 'postsWeek' => 20]]])->assertOk();
        $g = StudioFbGroup::where('fbGroupId', 'ricefarmers')->sole();

        $this->pastTheWait();
        $task = $this->next()['task'];
        $this->assertSame('gj-' . $g->id, $task['id']);
        $this->assertSame('running', $b->fresh()->status, 'a group was still being joined');
        $this->report($task['id'], true, ['requested' => true])->assertOk();

        $this->pastTheWait();
        $this->next();
        $b->refresh();
        $this->assertSame('done', $b->status, 'searched once and its group handled');
        $this->assertNotNull($b->finishedAt);
        $this->actingAs($admin)->getJson(route('studio-group-finder.data'))->assertJsonPath('data.current.statusLabel', 'Finished');
        $this->assertFalse(StudioGroupFinder::on($admin->id));

        $act = fn (string $action) => $this->actingAs($admin)->postJson(route('studio-group-finder.action'), ['id' => $b->id, 'action' => $action]);
        $act('pause')->assertStatus(422);
        $act('again')->assertOk();
        $this->assertSame(['running', null], [$b->fresh()->status, $t->fresh()->lastSearchedAt]);
        $this->pastTheWait();
        $this->assertSame('gf-' . $t->id, $this->next()['task']['id'], 'its words are searched again');
    }

    public function test_start_pause_resume_and_remove(): void
    {
        $admin = $this->admin();
        $this->paired();
        $b = $this->batch('aneeio', ['status' => 'draft', 'startedAt' => null]);
        $act = fn (string $action, ?int $id = null) => $this->actingAs($admin)->postJson(route('studio-group-finder.action'), ['id' => $id ?? $b->id, 'action' => $action]);
        $act('start')->assertStatus(422)->assertJsonFragment(['message' => 'Add the search words first: what the groups are about, like "rice farming".']);
        $this->term($b, 'rice farming');
        $act('pause')->assertStatus(422);
        $act('start')->assertOk();
        $this->assertSame('running', $b->fresh()->status);
        $this->assertTrue(StudioGroupFinder::on($admin->id));
        $act('pause')->assertOk();
        $this->assertSame('paused', $b->fresh()->status);
        $this->assertFalse(StudioGroupFinder::hasWork(StudioShareSetting::for($admin->id)));
        $act('resume')->assertOk();
        $this->assertSame('running', $b->fresh()->status);
        $this->actingAs($this->admin('other@example.test'))->postJson(route('studio-group-finder.action'), ['id' => $b->id, 'action' => 'pause'])->assertStatus(404);

        $queued = $this->group($b);
        $joined = $this->group($b, ['joinStatus' => 'joined', 'membership' => 'member']);
        $act('delete')->assertOk();
        $this->assertSame('deleted', $b->fresh()->delete_status);
        $this->assertSame(0, StudioGroupSearch::active()->where('batchId', $b->id)->count());
        $this->assertSame(['skipped', 'active'], [$queued->fresh()->joinStatus, $queued->fresh()->delete_status], 'still on the list, not joined');
        $this->assertSame(['joined', 'active'], [$joined->fresh()->joinStatus, $joined->fresh()->delete_status]);
        $this->assertFalse(StudioGroupFinder::on($admin->id));
        $act('resume')->assertStatus(404);
    }
}
