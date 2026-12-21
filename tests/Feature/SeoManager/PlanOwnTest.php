<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Plans\PlanIntake;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use App\Modules\SeoManager\Services\Plans\PlanOwn;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * The admin's own things in the action plan: a thing in a batch, a batch of their own, editing and
 * removing, what a new analysis and the checks do with them, and what the desktop app gets.
 */
class PlanOwnTest extends SeoTestCase
{
    private SeoSite $site;
    private int $fp = 0;

    protected function setUp(): void
    {
        parent::setUp();
        PlanOwn::forget();
        DesktopApp::forget();
        Http::fake(fn ($r) => str_contains($r->url(), '/contact') ? Http::response(self::html('Contact us', 'We are here.'), 200, ['Content-Type' => 'text/html']) : Http::response('', 404));
        $this->site = $this->site('anee', 'https://anee.io');
    }

    private function batch(int $number = 1, array $over = []): SeoPlanBatch
    {
        return SeoPlanBatch::create($over + ['usersId' => $this->site->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => $number, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
    }

    private function save(array $over = [], string $who = 'admin@example.test')
    {
        return $this->actingAs($this->admin($who))->postJson('/seo-plans-own', $over + ['batchId' => 0, 'siteId' => $this->site->id, 'title' => 'Add our new opening hours', 'group' => 'pages', 'impact' => 'high']);
    }

    private function issue(string $code = 'title_short'): SeoIssue
    {
        return SeoIssue::create(['usersId' => $this->site->usersId, 'siteId' => $this->site->id, 'fingerprint' => 'fp' . ++$this->fp, 'code' => $code, 'category' => 'content', 'severity' => 'medium',
            'title' => 'A problem: ' . $code, 'detail' => 'Details of it.', 'url' => 'https://anee.io/p' . $this->fp, 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active']);
    }

    private function analyze(): SeoPlan
    {
        $run = SeoRun::create(['usersId' => $this->site->usersId, 'siteId' => $this->site->id, 'trigger' => 'manual', 'status' => SeoRun::DONE, 'score' => 70, 'summary' => 'Fine.', 'steps' => [],
            'stats' => ['ran' => ['crawl', 'site'], 'pages' => 12], 'startedAt' => Carbon::now(), 'finishedAt' => Carbon::now()]);
        $this->site->update(['score' => 70, 'lastRunId' => $run->id, 'lastAnalyzedAt' => $run->finishedAt]);
        $this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk();
        $this->artisan('seo:work');
        $plan = SeoPlan::orderByDesc('id')->first();
        $this->assertSame(SeoPlan::DONE, $plan->status, (string) $plan->error);

        return $plan;
    }

    // ------------------------------------------------------------------

    public function test_a_thing_of_the_admins_goes_in_an_open_batch(): void
    {
        $b = $this->batch();
        $r = $this->save(['batchId' => $b->id, 'what' => 'Monday to Saturday, 8 to 5.', 'url' => '/contact', 'keyword' => 'anee contact'])->assertOk()->assertJsonPath('data.batchId', $b->id)->assertJsonPath('message', 'Added to Batch 1.');
        $i = SeoPlanItem::find($r->json('data.itemId'));
        $this->assertSame(['Add our new opening hours', 'Monday to Saturday, 8 to 5.', 'https://anee.io/contact', 'anee contact', 'pages', 'content', 'high', 'you', 'todo'],
            [$i->title, $i->what, $i->url, $i->keyword, $i->taskGroup, $i->area, $i->impact, $i->writtenBy, $i->status]);
        $this->assertSame('page_changed', $i->checkRule['type'], 'DS AXIS sees when the page changes');
        $this->assertSame('Contact us', $i->before['pages']['https://anee.io/contact']['title'] ?? null, 'the page as it is now is kept, to compare');
        $brief = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data');
        $this->assertTrue($brief['items'][0]['own']);
        $this->assertSame([false, 'Batch 1'], [$brief['batches'][0]['own'], $brief['batches'][0]['name']]);

        // the details are the first line when there are none; a new page asks for its address when it is done
        $i = SeoPlanItem::find($this->save(['batchId' => $b->id, 'title' => 'Write a page about abono', 'group' => 'new', 'keyword' => 'abono'])->json('data.itemId'));
        $this->assertSame(['Write a page about abono', 'new_page', 'abono', 'page'], [$i->what, $i->checkRule['type'], $i->checkRule['value'], $i->asks()]);
        $this->assertSame([1, 2], SeoPlanItem::active()->where('batchId', $b->id)->orderBy('id')->pluck('itemOrder')->all());
    }

    public function test_what_is_wrong_is_told(): void
    {
        $b = $this->batch();
        $this->save(['title' => ' '])->assertStatus(422)->assertJsonPath('data.field', 'title')->assertJsonPath('message', 'Write what has to be done.');
        $this->save(['title' => str_repeat('a', 256)])->assertStatus(422);
        $this->save(['what' => str_repeat('a', 4001)])->assertStatus(422)->assertJsonPath('data.field', 'what');
        $this->save(['url' => 'https://elsewhere.example/contact'])->assertStatus(422)->assertJsonPath('data.field', 'url');
        $this->save(['url' => 'javascript:alert(1)'])->assertStatus(422);
        $this->save(['group' => 'setup'])->assertStatus(422);
        $this->save(['siteId' => 999])->assertStatus(404);
        $this->save(['siteId' => $this->site('johntugare', 'https://johntugare.com')->id, 'batchId' => $b->id])->assertStatus(404);   // another company's batch
        $this->save(['batchId' => $b->id], 'other@example.test')->assertStatus(404);
        $b->update(['status' => SeoPlanBatch::DONE]);
        $this->save(['batchId' => $b->id])->assertStatus(404);
        $this->assertSame([0, 1], [SeoPlanItem::count(), SeoPlanBatch::count()]);
        foreach (['anee.io/contact', 'https://www.anee.io/contact', '/contact'] as $n => $url) {   // the ways people write an address
            $this->assertStringEndsWith('anee.io/contact', (string) SeoPlanItem::find($this->save(['url' => $url, 'title' => 'T' . $n])->assertOk()->json('data.itemId'))->url);
        }
    }

    public function test_a_batch_of_the_admins_own(): void
    {
        $this->batch(4);
        $r = $this->save(['label' => 'Christmas pages', 'ready' => 1])->assertOk()->assertJsonPath('message', 'Batch 5: Christmas pages is made, with this in it.');
        $b = SeoPlanBatch::find($r->json('data.batchId'));
        $this->assertSame([5, 'Test Admin', 'Christmas pages', true, 'Test Admin', 0], [$b->number, $b->madeBy, $b->label, $b->readyToFix, $b->readyBy, (int) $b->planId]);
        $this->save(['batchId' => $b->id, 'title' => 'A second one'])->assertOk()->assertJsonPath('message', 'Added to Batch 5: Christmas pages.');
        $this->assertSame(2, SeoPlanItem::active()->where('batchId', $b->id)->count());
        $d = collect($this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee&batchId=' . $b->id)->json('data.batches'))->firstWhere('id', $b->id);
        $this->assertSame([true, false, 'Batch 5: Christmas pages'], [$d['own'], $d['analysis'], $d['name']]);
        $this->assertContains('Batch 5: Christmas pages', array_column($this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data.openBatches'), 'name'), 'to pick from');
        // without a name, and not for the app
        $b2 = SeoPlanBatch::find($this->save()->json('data.batchId'));
        $this->assertSame(['Batch 6', false, null], [$b2->name(), $b2->readyToFix, $b2->label]);
        $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->assertSee('id="apOwnModal"', false);
    }

    public function test_it_can_be_edited_and_removed_but_only_the_admins_own(): void
    {
        $b = $this->batch();
        $theirs = SeoPlanItem::create(['usersId' => $this->site->usersId, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $this->site->id, 'itemOrder' => 1, 'title' => 'Of the analysis', 'area' => 'content', 'what' => 'x', 'issueIds' => [],
            'checkRule' => ['type' => 'none'], 'taskGroup' => 'pages', 'impact' => 'low', 'effort' => 'small', 'writtenBy' => 'ai', 'status' => 'todo', 'delete_status' => 'active']);
        $this->save(['id' => $theirs->id])->assertStatus(404);
        $act = fn (int $id, string $what) => $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $id, 'act' => $what]);
        $act($theirs->id, 'remove')->assertStatus(422);

        $i = SeoPlanItem::find($this->save(['batchId' => $b->id])->json('data.itemId'));
        $i->update(['agentState' => 'not_possible', 'agentNote' => 'Which hours?', 'agentTries' => 2]);
        $this->save(['id' => $i->id, 'title' => 'Add the hours: 8 to 5', 'url' => '/contact', 'group' => 'titles', 'impact' => 'low'])->assertOk()->assertJsonPath('message', 'Saved.');
        $i->refresh();
        $this->assertSame(['Add the hours: 8 to 5', 'titles', 'low', 'https://anee.io/contact', null, 0, $b->id], [$i->title, $i->taskGroup, $i->impact, $i->url, $i->agentState, $i->agentTries, (int) $i->batchId], 'the desktop app tries it again');
        $this->assertNotEmpty($i->before['pages'] ?? []);

        $act($i->id, 'done')->assertOk();
        $this->save(['id' => $i->id])->assertStatus(422);
        $act($i->id, 'remove')->assertStatus(422);
        $act($i->id, 'reopen')->assertOk();
        $act($i->id, 'remove')->assertOk()->assertJsonPath('message', 'Removed.');
        $this->assertSame(['deleted', 'active'], [$i->refresh()->delete_status, $b->refresh()->delete_status]);

        // the last one takes an own batch with it
        $r = $this->save(['label' => 'Mine']);
        $act($r->json('data.itemId'), 'remove')->assertOk()->assertJsonPath('data.batchGone', true);
        $this->assertSame('deleted', SeoPlanBatch::find($r->json('data.batchId'))->delete_status);
    }

    public function test_a_new_analysis_loses_nothing_of_the_admins(): void
    {
        $old = $this->batch();   // of an analysis, nobody began it
        $a = $this->save(['batchId' => $old->id, 'title' => 'Say it on this page', 'url' => '/one', 'what' => 'With these words.'])->json('data.itemId');
        $this->save(['batchId' => $old->id, 'title' => 'Say it on this page', 'url' => '/two'])->assertOk();
        $gone = $this->save(['batchId' => $old->id, 'title' => 'Not needed after all'])->json('data.itemId');
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $gone, 'act' => 'remove'])->assertOk();
        $mine = SeoPlanBatch::find($this->save(['title' => 'In my own batch', 'label' => 'Mine'])->json('data.batchId'));
        $this->assertSame([true, false], [PlanMaker::replaceable($old->fresh()), PlanMaker::replaceable($mine->fresh())]);

        // what a check finds goes in the analysis's batch, not in the admin's newer one
        $x = $this->issue();
        $this->assertSame($old->id, PlanIntake::add($this->site->usersId, 'anee', collect([$x]))['batch']->id);

        $this->analyze();
        $new = SeoPlanBatch::active()->where('businessKey', 'anee')->where('status', SeoPlanBatch::OPEN)->whereNull('madeBy')->get();
        $this->assertCount(1, $new);
        $this->assertSame(['deleted', 'active'], [$old->fresh()->delete_status, $mine->fresh()->delete_status]);
        $own = SeoPlanItem::active()->where('batchId', $new[0]->id)->where('writtenBy', 'you')->orderBy('url')->get();
        $this->assertSame([['Say it on this page', 'https://anee.io/one', 'With these words.', 'high'], ['Say it on this page', 'https://anee.io/two', 'Say it on this page', 'high']], $own->map(fn ($i) => [$i->title, $i->url, $i->what, $i->impact])->all());
        $this->assertSame('deleted', SeoPlanItem::find($a)->delete_status, 'the copy took its place');
        $this->assertSame(1, SeoPlanItem::active()->where('batchId', $mine->id)->count());

        // done in between, and analyzed again: it does not come back
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $own[0]->id, 'act' => 'done'])->assertOk();
        $this->analyze();
        $this->assertSame(1, SeoPlanItem::active()->where('writtenBy', 'you')->where('url', 'https://anee.io/one')->count());
        $this->assertSame(1, SeoPlanItem::active()->where('writtenBy', 'you')->where('url', 'https://anee.io/two')->where('status', 'todo')->count());
    }

    public function test_the_desktop_app_gets_it_as_the_owners_instruction(): void
    {
        $this->save(['title' => 'Add the hours', 'what' => 'Monday to Saturday, 8 to 5.', 'ready' => 1])->assertOk();
        $i = SeoPlanItem::first();
        $i->update(['aiNote' => 'In Taglish.']);
        $job = DesktopApp::work($this->site->usersId)[0]['content'][0] ?? DesktopApp::work($this->site->usersId)[0]['code'][0];
        $this->assertSame("The owner wrote this thing to do: Add the hours\nMonday to Saturday, 8 to 5.\nIn Taglish.", $job['ownerNote']);
    }

    public function test_the_page_works_before_its_migration(): void
    {
        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_22_400000_seo_manager_own_things_in_the_plan.php');
        $m->down();
        PlanOwn::forget();
        $this->batch();
        $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->assertDontSee('id="apOwnModal"', false);
        $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->assertOk();
        $this->save()->assertStatus(503);
        PlanIntake::add($this->site->usersId, 'anee', collect([$this->issue()]));
        $this->assertSame(1, SeoPlanItem::active()->count());
        $m->up();
        $m->up();
        PlanOwn::forget();
        $this->save()->assertOk();
    }
}
