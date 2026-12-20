<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Plans\PlanNotes;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * The admin's note for the AI on one thing to do: every AI that works on the thing gets it, and a
 * new analysis, which writes the things again, takes it over.
 */
class PlanNotesTest extends SeoTestCase
{
    private const BASE = 'https://anee.io';

    private const NOTE = 'Write it in Taglish. Start with "anee".';

    /** @var callable|null what Claude answers: fn (array) => array */
    private $claude = null;

    /** @var array[] every question Claude got: [system, input] */
    private array $asked = [];

    private array $web = [];

    private int $fp = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'api.anthropic.com')) {
                $in = json_decode($r['messages'][0]['content'], true);
                $system = $r['system'];
                $this->asked[] = [is_array($system) ? json_encode($system, JSON_UNESCAPED_UNICODE) : $system, $in];

                return Http::response(self::claudeAnswer(($this->claude)($in)));
            }
            $body = $this->web[rtrim($r->url(), '/')] ?? null;

            return $body === null ? Http::response('Not found', 404) : Http::response($body, 200, ['Content-Type' => str_contains($r->url(), '.xml') ? 'application/xml' : 'text/html']);
        });
    }

    private function issue(SeoSite $site, string $code = 'title_short', array $over = []): SeoIssue
    {
        return SeoIssue::create(array_merge([
            'usersId' => $site->usersId, 'siteId' => $site->id, 'fingerprint' => 'fp' . ++$this->fp, 'code' => $code, 'category' => 'content', 'severity' => 'medium',
            'title' => 'A problem: ' . $code, 'detail' => 'Details of it.', 'url' => $site->url . '/p' . $this->fp, 'status' => SeoIssue::OPEN, 'fixType' => 'manual', 'plannedAt' => Carbon::now(), 'delete_status' => 'active',
        ], $over));
    }

    private function batch(SeoSite $site, int $number = 1, array $over = []): SeoPlanBatch
    {
        return SeoPlanBatch::create($over + ['usersId' => $site->usersId, 'businessKey' => $site->businessKey, 'planId' => 1, 'number' => $number, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']);
    }

    private function thing(SeoPlanBatch $b, SeoSite $site, array $over = []): SeoPlanItem
    {
        return SeoPlanItem::create($over + ['usersId' => $site->usersId, 'planId' => 1, 'batchId' => $b->id, 'siteId' => $site->id, 'itemOrder' => SeoPlanItem::count() + 1, 'title' => 'Do a thing', 'area' => 'content',
            'what' => 'Change it.', 'issueIds' => [], 'checkRule' => ['type' => 'none', 'value' => null], 'taskGroup' => 'titles', 'impact' => 'medium', 'effort' => 'small', 'writtenBy' => 'rule', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
    }

    private function note(SeoPlanItem $i, string $text)
    {
        return $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'note', 'aiNote' => $text]);
    }

    /** An analysis of anee.io from start to end. The site was checked a moment ago, so it is not checked again. */
    private function analyze(SeoSite $site): SeoPlan
    {
        $run = SeoRun::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'trigger' => 'manual', 'status' => SeoRun::DONE, 'score' => 70, 'summary' => 'Fine.', 'steps' => [],
            'stats' => ['ran' => ['crawl', 'site'], 'pages' => 12], 'startedAt' => Carbon::now(), 'finishedAt' => Carbon::now()]);
        $site->update(['score' => 70, 'lastRunId' => $run->id, 'lastAnalyzedAt' => $run->finishedAt]);
        $this->actingAs($this->admin())->postJson('/seo-plans-start', ['business' => 'anee'])->assertOk();
        $this->artisan('seo:work');
        $plan = SeoPlan::orderByDesc('id')->first();
        $this->assertSame(SeoPlan::DONE, $plan->status, (string) $plan->error);

        return $plan;
    }

    private function with(SeoIssue $x): ?SeoPlanItem
    {
        return SeoPlanItem::active()->orderByDesc('id')->get()->first(fn ($i) => in_array($x->id, $i->issueIds ?: [], true));
    }

    private static function csv(string $content): array
    {
        $f = fopen('php://temp', 'r+');
        fwrite($f, substr($content, 3));
        rewind($f);
        $head = fgetcsv($f, null, ',', '"', '');
        $out = [];
        while ($row = fgetcsv($f, null, ',', '"', '')) {
            $out[] = array_combine($head, $row);
        }

        return $out;
    }

    // ------------------------------------------------------------------ writing it

    public function test_a_note_is_saved_changed_and_taken_away(): void
    {
        $site = $this->site('anee', self::BASE);
        $b = $this->batch($site);
        $i = $this->thing($b, $site, ['note' => 'What I said when I did it.']);

        $this->note($i, "  Write it in Taglish.\r\nNo prices.  ")->assertOk()->assertJsonPath('data.aiNote', "Write it in Taglish.\nNo prices.")->assertJsonPath('message', 'Note saved. The AI follows it from now on.');
        $d = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->assertOk()->json('data.items.0');
        $this->assertSame(["Write it in Taglish.\nNo prices.", 'What I said when I did it.', 'todo'], [$d['aiNote'], $d['note'], $d['status']], 'a note of its own, and nothing else changes');
        $this->assertStringEndsWith("Special note from the owner (follow it, also where it differs from the above): Write it in Taglish.\nNo prices.", $d['brief']);

        $this->note($i, str_repeat('ñ', PlanNotes::MAX))->assertOk();
        $this->note($i, str_repeat('ñ', PlanNotes::MAX + 1))->assertStatus(422);
        $this->assertSame(PlanNotes::MAX, mb_strlen($i->refresh()->aiNote), 'a note that is too long is refused, not cut');

        $this->note($i, '   ')->assertOk()->assertJsonPath('message', 'Note removed.')->assertJsonPath('data.aiNote', null);
        $this->assertNull($i->refresh()->aiNote);
        $this->assertStringNotContainsString('Special note', $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->json('data.items.0.brief'));

        // what is left in a done batch: the next analysis takes the note over, so it can be written
        $b->update(['status' => SeoPlanBatch::DONE, 'doneAt' => Carbon::now()]);
        $this->note($i, self::NOTE)->assertOk();

        $this->actingAs($this->admin('other@example.test'))->postJson('/seo-plans-item', ['id' => $i->id, 'act' => 'note', 'aiNote' => 'Mine now'])->assertStatus(404);
        $this->assertSame(self::NOTE, $i->refresh()->aiNote);
    }

    public function test_the_page_has_a_place_for_it(): void
    {
        $site = $this->site('anee', self::BASE);
        $this->thing($this->batch($site), $site);
        $html = $this->actingAs($this->admin())->get('/seo-plans?business=anee')->assertOk()->getContent();
        foreach (['id="apNoteModal"', 'maxlength="2000"', 'Add a note for the AI', 'Save and write with AI'] as $want) {
            $this->assertStringContainsString($want, $html);
        }
    }

    // ------------------------------------------------------------------ the AI follows it

    public function test_write_with_ai_gets_the_note(): void
    {
        $this->withClaude();
        $this->claude = fn () => ['proposedValue' => 'anee: gabay sa pagtatanim ng palay para sa bagong farmer', 'instructions' => 'Palitan ang title.'];
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site, 'title_short', ['fixField' => 'title', 'currentValue' => 'Palay']);
        $b = $this->issue($site, 'title_short', ['fixField' => 'title', 'currentValue' => 'Mais']);
        $open = $this->batch($site, 2);
        $i = $this->thing($open, $site, ['issueIds' => [$a->id], 'aiNote' => self::NOTE]);
        $this->thing($open, $site, ['issueIds' => [$b->id]]);

        $this->actingAs($this->admin())->postJson('/seo-issues-suggest', ['id' => $a->id])->assertOk()->assertJsonPath('data.proposedValue', 'anee: gabay sa pagtatanim ng palay para sa bagong farmer');
        $this->assertSame(self::NOTE, $this->asked[0][1]['ownerNote']);
        $this->assertStringContainsString('ownerNote, where there is one, is the owner', $this->asked[0][0]);

        // the thing beside it has none, and nobody told the AI about one
        $this->actingAs($this->admin())->postJson('/seo-issues-suggest', ['id' => $b->id])->assertOk();
        $this->assertArrayNotHasKey('ownerNote', $this->asked[1][1]);
        $this->assertStringNotContainsString('ownerNote', $this->asked[1][0]);

        // the same problem in an older batch that is done: what the open batch says counts
        $old = $this->batch($site, 1, ['status' => SeoPlanBatch::DONE, 'doneAt' => Carbon::now()]);
        $this->thing($old, $site, ['issueIds' => [$a->id, $b->id], 'aiNote' => 'An old note.']);
        $this->actingAs($this->admin())->postJson('/seo-issues-suggest', ['id' => $a->id])->assertOk();
        $this->assertSame(self::NOTE, $this->asked[2][1]['ownerNote']);
        $i->update(['aiNote' => null]);
        $this->actingAs($this->admin())->postJson('/seo-issues-suggest', ['id' => $a->id])->assertOk();
        $this->assertArrayNotHasKey('ownerNote', $this->asked[3][1]);
    }

    public function test_the_daily_check_gets_the_note_for_the_problems_it_is_about(): void
    {
        $this->withClaude();
        $this->claude = fn (array $in) => ['summary' => 'Fine.', 'keywords' => [], 'issues' => array_map(fn ($x) => ['id' => $x['id'], 'proposedValue' => '', 'instructions' => ''], $in['issues'])];
        $this->web = [
            self::BASE . '/sitemap.xml' => self::sitemap([self::BASE . '/rice', self::BASE . '/corn']),
            self::BASE => self::html('anee.io: the farm app for Filipino farmers', str_repeat('Plan your farm with it. ', 6)),
            self::BASE . '/rice' => self::html('Rice', str_repeat('How to plant rice. ', 7)),
            self::BASE . '/corn' => self::html('Corn', str_repeat('How to plant corn. ', 7)),
        ];
        $site = $this->site('anee', self::BASE);
        Analyzer::queue($site, 'manual');
        $this->artisan('seo:work');
        $short = fn (string $path) => SeoIssue::where('code', 'title_short')->where('url', self::BASE . $path)->sole();
        $this->assertNotNull($this->with($short('/rice')), 'in the plan');
        $this->assertStringNotContainsString('ownerNote', $this->asked[0][0]);

        // one thing for each page, only the rice one with a note
        SeoPlanItem::active()->get()->each(fn ($i) => $i->update(['delete_status' => 'deleted']));
        $b = SeoPlanBatch::active()->sole();
        $this->thing($b, $site, ['issueIds' => [$short('/rice')->id], 'aiNote' => self::NOTE]);
        $this->thing($b, $site, ['issueIds' => [$short('/corn')->id]]);
        Analyzer::queue($site, 'manual');
        $this->artisan('seo:work');
        [$system, $in] = end($this->asked);
        $rows = collect($in['issues'])->keyBy('id');
        $this->assertSame(self::NOTE, $rows[$short('/rice')->id]['ownerNote']);
        $this->assertArrayNotHasKey('ownerNote', $rows[$short('/corn')->id]);
        $this->assertStringContainsString('ownerNote, where there is one', $system);
    }

    public function test_every_file_for_an_ai_has_the_note(): void
    {
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site);
        $b = $this->issue($site);
        $batch = $this->batch($site);
        $i = $this->thing($batch, $site, ['title' => 'With a note', 'issueIds' => [$a->id], 'aiNote' => "=SUM(1)\nNo prices."]);
        $this->thing($batch, $site, ['title' => 'Without', 'issueIds' => [$b->id]]);
        $admin = $this->admin();
        $special = "Special note from the owner (follow it, also where it differs from the above): =SUM(1)\nNo prices.";

        foreach (['?batchId=' . $batch->id, '?business=anee'] as $q) {
            $rows = collect(self::csv($this->actingAs($admin)->get('/seo-plans-export' . $q)->assertOk()->streamedContent()))->keyBy('What to do');
            $this->assertSame("'=SUM(1)\nNo prices.", $rows['With a note']['Your note for the AI'], 'a spreadsheet does not run it');
            $this->assertStringEndsWith($special, $rows['With a note']['Brief for an AI']);
            $this->assertSame('', $rows['Without']['Your note for the AI']);
            $this->assertStringNotContainsString('Special note', $rows['Without']['Brief for an AI']);
        }

        $zip = new \ZipArchive;
        $path = $this->actingAs($admin)->get('/seo-plans-zip?batchId=' . $batch->id)->assertOk()->baseResponse->getFile()->getPathname();
        $this->assertTrue($zip->open($path));
        $rows = self::csv($zip->getFromIndex(0));
        $zip->close();
        @unlink($path);
        $this->assertStringEndsWith($special, $rows[0]['Brief for an AI']);

        // one row for each problem: the note of the thing it is in
        $rows = collect(self::csv($this->actingAs($admin)->get('/seo-issues-export?business=anee')->assertOk()->streamedContent()))->keyBy('Problem ID');
        $this->assertStringEndsWith($special, $rows[$a->id]['Brief for an AI']);
        $this->assertSame(["'=SUM(1)\nNo prices.", ''], [$rows[$a->id]['Your note for the AI'], $rows[$b->id]['Your note for the AI']]);
        $this->assertSame($i->id, $this->with($a)->id);
    }

    // ------------------------------------------------------------------ it is not lost

    public function test_a_new_analysis_takes_the_notes_over(): void
    {
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site, 'h1_missing');
        $b = $this->issue($site, 'thin_content');
        $this->analyze($site);
        $one = SeoPlanBatch::active()->sole();
        $setup = SeoPlanItem::active()->where('taskGroup', 'setup')->first();
        $this->assertNotNull($setup, 'a connection to make: no problem is behind it');
        $this->note($this->with($a), self::NOTE)->assertOk();
        $this->note($setup, 'Use the company account.')->assertOk();

        // nobody started that batch, so the new one takes its place
        $this->analyze($site);
        $two = SeoPlanBatch::active()->sole();
        $this->assertNotSame($one->id, $two->id);
        $this->assertSame([self::NOTE, null], [$this->with($a)->aiNote, $this->with($b)->aiNote]);
        $same = SeoPlanItem::active()->where('title', $setup->title)->sole();
        $this->assertSame([$two->id, 'Use the company account.'], [(int) $same->batchId, $same->aiNote]);

        // taken away: it does not come back from an older batch
        $this->note($this->with($a), '')->assertOk();
        $this->analyze($site);
        $this->assertNull($this->with($a)->aiNote);

        // left in a batch that is marked done: planned again, with its note
        $this->note($this->with($a), self::NOTE)->assertOk();
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $this->with($b)->id, 'act' => 'done'])->assertOk();
        $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => SeoPlanBatch::active()->sole()->id, 'act' => 'done'])->assertOk();
        $this->analyze($site);
        $new = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->sole();
        $this->assertSame([(int) $new->id, self::NOTE], [(int) $this->with($a)->batchId, $this->with($a)->aiNote]);
    }

    public function test_claude_reads_the_notes_and_cannot_drop_what_has_one(): void
    {
        $this->withClaude();
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site, 'h1_missing', ['url' => self::BASE . '/rice', 'severity' => 'low']);
        $b = $this->issue($site, 'thin_content', ['url' => self::BASE . '/rice', 'severity' => 'low']);
        $c = $this->issue($site, 'images_alt', ['url' => self::BASE . '/corn', 'severity' => 'low']);
        $d = $this->issue($site, 'canonical_elsewhere', ['url' => self::BASE . '/pig', 'severity' => 'low']);
        $old = $this->batch($site);
        $this->thing($old, $site, ['issueIds' => [$a->id], 'aiNote' => 'About the heading.']);
        $this->thing($old, $site, ['issueIds' => [$b->id], 'aiNote' => 'About the text.']);
        $this->thing($old, $site, ['issueIds' => [$c->id], 'aiNote' => 'Describe them in Tagalog.']);

        $this->claude = function (array $in) {
            $ref = fn (string $note) => collect($in['drafts'])->firstWhere('ownerNote', $note)['ref'];
            $other = collect($in['drafts'])->first(fn ($x) => str_contains(json_encode($x), 'pig'))['ref'];

            return ['summary' => 'Fine.', 'findings' => [],
                'items' => [['refs' => [$ref('About the heading.'), $ref('About the text.')], 'title' => 'Rewrite the rice page', 'what' => 'All of it.', 'why' => 'It is thin.', 'area' => 'content', 'group' => 'pages', 'page' => '/rice',
                    'keyword' => '', 'impact' => 'medium', 'effort' => 'medium', 'check' => '', 'checkValue' => '']],
                'drop' => [['ref' => $ref('Describe them in Tagalog.'), 'why' => 'Nobody sees them.'], ['ref' => $other, 'why' => 'Not needed.']]];
        };
        $this->analyze($site);
        $this->assertStringContainsString('ownerNote on a draft is the owner', $this->asked[0][0]);
        $this->assertSame("About the heading.\nAbout the text.", $this->with($a)->aiNote, 'two things made one: both notes');
        $this->assertSame($this->with($a)->id, $this->with($b)->id);
        $this->assertSame('Describe them in Tagalog.', $this->with($c)->aiNote, 'it has a note, so it stays in');
        $this->assertNull($this->with($d), 'one without can be left out');
    }

    public function test_an_idea_of_claudes_own_with_a_note_stays_as_it_is(): void
    {
        $this->withClaude();
        $site = $this->site('anee', self::BASE);
        $this->issue($site, 'h1_missing');
        $idea = fn (string $title) => ['refs' => [], 'title' => $title, 'what' => 'A new page.', 'why' => 'Competitors have one.', 'area' => 'content', 'group' => 'new', 'page' => '', 'keyword' => 'corn farming',
            'impact' => 'medium', 'effort' => 'large', 'check' => 'new_page', 'checkValue' => 'corn farming'];
        $answer = fn (array $titles) => fn () => ['summary' => 'Fine.', 'findings' => [], 'items' => array_map($idea, $titles), 'drop' => []];
        $this->claude = $answer(['Write a page about corn', 'Write a page about pigs']);
        $this->analyze($site);
        $corn = fn () => SeoPlanItem::active()->where('title', 'Write a page about corn')->get();
        $this->note($corn()->sole(), self::NOTE)->assertOk();

        // written anew with another title: the one with the note stays, the other goes
        $this->claude = $answer(['Write a page about ducks']);
        $this->analyze($site);
        $this->assertContains('Write a page about corn', end($this->asked)[1]['alreadyPlanned'], 'so Claude does not write it a second time');
        $kept = $corn()->sole();
        $this->assertSame([self::NOTE, 'new', 'new_page', 'ai', (int) SeoPlanBatch::active()->sole()->id], [$kept->aiNote, $kept->taskGroup, $kept->checkRule['type'], $kept->writtenBy, (int) $kept->batchId]);
        $titles = SeoPlanItem::active()->pluck('title')->all();
        $this->assertContains('Write a page about ducks', $titles);
        $this->assertNotContains('Write a page about pigs', $titles);

        // Claude writes it again all the same: still one
        $this->claude = $answer(['Write a page about CORN']);
        $this->analyze($site);
        $this->assertSame([self::NOTE], SeoPlanItem::active()->whereRaw('lower(title) = ?', ['write a page about corn'])->pluck('aiNote')->all());

        // left in a batch marked done: in the next one, once
        $this->claude = $answer([]);
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => SeoPlanItem::active()->where('taskGroup', 'setup')->first()->id, 'act' => 'done'])->assertOk();
        $this->actingAs($this->admin())->postJson('/seo-plans-batch', ['id' => SeoPlanBatch::active()->sole()->id, 'act' => 'done'])->assertOk();
        $this->analyze($site);
        $this->analyze($site);
        $open = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->sole();
        $mine = SeoPlanItem::active()->where('batchId', $open->id)->whereRaw('lower(title) = ?', ['write a page about corn'])->get();
        $this->assertSame([self::NOTE], $mine->pluck('aiNote')->all());

        // skipped: it does not come back
        $this->actingAs($this->admin())->postJson('/seo-plans-item', ['id' => $mine[0]->id, 'act' => 'skip'])->assertOk();
        $this->analyze($site);
        $this->assertSame(0, SeoPlanItem::active()->where('status', SeoPlanItem::TODO)->where('batchId', '!=', $open->id)->whereIn('batchId', SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->select('id'))->whereRaw('lower(title) = ?', ['write a page about corn'])->count());
    }

    public function test_a_problem_that_comes_back_has_its_note_again(): void
    {
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site);
        $done = $this->batch($site, 1, ['status' => SeoPlanBatch::DONE, 'doneAt' => Carbon::now()->subMonth()]);
        $this->thing($done, $site, ['issueIds' => [$a->id], 'aiNote' => self::NOTE, 'status' => SeoPlanItem::DONE, 'doneAt' => Carbon::now()->subMonth(), 'delete_status' => 'active']);
        $done->update(['delete_status' => 'deleted']);   // its batch is gone, the problem is not
        $a->update(['plannedAt' => null]);               // what a check does when it finds it again
        $this->artisan('seo:work');
        $new = SeoPlanItem::active()->where('planId', 0)->get()->first(fn ($i) => in_array($a->id, $i->issueIds, true));
        $this->assertSame(self::NOTE, $new->aiNote);
    }

    // ------------------------------------------------------------------ the column

    public function test_the_migration_runs_twice_and_the_plan_works_without_the_column(): void
    {
        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_21_600000_seo_manager_note_for_the_ai.php');
        $m->up();
        $m->down();
        $m->down();
        $this->assertFalse(Schema::hasColumn('seo_plan_items', 'aiNote'));
        $ready = new \ReflectionProperty(PlanNotes::class, 'ready');
        $ready->setValue(null, false);

        // the code can be live a moment before its migration
        $site = $this->site('anee', self::BASE);
        $a = $this->issue($site);
        $i = $this->thing($this->batch($site), $site, ['issueIds' => [$a->id]]);
        $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee')->assertOk()->assertJsonPath('data.items.0.aiNote', null);
        $this->note($i, self::NOTE)->assertStatus(503);
        $this->actingAs($this->admin())->get('/seo-plans-export?business=anee')->assertOk()->streamedContent();
        $this->actingAs($this->admin())->get('/seo-issues-export?business=anee')->assertOk()->streamedContent();
        $this->analyze($site);
        $this->assertNotNull($this->with($a));

        $m->up();
        $this->note($this->with($a), self::NOTE)->assertOk()->assertJsonPath('data.aiNote', self::NOTE);
    }
}
