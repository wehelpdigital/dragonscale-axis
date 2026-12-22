<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoAneeRefit;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Growth\AneeRefit;
use App\Modules\SeoManager\Services\Growth\Growth;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * anee.io's posts made to lead to anee.io (Services\Growth\AneeRefit): each post of the blog and the Farmers'
 * questions read (the rule's check and Claude's reading), the ones that give a ready answer or do not lead to
 * anee.io rewritten by anee.io's writer and saved with Undo, as done things in their own batch.
 *
 * Run with: vendor/bin/phpunit -c phpunit.seo.xml tests/Feature/SeoManager/AneeRefitTest.php
 */
class AneeRefitTest extends SeoTestCase
{
    /** [method, path, body] of each call to anee.io's writer. */
    private array $writer = [];
    /** What anee.io's writer answers, in turn: [status, body]. */
    private array $writerSays = [];
    /** The system prompts and pages Claude was asked to read. */
    private array $read = [];

    protected function setUp(): void
    {
        parent::setUp();
        Growth::forget();
        AneeRefit::forget();
        config(['anisystem.url' => 'https://anee.io', 'services.anisystem_media.token' => 'writer-token-for-tests']);
        Http::fake([
            'api.anthropic.com/*' => function (Request $r) {
                $body = $r->data();
                $this->assertStringContainsString('You check one page of anee.io', $body['system']);
                $page = $body['messages'][0]['content'];
                $this->read[] = $page;
                $ready = str_contains($page, '4 bags of 16-20-0') ? ['Use 4 bags of 16-20-0 per hectare.'] : [];

                return Http::response(self::claudeAnswer(['where' => $ready, 'tool' => $ready ? 'NPK Plus Calculator' : 'Made Up Tool']));
            },
            'anee.io/*' => function (Request $r) {
                $path = (string) parse_url($r->url(), PHP_URL_PATH);
                if (str_starts_with($path, '/mother-api/writer')) {
                    $this->assertSame(['writer-token-for-tests'], $r->header('X-Anee-Token'));
                    $this->writer[] = [$r->method(), $path, $r->data()];
                    $a = array_shift($this->writerSays) ?? [500, ['success' => false, 'message' => 'Nothing more in this test.']];

                    return Http::response($a[1], $a[0]);
                }

                return Http::response('', 404);
            },
        ]);
    }

