<?php

namespace Tests\Feature\SeoManager;

use App\Modules\SeoManager\Models\SeoAppRun;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\Content\ContentStore;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * The page texts the desktop app writes (anee.io keeps them in as_site_pages): which things go there, the
 * pages as files, what is checked before a page is saved, the change log, Undo, and the things that were
 * "not possible" before.
 */
class DesktopContentTest extends SeoTestCase
{
    private SeoSite $anee;
    private SeoPlanBatch $b;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        DesktopApp::forget();
        config(['anisystem.url' => 'https://anee.io']);
        Http::fake(fn ($r) => Http::response('', in_array(parse_url($r->url(), PHP_URL_PATH), ['/images/site/palay.jpg', '/crop-varieties/rice'], true) ? 200 : 404));
        $this->anee = $this->site('anee', 'https://anee.io');
        $this->b = SeoPlanBatch::create(['usersId' => $this->anee->usersId, 'businessKey' => 'anee', 'planId' => 1, 'number' => 1, 'status' => SeoPlanBatch::OPEN, 'readyToFix' => true, 'delete_status' => 'active']);
        $code = $this->actingAs($this->admin())->postJson('/seo-app-key')->json('data.code');
        $this->token = json_decode(base64_decode(strtr(substr($code, 8), '-_', '+/')), true)['k'];
    }

    // ------------------------------------------------------------------ helpers

    private static function blocks(): array
    {
        return [
            ['type' => 'text', 'text' => 'Palay is rice still in its husk. See [the pest guide](/pests/rice-bug).'],
            ['type' => 'heading', 'level' => 2, 'text' => 'How palay grows', 'id' => 'growth'],
            ['type' => 'steps', 'items' => [['title' => 'Sow', 'text' => 'Sow the seeds.', 'parts' => [['title' => 'Soak', 'text' => 'Soak them.', 'time' => '24 hours']]]]],
            ['type' => 'odd', 'kept' => 'an old block the editor does not know'],
            ['type' => 'faq', 'items' => [['q' => 'What is palay?', 'a' => 'Rice in its husk.']]],
        ];
    }

    private function page(string $section, string $slug, array $over = []): int
    {
        return (int) DB::table('as_site_pages')->insertGetId(array_merge([
            'section' => $section, 'slug' => $slug, 'lang' => 'en', 'category' => 'Palay', 'title' => 'Palay: What It Is', 'metaTitle' => 'Palay Meaning', 'metaDescription' => 'What palay means.', 'focusKeyword' => $slug,
            'keywords' => json_encode(['palay meaning']), 'excerpt' => 'Palay is rice.', 'heroImage' => json_encode(['src' => '/images/site/palay.jpg', 'alt' => 'Palay', 'credit' => '']), 'blocks' => json_encode(self::blocks()),
            'status' => 'published', 'deleteStatus' => 1, 'created_at' => now()->subDays(9), 'updated_at' => now()->subDays(9),
        ], $over));
    }

    private function thing(array $over = []): SeoPlanItem
    {
        return SeoPlanItem::create($over + ['usersId' => $this->anee->usersId, 'planId' => 1, 'batchId' => $this->b->id, 'siteId' => $this->anee->id, 'itemOrder' => SeoPlanItem::count() + 1, 'title' => 'Do a thing', 'area' => 'content',
            'what' => 'Change it.', 'issueIds' => [], 'checkRule' => ['type' => 'none', 'value' => null], 'taskGroup' => 'pages', 'impact' => 'medium', 'effort' => 'small', 'writtenBy' => 'ai', 'status' => SeoPlanItem::TODO, 'delete_status' => 'active']);
    }

    private function api(string $what, array $data = [], string $version = '1.1.0')
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token, 'X-App-Version' => $version, 'X-App-Machine' => 'OFFICE-PC'])->postJson('/api/seo-app/v1/' . $what, $data);
    }

    /** The page as the app has it, changed. */
    private function change(int $id, callable $do): array
    {
        $f = collect($this->api('pages', ['siteId' => $this->anee->id])->assertOk()->json('data.pages'))->firstWhere('id', $id);
        $p = $do(json_decode($f['json'], true));

        return ['file' => $f['file'], 'id' => $id, 'v' => $f['v'], 'json' => json_encode($p)];
    }

    // ------------------------------------------------------------------ tests

    public function test_things_about_a_pages_text_go_to_the_writer_and_the_rest_to_the_code(): void
    {
        $this->page('crops', 'palay');
        $this->page('blog', 'ani');
        $this->page('blog', 'secret', ['status' => 'draft']);
        $text = $this->thing(['title' => 'Answer palay in English in the first line of /crops/palay', 'url' => 'https://anee.io/crops/palay', 'what' => 'Link it to /blog/ani too, not /blog/secret.', 'aiNote' => 'In Taglish.']);
        $new = $this->thing(['title' => 'Create a table page of rice varieties', 'taskGroup' => 'new', 'checkRule' => ['type' => 'new_page', 'value' => null]]);
        $tech = $this->thing(['title' => 'Give pictures a size', 'url' => 'https://anee.io/crops/palay', 'taskGroup' => 'technical']);
        $land = $this->thing(['title' => 'Shorten the title of the landing page', 'url' => 'https://anee.io/best-farm-management-philippines', 'taskGroup' => 'titles']);

        $site = $this->api('start')->assertOk()->json('data.sites.0');
        $this->assertSame([$text->id, $new->id], array_column($site['content'], 'itemId'));
        $this->assertSame([$tech->id, $land->id], array_column($site['code'], 'itemId'));
        $this->assertSame(['crops/palay.json', 'blog/ani.json'], $site['content'][0]['files'], 'the live pages it names');
        $this->assertSame('In Taglish.', $site['content'][0]['ownerNote']);
        $this->assertSame(['key' => 'anee', 'folder' => 'database/site-pages'], $site['store']);

        // an app from before that cannot write pages: everything as code, as it was
        SeoAppRun::query()->update(['status' => SeoAppRun::DONE]);
        $site = $this->api('start', [], '1.0.1')->json('data.sites.0');
        $this->assertSame([[], 4], [$site['content'], count($site['code'])]);

        // a website whose texts are in its code
        $this->assertNull(ContentStore::for($this->site('johntugare', 'https://johntugare.com')));
        $this->assertNull(ContentStore::for($this->site('anee', 'https://shop.example')));
    }

    public function test_the_app_gets_every_live_page_and_then_only_what_changed(): void
    {
        $a = $this->page('crops', 'palay');
        $b = $this->page('blog', 'ani');
        $this->page('blog', 'draft', ['status' => 'draft']);
        $this->page('blog', 'gone', ['deleteStatus' => 0]);
        $this->page('blog', 'members', ['showIn' => 'tech']);
        $d = $this->api('pages', ['siteId' => $this->anee->id])->assertOk()->json('data');
        $this->assertSame([$a, $b], array_column($d['pages'], 'id'));
        $this->assertSame(['crops/palay.json', 'https://anee.io/crops/palay', null], [$d['pages'][0]['file'], $d['pages'][0]['url'], $d['next']]);
        $p = json_decode($d['pages'][0]['json'], true);
        $this->assertSame(['section', 'slug', 'lang', 'category', 'title', 'metaTitle', 'metaDescription', 'focusKeyword', 'keywords', 'excerpt', 'heroImage', 'blocks'], array_keys($p));
        $this->assertEquals(self::blocks(), $p['blocks']);
        $this->assertStringContainsString("\n", $d['pages'][0]['json'], 'one line per field, to edit');

        Carbon::setTestNow(Carbon::now()->addHour());
        DB::table('as_site_pages')->where('id', $a)->update(['title' => 'New', 'updated_at' => now()]);
        DB::table('as_site_pages')->where('id', $b)->update(['status' => 'draft', 'updated_at' => now()]);
        $d = $this->api('pages', ['siteId' => $this->anee->id, 'since' => $d['at']])->json('data');
        $this->assertSame([[$a], [$b]], [array_column($d['pages'], 'id'), $d['gone']]);

        $this->api('pages', ['siteId' => $this->site('johntugare', 'https://johntugare.com')->id])->assertStatus(404);
    }

    public function test_a_changed_page_is_live_kept_with_its_old_text_and_can_be_undone(): void
    {
        $id = $this->page('crops', 'palay');
        $this->page('pests', 'rice-bug');
        $t = $this->thing(['url' => 'https://anee.io/crops/palay']);
        $run = $this->api('start')->json('data.runId');
        $send = $this->change($id, function ($p) {
            $p['excerpt'] = 'Palay in English is unhusked rice, also called paddy.';
            $p['blocks'][] = ['type' => 'callout', 'tone' => 'tip', 'title' => 'Say it right', 'text' => 'Bigas is milled rice. More in [the guide](/pests/rice-bug).'];

            return $p;
        }) + ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id], 'sources' => ['https://example.com/paddy', 'not an address', 'https://example.com/paddy']];

        $this->api('page', $send + ['check' => true])->assertOk()->assertJsonPath('data.ok', true);
        $this->assertSame('Palay is rice.', DB::table('as_site_pages')->where('id', $id)->value('excerpt'), 'only checked');
        $r = $this->api('page', $send)->assertOk();
        $row = DB::table('as_site_pages')->where('id', $id)->first();
        $this->assertSame(['Palay in English is unhusked rice, also called paddy.', 'published', 'DS AXIS desktop app (OFFICE-PC)'], [$row->excerpt, $row->status, $row->editedBy]);
        $this->assertNotNull($row->editedAt, 'anee.io\'s next shipment leaves it alone');
        $blocks = json_decode($row->blocks, true);
        $this->assertEquals(self::blocks(), array_slice($blocks, 0, 5), 'what was not touched is kept to the letter: ids, parts, an unknown block');
        $this->assertCount(6, $blocks);

        $this->api('result', ['runId' => $run, 'itemId' => $t->id, 'state' => 'fixed', 'note' => 'The answer is first now.'])->assertStatus(422);
        $this->api('result', ['runId' => $run, 'itemId' => $t->id, 'state' => 'fixed', 'note' => 'The answer is first now.', 'changes' => [999]])->assertStatus(422);
        $this->api('result', ['runId' => $run, 'itemId' => $t->id, 'state' => 'fixed', 'note' => 'The answer is first now.', 'changes' => [$r->json('data.changeId')]])->assertOk();
        $this->assertSame([SeoPlanItem::DONE, 'fixed', null], [$t->refresh()->status, $t->agentState, $t->agentCommit]);
        $this->assertSame([1, 1], [SeoAppRun::find($run)->stats['pages'], SeoAppRun::find($run)->stats['fixed']]);
        $this->assertNotNull($this->anee->refresh()->sitemapDueAt);

        // in the action plan: the page, what changed, where it was looked up
        $res = $this->actingAs($this->admin())->getJson('/seo-plans-data?business=anee');
        $item = collect($res->assertOk()->json('data.items'))->firstWhere('id', $t->id);
        $this->assertSame([['https://anee.io/crops/palay', false, false, ['https://example.com/paddy']]], array_map(fn ($p) => [$p['url'], $p['isNew'], $p['undone'], $p['sources']], $item['pages']));
        $c = $item['pages'][0]['id'];
        $d = $this->actingAs($this->admin())->getJson('/seo-plans-page?id=' . $c)->assertOk()->json('data');
        $this->assertSame(['First paragraph', 'Added'], array_column($d['changes'], 'what'));
        $this->actingAs($this->admin('other@example.test'))->postJson('/seo-plans-page', ['id' => $c])->assertStatus(404);

        // Undo: the old text, and the app does not do it again by itself
        $this->actingAs($this->admin())->postJson('/seo-plans-page', ['id' => $c])->assertOk();
        $this->assertSame('Palay is rice.', DB::table('as_site_pages')->where('id', $id)->value('excerpt'));
        $this->assertCount(5, json_decode(DB::table('as_site_pages')->where('id', $id)->value('blocks'), true));
        $this->assertSame([SeoPlanItem::TODO, 'not_possible'], [$t->refresh()->status, $t->agentState]);
        $this->assertStringContainsString('You undid the change', $t->agentNote);
        $this->actingAs($this->admin())->postJson('/seo-plans-page', ['id' => $c])->assertStatus(422);
    }

    public function test_a_page_that_changed_meanwhile_is_not_overwritten(): void
    {
        $id = $this->page('crops', 'palay');
        $t = $this->thing();
        $run = $this->api('start')->json('data.runId');
        $send = $this->change($id, fn ($p) => ['title' => 'Palay: Meaning'] + $p) + ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id]];
        DB::table('as_site_pages')->where('id', $id)->update(['excerpt' => 'Somebody wrote this.']);
        $this->api('page', $send)->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->assertSame('Somebody wrote this.', DB::table('as_site_pages')->where('id', $id)->value('excerpt'));

        // and Undo does not lose what came after it either
        $r = $this->api('page', $this->change($id, fn ($p) => ['title' => 'Palay: Meaning'] + $p) + ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id]])->assertOk();
        DB::table('as_site_pages')->where('id', $id)->update(['excerpt' => 'And this later.']);
        $this->actingAs($this->admin())->postJson('/seo-plans-page', ['id' => $r->json('data.changeId')])->assertStatus(422);
        $this->assertSame('And this later.', DB::table('as_site_pages')->where('id', $id)->value('excerpt'));
    }

    public function test_what_is_wrong_with_a_page_is_told_and_nothing_is_saved(): void
    {
        $id = $this->page('crops', 'palay');
        $this->page('blog', 'ani');
        $t = $this->thing();
        $run = $this->api('start')->json('data.runId');
        $try = function (callable $do) use ($id, $run, $t) {
            $r = $this->api('page', $this->change($id, $do) + ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id]])->assertStatus(422);

            return implode(' ', $r->json('error.problems') ?? [$r->json('error.message')]);
        };
        $add = fn (array $b) => function ($p) use ($b) {
            $p['blocks'][] = $b;

            return $p;
        };
        $this->assertStringContainsString('nothing is different', $try(fn ($p) => $p));
        $this->assertStringContainsString('metaTitle has 121 characters', $try(fn ($p) => ['metaTitle' => str_repeat('a', 121)] + $p));
        $this->assertStringContainsString('excerpt is empty', $try(fn ($p) => ['excerpt' => ' '] + $p));
        $this->assertStringContainsString('may not change', $try(fn ($p) => ['slug' => 'rice'] + $p));
        $this->assertStringContainsString('unknown type "html"', $try($add(['type' => 'html', 'html' => '<b>x</b>'])));
        $this->assertStringContainsString('fields this kind of block does not take', $try($add(['type' => 'text', 'text' => 'Fine.', 'body' => 'This would be lost.'])));
        $this->assertStringContainsString('No HTML', $try($add(['type' => 'text', 'text' => 'Look <script>alert(1)</script>'])));
        $this->assertStringContainsString('No HTML', $try($add(['type' => 'text', 'text' => '[x](javascript:alert(1))'])));
        $this->assertStringContainsString('lead nowhere: /blog/not-there', $try($add(['type' => 'text', 'text' => 'See [it](/blog/not-there) and [ani](/blog/ani).'])));
        $this->assertStringContainsString('lead nowhere: /pests/none', $try($add(['type' => 'links', 'title' => 'More', 'items' => [['label' => 'x', 'url' => '/pests/none']]])));
        $this->assertStringContainsString('is not on the website', $try($add(['type' => 'image', 'src' => 'https://elsewhere.example/a.jpg', 'alt' => 'A field', 'caption' => ''])));
        $this->assertStringContainsString('is not on the website', $try($add(['type' => 'image', 'src' => '/images/site/none.jpg', 'alt' => 'A field', 'caption' => ''])));
        $this->assertStringContainsString('belongs to /blog/ani already', $try(fn ($p) => ['focusKeyword' => 'ANI'] + $p));
        $this->api('page', ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id], 'file' => 'crops/palay.json', 'id' => $id, 'json' => '{"section": '])->assertStatus(422)->assertJsonPath('error.code', 'invalid');
        $this->api('page', ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [], 'file' => 'crops/palay.json', 'id' => $id, 'json' => '{}'])->assertStatus(422);
        $this->assertSame([0, 'Palay is rice.'], [SeoPageChange::count(), DB::table('as_site_pages')->where('id', $id)->value('excerpt')]);

        // a picture the site has, and the hub of a crop that has no row, are fine
        $this->api('page', $this->change($id, function ($p) {
            $p['blocks'][] = ['type' => 'image', 'src' => '/images/site/palay.jpg', 'alt' => 'Ripe palay', 'caption' => ''];
            $p['blocks'][] = ['type' => 'text', 'text' => 'See [every variety](/crop-varieties/rice).'];

            return $p;
        }) + ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id]])->assertOk();
    }

    /** Seen live on 2026-12-22: every new picture was refused, because the server's ANISYSTEM_URL was not anee.io's address. */
    public function test_a_new_picture_is_looked_up_on_anee_io_whatever_the_setting_says(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($r) => parse_url($r->url(), PHP_URL_HOST) === 'anee.io'
            ? Http::response('', preg_match('#^/images/site/new-\d\.webp$|^/crop-varieties/rice$#', (string) parse_url($r->url(), PHP_URL_PATH)) ? 200 : 404)
            : throw new \Illuminate\Http\Client\ConnectionException('no such place'));
        $id = $this->page('crops', 'palay');
        $this->page('pests', 'rice-bug');
        $to = ['runId' => $this->api('start')->json('data.runId'), 'siteId' => $this->anee->id, 'items' => [$this->thing()->id]];
        foreach (['', 'http://anisystem.test', 'anee.io', 'https://anee.io/'] as $n => $set) {
            config(['anisystem.url' => $set]);
            $with = fn (string $src, string $link) => $this->api('page', $to + $this->change($id, function ($p) use ($src, $link, $n) {
                $p['blocks'][] = ['type' => 'image', 'src' => $src, 'alt' => "A field, $n", 'caption' => ''];
                $p['blocks'][] = ['type' => 'text', 'text' => "Look $n at [the varieties]($link)."];

                return $p;
            }));
            $this->assertStringContainsString('is not on the website', implode(' ', $with('/images/site/none.webp', '/crop-varieties/rice')->assertStatus(422)->json('error.problems')), $set);
            $with("/images/site/new-$n.webp", '/crop-varieties/rice')->assertOk();
        }
    }

    /** Seen live on 2026-12-22: "The page the desktop app wrote anee.io/blog/rice-pest" opened inside DS AXIS, a 404 (ANISYSTEM_URL was "anee.io"). */
    public function test_the_address_of_a_written_page_opens_on_anee_io_and_old_ones_are_mended(): void
    {
        $keep = [getenv('ANISYSTEM_URL'), $_SERVER['ANISYSTEM_URL'] ?? null, $_ENV['ANISYSTEM_URL'] ?? null];
        $setting = function (string $set) {
            putenv('ANISYSTEM_URL=' . $set);
            $_SERVER['ANISYSTEM_URL'] = $_ENV['ANISYSTEM_URL'] = $set;

            return (require base_path('config/anisystem.php'))['url'];
        };
        try {
            foreach (['anee.io' => 'https://anee.io', 'anee.io/' => 'https://anee.io', ' https://anee.io/ ' => 'https://anee.io', '//anee.io' => 'https://anee.io',
                'http://anisystem.test' => 'http://anisystem.test', 'HTTPS://anee.io' => 'HTTPS://anee.io', '' => ''] as $set => $want) {
                $this->assertSame($want, $setting((string) $set), "ANISYSTEM_URL=$set");
            }
        } finally {
            $keep[0] === false ? putenv('ANISYSTEM_URL') : putenv('ANISYSTEM_URL=' . $keep[0]);
            foreach (['_SERVER' => $keep[1], '_ENV' => $keep[2]] as $g => $v) {
                if ($v === null) {
                    unset($GLOBALS[$g]['ANISYSTEM_URL']);
                } else {
                    $GLOBALS[$g]['ANISYSTEM_URL'] = $v;
                }
            }
        }

        $t = $this->thing(['taskGroup' => 'new', 'checkRule' => ['type' => 'new_page', 'value' => null]]);
        $run = $this->api('start')->json('data.runId');
        $page = ['section' => 'blog', 'slug' => 'rice-pest', 'lang' => 'en', 'category' => 'Palay', 'title' => 'Rice Pests', 'metaTitle' => 'Rice Pests', 'metaDescription' => 'The pests of rice.',
            'focusKeyword' => 'rice pest', 'keywords' => ['rice pest'], 'excerpt' => 'The pests of rice and what to do.', 'heroImage' => null, 'blocks' => [['type' => 'text', 'text' => 'Rice bugs suck the grains.']]];
        foreach (['https://anee.io', ''] as $n => $set) {
            config(['anisystem.url' => $set]);
            $r = $this->api('page', ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id], 'file' => 'blog/rice-pest-' . $n . '.json', 'json' => json_encode(['slug' => 'rice-pest-' . $n, 'focusKeyword' => 'rice pest ' . $n] + $page)]);
            $this->assertSame(200, $r->status(), json_encode($r->json()));
            $this->assertSame('https://anee.io/blog/rice-pest-' . $n, $r->json('data.url'), "setting '$set'");
            $this->assertSame('https://anee.io/blog/rice-pest-' . $n, SeoPageChange::find($r->json('data.changeId'))->url);
        }
        $this->api('result', ['runId' => $run, 'itemId' => $t->id, 'state' => 'fixed', 'note' => 'Written.', 'changes' => [$r->json('data.changeId')]])->assertOk();

        // what was kept before: mended, and the thing is looked at again now
        $c = SeoPageChange::find($r->json('data.changeId'));
        $c->update(['url' => 'anee.io/blog/rice-pest-1']);
        $path = SeoPageChange::where('id', '!=', $c->id)->first();
        $path->update(['url' => '/blog/rice-pest-0']);
        $t->refresh()->update(['resultUrl' => 'anee.io/blog/rice-pest-1', 'nextCheckAt' => now()->addDays(3)]);
        $m = require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_23_300000_seo_manager_absolute_page_addresses.php');
        $m->up();
        $this->assertSame('https://anee.io/blog/rice-pest-1', $c->refresh()->url);
        $this->assertSame('/blog/rice-pest-0', $path->refresh()->url, 'a path is left as it is');
        $this->assertSame('https://anee.io/blog/rice-pest-1', $t->refresh()->resultUrl);
        $this->assertTrue($t->nextCheckAt->lte(now()), 'looked at again now');
        $m->up();
        $this->assertSame('https://anee.io/blog/rice-pest-1', $c->refresh()->url, 'twice changes nothing');
        $m->down();
    }

    public function test_half_a_page_may_not_go(): void
    {
        $many = array_map(fn ($n) => ['type' => 'text', 'text' => 'Paragraph ' . $n], range(1, 12));
        $id = $this->page('blog', 'long', ['blocks' => json_encode($many)]);
        $t = $this->thing();
        $run = $this->api('start')->json('data.runId');
        $send = $this->change($id, fn ($p) => ['blocks' => array_slice($many, 0, 4)] + $p);
        $this->assertStringContainsString('Half of the page is gone', $this->api('page', $send + ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id]])->assertStatus(422)->json('error.message'));
    }

    public function test_a_new_page_goes_live_and_undo_takes_it_down(): void
    {
        $this->page('crops', 'palay');
        $this->page('blog', 'taken', ['status' => 'draft']);
        $t = $this->thing(['taskGroup' => 'new', 'checkRule' => ['type' => 'new_page', 'value' => null]]);
        $run = $this->api('start')->json('data.runId');
        $page = ['section' => 'rice-varieties', 'slug' => 'maturity-days', 'lang' => 'en', 'category' => 'Palay', 'title' => 'Rice Varieties by Maturity Days', 'metaTitle' => 'Rice Varieties by Maturity Days', 'metaDescription' => 'Every variety and its days.',
            'focusKeyword' => 'rice maturity days', 'keywords' => ['maturity days'], 'excerpt' => 'Rice varieties ripen in 100 to 130 days.', 'heroImage' => null, 'blocks' => [['type' => 'table', 'caption' => 'Days', 'rows' => [['Variety', 'Days'], ['NSIC Rc 222', '114']]]]];
        $send = fn (array $p) => $this->api('page', ['runId' => $run, 'siteId' => $this->anee->id, 'items' => [$t->id], 'file' => $p['section'] . '/' . $p['slug'] . '.json', 'json' => json_encode($p)]);
        $this->assertStringContainsString('is taken', $send(['section' => 'blog', 'slug' => 'taken'] + $page)->assertStatus(422)->json('error.message'));
        $this->assertStringContainsString('one of the folders', $send(['section' => 'secrets'] + $page)->assertStatus(422)->json('error.message'));
        $r = $send($page)->assertOk()->assertJsonPath('data.isNew', true)->assertJsonPath('data.url', 'https://anee.io/rice-varieties/maturity-days');
        $this->assertSame('published', DB::table('as_site_pages')->where('slug', 'maturity-days')->value('status'));
        $this->api('result', ['runId' => $run, 'itemId' => $t->id, 'state' => 'fixed', 'note' => 'It is there.', 'changes' => [$r->json('data.changeId')]])->assertOk();
        $this->assertSame('https://anee.io/rice-varieties/maturity-days', $t->refresh()->resultUrl, 'so the plan looks at it');

        $this->actingAs($this->admin())->postJson('/seo-plans-page', ['id' => $r->json('data.changeId')])->assertOk()->assertJsonPath('message', 'The new page is taken down: it is a draft in anee.io > Website pages now.');
        $this->assertSame('draft', DB::table('as_site_pages')->where('slug', 'maturity-days')->value('status'));
    }

    public function test_a_run_with_nothing_to_do_says_what_to_press(): void
    {
        $why = fn () => $this->api('start')->assertOk()->json('data.why');
        $this->assertStringContainsString('is done', $why());
        $this->b->update(['readyToFix' => false]);
        $this->assertStringContainsString('has a switch "Ready to be fixed"', $why());
        $this->b->update(['readyToFix' => true]);
        $this->thing(['agentState' => 'not_possible']);
        $this->assertStringContainsString('needs you, or could not be done', $why());
        $this->b->update(['status' => SeoPlanBatch::DONE]);
        $this->assertStringContainsString('press "Analyze everything"', $why());
    }

    public function test_the_migration_lets_the_app_try_the_page_texts_again(): void
    {
        $old = $this->thing(['agentState' => 'not_possible', 'agentNote' => 'The title is stored in the website\'s database, and that needs a migration.', 'agentTries' => 1]);
        $other = $this->thing(['agentState' => 'not_possible', 'agentNote' => 'It needs photos of the farm.']);
        $jt = $this->site('johntugare', 'https://johntugare.com');
        $theirs = $this->thing(['siteId' => $jt->id, 'agentState' => 'not_possible', 'agentNote' => 'It is in the database.']);
        (require base_path('app/Modules/SeoManager/Database/Migrations/2026_12_22_300000_seo_manager_page_changes.php'))->up();
        $this->assertSame([null, 'not_possible', 'not_possible'], [$old->refresh()->agentState, $other->refresh()->agentState, $theirs->refresh()->agentState]);
        $this->assertNull(SeoSetting::for($this->anee->usersId)->psiKey());
    }
}
