<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoDaily;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Plans\PlanChecks;
use App\Modules\SeoManager\Services\Plans\PlanResults;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\Plans\TaskGroups;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * SEO Manager > Action plan and Reports > Batches: the analysis of a company writes everything
 * there is to do as one batch, in task groups (by rules, and with Claude over them), a thing marked done is looked
 * at on the website again and again, and a batch marked done records what changed after it.
 * "Today" is 2026-12-18 (SeoTestCase::NOW).
 */
class PlansTest extends SeoTestCase
{
    private const BASE = 'https://anee.io';

    /** The fake web: address => body, [status, body] or [status, '', headers]. Anything else answers 404. */
    private array $web = [];
    /** @var callable|null what Claude answers: fn (array $input) => array */
    private $claude = null;
    private array $asked = [];
    private int $fp = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'api.anthropic.com')) {
                $in = json_decode($r['messages'][0]['content'], true);
                $this->asked[] = $in;

                return $this->claude ? Http::response(self::claudeAnswer(($this->claude)($in))) : Http::response(['error' => ['message' => 'Overloaded']], 529);
            }
            $x = $this->web[rtrim($r->url(), '/')] ?? $this->web[$r->url()] ?? [404, 'Not found'];
            [$status, $body, $headers] = is_array($x) ? $x + [200, '', []] : [200, $x, []];

            return Http::response($body, $status, $headers + ['Content-Type' => str_contains($r->url(), '.xml') ? 'application/xml' : 'text/html']);
        });
    }

    // ------------------------------------------------------------------ helpers

    private function page(string $path, ?string $title = 'Rice farming guide for Filipino farmers today', ?string $desc = null, string $h1 = 'Rice farming', int $words = 500, array $links = []): void
    {
        $desc ??= 'How to plant, water and harvest rice in the Philippines: the right season, seeds, fertilizer and pests, step by step for new farmers.';
        $this->web[self::BASE . rtrim($path, '/')] = str_replace('<h1></h1>', '', self::html($title, $desc, $h1, $words, $links));
    }

    private function issue(SeoSite $site, string $code, array $over = []): SeoIssue
    {
        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'fp' . ++$this->fp, 'code' => $code, 'category' => 'content', 'severity' => 'medium',
            'title' => 'A problem: ' . $code, 'detail' => 'Details of it.', 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'delete_status' => 'active',
        ], $over));
    }

    private function checked(SeoSite $site, array $over = []): SeoRun
    {
        $run = SeoRun::create(array_merge(['usersId' => $site->usersId, 'siteId' => $site->id, 'trigger' => 'manual', 'status' => SeoRun::DONE, 'score' => 70, 'summary' => 'Fine.',
            'steps' => [], 'stats' => ['ran' => ['crawl', 'site'], 'pages' => 12], 'startedAt' => Carbon::now()->subHours(2), 'finishedAt' => Carbon::now()->subHours(2)], $over));
        $site->update(['score' => $run->score, 'lastRunId' => $run->id, 'lastAnalyzedAt' => $run->finishedAt]);

        return $run;
    }

    /** One thing in an open batch, ready to be marked done. */
    private function thing(SeoSite $site, array $check, array $over = [], ?SeoPlanBatch $batch = null): SeoPlanItem
    {
        $batch ??= SeoPlanBatch::where('businessKey', $site->businessKey)->where('status', 'open')->first()
            ?: SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => $site->businessKey, 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);

        return SeoPlanItem::create(array_merge(['usersId' => $site->usersId, 'planId' => 1, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => SeoPlanItem::count() + 1,
            'title' => 'Do a thing', 'area' => 'content', 'what' => 'Change it.', 'checkRule' => $check + ['value' => null], 'status' => SeoPlanItem::TODO, 'delete_status' => 'active'], $over));
    }

    private function markDone(SeoPlanItem $i, array $more = []): array
    {
        return $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'done'] + $more)->assertOk()->json();
    }

    /** The look a minute later. */
    private function look(SeoPlanItem $i): SeoPlanItem
    {
        $i->update(['nextCheckAt' => Carbon::now()]);
        $this->artisan('seo:work');

        return $i->refresh();
    }

    private function days(SeoSite $site, string $from, string $to, array $row): void
    {
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            SeoDaily::create(['siteId' => $site->id, 'day' => $d->toDateString()] + $row);
        }
    }

    // ------------------------------------------------------------------ the analysis

    public function test_by_rules_every_open_problem_ends_up_in_one_batch_sorted_into_task_groups(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->checked($site);
        $ids = [];
        foreach (range(1, 12) as $n) {
            $ids[] = $this->issue($site, 'title_short', ['url' => self::BASE . '/p' . $n, 'severity' => 'low'])->id;
        }
        $ids[] = $this->issue($site, 'noindex', ['url' => self::BASE . '/hidden', 'severity' => 'critical', 'category' => 'technical'])->id;
        $ids[] = $this->issue($site, 'robots_missing', ['severity' => 'medium', 'category' => 'technical'])->id;
        $ids[] = $this->issue($site, 'ub_keyword_gap', ['subject' => 'corn farming', 'severity' => 'medium', 'category' => 'growth', 'status' => SeoIssue::MANUAL, 'evidence' => ['keyword' => 'corn farming', 'volume' => 900]])->id;
        $other = $this->site('meetly', 'https://meetly.example');
        $this->checked($other);
        $foreign = $this->issue($other, 'title_short', ['url' => 'https://meetly.example/x']);

        $admin = $this->admin();
        $r = $this->actingAs($admin)->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk()->json('data');
        $this->assertSame('analyzing', $r['status'], 'a site checked two hours ago is not checked again');
        $this->artisan('seo:work')->assertSuccessful();

        $plan = SeoPlan::first();
        $this->assertSame(SeoPlan::DONE, $plan->status, (string) $plan->error);
        $items = SeoPlanItem::where('planId', $plan->id)->orderBy('batchId')->orderBy('itemOrder')->get();
        $this->assertEqualsCanonicalizing($ids, $items->pluck('issueIds')->flatten()->all(), 'every open problem is in exactly one thing to do');
        $this->assertNotContains($foreign->id, $items->pluck('issueIds')->flatten()->all(), 'another company has its own plan');
        $this->assertSame([$foreign->id], SeoPlanItem::whereIn('batchId', SeoPlanBatch::where('businessKey', 'meetly')->select('id'))->sole()->issueIds);
        $this->assertSame([1], SeoPlanBatch::where('businessKey', 'anee')->pluck('number')->all(), 'one analysis is one batch');
        $this->assertSame(range(1, $items->count()), $items->pluck('itemOrder')->all());

        // the kinds of work one after the other, the biggest impact first in each
        $this->assertSame(['setup', 'technical', 'titles', 'new'], $items->pluck('taskGroup')->unique()->values()->all());
        $place = TaskGroups::order();
        $rank = $items->map(fn ($i) => $place[$i->taskGroup] * 10 + SeoPlanItem::IMPACT[$i->impact])->all();
        $this->assertSame(collect($rank)->sort()->values()->all(), $rank);
        $in = fn (string $g) => $items->where('taskGroup', $g)->values();
        $this->assertStringContainsString('Connect Search Console', $in('setup')[0]->title);
        $this->assertStringContainsString('/hidden', $in('technical')[0]->title);
        $this->assertCount(3, $in('technical'));
        // the site does not record its visitors yet: one line in its layout, for the desktop app, checked by itself
        $rec = $items->first(fn ($i) => ($i->checkRule['type'] ?? '') === 'bh_recording');
        $this->assertSame(['technical', 'Put DS AXIS\'s visitor recording on ' . $site->name], [$rec->taskGroup, $rec->title]);
        $this->assertStringContainsString('/seo-app/dsbh.js?v=', $rec->what);
        $this->assertStringContainsString('data-k="' . $site->fresh()->bhKey . '"', $rec->what);
        $this->assertCount(2, $in('titles'), 'twelve pages are two jobs: ten pages at a time');
        $gap = $items->first(fn ($i) => ($i->checkRule['type'] ?? '') === 'new_page');
        $this->assertSame(['corn farming', 'new'], [$gap->checkRule['value'], $gap->taskGroup]);

        $d = $this->actingAs($admin)->getJson('/seo-plans-data?business=anee')->assertOk()->json('data');
        $this->assertCount($items->count(), $d['items']);
        $this->assertSame([$items->count(), 4, 1], [$d['last']['items'], $d['last']['groups'], $d['last']['batch']]);
        $this->assertSame('setup', $d['items'][0]['group']);
        $this->assertSame('2026-12-18', substr($d['batches'][0]['madeAt'], 0, 10));
        $this->assertNull($d['last']['ai']);
        $this->assertSame('Batch 1', $d['batches'][0]['name']);
        $this->assertNotEmpty($d['last']['sites'][0]['sources']);
        $this->assertArrayHasKey((string) $in('technical')[0]->issueIds[0], $d['issues']);
        $this->assertStringContainsString('Do this SEO job on the website', $d['items'][0]['brief']);
    }

    public function test_claude_reads_everything_together_and_what_it_forgets_stays_in(): void
    {
        $this->withClaude();
        $site = $this->site('anee', self::BASE, ['gscStatus' => 'ok']);
        $this->checked($site, ['stats' => ['ran' => ['crawl', 'site', 'gsc'], 'pages' => 12, 'gsc' => ['clicks' => 420, 'clicksBefore' => 500, 'impressions' => 9000,
            'topQueries' => [['query' => 'rice farming', 'clicks' => 100, 'impressions' => 4000, 'position' => 6.2]], 'topPages' => [['page' => self::BASE . '/rice', 'clicks' => 90, 'impressions' => 4000, 'ctr' => 0.02, 'position' => 6.2]]]]]);
        SeoKeyword::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => 'rice farming', 'volume' => 2400, 'position' => 6.2, 'targetUrl' => self::BASE . '/rice', 'delete_status' => 'active']);
        $a = $this->issue($site, 'title_long', ['url' => self::BASE . '/rice', 'currentValue' => 'A very long title', 'proposedValue' => 'Rice farming guide', 'fixField' => 'title']);
        $b = $this->issue($site, 'desc_missing', ['url' => self::BASE . '/rice']);
        $serious = $this->issue($site, 'http_error', ['url' => self::BASE . '/gone', 'severity' => 'critical', 'category' => 'technical']);
        $small = $this->issue($site, 'images_alt', ['url' => self::BASE . '/corn', 'severity' => 'low']);
        $this->page('/rice');
        // an earlier batch, done: Claude is told what it did (the autopilot learns from its own work)
        $earlier = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 0, 'number' => 7, 'status' => SeoPlanBatch::DONE,
            'doneAt' => Carbon::now()->subDays(20), 'delete_status' => 'active']);
        SeoPlanItem::create(['usersId' => $site->usersId, 'planId' => 0, 'batchId' => $earlier->id, 'siteId' => $site->id, 'itemOrder' => 1, 'title' => 'Add a rice planting calendar',
            'area' => 'content', 'what' => 'x', 'checkRule' => ['type' => 'none', 'value' => null], 'status' => SeoPlanItem::DONE, 'doneAt' => Carbon::now()->subDays(21), 'delete_status' => 'active']);

        $this->claude = function (array $in) {
            $ref = fn (string $code) => collect($in['drafts'])->first(fn ($d) => str_contains(mb_strtolower($d['title']), $code))['ref'];

            return [
                'summary' => 'Many people see the rice page, few click it.',
                'findings' => [['title' => 'Seen a lot, clicked little', 'text' => '4,000 times seen, 90 clicks.']],
                'items' => [
                    ['refs' => [$ref('shorten'), $ref('meta description')], 'title' => 'Rewrite the title and description of the rice page', 'what' => 'Title: "Rice farming guide".', 'why' => 'Seen 4,000 times, 90 clicks.',
                        'area' => 'search', 'page' => '/rice', 'keyword' => 'rice farming', 'impact' => 'high', 'effort' => 'small', 'group' => 'titles', 'check' => '', 'checkValue' => ''],
                    ['refs' => [], 'title' => 'Write a page about corn', 'what' => 'A new page.', 'why' => 'Competitors have one.', 'area' => 'content', 'page' => '', 'keyword' => 'corn farming',
                        'impact' => 'medium', 'effort' => 'large', 'group' => 'links', 'check' => 'new_page', 'checkValue' => 'corn farming'],
                    ['refs' => [], 'title' => 'Answer "when to plant rice" on the rice page', 'what' => 'Add a section.', 'why' => 'People search for it.', 'area' => 'content', 'page' => '/rice', 'keyword' => 'when to plant rice',
                        'impact' => 'medium', 'effort' => 'medium', 'group' => 'no such group', 'check' => 'text_has', 'checkValue' => 'when to plant rice'],
                ],
                'drop' => [['ref' => $ref('describe the pictures'), 'why' => 'Nobody visits that page.'], ['ref' => $ref('open again'), 'why' => 'Not needed.']],
            ];
        };
        $this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk();
        $this->artisan('seo:work');

        // what it was given: everything together
        $in = $this->asked[0];
        $this->assertSame(420, $in['searchConsole28Days']['clicks']);
        $this->assertSame('rice farming', $in['trackedKeywords'][0]['keyword']);
        $this->assertNotEmpty($in['dataWeHave']);
        $this->assertSame('no research yet', $in['ubersuggest']);
        $this->assertSame('technical', collect($in['drafts'])->first(fn ($d) => str_contains($d['title'], '/gone'))['group']);
        $this->assertSame([7, ['Add a rice planting calendar'], 'not measured yet'], [$in['whatEarlierWorkDid']['earlierBatches'][0]['batch'],
            $in['whatEarlierWorkDid']['earlierBatches'][0]['some'], $in['whatEarlierWorkDid']['earlierBatches'][0]['after']]);

        $items = SeoPlanItem::orderBy('itemOrder')->get();
        $merged = $items->firstWhere('title', 'Rewrite the title and description of the rice page');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $merged->issueIds);
        $this->assertSame('problem', $merged->checkRule['type']);
        $this->assertSame(self::BASE . '/rice', $merged->url);
        $this->assertSame(['ai', 'titles'], [$merged->writtenBy, $merged->taskGroup]);
        $this->assertSame('new', $items->firstWhere('title', 'Write a page about corn')->taskGroup, 'a page to write is in the group of new pages, whatever Claude says');
        $own = $items->firstWhere('keyword', 'when to plant rice');
        $this->assertSame(['text_has', 'when to plant rice', 'pages'], [$own->checkRule['type'], $own->checkRule['value'], $own->taskGroup]);
        $this->assertSame('Rice farming', $own->before['pages'][self::BASE . '/rice']['h1'], 'the page as it was, read live because no check had it');
        $this->assertContains($serious->id, $items->pluck('issueIds')->flatten()->all(), 'a serious problem cannot be dropped');
        $this->assertNotContains($small->id, $items->pluck('issueIds')->flatten()->all());

        $last = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data.last');
        $this->assertStringContainsString('Claude', $last['ai']);
        $this->assertSame('Seen a lot, clicked little', $last['sites'][0]['findings'][0]['title']);
        $this->assertSame('Nobody visits that page.', $last['sites'][0]['left'][0]['why']);
    }

    public function test_when_claude_fails_the_rules_write_the_plan_and_it_says_so(): void
    {
        $this->withClaude();
        $site = $this->site('anee', self::BASE);
        $this->checked($site);
        $this->issue($site, 'title_short', ['url' => self::BASE . '/a']);
        $this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee']);
        $this->artisan('seo:work');

        $this->assertSame(SeoPlan::DONE, SeoPlan::first()->status);
        $this->assertTrue(SeoPlanItem::exists());
        $this->assertNotEmpty($this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data.last.sites.0.aiError'));
    }

    public function test_an_old_check_is_refreshed_first_and_finish_goes_on_without_it(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->checked($site, ['finishedAt' => Carbon::now()->subDays(3), 'startedAt' => Carbon::now()->subDays(3)]);
        $this->issue($site, 'title_short', ['url' => self::BASE . '/a']);
        $r = $this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk()->json('data');
        $this->assertSame('collecting', $r['status']);
        $this->assertSame('check', $r['waiting'][0]['kind']);
        $this->assertTrue($r['waiting'][0]['busy']);
        $this->assertSame(1, SeoRun::where('status', SeoRun::QUEUED)->count());

        // pressed twice: still one analysis
        $this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk()->assertJsonPath('data.id', $r['id']);
        $this->assertSame(1, SeoPlan::count());

        $this->actingAs($this->admin())->postJson('/seo-plans-finish', ['id' => $r['id']])->assertOk()->assertJsonPath('data.status', 'analyzing');
    }

    public function test_a_new_analysis_replaces_only_a_batch_nobody_started(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->checked($site);
        $a = $this->issue($site, 'noindex', ['url' => self::BASE . '/a', 'severity' => 'critical']);
        foreach (range(1, 6) as $n) {
            $this->issue($site, ['thin_content', 'h1_missing', 'desc_missing', 'images_alt', 'slow_page', 'broken_links'][$n - 1], ['url' => self::BASE . '/x' . $n]);
        }
        $this->page('/a');
        $start = fn () => [$this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk(), $this->artisan('seo:work')->run()];
        $start();
        $old = SeoPlanBatch::active()->sole();
        $had = SeoPlanItem::active()->count();
        $skipped = SeoPlanItem::active()->whereJsonContains('issueIds', SeoIssue::where('code', 'images_alt')->value('id'))->sole();
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $skipped->id, 'act' => 'skip'])->assertOk();

        // nobody began it: the new one takes its place and its number, without what was skipped
        $start();
        $batch = SeoPlanBatch::active()->sole();
        $this->assertNotSame($old->id, $batch->id);
        $this->assertSame(1, $batch->number);
        $this->assertSame($had - 1, SeoPlanItem::active()->count());

        // begun: it stays, and the next one has only what is not in it
        $this->markDone(SeoPlanItem::active()->whereJsonContains('issueIds', $a->id)->sole());
        $new = $this->issue($site, 'schema_invalid', ['url' => self::BASE . '/new', 'category' => 'schema']);
        $start();
        $now = SeoPlanBatch::active()->orderBy('number')->get();
        $this->assertSame([1, 2], $now->pluck('number')->all());
        $this->assertSame($batch->id, $now[0]->id);
        $this->assertSame($had - 1, SeoPlanItem::active()->where('batchId', $batch->id)->count());
        $this->assertSame([[$new->id], 'looks'], [SeoPlanItem::active()->where('batchId', $now[1]->id)->sole()->issueIds, SeoPlanItem::active()->where('batchId', $now[1]->id)->value('taskGroup')]);
        $d = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data');
        $this->assertSame($now[1]->id, $d['batchId'], 'the page opens with the newest');

        // and again with nothing new: no empty batch
        $this->markDone(SeoPlanItem::active()->where('batchId', $now[1]->id)->sole());
        $start();
        $this->assertSame(2, SeoPlanBatch::active()->count());
        $last = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data.last');
        $this->assertSame([0, null], [$last['items'], $last['batch']]);
    }

    public function test_a_batch_started_while_the_new_one_is_written_keeps_its_things(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->checked($site);
        foreach (['title_short', 'h1_missing', 'thin_content'] as $n => $code) {
            $this->issue($site, $code, ['url' => self::BASE . '/x' . $n]);
        }
        $start = fn () => [$this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk(), $this->artisan('seo:work')->run()];
        $start();
        $first = SeoPlanBatch::active()->sole();
        $this->withClaude();
        $this->claude = function () {
            Plans::done(SeoPlanItem::active()->where('taskGroup', 'pages')->first(), 'Me');

            return ['summary' => 'Fine.', 'findings' => [], 'items' => [], 'drop' => []];
        };
        $start();
        $this->assertSame(SeoPlan::DONE, SeoPlan::orderByDesc('id')->first()->status);
        $this->assertSame($first->id, SeoPlanBatch::active()->sole()->id, 'everything the new plan had is in the batch that was just started');
    }

    public function test_what_is_left_in_a_done_batch_is_planned_again_once(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->checked($site);
        $a = $this->issue($site, 'title_short', ['url' => self::BASE . '/a']);
        $b = $this->issue($site, 'h1_missing', ['url' => self::BASE . '/b']);
        $this->page('/a');
        $admin = $this->admin();
        $start = fn () => [$this->actingAs($admin)->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk(), $this->artisan('seo:work')->run()];
        $start();
        $one = SeoPlanBatch::active()->sole();
        $has = fn (SeoIssue $x, SeoPlanBatch $in) => SeoPlanItem::active()->where('batchId', $in->id)->whereJsonContains('issueIds', $x->id)->first();
        $this->markDone($has($a, $one));
        $left = SeoPlanItem::active()->where('batchId', $one->id)->where('status', 'todo')->count();
        $this->actingAs($admin)->postJson('/seo-plans-batch', ['id' => $one->id, 'act' => 'done'])->assertOk()->assertJsonPath('data.left', $left)
            ->assertJsonFragment(['message' => 'Batch 1 is done and in Archived now. ' . $left . ' things were not done: the next analysis plans them again. Reports > Batches records what changes after it.']);
        $this->assertSame(1, SeoPlanBatch::active()->count(), 'no batch is made of what is left');

        // it stays there as not done: no button changes it, and it is not counted as to do
        $not = $has($b, $one);
        foreach (['done', 'skip'] as $act) {
            $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $not->id, 'act' => $act])->assertStatus(422);
        }
        $this->assertSame(0, $this->actingAs($admin)->getJson('/seo-plans-data?business=anee')->json('data.companies.0.todo'));

        // the next analysis has it again, and what was done is not in it
        $start();
        $two = SeoPlanBatch::active()->where('number', 2)->sole();
        $this->assertNotNull($again = $has($b, $two));
        $this->assertNull($has($a, $two));
        $this->assertSame($left, SeoPlanItem::active()->where('batchId', $two->id)->count());

        // its problem marked done: the new batch knows, the old one stays as it was
        $this->actingAs($admin)->postJson('/seo-issues-done', ['id' => $b->id])->assertOk();
        $this->artisan('seo:work');
        $this->assertSame([SeoPlanItem::DONE, SeoPlanItem::TODO], [$again->refresh()->status, $not->refresh()->status]);

        // the old one opened again: what the newer batch has leaves it
        $this->actingAs($admin)->postJson('/seo-plans-batch', ['id' => $one->id, 'act' => 'reopen'])->assertOk();
        $this->assertSame([$a->id], SeoPlanItem::active()->where('batchId', $one->id)->pluck('issueIds')->flatten()->all());
        $this->assertSame($left, SeoPlanItem::active()->where('batchId', $two->id)->count());
    }

    public function test_every_problem_has_a_task_group(): void
    {
        foreach (array_merge(array_keys(Analyzer::HOW), ['goal_idea']) as $code) {
            $this->assertTrue(TaskGroups::valid(TaskGroups::ofCode($code)), $code);
        }
        $this->assertSame('titles', TaskGroups::of(['title_long', 'desc_short', 'noindex'], 'technical', 'problem'), 'most of them decide');
        $this->assertSame('setup', TaskGroups::of([], 'search', 'gsc_connected'));
        $this->assertSame('looks', TaskGroups::of([], 'social', 'page_changed'));
        $this->assertSame('pages', TaskGroups::of([], null, null));
    }

    /** The plans made before: an analysis was cut into batches of ten. */
    public function test_the_batches_an_analysis_was_cut_into_become_one(): void
    {
        $site = $this->site('anee', self::BASE);
        $mk = fn (int $n, array $more = []) => SeoPlanBatch::create($more + ['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 7, 'number' => $n, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $closed = $mk(1, ['planId' => 6, 'status' => SeoPlanBatch::DONE]);
        $lone = $mk(2, ['planId' => 6]);
        [$b3, $b4, $b5] = [$mk(3, ['startedAt' => '2026-12-17 08:00:00']), $mk(4), $mk(5, ['startedAt' => '2026-12-16 08:00:00'])];
        $thing = fn (SeoPlanBatch $b, int $order, string $code, string $check = 'problem') => $this->thing($site, ['type' => $check], ['planId' => $b->planId, 'itemOrder' => $order, 'area' => 'technical',
            'issueIds' => $check === 'problem' ? [$this->issue($site, $code)->id] : []], $b);
        $old = $thing($closed, 1, 'title_long');
        $own = $thing($lone, 1, 'title_long');
        $title = $thing($b3, 1, 'title_long');
        $fast = $thing($b3, 2, 'slow_page');
        $map = $thing($b4, 1, 'sitemap_missing');
        $page = $thing($b5, 1, '', 'new_page');
        $link = $thing($b5, 2, '', 'psi_key');
        SeoPlanItem::query()->update(['taskGroup' => null]);

        $up = fn () => (require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_20_600000_seo_manager_one_batch_per_analysis.php'))->up();
        $up();
        $look = fn () => [
            SeoPlanBatch::active()->orderBy('number')->pluck('id')->all(),
            SeoPlanItem::active()->where('batchId', $b3->id)->orderBy('itemOrder')->get()->map(fn ($i) => [$i->id, $i->itemOrder, $i->taskGroup])->all(),
        ];
        $now = $look();
        $this->assertSame([$closed->id, $lone->id, $b3->id], $now[0], 'the batches of one analysis are one; a done one and another analysis stay');
        $this->assertSame([[$link->id, 1, 'setup'], [$fast->id, 2, 'technical'], [$map->id, 3, 'technical'], [$title->id, 4, 'titles'], [$page->id, 5, 'new']], $now[1]);
        $this->assertSame('2026-12-16 08:00:00', $b3->refresh()->startedAt->format('Y-m-d H:i:s'));
        $this->assertSame([$closed->id, $lone->id, 'titles'], [$old->refresh()->batchId, $own->refresh()->batchId, $old->taskGroup]);
        $up();
        $this->assertSame($now, $look(), 'a second time changes nothing');
    }

    // ------------------------------------------------------------------ was it really done

    public function test_a_problem_marked_done_is_looked_at_again_and_again(): void
    {
        $site = $this->site('anee', self::BASE);
        $issue = $this->issue($site, 'title_short', ['url' => self::BASE . '/rice']);
        $i = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$issue->id], 'url' => self::BASE . '/rice']);
        $this->page('/rice', 'Rice');
        $this->markDone($i);
        $this->assertSame(SeoIssue::DONE, $issue->refresh()->status, 'its problem is done too');
        $this->assertNotNull(SeoPlanBatch::first()->startedAt);

        $this->artisan('seo:work');
        $i->refresh();
        $this->assertSame(SeoPlanItem::MISSING, $i->checkState, (string) $i->checkNote);
        $this->assertSame('2026-12-19', $i->nextCheckAt->toDateString(), 'not there: looked at every day');
        $this->assertSame(1, Plans::attention($this->admin()->id));

        // really changed the next day
        $this->travelTo(Carbon::parse('2026-12-19 10:30:00', 'Asia/Manila'));
        $this->page('/rice');
        $this->artisan('seo:work');
        $i->refresh();
        $this->assertSame(SeoPlanItem::OK, $i->checkState, (string) $i->checkNote);
        $this->assertStringContainsString('Rice farming guide for Filipino farmers today', $i->checkNote);
        $this->assertNotNull($i->confirmedAt);
        $this->assertSame(2, $i->checks);

        // seen: then after a day, three days, every week
        $gaps = [];
        foreach (range(1, 4) as $n) {
            $at = $i->nextCheckAt->copy();
            $gaps[] = (int) round(Carbon::now()->diffInDays($at, true));
            $this->travelTo($at->addMinute());
            $this->artisan('seo:work');
            $i->refresh();
            $this->assertSame(SeoPlanItem::OK, $i->checkState);
        }
        $this->assertSame([1, 3, 7, 7], $gaps);

        // it came back
        $this->page('/rice', 'Rice');
        $this->travelTo($i->nextCheckAt->copy()->addMinute());
        $this->artisan('seo:work');
        $i->refresh();
        $this->assertSame(SeoPlanItem::BACK, $i->checkState);
        $this->assertSame(['missing', 'ok', 'back'], array_column($i->history, 'state'));

        // a website that does not answer changes nothing
        $this->web[self::BASE . '/rice'] = [503, 'Down'];
        $this->look($i);
        $this->assertSame(SeoPlanItem::BACK, $i->checkState);
        $this->assertStringContainsString('answered 503', $i->checkNote);
    }

    public function test_a_check_that_found_it_again_before_the_change_was_live_is_closed_again(): void
    {
        $site = $this->site('anee', self::BASE);
        $issue = $this->issue($site, 'title_short', ['url' => self::BASE . '/rice']);
        $i = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$issue->id], 'url' => self::BASE . '/rice']);
        $this->page('/rice');
        $this->markDone($i);
        $this->look($i);
        $this->assertSame(SeoPlanItem::OK, $i->checkState);

        $this->travel(2)->hours();
        $issue->refresh()->update(['status' => SeoIssue::OPEN, 'doneAt' => null]);
        $next = $i->nextCheckAt;
        $this->artisan('seo:work');   // sync sees it open, and looks right away
        $this->assertSame(SeoIssue::DONE, $issue->refresh()->status);
        $this->assertSame(2, $i->refresh()->checks);
        $this->assertTrue($i->nextCheckAt->gte($next->copy()->subMinute()));
    }

    public static function pageProblems(): array
    {
        // code, the page while the problem is there, the page when it is fixed
        $ok = ['Rice farming guide for Filipino farmers today', null, 'Rice farming', 500];

        return [
            'title_missing' => ['title_missing', [null, null, 'Rice', 500], $ok],
            'title cut too short is not fixed' => ['title_long', ['Rice', null, 'Rice', 500], $ok],
            'desc_missing' => ['desc_missing', ['Rice farming guide for Filipino farmers today', '', 'Rice', 500], $ok],
            'h1_missing' => ['h1_missing', ['Rice farming guide for Filipino farmers today', null, '', 500], $ok],
            'thin_content' => ['thin_content', ['Rice farming guide for Filipino farmers today', null, 'Rice', 30], $ok],
        ];
    }

    /** @dataProvider pageProblems */
    #[\PHPUnit\Framework\Attributes\DataProvider('pageProblems')]
    public function test_page_problems_are_judged_by_the_rules_that_found_them(string $code, array $bad, array $good): void
    {
        $site = $this->site('anee', self::BASE);
        $issue = $this->issue($site, $code, ['url' => self::BASE . '/rice']);
        $i = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$issue->id], 'url' => self::BASE . '/rice']);
        $this->page('/rice', ...$bad);
        $this->markDone($i);
        $this->assertSame(SeoPlanItem::MISSING, $this->look($i)->checkState, (string) $i->checkNote);
        $this->page('/rice', ...$good);
        $this->assertSame(SeoPlanItem::OK, $this->look($i)->checkState, (string) $i->checkNote);
    }

    public function test_one_job_for_many_pages_says_which_are_left(): void
    {
        $site = $this->site('anee', self::BASE);
        $ids = [];
        foreach (['a', 'b', 'c'] as $p) {
            $ids[] = $this->issue($site, 'title_short', ['url' => self::BASE . '/' . $p])->id;
            $this->page('/' . $p);
        }
        $this->page('/c', 'Corn');
        $i = $this->thing($site, ['type' => 'problem'], ['issueIds' => $ids]);
        $this->markDone($i);
        $this->look($i);
        $this->assertSame(SeoPlanItem::MISSING, $i->checkState);
        $this->assertStringContainsString('2 of 3 are fixed', $i->checkNote);
        $this->assertStringContainsString('/c', $i->checkNote);
        $this->assertSame(['ok', 'ok', 'missing'], array_column($i->checkDetails, 'state'));

        $this->page('/c');
        $this->assertSame('All 3 are fixed.', $this->look($i)->checkNote);
    }

    public function test_broken_links_errors_and_redirects(): void
    {
        $site = $this->site('anee', self::BASE);
        $links = $this->issue($site, 'broken_links', ['url' => self::BASE . '/rice', 'category' => 'links', 'evidence' => ['links' => [['url' => self::BASE . '/dead', 'status' => 404]]]]);
        $gone = $this->issue($site, 'http_error', ['url' => self::BASE . '/gone', 'category' => 'technical']);
        $a = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$links->id]]);
        $b = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$gone->id]]);
        $this->page('/rice', links: [self::BASE . '/dead']);
        $this->markDone($a);
        $this->markDone($b);
        $this->assertSame(SeoPlanItem::MISSING, $this->look($a)->checkState);
        $this->assertSame(SeoPlanItem::MISSING, $this->look($b)->checkState);

        $this->page('/rice');
        $this->web[self::BASE . '/gone'] = [301, '', ['Location' => self::BASE . '/rice']];
        $this->assertSame(SeoPlanItem::OK, $this->look($a)->checkState, (string) $a->checkNote);
        $this->look($b);
        $this->assertSame(SeoPlanItem::OK, $b->checkState, (string) $b->checkNote);
        $this->assertStringContainsString('/rice', $b->checkNote);
    }

    public function test_site_wide_and_deeper_problems(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->page('', 'anee.io, the farm app for Filipino farmers');
        $this->page('/rice');
        $robots = $this->issue($site, 'robots_missing', ['category' => 'technical']);
        $canon = $this->issue($site, 'canonical_missing', ['category' => 'technical', 'evidence' => ['affected' => [['url' => self::BASE . '/rice', 'note' => null]], 'total' => 1]]);
        $map = $this->issue($site, 'sitemap_missing', ['category' => 'technical']);
        $things = array_map(fn ($x) => $this->thing($site, ['type' => 'problem'], ['issueIds' => [$x->id]]), [$robots, $canon, $map]);
        foreach ($things as $t) {
            $this->markDone($t);
            $this->look($t);
            $this->assertSame(SeoPlanItem::MISSING, $t->checkState, $t->issueIds[0] . ': ' . $t->checkNote);
        }

        $this->web[self::BASE . '/robots.txt'] = [200, "User-agent: *\nAllow: /\nSitemap: " . self::BASE . "/sitemap.xml\n"];
        $this->web[self::BASE . '/sitemap.xml'] = self::sitemap([self::BASE . '/', self::BASE . '/rice']);
        $this->web[self::BASE . '/rice'] = str_replace('</head>', '<link rel="canonical" href="' . self::BASE . '/rice"></head>', $this->web[self::BASE . '/rice']);
        foreach ($things as $t) {
            $this->look($t);
            $this->assertSame(SeoPlanItem::OK, $t->checkState, $t->issueIds[0] . ': ' . $t->checkNote);
        }
    }

    public function test_structured_data_that_leaves_out_a_fact_the_page_does_not_have_is_done(): void
    {
        $site = $this->site('anee', self::BASE);
        $howTo = fn (string $more) => '<script type="application/ld+json">{"@context":"https://schema.org","@type":"HowTo","name":"Plant rice",'
            . '"step":[{"@type":"HowToStep","text":"Soak the seeds."}]' . $more . '}</script></head>';
        foreach (['/blog/rice', '/blog/corn'] as $p) {
            $this->page($p);
            $this->web[self::BASE . $p] = str_replace('</head>', $howTo(''), $this->web[self::BASE . $p]);
        }
        $warn = $this->issue($site, 'schema_warnings', ['category' => 'schema', 'evidence' => ['affected' => [
            ['url' => self::BASE . '/blog/rice', 'note' => 'HowTo: image, totalTime'], ['url' => self::BASE . '/blog/corn', 'note' => 'HowTo: image, totalTime']], 'total' => 2]]);
        $t = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$warn->id]]);
        $this->markDone($t);
        $this->look($t);
        $this->assertSame(SeoPlanItem::MISSING, $t->checkState);
        $this->assertStringContainsString('Still on 2 of 2 pages', $t->checkNote);
        $this->assertStringContainsString('HowTo: image)', $t->checkNote, 'only the picture is asked for');
        $this->assertStringNotContainsString('totalTime', $t->checkNote);

        // the fixer adds the pictures and leaves out the total time the pages do not state
        foreach (['/blog/rice', '/blog/corn'] as $p) {
            $this->web[self::BASE . $p] = str_replace($howTo(''), $howTo(',"image":"' . self::BASE . '/rice.jpg"'), $this->web[self::BASE . $p]);
        }
        $this->look($t);
        $this->assertSame(SeoPlanItem::OK, $t->checkState, (string) $t->checkNote);
        $this->assertSame('Fixed on all 2 pages looked at.', $t->checkNote);
    }

    public function test_every_kind_of_problem_can_be_looked_at(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->page('', 'anee.io, the farm app for Filipino farmers');
        $this->page('/rice');
        $this->page('/corn');
        $this->web[self::BASE . '/robots.txt'] = [200, "User-agent: *\nAllow: /\nSitemap: " . self::BASE . "/sitemap.xml\n"];
        $this->web[self::BASE . '/sitemap.xml'] = self::sitemap([self::BASE . '/', self::BASE . '/rice']);
        $this->web['http://anee.io'] = [301, '', ['Location' => self::BASE . '/']];
        $this->web['https://www.anee.io'] = [301, '', ['Location' => self::BASE . '/']];
        $run = $this->checked($site);
        $pages = [['url' => self::BASE . '/rice', 'note' => 'x'], ['url' => self::BASE . '/corn', 'note' => 'y']];
        $seen = [];
        foreach (array_keys(Analyzer::HOW) as $code) {
            foreach ([self::BASE . '/rice', null] as $url) {
                $x = $this->issue($site, $code, ['url' => $url, 'subject' => 'rice farming', 'lastSeenRunId' => $run->id,
                    'evidence' => ['affected' => $pages, 'total' => 2, 'pages' => [self::BASE . '/rice', self::BASE . '/corn'], 'links' => [], 'domains' => ['agri.example'], 'domain' => 'agri.example', 'keyword' => 'rice farming']]);
                $t = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$x->id], 'url' => $url]);
                $this->markDone($t);
                $this->look($t);
                $this->assertStringNotContainsString('could not be checked', (string) $t->checkNote, $code);
                $this->assertNotSame('', (string) $t->checkNote, $code);
                $this->assertContains($t->checkState, ['waiting', 'ok', 'changed', 'missing', 'unseen'], $code);
                $seen[$code . ($url ? ' page' : ' site')] = $t->checkState;
            }
        }
        // what is fine on this website is seen as fixed, not only "not judged"
        foreach (['robots_missing site', 'robots_blocks_all site', 'robots_no_sitemap site', 'http_no_redirect site', 'host_duplicate site', 'soft_404 site', 'sitemap_missing site', 'sitemap_bad_urls site',
            'redirect_chain site', 'canonical_multiple page', 'mixed_content site', 'lang_missing page', 'noindex page', 'http_error page', 'slow_page page', 'images_alt page', 'keyword_not_in_title page', 'keyword_not_in_h1 page'] as $k) {
            $this->assertSame('ok', $seen[$k] ?? null, $k);
        }
        $this->assertSame('missing', $seen['title_duplicate page']);
        $this->assertSame('missing', $seen['favicon_missing site']);
        $this->assertSame('missing', $seen['viewport_missing site']);
        $this->assertSame('unseen', $seen['core_web_vitals page'], 'needs the PageSpeed key');
        $this->assertSame('waiting', $seen['orphan_pages site']);
    }

    public function test_a_new_page_needs_its_address_and_has_to_say_its_search(): void
    {
        $site = $this->site('anee', self::BASE);
        $i = $this->thing($site, ['type' => 'new_page', 'value' => 'corn farming'], ['keyword' => 'corn farming']);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'done'])->assertStatus(422);
        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'done', 'url' => 'not an address'])->assertStatus(422);
        $this->markDone($i, ['url' => '/corn', 'note' => 'Published today']);
        $this->assertSame(self::BASE . '/corn', $i->refresh()->resultUrl);

        $this->assertSame(SeoPlanItem::MISSING, $this->look($i)->checkState);
        $this->assertStringContainsString('not there yet', $i->checkNote);
        $this->page('/corn', 'Vegetables to plant this year in the Philippines', h1: 'Vegetables');
        $this->assertSame(SeoPlanItem::MISSING, $this->look($i)->checkState);
        $this->page('/corn', 'Corn farming in the Philippines: a guide for 2027', h1: 'Corn farming');
        $this->assertSame(SeoPlanItem::OK, $this->look($i)->checkState, (string) $i->checkNote);
    }

    public function test_words_on_a_page_and_changes_a_machine_cannot_judge(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->page('/rice');
        $was = PlanChecks::facts((new PlanChecks())->page(self::BASE . '/rice'));
        $text = $this->thing($site, ['type' => 'text_has', 'value' => 'When to plant rice?'], ['url' => self::BASE . '/rice']);
        $any = $this->thing($site, ['type' => 'page_changed'], ['url' => self::BASE . '/rice', 'before' => ['pages' => [self::BASE . '/rice' => $was]]]);
        $none = $this->thing($site, ['type' => 'none']);
        foreach ([$text, $any, $none] as $t) {
            $this->markDone($t);
            $this->look($t);
        }
        $this->assertSame([SeoPlanItem::MISSING, SeoPlanItem::MISSING, SeoPlanItem::UNSEEN], [$text->checkState, $any->checkState, $none->checkState]);
        $this->assertNull($none->nextCheckAt, 'nothing to look at again');

        $this->web[self::BASE . '/rice'] = str_replace('</body>', '<h2>When to plant rice</h2><p>' . str_repeat('Plant in June. ', 20) . '</p></body>', $this->web[self::BASE . '/rice']);
        $this->assertSame(SeoPlanItem::OK, $this->look($text)->checkState, (string) $text->checkNote);
        $this->assertSame(SeoPlanItem::CHANGED, $this->look($any)->checkState, (string) $any->checkNote);
        $this->assertStringContainsString('words (it had', $any->checkNote);
    }

    public function test_a_link_from_another_website(): void
    {
        $site = $this->site('anee', self::BASE);
        $i = $this->thing($site, ['type' => 'link_from', 'value' => 'farmnews.example'], ['area' => 'links']);
        $this->markDone($i);
        $this->assertSame(SeoPlanItem::WAITING, $this->look($i)->checkState);

        $doneAt = $i->doneAt->copy();
        $this->travel(1)->hours();
        $this->markDone($i, ['url' => 'farmnews.example/post']);
        $this->assertTrue($i->refresh()->doneAt->equalTo($doneAt), 'the day it was done stays');
        $this->web['https://farmnews.example/post'] = '<a href="https://other.example">x</a>';
        $this->assertSame(SeoPlanItem::MISSING, $this->look($i)->checkState, (string) $i->checkNote);
        $this->web['https://farmnews.example/post'] = '<a rel="nofollow" href="https://www.anee.io/rice">anee</a>';
        $this->assertSame(SeoPlanItem::OK, $this->look($i)->checkState);
        $this->assertStringContainsString('nofollow', $i->checkNote);

        // without an address: when Ubersuggest lists the link
        $j = $this->thing($site, ['type' => 'link_from', 'value' => 'agri.example']);
        $this->markDone($j);
        SeoUbItem::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'captureId' => 1, 'kind' => 'backlink', 'domain' => 'www.agri.example', 'url' => 'https://www.agri.example/a']);
        $this->assertSame(SeoPlanItem::OK, $this->look($j)->checkState, (string) $j->checkNote);
    }

    public function test_addresses_inside_our_network_are_never_opened(): void
    {
        foreach (['http://127.0.0.1/x', 'http://10.0.0.5/', 'http://localhost/x', 'http://169.254.169.254/latest/meta-data', 'ftp://site.com/x', 'http://intranet/x', 'https://user:pw@site.com/', 'https://site.com:8080/', 'http://[::1]/'] as $u) {
            $this->assertFalse(PlanChecks::isPublic($u), $u);
        }
        $this->assertTrue(PlanChecks::isPublic('https://farmnews.example/post?a=1'));
        $site = $this->site('anee', self::BASE);
        $i = $this->thing($site, ['type' => 'link_from', 'value' => 'farmnews.example']);
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'done', 'url' => 'http://169.254.169.254/latest'])->assertStatus(422);
    }

    public function test_problems_from_google_are_settled_by_a_later_full_check_or_by_the_page(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->page('/rice');
        $was = PlanChecks::facts((new PlanChecks())->page(self::BASE . '/rice'));
        $run = $this->checked($site);
        $low = $this->issue($site, 'low_ctr', ['url' => self::BASE . '/rice', 'category' => 'search', 'lastSeenRunId' => $run->id]);
        $strike = $this->issue($site, 'striking_distance', ['url' => self::BASE . '/rice', 'subject' => 'rice farming', 'category' => 'search', 'lastSeenRunId' => $run->id]);
        SeoKeyword::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => 'rice farming', 'position' => 8.4, 'positionAt' => '2026-12-15', 'delete_status' => 'active']);
        $before = ['pages' => [self::BASE . '/rice' => $was]];
        $a = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$low->id], 'before' => $before]);
        $b = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$strike->id], 'before' => $before]);
        $this->markDone($a);
        $this->markDone($b);
        $this->assertSame(SeoPlanItem::MISSING, $this->look($a)->checkState);
        $this->look($b);
        $this->assertStringContainsString('"rice farming" is at position 8.4 now.', $b->checkNote);

        $this->page('/rice', 'Rice farming in the Philippines: when, how, how much');
        $this->assertSame(SeoPlanItem::OK, $this->look($a)->checkState, (string) $a->checkNote);
        $this->assertSame(SeoPlanItem::CHANGED, $this->look($b)->checkState);

        $this->travel(5)->days();
        $this->checked($site, ['startedAt' => Carbon::now()->subHour(), 'finishedAt' => Carbon::now(), 'stats' => ['ran' => ['crawl', 'gsc', 'ga', 'keywords']]]);
        $this->assertSame(SeoPlanItem::OK, $this->look($b)->checkState);
        $this->assertStringContainsString('did not find it any more', $b->checkNote);
    }

    // ------------------------------------------------------------------ problem by problem

    public function test_a_thing_follows_what_is_done_to_its_problems(): void
    {
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site, 'title_short', ['url' => self::BASE . '/a']);
        $b = $this->issue($site, 'title_short', ['url' => self::BASE . '/b']);
        $gap = $this->issue($site, 'ub_keyword_gap', ['subject' => 'corn', 'category' => 'growth', 'status' => SeoIssue::GONE]);
        $one = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$a->id]]);
        $two = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$b->id]]);
        $idea = $this->thing($site, ['type' => 'new_page'], ['issueIds' => [$gap->id]]);
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/seo-issues-done', ['id' => $a->id])->assertOk();
        $this->actingAs($admin)->postJson('/seo-issues-dismiss', ['id' => $b->id])->assertOk();
        $this->actingAs($admin)->getJson('/seo-plans-data?business=anee')->assertOk()->assertJsonPath('data.batches.0.done', 1)->assertJsonPath('data.batches.0.skipped', 1);
        $this->assertSame([SeoPlanItem::DONE, 'you, problem by problem'], [$one->refresh()->status, $one->doneBy]);
        $this->assertSame(SeoPlanItem::SKIPPED, $two->refresh()->status);
        $this->assertSame(SeoPlanItem::TODO, $idea->refresh()->status, 'an idea a newer research does not list was not done');

        $this->actingAs($admin)->postJson('/seo-plans-item', ['id' => $one->id, 'act' => 'reopen'])->assertOk();
        $this->assertSame(SeoIssue::OPEN, $a->refresh()->status);
        $this->assertNull(SeoPlanBatch::first()->startedAt);
    }

    // ------------------------------------------------------------------ a batch marked done, and what changed after it

    public function test_a_done_batch_records_what_changed_after_it(): void
    {
        $site = $this->site('anee', self::BASE);
        $run = $this->checked($site, ['score' => 60]);
        $this->page('/rice');
        $k = SeoKeyword::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => 'rice farming', 'volume' => 2400, 'position' => 12, 'positionAt' => '2026-12-16', 'delete_status' => 'active']);
        SeoKeywordPosition::create(['keywordId' => $k->id, 'siteId' => $site->id, 'day' => '2026-12-10', 'position' => 12]);
        $this->days($site, '2026-11-01', '2026-12-17', ['gscClicks' => 10, 'gscImpressions' => 1000, 'gscCtr' => 0.01, 'gscPosition' => 12, 'gaSessions' => 20, 'gaUsers' => 18, 'gaEngagedSessions' => 10, 'gaEngagementRate' => 0.5, 'gaAvgEngagementSec' => 30, 'gaKeyEvents' => 2]);

        $issue = $this->issue($site, 'title_short', ['url' => self::BASE . '/rice']);
        $i = $this->thing($site, ['type' => 'problem'], ['issueIds' => [$issue->id], 'url' => self::BASE . '/rice', 'keyword' => 'rice farming']);
        $left = $this->thing($site, ['type' => 'none'], ['title' => 'Not done yet']);
        $b = SeoPlanBatch::first();
        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'done'])->assertStatus(422);
        $this->markDone($i);
        $this->artisan('seo:work');
        $this->actingAs($admin)->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'done'])->assertOk()->assertJsonPath('data.left', 1);

        $b->refresh();
        $this->assertSame(SeoPlanBatch::DONE, $b->status);
        $this->assertSame([$b->id, SeoPlanItem::TODO], [$left->refresh()->batchId, $left->status], 'what is left stays in it as not done');
        $this->assertSame(['2026-11-20', '2026-12-17'], [$b->baseline['from'], $b->baseline['to']]);
        $this->assertEquals([10, 1000, 12, 20, 2], [$b->baseline['total']['clicks'], $b->baseline['total']['impressions'], $b->baseline['total']['position'], $b->baseline['total']['sessions'], $b->baseline['total']['keyEvents']]);
        $this->assertSame(60, $b->baseline['sites'][$site->id]['score']);
        $this->assertEquals(12, $b->baseline['keywords'][$k->id]);

        $list = $this->actingAs($admin)->getJson('/seo-reports-batches?business=anee')->assertOk()->json('data.batches');
        $this->assertSame('early', $list[0]['verdict']);
        $this->assertNotNull($list[0]['readyOn']);
        $this->assertSame([], $this->actingAs($admin)->getJson('/seo-reports-batches?business=meetly')->json('data.batches'));

        // ten days later, more clicks and a better place
        $this->days($site, '2026-12-18', '2027-01-20', ['gscClicks' => 15, 'gscImpressions' => 1100, 'gscCtr' => 0.0136, 'gscPosition' => 9, 'gaSessions' => 26, 'gaUsers' => 20, 'gaEngagedSessions' => 16, 'gaEngagementRate' => 0.6, 'gaAvgEngagementSec' => 30, 'gaKeyEvents' => 3]);
        $k->update(['position' => 7.5, 'positionAt' => '2026-12-28']);
        $this->travelTo(Carbon::parse('2026-12-27 10:00:00', 'Asia/Manila'));
        $this->artisan('seo:work');
        $this->assertSame([], $b->refresh()->records, 'Search Console is three days behind: not yet');
        $this->travelTo(Carbon::parse('2026-12-29 00:30:00', 'Asia/Manila'));
        $this->artisan('seo:work');
        $b->refresh();
        $this->assertSame([7], array_column($b->records, 'day'));
        $this->assertSame(['2026-12-19', '2026-12-25'], [$b->records[0]['from'], $b->records[0]['to']]);
        $this->assertSame('better', $b->records[0]['verdict']);
        $this->assertEquals(50, $b->records[0]['changes']['clicks']);
        $this->assertEquals(50, $b->records[0]['changes']['keyEvents']);
        $this->assertEquals(3, $b->records[0]['changes']['position']);
        $this->assertSame(1, $b->records[0]['keywords']['up']);

        // a month without the worker: the missed records are made when it runs again
        $this->travelTo(Carbon::parse('2027-01-20 10:00:00', 'Asia/Manila'));
        $this->artisan('seo:work');
        $this->assertSame([7, 14, 28], array_column($b->refresh()->records, 'day'));
        $this->assertSame('2026-12-19', $b->records[2]['from']);
        $this->assertSame('2027-01-15', $b->records[2]['to']);

        $d = $this->actingAs($admin)->getJson('/seo-reports-batch?id=' . $b->id)->assertOk()->json('data');
        $this->assertSame('better', $d['now']['verdict']);
        $this->assertStringContainsString('clicks from Google went from 10 to 15 a day (up 50%)', $d['summary']);
        $this->assertSame([56, 84], array_column($d['upcoming'], 'day'));
        $this->assertSame(['rice farming', 4.5, true], [$d['keywords'][0]['keyword'], $d['keywords'][0]['places'], $d['keywords'][0]['worked']]);
        $this->assertSame([SeoPlanItem::OK, 'Better text on your pages'], [$d['items'][0]['state'], $d['items'][0]['group']]);
        $this->assertSame(['todo', null], [$d['items'][1]['status'], $d['items'][1]['state']]);
        $this->assertSame('2026-11-20', $d['daily'][0]['day']);
        $this->actingAs($admin)->getJson('/seo-reports-batch-pages?id=' . $b->id)->assertOk()->assertJsonPath('data.status', 'no-google');

        // open again: its results start over
        $this->actingAs($admin)->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'reopen'])->assertOk();
        $this->assertNull($b->refresh()->records);
        $this->actingAs($admin)->getJson('/seo-reports-batch?id=' . $b->id)->assertStatus(404);
    }

    public function test_without_search_console_the_visits_decide_and_without_both_it_says_so(): void
    {
        $site = $this->site('anee', self::BASE);
        $i = $this->thing($site, ['type' => 'none']);
        $this->days($site, '2026-11-01', '2026-12-17', ['gaSessions' => 20, 'gaUsers' => 18, 'gaEngagedSessions' => 10]);
        $this->markDone($i);
        $b = SeoPlanBatch::first();
        PlanResults::close($b, 'Me');
        $this->days($site, '2026-12-18', '2027-01-10', ['gaSessions' => 14, 'gaUsers' => 12, 'gaEngagedSessions' => 7]);
        $this->travelTo(Carbon::parse('2027-01-11 10:00:00', 'Asia/Manila'));
        $now = PlanResults::now($b->refresh());
        $this->assertSame('worse', $now['verdict']);
        $this->assertEquals(-30, $now['changes']['sessions']);

        $bare = $this->site('meetly', 'https://meetly.example');
        $j = $this->thing($bare, ['type' => 'none']);
        $this->markDone($j);
        $c = SeoPlanBatch::find($j->batchId);
        PlanResults::close($c, 'Me');
        $d = $this->actingAs($this->admin())->getJson('/seo-reports-batch?id=' . $c->id)->assertOk()->json('data');
        $this->assertSame('nodata', $d['now']['verdict']);
        $this->assertStringContainsString('no numbers to compare', $d['summary']);
    }

    // ------------------------------------------------------------------ the page

    public function test_nobody_reaches_another_admins_plan(): void
    {
        $theirs = $this->site('anee', 'https://theirs.example', ['usersId' => $this->admin('someone@example.test')->id]);
        $i = $this->thing($theirs, ['type' => 'none']);
        $this->site('anee', self::BASE);
        $me = $this->admin();
        $this->actingAs($me)->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'done'])->assertStatus(404);
        $this->actingAs($me)->postJson('/seo-plans-check', ['batchId' => $i->batchId])->assertStatus(404);
        $this->actingAs($me)->postJson('/seo-plans-batch', ['id' => $i->batchId, 'act' => 'delete'])->assertStatus(404);
        $this->actingAs($me)->get('/seo-plans-export?batchId=' . $i->batchId)->assertStatus(404);
        $this->assertSame([], $this->actingAs($me)->getJson('/seo-plans-data?business=anee')->json('data.batches'));
        $this->actingAs($me)->postJson('/seo-plans-start', ['business' => 'meetly'])->assertStatus(422);
        $this->assertSame(SeoPlanItem::TODO, $i->refresh()->status);
    }

    public function test_the_batch_as_a_csv_file_for_an_ai(): void
    {
        $site = $this->site('anee', self::BASE);
        $issue = $this->issue($site, 'title_long', ['url' => self::BASE . '/rice', 'title' => 'The page title is too long', 'currentValue' => 'Old', 'proposedValue' => 'Rice farming guide', 'fixField' => 'title']);
        $i = $this->thing($site, ['type' => 'problem'], ['title' => 'Shorten the title of /rice', 'taskGroup' => 'titles', 'issueIds' => [$issue->id], 'url' => self::BASE . '/rice', 'why' => '=1+1', 'sources' => ['pages', 'gsc']]);
        $res = $this->actingAs($this->admin())->get('/seo-plans-export?batchId=' . $i->batchId)->assertOk();
        $this->assertStringContainsString('seo-plan-anee-batch-1-2026-12-18.csv', $res->headers->get('Content-Disposition'));
        $f = fopen('php://temp', 'r+');
        fwrite($f, substr($res->streamedContent(), 3));
        rewind($f);
        $head = fgetcsv($f, null, ',', '"', '');
        $row = array_combine($head, fgetcsv($f, null, ',', '"', ''));
        $this->assertSame('Shorten the title of /rice', $row['What to do']);
        $this->assertSame(['Batch 1', 'Titles, descriptions and headings'], [$row['Batch'], $row['Task group']]);
        $this->assertSame("'=1+1", $row['Why']);
        $this->assertSame('Page checks, Search Console', $row['Data it comes from']);
        $this->assertStringContainsString('Suggested page title: "Rice farming guide"', $row['Brief for an AI']);
        $this->assertFalse(fgetcsv($f, null, ',', '"', ''));
        $this->actingAs($this->admin())->get('/seo-plans-export?business=anee')->assertOk();
    }

    public function test_the_csv_can_be_only_what_is_not_done_yet_for_one_company_or_every_company(): void
    {
        // 2026-12-29, the user: "for the download csv have an option to download only those not yet done and if what company"
        $anee = $this->site('anee', self::BASE);
        $tg = $this->site('touristguideph', 'https://touristguide.ph');
        $todo = $this->thing($anee, ['type' => 'none'], ['title' => 'anee to do']);
        Plans::done($this->thing($anee, ['type' => 'none'], ['title' => 'anee done']), 'Admin');
        Plans::skip($this->thing($anee, ['type' => 'none'], ['title' => 'anee skipped']));
        $this->thing($tg, ['type' => 'none'], ['title' => 'tg to do']);
        $old = SeoPlanBatch::create(['usersId' => $anee->usersId, 'businessKey' => 'anee', 'planId' => 0, 'number' => 2, 'status' => SeoPlanBatch::DONE, 'doneBy' => 'Admin', 'delete_status' => 'active']);
        $this->thing($anee, ['type' => 'none'], ['title' => 'anee archived, not done'], $old);
        $rows = function (string $q, ?string $file = null) {
            $res = $this->actingAs($this->admin())->get('/seo-plans-export' . $q)->assertOk();
            if ($file) {
                $this->assertStringContainsString($file, $res->headers->get('Content-Disposition'));
            }
            $f = fopen('php://temp', 'r+');
            fwrite($f, substr($res->streamedContent(), 3));
            rewind($f);
            $head = fgetcsv($f, null, ',', '"', '');
            $out = [];
            while ($row = fgetcsv($f, null, ',', '"', '')) {
                $row = array_combine($head, $row);
                $out[] = $row['Company'] . ': ' . $row['What to do'] . ' (' . $row['Status'] . ')';
            }

            return $out;
        };

        // as before: a company's open batches, only what is still to do; a batch: everything in it
        $this->assertSame(['anee.io: anee to do (To do)'], $rows('?business=anee', 'seo-plan-anee-to-do-'));
        $this->assertCount(3, $rows('?batchId=' . $todo->batchId, 'seo-plan-anee-batch-1-'));
        // a batch: only what is not done yet
        $this->assertSame(['anee.io: anee to do (To do)'], $rows('?only=todo&batchId=' . $todo->batchId, 'seo-plan-anee-batch-1-to-do-'));
        // a company, everything of its open batches, and with the archived ones
        $this->assertCount(3, $rows('?business=anee&only=all', 'seo-plan-anee-everything-'));
        $this->assertContains('anee.io: anee archived, not done (To do)', $rows('?business=anee&only=todo&batches=all', 'seo-plan-anee-to-do-with-archived-'));
        // every company: company by company
        $this->assertSame(['anee.io: anee to do (To do)', 'TouristGuide.ph: tg to do (To do)'], $rows('?business=all&only=todo', 'seo-plan-every-company-to-do-'));
        $this->assertCount(4, $rows('?business=all&only=all'));
        // a company with no website here: nothing to export
        $this->actingAs($this->admin())->get('/seo-plans-export?business=nobody')->assertStatus(404);

        // the page offers it
        $html = $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->getContent();
        $this->assertStringContainsString('Download the action plan as CSV', $html);
        $this->assertStringContainsString('Only what is not done yet', $html);
    }

    public function test_a_batch_as_a_zip_with_one_csv_per_task_group(): void
    {
        $site = $this->site('anee', self::BASE);
        $title = $this->thing($site, ['type' => 'problem'], ['title' => 'Shorten the title', 'taskGroup' => 'titles', 'why' => '=1+1']);
        $this->thing($site, ['type' => 'problem'], ['title' => 'Write a description', 'taskGroup' => 'titles', 'status' => SeoPlanItem::DONE, 'doneAt' => Carbon::now()]);
        $this->thing($site, ['type' => 'psi_key'], ['title' => 'Turn on the speed check', 'taskGroup' => null]);
        $this->thing($site, ['type' => 'new_page', 'value' => 'ñ corn'], ['title' => 'Write about "corn", for farmers', 'taskGroup' => 'new']);
        $gone = $this->thing($site, ['type' => 'none'], ['title' => 'Deleted', 'taskGroup' => 'links', 'delete_status' => 'deleted']);

        $res = $this->actingAs($this->admin())->get('/seo-plans-zip?batchId=' . $title->batchId)->assertOk();
        $this->assertStringContainsString('seo-plan-anee-batch-1-2026-12-18.zip', $res->headers->get('Content-Disposition'));
        $zip = new \ZipArchive();
        $path = $res->baseResponse->getFile()->getPathname();
        $this->assertTrue($zip->open($path));
        $files = [];
        for ($n = 0; $n < $zip->numFiles; $n++) {
            $f = fopen('php://temp', 'r+');
            $csv = $zip->getFromIndex($n);
            $this->assertSame("\xEF\xBB\xBF", substr($csv, 0, 3), 'Excel reads it as UTF-8');
            fwrite($f, substr($csv, 3));
            rewind($f);
            $head = fgetcsv($f, null, ',', '"', '');
            while ($row = fgetcsv($f, null, ',', '"', '')) {
                $files[$zip->getNameIndex($n)][] = array_combine($head, $row);
            }
        }
        $zip->close();
        @unlink($path);
        $this->assertSame(['1-connect-your-data.csv', '2-titles-descriptions-and-headings.csv', '3-new-pages-to-write.csv'], array_keys($files), 'in the order they are worked through; nothing for a group without things');
        $this->assertSame(['Turn on the speed check', 'Connect your data'], [$files['1-connect-your-data.csv'][0]['What to do'], $files['1-connect-your-data.csv'][0]['Task group']]);
        $titles = $files['2-titles-descriptions-and-headings.csv'];
        $this->assertSame([['Shorten the title', 'To do', "'=1+1"], ['Write a description', 'Done', '']], array_map(fn ($r) => [$r['What to do'], $r['Status'], $r['Why']], $titles));
        $this->assertStringContainsString('Do this SEO job', $titles[0]['Brief for an AI']);
        $this->assertSame('Write about "corn", for farmers', $files['3-new-pages-to-write.csv'][0]['What to do']);

        // an empty batch has no file, and nobody gets another admin's
        $empty = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => 2, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        $this->actingAs($this->admin())->get('/seo-plans-zip?batchId=' . $empty->id)->assertStatus(422);
        $this->actingAs($this->admin('someone@example.test'))->get('/seo-plans-zip?batchId=' . $title->batchId)->assertStatus(404);
        $this->assertSame([], glob(storage_path('app/tmp/seo-plan-*.zip')) ?: [], 'no file is left on the server');
    }

    public function test_lots_of_batches_come_a_page_at_a_time_the_newest_first(): void
    {
        $site = $this->site('anee', self::BASE);
        $ids = [];
        foreach (range(1, 23) as $n) {
            $b = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => $n, 'number' => $n, 'status' => in_array($n, [12, 20], true) ? SeoPlanBatch::OPEN : SeoPlanBatch::DONE,
                'startedAt' => $n === 20 ? null : Carbon::now(), 'doneAt' => Carbon::now(), 'delete_status' => 'active']);
            $this->thing($site, ['type' => 'none'], ['title' => 'Thing of ' . $n], $b);
            $ids[$n] = $b->id;
        }
        $get = fn (string $more = '') => $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee' . $more)->assertOk()->json('data');
        $no = fn (array $d) => array_column($d['batches'], 'number');

        // left out: Batches, the open ones, the newest with work in it opened (2026-12-24: the ones marked done are in Archived)
        $d = $get();
        $this->assertSame([[20, 12], $ids[20], ['Thing of 20'], 'active', ['active' => 2, 'archived' => 21]], [$no($d), $d['batchId'], array_column($d['items'], 'title'), $d['view'], $d['views']]);
        $this->assertSame(['page' => 1, 'pages' => 1, 'total' => 2, 'perPage' => 10], $d['pager']);
        $this->assertSame([['Batch 20', false], ['Batch 12', true]], array_map(fn ($b) => [$b['name'], $b['started']], $d['openBatches']));

        // Archived: a page at a time, the newest first, none opened by itself
        $d = $get('&view=archived');
        $this->assertSame([[23, 22, 21, 19, 18, 17, 16, 15, 14, 13], null, [], 'archived'], [$no($d), $d['batchId'], $d['items'], $d['view']]);
        $this->assertSame(['page' => 1, 'pages' => 3, 'total' => 21, 'perPage' => 10], $d['pager']);
        $this->assertSame([11, 10, 9, 8, 7, 6, 5, 4, 3, 2], $no($get('&view=archived&batchId=0&page=2')));
        $this->assertSame([3, [1]], [($d = $get('&view=archived&batchId=0&page=99'))['pager']['page'], $no($d)]);
        $this->assertSame(1, $get('&view=archived&batchId=0&page=-4')['pager']['page']);
        $this->assertSame([[20, 12], null, 1], [$no($d = $get('&batchId=0&page=2')), $d['batchId'], $d['pager']['page']], 'Batches has one page here');

        // a batch from a link: where it is (Archived), its own page, opened
        $d = $get('&batchId=' . $ids[2] . '&page=1');
        $this->assertSame(['archived', 2, $ids[2], ['Thing of 2'], 1], [$d['view'], $d['pager']['page'], $d['batchId'], array_column($d['items'], 'title'), $d['batches'][9]['total']]);
        $this->assertSame($ids[20], $get('&batchId=999999')['batchId'], 'a batch that is gone: the usual one');
        $this->assertSame([null, 'active', [20, 12]], [($d = $get('&view=active&batchId=' . $ids[2]))['batchId'], $d['view'], $no($d)], 'archived while it was open on Batches: not opened there');

        $html = $this->actingAs($this->admin())->get('/seo-plans?business=anee&page=3')->assertOk()->getContent();
        $this->assertStringContainsString('batchId: 0, page: 3,', $html);
    }

    public function test_a_finished_batch_moves_to_archived_by_itself_and_archived_has_its_own_list(): void
    {
        // 2026-12-24, the user: "for completed batch auto move it to archives (have an archived in action plan)"
        $site = $this->site('anee', self::BASE);
        $b = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        [$a, $c, $d] = [$this->thing($site, ['type' => 'none'], ['title' => 'One'], $b), $this->thing($site, ['type' => 'none'], ['title' => 'Two'], $b), $this->thing($site, ['type' => 'none'], ['title' => 'Three'], $b)];
        $why = fn () => PlanResults::finished($b->refresh());
        $data = fn (string $more = '') => $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee' . $more)->assertOk()->json('data');

        // something still to do: it stays, and the page says nothing about archiving
        Plans::done($a, 'Admin');
        $this->assertSame(['todo', 0], [$why(), PlanResults::archiveFinished()]);
        $this->assertArrayNotHasKey('archive', $data()['batches'][0]);

        // all done or skipped, while an analysis of the company is on its way: it waits for it
        Plans::done($c, 'Admin');
        Plans::skip($d);
        $plan = SeoPlan::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'status' => SeoPlan::COLLECTING, 'siteIds' => [$site->id], 'delete_status' => 'active']);
        $this->assertSame(['busy', 0], [$why(), PlanResults::archiveFinished()]);
        $this->assertSame(['why' => 'busy'], $data()['batches'][0]['archive']);
        $plan->update(['status' => SeoPlan::DONE]);

        // finished: no more waiting (2026-12-29, the user: "if a batch has all done like 10 of 10 done, then auto mark that
        // batch as done"): not for DS AXIS's look at the website, a thing not on it, nor an hour. seo:work marks it done
        // within a minute, as the button does (Reports > Batches records after it)
        $c->update(['checkState' => SeoPlanItem::MISSING]);
        $this->assertSame([null, ['why' => 'soon']], [$why(), $data()['batches'][0]['archive']]);
        $out = Plans::work();
        $this->assertSame(1, $out['archived']);
        $b->refresh();
        $this->assertSame([SeoPlanBatch::DONE, PlanResults::ARCHIVER], [$b->status, $b->doneBy]);
        $this->assertNotNull($b->baseline);
        $this->assertNotNull($b->nextRecordAt);

        // the page: Batches has none open, Archived has it, moved there by itself
        $d1 = $data();
        $this->assertSame(['active', [], ['active' => 0, 'archived' => 1]], [$d1['view'], $d1['batches'], $d1['views']]);
        $d2 = $data('&view=archived');
        $this->assertSame([[1], true, null], [array_column($d2['batches'], 'number'), $d2['batches'][0]['byItself'], $d2['batchId']]);
        $this->assertSame(['archived', $b->id, ['One', 'Two', 'Three']], [($d3 = $data('&batchId=' . $b->id))['view'], $d3['batchId'], array_column($d3['items'], 'title')]);

        // a thing in it back on the list (the item's own "Not done after all", an undo, a fix taken back): the batch comes
        // back to Batches with it, and moves again when everything is done again
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $a->id, 'act' => 'reopen'])->assertOk()
            ->assertJsonFragment(['message' => 'It is on the to-do list again, and its batch is back in Batches.']);
        $this->assertSame([SeoPlanBatch::OPEN, null, SeoPlanItem::TODO], [$b->refresh()->status, $b->doneBy, $a->refresh()->status]);
        Plans::done($a, 'Admin');
        $this->assertSame(1, PlanResults::archiveFinished());
        $this->assertSame([SeoPlanBatch::DONE, PlanResults::ARCHIVER], [$b->refresh()->status, $b->doneBy]);

        // opened again: back in Batches, and it moves again only when it is finished again
        $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $b->id, 'act' => 'reopen'])->assertOk()->assertJsonFragment(['message' => 'Batch 1 is open again, back in Batches. Its results start over when you mark it done.']);
        $this->assertSame(['active', $b->id], [($d4 = $data('&batchId=' . $b->id))['view'], $d4['batchId']]);

        // left alone: only skipped (nothing done), and anee.io's rewrites batch (it closes itself)
        $skipped = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 0, 'number' => 2, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        Plans::skip($this->thing($site, ['type' => 'none'], [], $skipped));
        $refit = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 0, 'number' => 3, 'status' => SeoPlanBatch::OPEN, 'madeBy' => \App\Modules\SeoManager\Services\Growth\AneeRefit::WHO, 'delete_status' => 'active']);
        $r = $this->thing($site, ['type' => 'none'], [], $refit);
        Plans::done($r, 'DS AXIS');
        $r->update(['checkState' => SeoPlanItem::UNSEEN]);
        $this->travel(2)->hours();
        $this->assertSame(['nothing', 'own'], [PlanResults::finished($skipped), PlanResults::finished($refit)]);
        $this->assertSame(1, PlanResults::archiveFinished(), 'only the reopened one, finished again');
        $this->assertSame([SeoPlanBatch::DONE, SeoPlanBatch::OPEN, SeoPlanBatch::OPEN], [$b->refresh()->status, $skipped->refresh()->status, $refit->refresh()->status]);

        // the button: done and in Archived at once
        $own = SeoPlanBatch::create(['usersId' => $site->usersId, 'businessKey' => 'anee', 'planId' => 0, 'number' => 4, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
        Plans::done($this->thing($site, ['type' => 'none'], [], $own), 'Admin');
        $this->thing($site, ['type' => 'none'], [], $own);
        $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => $own->id, 'act' => 'done'])->assertOk()
            ->assertJsonFragment(['message' => 'Batch 4 is done and in Archived now. 1 thing was not done: the next analysis plans it again. Reports > Batches records what changes after it.']);
        $this->assertSame([[4, 1], false], [array_column(($d5 = $data('&view=archived'))['batches'], 'number'), $d5['batches'][0]['byItself']]);

        // the dashboard's autopilot card lists it
        $job = collect(\App\Modules\SeoManager\Services\Autopilot::status($site->usersId)['jobs'])->firstWhere('key', 'archive');
        $this->assertSame(['on', '1 archived this week.'], [$job['state'], $job['note']], 'batch 1 (twice); batch 4 was the button');
    }

    public function test_the_page_and_the_menu(): void
    {
        $site = $this->site('anee', self::BASE);
        $i = $this->thing($site, ['type' => 'page_changed'], ['status' => SeoPlanItem::DONE, 'checkState' => SeoPlanItem::MISSING]);
        $html = $this->actingAs($this->admin())->get('/seo-plans?business=anee&batch=' . $i->batchId)->assertOk()->getContent();
        $this->assertStringContainsString('Analyze everything', $html);
        $this->assertStringContainsString('One analysis is one batch', $html);
        $this->assertStringContainsString('"name":"Titles, descriptions and headings"', $html);
        $this->assertStringNotContainsString('Things per batch', $html);
        $this->assertStringContainsString('Marked done, but not seen on the website', $html);
        $html = $this->actingAs($this->admin())->get('/seo-reports?tab=batches')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/class="nav-link active" data-tab="batches"/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="rp-batches" role="tabpanel"\s+hidden/', $html);
    }
}