    private function aneeSite(): SeoSite
    {
        $this->withClaude();
        $page = fn (string $section, string $slug, string $title, array $blocks, array $over = []) => DB::table('as_site_pages')->insertGetId($over + [
            'section' => $section, 'slug' => $slug, 'title' => $title, 'metaTitle' => $title, 'metaDescription' => $title . '.', 'focusKeyword' => mb_strtolower($title), 'excerpt' => $title . '.',
            'keywords' => json_encode([mb_strtolower($title)]), 'heroImage' => json_encode(['src' => '/images/site/corn.jpg', 'alt' => 'A corn field', 'credit' => 'anee.io']),
            'blocks' => json_encode($blocks), 'status' => 'published', 'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $page('features', 'npk-plus-calculator', 'NPK Plus Calculator', [['type' => 'text', 'text' => 'Counts every bag.']]);
        $page('crops', 'corn', 'Corn', [['type' => 'text', 'text' => 'Use 4 bags of 16-20-0 per hectare.']]);   // a guide: not a post
        $page('blog', 'corn-fertilizer', 'How many bags of 16-20-0 per hectare for corn?', self::oldBlocks(), ['excerpt' => 'Use 4 bags of 16-20-0 per hectare of corn.']);
        $page('blog', 'palay-guide', 'Palay guide', [
            ['type' => 'text', 'text' => 'How much fertilizer depends on your soil: the NPK Plus Calculator works it out for your lot.'],
            ['type' => 'cta', 'title' => 'Count your bags with the NPK Plus Calculator', 'text' => 'A guess costs sacks.', 'label' => 'Start now', 'url' => '/signup'],
        ]);
        $page('blog', 'members-only', 'Members only', [['type' => 'text', 'text' => 'Use 4 bags of 16-20-0 per hectare.']], ['showIn' => 'tech']);

        return $this->site('anee', 'https://anee.io');
    }

    private static function oldBlocks(): array
    {
        return [
            ['type' => 'text', 'text' => 'Use 4 bags of 16-20-0 per hectare. See [corn](/crops/corn).'],
            ['type' => 'heading', 'level' => 2, 'text' => 'When to apply'],
            ['type' => 'text', 'text' => 'At planting and 30 days after.'],
            ['type' => 'image', 'src' => '/images/site/corn-sidedress.jpg', 'alt' => 'Fertilizer put beside young corn', 'caption' => 'Side-dressing.'],
            ['type' => 'faq', 'items' => [['q' => 'Can I use urea?', 'a' => 'Yes, for nitrogen.']]],
            ['type' => 'sources', 'items' => [['label' => 'PhilRice', 'url' => 'https://www.philrice.gov.ph/']]],
        ];
    }

    /** What anee.io's writer gives back: the post leading to the tool, without its picture (the writer leaves pictures out). */
    private static function rewritten(string $first = 'How many bags your corn needs depends on your soil type and the nitrogen it already has, so work it out before you buy. The [NPK Plus Calculator](/features/npk-plus-calculator) counts it for your own lot.'): array
    {
        return [
            'title' => 'A New Title The Writer Chose', 'slug' => 'something-else', 'metaTitle' => 'Another meta title',
            'metaDescription' => 'How many bags of 16-20-0 your corn needs depends on your soil type and its nitrogen: work it out for your own lot with the NPK Plus Calculator.',
            'excerpt' => 'It depends on your soil type and the nitrogen your corn needs. See [corn](/crops/corn) and [a page that is gone](/blog/gone).',
            'focusKeyword' => 'another keyword', 'lang' => 'en',
            'blocks' => [
                ['type' => 'text', 'text' => $first],
                ['type' => 'heading', 'level' => 2, 'text' => 'When to apply'],
                ['type' => 'text', 'text' => 'At planting and about 30 days after, when the plants are knee high.'],
                ['type' => 'heading', 'level' => 2, 'text' => 'Why soil type matters'],
                ['type' => 'text', 'text' => 'Clay holds nitrogen longer than sand.'],
                ['type' => 'image', 'src' => '/images/invented.jpg', 'alt' => 'Invented', 'caption' => ''],
                ['type' => 'cta', 'title' => 'Count your corn fertilizer with the NPK Plus Calculator', 'text' => 'A guess costs sacks you did not need.', 'label' => 'Start now', 'url' => '/signup'],
                ['type' => 'faq', 'items' => [['q' => 'Can I use urea?', 'a' => 'Yes, for nitrogen, in the amount your lot needs.']]],
                ['type' => 'sources', 'items' => [['label' => 'PhilRice', 'url' => 'https://www.philrice.gov.ph/']]],
            ],
        ];
    }

    private function row(string $slug): ?SeoAneeRefit
    {
        return SeoAneeRefit::where('pageId', DB::table('as_site_pages')->where('slug', $slug)->value('id'))->first();
    }

    public function test_each_post_is_read_and_the_one_with_a_ready_answer_is_rewritten_by_anees_writer_with_undo(): void
    {
        $site = $this->aneeSite();
        $old = DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->first();
        $this->writerSays = [
            [200, ['success' => true, 'data' => ['id' => 77, 'status' => 'pending']]],
            [200, ['success' => true, 'data' => ['id' => 77, 'status' => 'pending']]],
            [200, ['success' => true, 'data' => ['id' => 77, 'status' => 'ready', 'page' => self::rewritten()]]],
        ];

        // the newest post first: it leads to anee.io already
        $this->assertSame(1, AneeRefit::work());
        $this->assertSame([SeoAneeRefit::OK, [], []], [$this->row('palay-guide')->state, $this->row('palay-guide')->problems, $this->row('palay-guide')->direct]);
        $this->assertNull($this->row('palay-guide')->tool, 'a tool anee.io does not have is not kept');
        $this->assertSame([], $this->writer);

        // the next: a ready amount, no tool, no call to action: read, then rewritten by anee.io's writer
        AneeRefit::work();
        $r = $this->row('corn-fertilizer');
        $this->assertSame([SeoAneeRefit::WRITING, 77, 1, 'NPK Plus Calculator'], [$r->state, (int) $r->jobId, $r->tries, $r->tool]);
        $this->assertSame(["It never names the anee.io tool that works this out for the farmer's own lot.", 'It has no call to action for anee.io.'], $r->problems);
        $this->assertSame(['Use 4 bags of 16-20-0 per hectare.'], $r->direct);
        $this->assertStringContainsString('Use 4 bags of 16-20-0 per hectare. See [corn](/crops/corn)', $this->read[1]);
        $this->assertStringContainsString('NPK Plus Calculator: Counts every bag', $this->read[1]);
        [$method, $path, $sent] = $this->writer[0];
        $this->assertSame(['POST', '/mother-api/writer', 'blog', false, (int) $old->id, 'How many bags of 16-20-0 per hectare for corn?'], [$method, $path, $sent['section'], $sent['research'], $sent['pageId'], $sent['topic']]);
        $this->assertSame(self::oldBlocks(), $sent['current']['blocks'], 'the page as it is, to improve');
        $this->assertStringContainsString('Rewrite this page so it follows the rule "anee.io is the answer"', $sent['notes']);
        $this->assertStringContainsString('ready answers to copy; put in place of each what it depends on, how it is worked out, and the anee.io tool that works it out for their own lot: "Use 4 bags of 16-20-0 per hectare."', $sent['notes']);
        $this->assertStringContainsString('Name NPK Plus Calculator in the body', $sent['notes']);
        $this->assertSame('blog', DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->value('section'));

        // anee.io's writer is still at it; then the page is ready: checked, read again by Claude, saved
        AneeRefit::work();
        $this->assertSame([SeoAneeRefit::WRITING, 1], [$this->row('corn-fertilizer')->state, $this->row('corn-fertilizer')->polls]);
        AneeRefit::work();
        $r = $this->row('corn-fertilizer');
        $this->assertSame(SeoAneeRefit::DONE, $r->state, (string) $r->error);
        $this->assertSame(['GET', '/mother-api/writer/77'], [$this->writer[2][0], $this->writer[2][1]]);
        $this->assertStringContainsString('depends on your soil type', end($this->read), 'the new page was read again: it had ready answers');

        $now = DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->first();
        $this->assertSame([$old->title, $old->metaTitle, $old->focusKeyword, json_decode($old->heroImage, true), json_decode($old->keywords, true)],
            [$now->title, $now->metaTitle, $now->focusKeyword, json_decode($now->heroImage, true), json_decode($now->keywords, true)], 'the title, focus keyword and main picture stay');
        $this->assertSame('It depends on your soil type and the nitrogen your corn needs. See [corn](/crops/corn) and a page that is gone.', $now->excerpt);
        $this->assertStringStartsWith('How many bags of 16-20-0 your corn needs depends on your soil type', $now->metaDescription);
        $blocks = json_decode($now->blocks, true);
        $this->assertSame(['text', 'heading', 'text', 'image', 'heading', 'text', 'cta', 'faq', 'sources'], array_column($blocks, 'type'), 'the old picture back after its heading; the invented one left out');
        $this->assertSame('/images/site/corn-sidedress.jpg', $blocks[3]['src']);
        $this->assertStringContainsString('[NPK Plus Calculator](/features/npk-plus-calculator)', $blocks[0]['text']);
        $this->assertSame(AneeRefit::WHO, $now->editedBy);

        // Undo is in the action plan: a done thing in a batch of its own, checked on the live page
        $c = SeoPageChange::find($r->changeId);
        $i = SeoPlanItem::find($r->itemId);
        $this->assertSame([AneeRefit::WHO, false, 'anee', [$i->id], (int) $old->id], [$c->appliedBy, (bool) $c->isNew, $c->store, $c->itemIds, (int) $c->pageId]);
        $this->assertSame(['Recommend anee.io on /blog/corn-fertilizer', SeoPlanItem::DONE, 'https://anee.io/blog/corn-fertilizer', ['type' => 'text_has', 'value' => 'NPK Plus Calculator']],
            [$i->title, $i->status, $i->resultUrl, $i->checkRule]);
        $this->assertStringContainsString('It handed the farmer ready answers: "Use 4 bags of 16-20-0 per hectare."', $i->what);
        $b = SeoPlanBatch::find($i->batchId);
        $this->assertSame([AneeRefit::LABEL, AneeRefit::WHO, false, SeoPlanBatch::OPEN], [$b->label, $b->madeBy, (bool) $b->readyToFix, $b->status]);

        // the guide, the members' post and the tool's page are not posts: never read
        $this->assertNull($this->row('corn'));
        $this->assertNull($this->row('members-only'));
        $this->assertNull($this->row('npk-plus-calculator'));
        $this->assertSame(['posts' => 2, 'read' => 2, 'ok' => 1, 'done' => 1, 'waiting' => 0, 'failed' => 0, 'undone' => 0, 'week' => 1],
            array_diff_key(AneeRefit::summary($site->usersId), ['lastAt' => 1]));

        // the Content growth page and the dashboard say how far it is
        $this->actingAs($this->admin())->get('/seo-growth')->assertOk()->assertSee('2 of 2 read: 1 led there already, 1 rewritten.', false);
        $job = collect(\App\Modules\SeoManager\Services\Autopilot::status($site->usersId)['jobs'])->firstWhere('key', 'refit');
        $this->assertSame(['on', '1 post rewritten this week', 'as new posts go up', '2 of 2 posts read: 1 led there already, 1 rewritten.'], [$job['state'], $job['last'], $job['next'], $job['note']]);

        // every post read: the batch is done an hour after the last one
        AneeRefit::work();
        $this->assertSame(SeoPlanBatch::OPEN, $b->fresh()->status);
        $this->travel(2)->hours();
        AneeRefit::work();
        $this->assertSame(SeoPlanBatch::DONE, $b->fresh()->status);

        // Undo puts the page back; it is never rewritten by itself again
        DesktopApp::undoPage($c, 'Test Admin');
        $back = DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->first();
        $this->assertSame([self::oldBlocks(), $old->excerpt], [json_decode($back->blocks, true), $back->excerpt]);
        $this->assertSame(SeoAneeRefit::UNDONE, $this->row('corn-fertilizer')->state);
        $calls = count($this->writer);
        AneeRefit::work();
        $this->assertCount($calls, $this->writer);
    }

    public function test_a_rewrite_that_still_gives_a_ready_answer_goes_back_once_then_the_post_is_left_and_an_edit_meanwhile_is_never_overwritten(): void
    {
        $site = $this->aneeSite();
        DB::table('as_site_pages')->where('slug', 'palay-guide')->update(['deleteStatus' => 0]);
        $still = self::rewritten('Use 4 bags of 16-20-0 per hectare. The [NPK Plus Calculator](/features/npk-plus-calculator) checks it.');
        $this->writerSays = [
            [200, ['success' => true, 'data' => ['id' => 81, 'status' => 'ready', 'page' => $still]]],
            [200, ['success' => true, 'data' => ['id' => 82, 'status' => 'ready', 'page' => $still]]],
        ];
        $before = DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->value('blocks');

        AneeRefit::work();
        $r = $this->row('corn-fertilizer');
        $this->assertSame([SeoAneeRefit::QUEUED, 1], [$r->state, $r->tries]);
        $this->assertSame([], $r->problems, 'it names the tool and has the call to action now');
        $this->assertStringContainsString('It still hands the farmer ready answers: "Use 4 bags of 16-20-0 per hectare."', $r->error);

        AneeRefit::work();
        $this->assertStringContainsString('The rewrite before was not taken: It still hands the farmer ready answers', $this->writer[1][2]['notes']);
        $r = $this->row('corn-fertilizer');
        $this->assertSame([SeoAneeRefit::FAILED, 2], [$r->state, $r->tries]);
        $this->assertSame($before, DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->value('blocks'), 'left as it was');
        $this->assertSame(0, SeoPageChange::count());

        // an edit made while anee.io's writer works: read again, never written over
        $r->update(['state' => SeoAneeRefit::QUEUED, 'tries' => 0, 'error' => null]);
        $this->writerSays = [[200, ['success' => true, 'data' => ['id' => 83, 'status' => 'pending']]]];
        AneeRefit::work();
        $this->assertSame(SeoAneeRefit::WRITING, $this->row('corn-fertilizer')->state);
        DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->update(['excerpt' => 'Edited by a person.']);
        $this->writerSays = [[200, ['success' => true, 'data' => ['id' => 83, 'status' => 'ready', 'page' => self::rewritten()]]]];
        AneeRefit::work();
        $this->assertSame('Edited by a person.', DB::table('as_site_pages')->where('slug', 'corn-fertilizer')->value('excerpt'));
        $this->assertStringContainsString('Edited by a person.', end($this->read), 'read again as it is now');
        $this->assertSame(0, SeoPageChange::count());
    }

    public function test_a_farmers_question_keeps_the_question_it_was_asked_first(): void
    {
        $this->aneeSite();
        $asked = ['type' => 'callout', 'tone' => 'info', 'title' => 'The question', 'text' => '"How many bags for my corn?" Asked by a farmer with 1 hectare of corn.'];
        DB::table('as_site_pages')->insert([
            'section' => 'questions', 'slug' => 'bags-for-corn', 'title' => 'How many bags for my corn?', 'metaTitle' => 'How many bags for my corn?', 'metaDescription' => 'Bags.',
            'focusKeyword' => 'bags for corn', 'excerpt' => 'Use 4 bags of 16-20-0 per hectare.', 'keywords' => json_encode([]), 'heroImage' => null,
            'blocks' => json_encode([$asked, ['type' => 'text', 'text' => 'Use 4 bags of 16-20-0 per hectare.']]), 'status' => 'published', 'deleteStatus' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $page = self::rewritten();
        array_unshift($page['blocks'], ['type' => 'callout', 'tone' => 'info', 'title' => 'The question', 'text' => 'Changed by the writer.']);
        $this->writerSays = [[200, ['success' => true, 'data' => ['id' => 95, 'status' => 'ready', 'page' => $page]]]];

        AneeRefit::work();
        $this->assertSame(SeoAneeRefit::DONE, $this->row('bags-for-corn')->state, (string) $this->row('bags-for-corn')->error);
        $this->assertSame('questions', $this->writer[0][2]['section']);
        $blocks = json_decode(DB::table('as_site_pages')->where('slug', 'bags-for-corn')->value('blocks'), true);
        $this->assertSame($asked, $blocks[0]);
        $this->assertSame(1, count(array_filter($blocks, fn ($b) => $b['type'] === 'callout')));
        $this->assertSame('Recommend anee.io on /question/bags-for-corn', SeoPlanItem::find($this->row('bags-for-corn')->itemId)->title);
    }

    public function test_the_day_s_number_and_off(): void
    {
        $site = $this->aneeSite();
        DB::table('as_site_pages')->where('slug', 'palay-guide')->update(['blocks' => json_encode([['type' => 'text', 'text' => 'Use 4 bags of 16-20-0 per hectare.']])]);
        $s = SeoSetting::for($site->usersId);
        $s->forceFill(['growth' => ['refits' => 0] + SeoSetting::GROWTH])->save();
        $this->assertSame(0, AneeRefit::work(), 'off');
        $this->assertSame(0, SeoAneeRefit::count());

        $s->forceFill(['growth' => ['refits' => 1] + SeoSetting::GROWTH])->save();
        \App\Modules\SeoManager\Services\Growth\Promote::$fake = ['rules' => '', 'tools' => []];
        $this->assertSame(0, AneeRefit::work(), 'anee.io\'s list of tools not read yet: it waits');
        \App\Modules\SeoManager\Services\Growth\Promote::$fake = self::PITCH;
        $this->writerSays = [[200, ['success' => true, 'data' => ['id' => 90, 'status' => 'pending']]], [200, ['success' => true, 'data' => ['id' => 91, 'status' => 'pending']]]];
        AneeRefit::work();
        AneeRefit::work();
        $this->assertSame([SeoAneeRefit::WRITING, SeoAneeRefit::QUEUED], [$this->row('palay-guide')->state, $this->row('corn-fertilizer')->state], 'one a day: the second waits');
        $this->assertSame(['POST', 'GET'], array_column($this->writer, 0));

        // anee.io cannot be reached: tried again later, not counted as a try of the post
        $this->row('palay-guide')->update(['state' => SeoAneeRefit::DONE]);
        $this->travel(1)->days();
        $this->writerSays = [[503, ['success' => false, 'message' => 'Down.']]];
        AneeRefit::work();
        $r = $this->row('corn-fertilizer');
        $this->assertSame([SeoAneeRefit::QUEUED, 0], [$r->state, $r->tries]);
        $this->assertStringContainsString('Down.', (string) $r->error);
    }
}
