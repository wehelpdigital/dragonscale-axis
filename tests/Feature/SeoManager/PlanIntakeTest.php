<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Support\SeoBadge;
use App\Support\RgDb;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The action plan is the one list of things to do: what a check finds goes in by itself, and what
 * the admin does to a problem (approve, undo, dismiss, open again) shows on its thing to do.
 */
class PlanIntakeTest extends SeoTestCase
{
    private const BASE = 'https://anee.io';

    private int $fp = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(self::html('Rice farming guide for Filipino farmers today', 'How to plant rice.')));
    }

    private function issue(SeoSite $site, string $code = 'title_short', array $over = []): SeoIssue
    {
        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'fp' . ++$this->fp, 'code' => $code, 'category' => 'content', 'severity' => 'medium',
            'title' => 'A problem: ' . $code, 'detail' => 'Details of it.', 'url' => $site->url . '/p' . $this->fp, 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active',
        ], $over));
    }

    private function batch(SeoSite $site, int $number = 1, array $over = []): SeoPlanBatch
    {
        return SeoPlanBatch::create($over + ['usersId' => $site->usersId, 'businessKey' => $site->businessKey, 'planId' => 1, 'number' => $number, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
    }

    private function thing(SeoPlanBatch $b, SeoSite $site, array $issueIds, array $over = []): SeoPlanItem
    {
        SeoIssue::whereIn('id', $issueIds)->toBase()->update(['plannedAt' => Carbon::now()]);

        return SeoPlanItem::create($over + ['usersId' => $site->usersId, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $site->id, 'itemOrder' => SeoPlanItem::count() + 1, 'title' => 'Do a thing', 'area' => 'content',
            'what' => 'Change it.', 'issueIds' => $issueIds, 'checkRule' => ['type' => 'problem', 'value' => null], 'taskGroup' => 'titles', 'impact' => 'medium', 'effort' => 'small', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
    }

    private function has(SeoIssue $x): array
    {
        return SeoPlanItem::active()->get()->filter(fn ($i) => in_array($x->id, $i->issueIds ?: [], true))->values()->all();
    }

    // ------------------------------------------------------------------ by itself

    public function test_what_a_check_finds_goes_into_the_newest_open_batch(): void
    {
        $site = $this->site('anee', self::BASE);
        $one = $this->batch($site);
        $old = $this->issue($site);
        $this->thing($one, $site, [$old->id]);
        $two = $this->batch($site, 2);
        $this->thing($two, $site, [], ['itemOrder' => 1]);
        $this->batch($site, 3, ['status' => SeoPlanBatch::DONE]);
        $a = $this->issue($site, 'title_short', ['severity' => 'critical']);
        $b = $this->issue($site, 'slow_page', ['category' => 'technical', 'status' => SeoIssue::MANUAL]);
        $closed = $this->issue($site, 'h1_missing', ['status' => SeoIssue::DISMISSED]);

        $this->artisan('seo:work')->assertSuccessful();
        foreach ([$a, $b] as $x) {
            $i = $this->has($x);
            $this->assertCount(1, $i);
            $this->assertSame([$two->id, 0, SeoPlanItem::TODO], [(int) $i[0]->batchId, (int) $i[0]->planId, $i[0]->status]);
            $this->assertNotNull($x->refresh()->plannedAt);
        }
        $this->assertSame([], $this->has($closed), 'a dismissed problem is nothing to do');
        $this->assertCount(1, $this->has($old));
        $this->assertSame(3, SeoPlanItem::where('batchId', $two->id)->count());
        $this->assertSame(3, SeoPlanItem::where('batchId', $two->id)->distinct()->count('itemOrder'), 'after the ones that were there');

        // a second time nothing is added, and the page says what came later
        $this->artisan('seo:work');
        $this->assertSame(4, SeoPlanItem::count());
        $d = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->assertOk()->json('data');
        $this->assertSame([$two->id, true], [$d['batchId'], collect($d['batches'])->firstWhere('id', $two->id)['analysis']]);
        $this->assertSame([null, '2026-12-18 10:00', '2026-12-18 10:00'], collect($d['items'])->sortBy('id')->pluck('addedAt')->values()->all());
    }

    public function test_with_no_open_batch_it_gets_one_of_its_own_and_every_company_its_own(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->batch($site, 4, ['status' => SeoPlanBatch::DONE]);
        $x = $this->issue($site);
        $other = $this->site('meetly', 'https://meetly.example');
        $y = $this->issue($other);
        $gone = $this->site('johntugare', 'https://johntugare.com', ['delete_status' => 'deleted']);
        $this->issue($gone);

        $this->artisan('seo:work');
        $mine = SeoPlanBatch::find($this->has($x)[0]->batchId);
        $theirs = SeoPlanBatch::find($this->has($y)[0]->batchId);
        $this->assertSame(['anee', 5, 0, SeoPlanBatch::OPEN], [$mine->businessKey, (int) $mine->number, (int) $mine->planId, $mine->status]);
        $this->assertSame(['meetly', 1], [$theirs->businessKey, (int) $theirs->number]);
        $this->assertSame(2, SeoPlanItem::count(), 'a removed website has nothing to do');
        $this->assertFalse($mine->toBrief([])['analysis']);
    }

    public function test_it_waits_for_a_check_and_for_an_analysis(): void
    {
        $site = $this->site('anee', self::BASE);
        $x = $this->issue($site);
        $run = SeoRun::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'trigger' => 'manual', 'status' => SeoRun::RUNNING, 'heartbeatAt' => Carbon::now(), 'startedAt' => Carbon::now(), 'steps' => []]);
        $work = fn () => \App\Modules\SeoManager\Services\Plans\PlanIntake::work();
        $this->assertSame(0, $work(), 'the check may still change it');
        $run->update(['status' => SeoRun::DONE, 'finishedAt' => Carbon::now()]);
        $plan = SeoPlan::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'status' => SeoPlan::ANALYZING, 'siteIds' => [$site->id], 'delete_status' => 'active']);
        $this->assertSame(0, $work(), 'the analysis reads it');
        $this->assertNull($x->refresh()->plannedAt);
        $plan->update(['status' => SeoPlan::DONE, 'finishedAt' => Carbon::now()]);
        $this->assertSame(1, $work());
    }

    public function test_what_was_left_out_on_purpose_stays_out(): void
    {
        $site = $this->site('anee', self::BASE);
        $b = $this->batch($site);
        [$known, $skipped, $deleted, $back] = [$this->issue($site), $this->issue($site), $this->issue($site), $this->issue($site)];
        SeoIssue::where('id', $known->id)->update(['plannedAt' => Carbon::now()]);   // an analysis left it out
        $this->thing($b, $site, [$skipped->id], ['status' => SeoPlanItem::SKIPPED]);
        $gone = $this->batch($site, 2, ['delete_status' => 'deleted']);
        $this->thing($gone, $site, [$deleted->id], ['delete_status' => 'deleted']);
        $done = $this->thing($b, $site, [$back->id], ['status' => SeoPlanItem::DONE, 'checkState' => SeoPlanItem::OK, 'doneAt' => Carbon::now()->subDays(9), 'checkedAt' => Carbon::now()->subDay(), 'nextCheckAt' => Carbon::now()->addDays(5)]);
        // a check found this one again after it was fixed: its own thing says so, no second one is made
        SeoIssue::where('id', $back->id)->update(['plannedAt' => null]);
        SeoIssue::where('id', $skipped->id)->update(['plannedAt' => null]);

        $n = SeoPlanItem::count();
        $this->artisan('seo:work');
        $this->assertSame($n, SeoPlanItem::count());
        $this->assertNotNull($back->refresh()->plannedAt);
        $this->assertSame(SeoPlanItem::DONE, $done->refresh()->status);
    }

    public function test_the_check_itself_fills_the_plan(): void
    {
        $site = $this->site('anee', self::BASE);
        Http::fake([
            self::BASE . '/sitemap.xml' => Http::response(self::sitemap([self::BASE . '/a'])),
            self::BASE . '/a' => Http::response(self::html('Rice', null, 'Rice')),
            '*' => Http::response('Not found', 404),
        ]);
        $this->actingAs($this->admin())->postJson('/seo-sites-analyze', ['id' => $site->id])->assertOk();
        $this->artisan('seo:work')->assertSuccessful();
        $open = SeoIssue::where('siteId', $site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->pluck('id')->all();
        $this->assertNotEmpty($open);
        $this->assertEqualsCanonicalizing($open, SeoPlanItem::active()->pluck('issueIds')->flatten()->all(), 'every open problem is to do, once');
        $this->assertSame(SeoPlanItem::where('status', SeoPlanItem::TODO)->count(), SeoBadge::count($this->admin()->id));

        // the site's page: the first things to do, and where each problem is
        $d = $this->actingAs($this->admin())->getJson('/seo-site-data?id=' . $site->id)->assertOk()->json('data');
        $this->assertSame(min(8, SeoPlanItem::count()), count($d['todo']));
        $this->assertSame(['itemId', 'batchId', 'siteId', 'site', 'business', 'title', 'why', 'impact', 'effort'], array_keys($d['todo'][0]));
        $rows = $this->actingAs($this->admin())->getJson('/seo-issues-data?siteId=' . $site->id)->assertOk()->json('data.rows');
        foreach ($rows as $r) {
            $this->assertSame(['Batch 1', 'todo', true, false], [$r['plan']['batch'], $r['plan']['status'], $r['plan']['open'], $r['soon']]);
        }
        $p = $this->actingAs($this->admin())->getJson('/seo-pipeline-data')->assertOk()->json('data');
        $this->assertSame([count($open), SeoPlanItem::count(), 0], [$p['pipeline']['open'], $p['pipeline']['planTodo'], $p['pipeline']['planNotSeen']]);
        $this->assertSame($d['todo'], $p['actions']);
    }

    // ------------------------------------------------------------------ by hand

    public function test_a_problem_opened_again_is_to_do_again(): void
    {
        $site = $this->site('anee', self::BASE);
        $b = $this->batch($site);
        $x = $this->issue($site);
        $i = $this->thing($b, $site, [$x->id]);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/seo-issues-dismiss', ['id' => $x->id])->assertOk();
        $this->assertSame([SeoPlanItem::SKIPPED, 'Its problem was dismissed.'], [$i->refresh()->status, $i->note]);
        $this->assertSame(0, SeoBadge::count($admin->id));

        $this->actingAs($admin)->postJson('/seo-issues-reopen', ['id' => $x->id])->assertOk()->assertJsonPath('message', 'Open again. It is in Batch 1 of the action plan.');
        $this->assertSame([SeoIssue::OPEN, SeoPlanItem::TODO, 1], [$x->refresh()->status, $i->refresh()->status, SeoPlanItem::count()]);
        $this->assertSame(1, SeoBadge::count($admin->id));

        // skipped in the plan, then added again from the site's page
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'skip'])->assertOk();
        $this->actingAs($admin)->postJson('/seo-issues-reopen', ['id' => $x->id])->assertOk()->assertJsonPath('message', 'It is in Batch 1 of the action plan.');
        $this->assertSame(SeoPlanItem::TODO, $i->refresh()->status);

        // left in a batch that is marked done: it goes into a new one
        $b->update(['status' => SeoPlanBatch::DONE]);
        $this->actingAs($admin)->postJson('/seo-issues-reopen', ['id' => $x->id])->assertOk()->assertJsonPath('message', 'It is in Batch 2 of the action plan.');
        $this->assertSame(2, SeoPlanItem::count());

        // while an analysis is being written it waits, and then it is there
        $y = $this->issue($site, 'h1_missing', ['status' => SeoIssue::DISMISSED]);
        SeoIssue::where('id', $y->id)->update(['plannedAt' => Carbon::now()]);
        $plan = SeoPlan::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'status' => SeoPlan::ANALYZING, 'siteIds' => [], 'delete_status' => 'active']);
        $this->actingAs($admin)->postJson('/seo-issues-reopen', ['id' => $y->id])->assertOk()->assertJsonPath('message', 'Open again. It goes into the action plan when the analysis that is running is finished.');
        $this->assertSame([], $this->has($y));
        $plan->update(['status' => SeoPlan::DONE, 'finishedAt' => Carbon::now()]);
        $this->artisan('seo:work');
        $this->assertCount(1, $this->has($y));
    }

    public function test_skipping_by_dismissing_and_to_do_again_open_the_problem_too(): void
    {
        $site = $this->site('anee', self::BASE);
        $b = $this->batch($site);
        [$x, $y] = [$this->issue($site), $this->issue($site)];
        $i = $this->thing($b, $site, [$x->id, $y->id]);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/seo-issues-dismiss', ['id' => $x->id])->assertOk();
        $this->assertSame(SeoPlanItem::TODO, $i->refresh()->status, 'one problem is left');
        $this->actingAs($admin)->postJson('/seo-issues-dismiss', ['id' => $y->id])->assertOk();
        $this->assertSame(SeoPlanItem::SKIPPED, $i->refresh()->status);
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'reopen'])->assertOk();
        $this->assertSame([SeoIssue::OPEN, SeoIssue::OPEN, SeoPlanItem::TODO], [$x->refresh()->status, $y->refresh()->status, $i->refresh()->status]);
        $this->artisan('seo:work');
        $this->assertSame(SeoPlanItem::TODO, $i->refresh()->status, 'it is not skipped again');
    }

    public function test_approve_and_undo_in_the_plan(): void
    {
        $admin = $this->admin();
        $site = $this->site('touristguideph', 'https://touristguide.ph');
        $page = RgDb::table('rg_seo_pages')->insertGetId(['slug' => 'batangas-resorts', 'meta_title' => 'Resorts']);
        $x = $this->issue($site, 'title_short', ['url' => 'https://touristguide.ph/batangas-resorts', 'fixType' => 'auto', 'fixer' => 'touristguideph.rg_seo_pages', 'fixField' => 'title',
            'currentValue' => 'Resorts', 'proposedValue' => 'Resorts in Batangas: Best Beach and Pool Stays', 'proposedBy' => 'ai']);
        $this->artisan('seo:work');
        $i = $this->has($x)[0];
        $log = $this->actingAs($admin)->postJson('/seo-issues-approve', ['id' => $x->id])->assertOk()->assertJsonPath('data.applied', true)->json('data.logId');
        $this->assertSame('Resorts in Batangas: Best Beach and Pool Stays', RgDb::table('rg_seo_pages')->where('id', $page)->value('meta_title'));
        $this->assertSame([SeoPlanItem::DONE, 'DS AXIS, as you approved'], [$i->refresh()->status, $i->doneBy]);

        $d = $this->actingAs($admin)->getJson('/seo-plans-data?business=touristguideph')->assertOk()->json('data');
        $this->assertSame([1, $log], [$d['changes'], $d['issues'][$x->id]['logId']]);
        $this->assertSame(0, $this->actingAs($admin)->getJson('/seo-plans-data?business=anee')->json('data.changes') ?? 0);
        $this->actingAs($admin)->getJson('/seo-fixes-data?business=touristguideph')->assertOk()->assertJsonPath('data.0.id', $log);
        $this->actingAs($admin)->getJson('/seo-fixes-data?business=anee')->assertOk()->assertJsonPath('data', []);

        $this->actingAs($admin)->postJson('/seo-fixes-undo', ['id' => $log])->assertOk();
        $this->assertSame('Resorts', RgDb::table('rg_seo_pages')->where('id', $page)->value('meta_title'));
        $this->assertSame([SeoIssue::OPEN, SeoPlanItem::TODO, 1], [$x->refresh()->status, $i->refresh()->status, SeoPlanItem::count()]);
    }

    public function test_a_removed_website_takes_its_things_to_do_along(): void
    {
        $site = $this->site('anee', self::BASE);
        $b = $this->batch($site);
        $todo = $this->thing($b, $site, [$this->issue($site)->id]);
        $done = $this->thing($b, $site, [$this->issue($site)->id], ['status' => SeoPlanItem::DONE, 'doneAt' => Carbon::now()]);
        $this->assertSame(1, SeoBadge::count($this->admin()->id));
        $this->actingAs($this->admin())->postJson('/seo-sites-delete', ['id' => $site->id])->assertOk();
        $this->assertSame(['deleted', 'active'], [$todo->refresh()->delete_status, $done->refresh()->delete_status]);
        $this->assertSame(0, SeoBadge::count($this->admin()->id));
        $this->assertSame([], Plans::first([$site->id]));
    }

    // ------------------------------------------------------------------ the day it is switched on

    public function test_the_migration_marks_what_the_plans_know(): void
    {
        $file = base_path('app/Modules/SeoManager/Database/Migrations/2026_12_21_100000_seo_manager_problems_in_the_action_plan.php');
        $site = $this->site('anee', self::BASE);
        $b = $this->batch($site);
        $never = $this->issue($this->site('meetly', 'https://meetly.example'));   // a company no analysis has read
        $this->travelTo(Carbon::parse('2026-12-10 08:00:00', 'Asia/Manila'));
        [$left, $in] = [$this->issue($site), $this->issue($site)];
        $this->travelTo(Carbon::parse('2026-12-15 08:00:00', 'Asia/Manila'));
        $later = $this->issue($site);
        $laterIn = $this->issue($site);
        foreach ([$in, $laterIn] as $x) {
            $this->thing($b, $site, [$x->id]);
        }
        SeoPlan::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'status' => SeoPlan::DONE, 'siteIds' => [$site->id], 'collectedAt' => '2026-12-12 08:00:00', 'finishedAt' => '2026-12-12 08:05:00', 'delete_status' => 'active']);
        (require $file)->down();
        $this->assertFalse(Schema::hasColumn('seo_issues', 'plannedAt'));

        (require $file)->up();
        $known = DB::table('seo_issues')->whereNotNull('plannedAt')->orderBy('id')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$left->id, $in->id, $laterIn->id], $known, 'what a batch has, and what the analysis read and left out');
        (require $file)->up();
        $this->assertSame($known, DB::table('seo_issues')->whereNotNull('plannedAt')->orderBy('id')->pluck('id')->all(), 'a second time changes nothing');

        $this->artisan('seo:work');
        $this->assertSame([$b->id], array_column($this->has($later), 'batchId'), 'found after the analysis: in the open batch');
        $this->assertCount(1, $this->has($never));
        $this->assertSame([], $this->has($left));
    }
}
