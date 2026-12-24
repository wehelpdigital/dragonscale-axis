<?php

namespace Tests\Feature\Studio;

use App\Models\StudioMedia;
use App\Models\StudioProject;
use App\Models\StudioSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** The Post designer: designs (kind = design), their saves, AI words, and Instagram's photo shapes. */
class StudioDesignTest extends StudioTestCase
{
    private function doc(array $over = []): string
    {
        return json_encode(array_merge(['version' => 1, 'width' => 1080, 'height' => 1080, 'template' => 'statement', 'bg' => ['fill' => 'primary'],
            'layers' => [['id' => 'l1', 'type' => 'text', 'role' => 'headline', 'text' => 'Hello *world*', 'x' => 0.1, 'y' => 0.2, 'w' => 0.8, 'size' => 90]]], $over));
    }

    public function test_the_designer_opens_on_its_start_step_and_after_creating_a_design(): void
    {
        $this->actingAs($this->admin())->get(route('studio-design.index'))->assertOk()->assertSee('STUDIO_DESIGN', false)->assertSee('studio-design-ui.js', false);

        $res = $this->actingAs($this->admin())->postJson(route('studio-design.create'), ['sizeKey' => 'ig_portrait', 'brandId' => $this->brand('dragonscalegames')->id, 'doc' => $this->doc()])->assertOk();
        $project = StudioProject::findOrFail($res->json('data.id'));
        $this->assertSame(['design', 'ig_portrait', 1080, 1350], [$project->kind, $project->presetKey, $project->width, $project->height]);
        $this->assertSame($this->brand('dragonscalegames')->themeId, $project->themeId);
        $this->assertSame(route('studio-design.index', ['id' => $project->id]), $res->json('data.url'));

        $this->actingAs($this->admin())->get($res->json('data.url'))->assertOk()->assertSee('Hello *world*');
        // a design opened in the video editor goes to the designer, and the other way round
        $this->actingAs($this->admin())->get(route('studio-editor.index', ['id' => $project->id]))->assertRedirect(route('studio-design.index', ['id' => $project->id]));
        $video = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'V', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $this->actingAs($this->admin())->get(route('studio-design.index', ['id' => $video->id]))->assertRedirect(route('studio-editor.index', ['id' => $video->id]));
        // the hub lists it as a design and links to the designer
        $this->actingAs($this->admin())->get(route('studio.index'))->assertOk()->assertSee('Design · Instagram portrait')->assertSee(route('studio-design.index', ['id' => $project->id]));
    }

    public function test_a_design_saves_its_layers_size_and_company(): void
    {
        $id = $this->actingAs($this->admin())->postJson(route('studio-design.create'), ['sizeKey' => 'ig_square'])->json('data.id');
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        imagejpeg($img);
        $jpeg = (string) ob_get_clean();

        $this->actingAs($this->admin())->postJson(route('studio-design.save'), [
            'id' => $id, 'name' => 'Promo', 'sizeKey' => 'story', 'brandId' => $this->brand('johntugare')->id, 'themeId' => $this->brand('johntugare')->themeId,
            'doc' => $this->doc(['width' => 1080, 'height' => 1920]), 'thumb' => 'data:image/jpeg;base64,' . base64_encode($jpeg),
        ])->assertOk();
        $p = StudioProject::find($id);
        $this->assertSame(['Promo', 'story', 1920, $this->brand('johntugare')->id], [$p->name, $p->presetKey, $p->height, $p->brandId]);
        $this->assertSame('Hello *world*', $p->timelineArray()['layers'][0]['text']);
        $this->assertTrue(Storage::disk('public')->exists($p->thumbPath));

        $this->actingAs($this->admin())->postJson(route('studio-design.save'), ['id' => $id, 'name' => 'x', 'sizeKey' => 'story', 'doc' => '{"no":"layers"}'])->assertStatus(422);
        $this->actingAs($this->admin())->postJson(route('studio-design.save'), ['id' => $id, 'name' => 'x', 'sizeKey' => 'billboard', 'doc' => $this->doc()])->assertStatus(422);
        $this->actingAs($this->admin('other@example.test'))->postJson(route('studio-design.save'), ['id' => $id, 'name' => 'x', 'sizeKey' => 'story', 'doc' => $this->doc()])->assertStatus(404);
    }

    public function test_a_design_can_start_from_a_blank_page(): void
    {
        // 2026-12-24 (the user: "when designing a post have an option to start from blank"): the start step's
        // "Start from blank" makes the "Empty page" template, a white page with nothing on it, which saves as it is
        $empty = json_encode(['tpl' => 'empty', 'n' => 0, 'bg' => ['fill' => 'white'], 'layers' => []]);
        $res = $this->actingAs($this->admin())->postJson(route('studio-design.create'), ['sizeKey' => 'ig_square', 'brandId' => $this->brand()->id, 'doc' => $empty])->assertOk();
        $id = $res->json('data.id');
        $this->assertSame([], StudioProject::findOrFail($id)->timelineArray()['layers'] ?? null);
        $this->actingAs($this->admin())->postJson(route('studio-design.save'), ['id' => $id, 'name' => 'Blank', 'sizeKey' => 'ig_square', 'doc' => $empty])->assertOk();
        $this->actingAs($this->admin())->get($res->json('data.url'))->assertOk();

        $js = file_get_contents(public_path('studio-app/js/studio-design.js'));
        $this->assertMatchesRegularExpression("/D\\.TEMPLATES = Object\\.assign\\(\\{\\s*empty: \\{\\s*label: 'Empty page'/", $js, 'the empty page comes first in the gallery');
        $this->assertStringContainsString("return { bg: { fill: 'white' }, layers: [] };", $js);
        $this->assertStringContainsString("label: 'Blank brand page'", $js);
        $ui = file_get_contents(public_path('studio-app/js/studio-design-ui.js'));
        $this->assertStringContainsString('id="sdBlank"', $ui);
        $this->assertStringContainsString("create(e, 'empty')", $ui);
    }

    public function test_every_colour_row_offers_any_colour_a_hex_field_and_the_colours_used(): void
    {
        // 2026-12-24 (the user: "in the background the only selection of colors is the company's colors, no have options
        // for color picker as well as hex selecto"): swatchRow() draws every colour row of the inspector
        $ui = file_get_contents(public_path('studio-app/js/studio-design-ui.js'));
        $row = substr($ui, strpos($ui, 'function swatchRow('), 3000);
        $this->assertStringContainsString('<input type="color"', $row);
        $this->assertStringContainsString('class="form-control form-control-sm sd-hex"', $row);
        $this->assertStringContainsString('Any colour', $row);
        $this->assertStringContainsString('window.EyeDropper', $row, 'the dropper only where the browser has one');
        $this->assertStringContainsString('sd-used', $row, 'the colours you used');
        $this->assertStringContainsString("const COLORS_KEY = 'studio-design-colors-v1';", $ui);
        // hex written three ways, a shape keeps its see-through amount with a hex colour, one undo step per pick
        $this->assertStringContainsString("/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i", $ui);
        $this->assertStringContainsString("set(L, path, path === 'fill' ? withAlpha(v, alphaOf(L.fill)) : v);", $ui);
        $this->assertStringContainsString("pick.addEventListener('change', () => choose(pick.value.toLowerCase()));", $ui);
        $this->assertSame(9, substr_count($ui, "swatchRow('"), 'background, gradient, text, highlight, outline, box, shape, gradient and border colours');
        $css = file_get_contents(public_path('studio-app/css/studio.css'));
        foreach (['#se .sd-pick ', '#se .sd-hex ', '#se .sd-drop ', '#se .sd-colors .sd-used '] as $rule) {
            $this->assertStringContainsString($rule, $css);
        }
    }

    public function test_a_design_of_several_pages_is_saved_and_exported_as_one_post(): void
    {
        // 2026-12-24 (the user: "in the editor have an option to create more pages since the studio only allows 1 media
        // to be posted whereas posts can be multiple right?"): doc.pages keeps every page, page 1 on top
        $admin = $this->admin();
        $page = fn (string $fill, string $text) => ['bg' => ['fill' => $fill], 'template' => null,
            'layers' => [['id' => 'l' . md5($text), 'type' => 'text', 'role' => 'headline', 'text' => $text, 'x' => 0.1, 'y' => 0.2, 'w' => 0.8, 'size' => 90]]];
        $pages = [$page('#112233', 'Page one'), $page('#445566', 'Page two'), $page('white', 'Page three')];
        $doc = json_encode(array_merge($pages[0], ['version' => 1, 'width' => 1080, 'height' => 1080, 'pages' => $pages, 'page' => 0]));
        $id = $this->actingAs($admin)->postJson(route('studio-design.create'), ['sizeKey' => 'ig_square', 'doc' => $doc])->assertOk()->json('data.id');
        $this->actingAs($admin)->postJson(route('studio-design.save'), ['id' => $id, 'name' => 'Rice tips', 'sizeKey' => 'ig_square', 'doc' => $doc])->assertOk();
        $saved = StudioProject::findOrFail($id)->timelineArray();
        $this->assertCount(3, $saved['pages']);
        $this->assertSame('Page one', $saved['layers'][0]['text'], 'page 1 on top, for whatever reads a design');
        $this->assertSame('Page three', $saved['pages'][2]['layers'][0]['text']);
        $this->actingAs($admin)->get(route('studio-design.index', ['id' => $id]))->assertOk()->assertSee('Page two')->assertSee('Page three');

        // an upload keeps which page of which export it is (and nothing else that was sent)
        $start = fn (array $meta, string $kind = 'image') => $this->actingAs($admin)->postJson(route('studio-upload.start'), ['kind' => $kind, 'name' => 'p.' . ($kind === 'image' ? 'jpg' : 'mp4'),
            'mime' => $kind === 'image' ? 'image/jpeg' : 'video/mp4', 'size' => 1000, 'source' => 'export', 'projectId' => $id, 'meta' => $meta])->assertOk()->json('data.media.id');
        $meta = fn ($mediaId) => (array) StudioMedia::findOrFail($mediaId)->meta;
        $ok = $meta($start(['presetKey' => 'ig_square', 'pages' => 3, 'page' => 2, 'exportKey' => 'xk2abc9def']));
        $this->assertSame([3, 2, 'xk2abc9def', 'ig_square'], [$ok['pages'], $ok['page'], $ok['exportKey'], $ok['presetKey']]);
        foreach ([['pages' => 30, 'page' => 2, 'exportKey' => 'xk2abc9def'], ['pages' => 3, 'page' => 4, 'exportKey' => 'xk2abc9def'], ['pages' => 3, 'page' => 1, 'exportKey' => '<b>x</b>'], ['pages' => 1, 'page' => 1, 'exportKey' => 'xk2abc9def']] as $bad) {
            $this->assertArrayNotHasKey('exportKey', $meta($start($bad)), json_encode($bad));
        }
        $this->assertArrayNotHasKey('exportKey', $meta($start(['pages' => 3, 'page' => 1, 'exportKey' => 'xk2abc9def'], 'video')), 'pages are photos');

        // saved from the last page to the first: page 1 is the last export, and every page goes to the Scheduler in order
        $files = [];
        foreach ([3, 2, 1] as $n) {
            $files[$n] = $this->media('image', 600, ['projectId' => $id, 'meta' => ['presetKey' => 'ig_square', 'pages' => 3, 'page' => $n, 'exportKey' => 'xpages001']]);
        }
        $project = StudioProject::findOrFail($id);
        $project->forceFill(['lastExportId' => $files[1]->id])->save();
        $this->assertSame([$files[1]->id, $files[2]->id, $files[3]->id], $project->fresh()->lastExportIds());
        $this->actingAs($admin)->get(route('studio.index'))->assertOk()->assertSee('Schedule last export (3 pages)')
            ->assertSee(route('studio-scheduler.index', ['media' => implode(',', [$files[1]->id, $files[2]->id, $files[3]->id]), 'brand' => $project->brandId]));
        $uses = \App\Services\Studio\StudioMediaUses::forUser($admin->id);
        foreach ($files as $f) {
            $this->assertSame('The latest export of the design "Rice tips"', $uses[$f->id][0]['label'] ?? null, 'page ' . $f->meta['page']);
        }
        // a later export of one page is the last export on its own
        $one = $this->media('image', 600, ['projectId' => $id, 'meta' => ['presetKey' => 'ig_square']]);
        $project->forceFill(['lastExportId' => $one->id])->save();
        $this->assertSame([$one->id], $project->fresh()->lastExportIds());
        $this->actingAs($admin)->get(route('studio.index'))->assertOk()->assertDontSee('(3 pages)');

        // the page strip, the pages' order and the export of every page (studio-design-ui.js)
        $ui = file_get_contents(public_path('studio-app/js/studio-design-ui.js'));
        $this->assertStringContainsString('const MAX_PAGES = ' . StudioProject::MAX_PAGES . ';', $ui);
        $this->assertSame(StudioProject::MAX_PAGES, \App\Http\Controllers\Studio\StudioSchedulerController::MAX_FILES, 'a page for each photo a post takes');
        foreach (["'<div class=\"sd-pages\" id=\"sdPages\"></div>'", 'data-addpage="same"', 'data-addpage="empty"', 'data-addpage="copy"', 'data-pmove="-1"', 'data-pdel',
            "return Object.assign({}, doc, clone(pages[0]), { pages, page: 0 });", "const json = JSON.stringify(savedDoc(st.doc));",
            'for (let k = files.length - 1, done = 0; k >= 0; k--, done++)', "'?media=' + ids.join(',')", "e.key === 'PageUp' || e.key === 'PageDown'"] as $needle) {
            $this->assertStringContainsString($needle, $ui);
        }
        $css = file_get_contents(public_path('studio-app/css/studio.css'));
        $this->assertStringContainsString('#se .se-center.sd-has-pages { grid-template-rows: minmax(0, 1fr) auto 44px; }', $css);
    }

    public function test_ai_writes_the_words_of_an_image_post(): void
    {
        StudioSetting::put('ai.claude.key', 'ak', true);
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => '```json
{"label":"NEW","headline":"Plan your *whole* season","sub":"Free for 30 days","body":"Every task from planting to harvest.","cta":"Try it free","hashtags":"#anee #farming","points":["Test the soil","Plant on time","Keep records"],"number":"","quote":"","name":"","role":"","date":"DEC 12","details":"Online"}
```']]])]);

        $words = $this->actingAs($this->admin())->postJson(route('studio-ai.text'), ['kind' => 'post', 'topic' => 'season planner launch', 'brandId' => $this->brand()->id, 'template' => 'Announcement'])
            ->assertOk()->json('data.words');
        $this->assertSame('Plan your *whole* season', $words['headline']);
        $this->assertSame(['Test the soil', 'Plant on time', 'Keep records'], $words['points']);
        $this->assertSame('DEC 12', $words['date']);
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data()), 'Announcement') && str_contains(json_encode($r->data()), 'anee.io'));
    }

    public function test_the_designer_loads_its_blocks_and_template_packs_in_order(): void
    {
        // the engine first, then the blocks (charts, tables, lists, calendars, celebration art),
        // the template packs and the PH celebrations, then the screens that use them all
        $this->actingAs($this->admin())->get(route('studio-design.index'))->assertOk()->assertSeeInOrder([
            'studio-design.js?v=', 'studio-design-blocks.js?v=', 'studio-design-pack1.js?v=', 'studio-design-pack2.js?v=',
            'studio-design-pack3.js?v=', 'studio-design-pack4.js?v=', 'studio-design-ph.js?v=', 'studio-design-ui.js?v=',
        ], false);
    }

    public function test_a_celebration_tells_the_ai_what_the_day_is(): void
    {
        StudioSetting::put('ai.claude.key', 'ak', true);
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => '{"label":"DECEMBER 25","headline":"Maligayang *Pasko*!","sub":"Salamat sa bawat ani.","points":[]}']]])]);
        $about = "Undas (All Saints' and All Souls' Day), quiet remembrance, no selling. A long description from a PH celebration template";

        $words = $this->actingAs($this->admin())->postJson(route('studio-ai.text'), ['kind' => 'post', 'topic' => 'our greeting', 'brandId' => $this->brand()->id, 'template' => $about])
            ->assertOk()->json('data.words');
        $this->assertSame('Maligayang *Pasko*!', $words['headline']);
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data()), 'quiet remembrance, no selling'));
        // still bounded
        $this->actingAs($this->admin())->postJson(route('studio-ai.text'), ['kind' => 'post', 'topic' => 'x', 'template' => str_repeat('a', 201)])->assertStatus(422);
    }

    public function test_instagram_refuses_a_story_shaped_photo_for_the_feed(): void
    {
        $story = $this->media('image', 400, ['width' => 1080, 'height' => 1920, 'name' => 'story.jpg']);
        $square = $this->media('image', 400, ['width' => 1080, 'height' => 1080, 'name' => 'square.jpg']);
        $ig = $this->account('instagram');

        $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $story->id, 'caption' => 'Hi', 'when' => 'now', 'targets' => [['accountId' => $ig->id]]])
            ->assertStatus(422)->assertSee('between 4:5');
        $this->actingAs($this->admin())->postJson(route('studio-scheduler.save'), ['brandId' => $this->brand()->id, 'mediaId' => $square->id, 'caption' => 'Hi', 'when' => 'later',
            'scheduledAt' => now('Asia/Manila')->addDay()->format('Y-m-d H:i'), 'targets' => [['accountId' => $ig->id]]])->assertOk();
    }

    public function test_the_designers_back_button_returns_only_to_a_page_of_this_site(): void
    {
        // 2026-12-14, the user: "clicking back should go back to /studio-posts-item so that i can easily go back and forth"
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(route('studio-design.create'), ['sizeKey' => 'ig_portrait', 'doc' => $this->doc()])->json('data.id');
        $open = fn ($back) => $this->actingAs($admin)->get(route('studio-design.index', ['id' => $id] + ($back === null ? [] : ['back' => $back])))->assertOk()->viewData('config');

        $config = $open('/studio-posts-item?id=5#file-9');
        $this->assertSame('/studio-posts-item?id=5#file-9', $config['back']);
        $this->assertSame('Back to the post', $config['backLabel']);
        $this->assertSame('Back to the Scheduler', $open('/studio-scheduler?brand=2')['backLabel']);
        $this->assertSame('Back', $open('/studio-somewhere')['backLabel']);
        $this->assertNull($open(null)['back']);

        // never another site, a script or a mangled address (no open redirect)
        foreach (['https://evil.test/x', 'http:/evil.test', '//evil.test/studio-posts-item', '/\\evil.test', '\\\\evil.test', 'javascript:alert(1)', 'studio-posts-item?id=5',
            "/studio-posts-item\r\nLocation: https://evil.test", '/studio posts', '/%2F%2Fevil.test', '/%5Cevil.test', '/x%0d%0aSet-Cookie:a=b', '', str_repeat('/a', 400)] as $bad) {
            $this->assertNull($open($bad)['back'], 'refused: ' . json_encode($bad));
        }
        $this->assertNull($this->actingAs($admin)->get(route('studio-design.index', ['id' => $id, 'back' => ['/x']]))->assertOk()->viewData('config')['back']);
        // the start step honours it too; inside the AI post maker there is no back (the maker has its own)
        $this->assertSame('/studio-posts?brand=1', $this->actingAs($admin)->get(route('studio-design.index', ['back' => '/studio-posts?brand=1']))->assertOk()->viewData('config')['back']);
        $this->assertNull($this->actingAs($admin)->get(route('studio-design.index', ['embed' => 1, 'back' => '/studio-posts']))->assertOk()->viewData('config')['back']);
        // it reaches the page as data, escaped
        $this->actingAs($admin)->get(route('studio-design.index', ['id' => $id, 'back' => '/studio-posts-item?id=5&x=</script>']))->assertOk()->assertDontSee('x=</script>', false);
    }

    public function test_the_scheduler_can_open_a_design_in_a_platforms_size(): void
    {
        // the Scheduler's "Finish for each platform": /studio-design?id=N&size=story&back=/studio-scheduler
        $admin = $this->admin();
        $id = $this->actingAs($admin)->postJson(route('studio-design.create'), ['sizeKey' => 'ig_portrait', 'doc' => $this->doc()])->json('data.id');
        $open = fn (array $q) => $this->actingAs($admin)->get(route('studio-design.index', $q))->assertOk()->viewData('config');

        $config = $open(['id' => $id, 'size' => 'story', 'back' => '/studio-scheduler']);
        $this->assertSame('story', $config['openSize']);
        $this->assertSame('Back to the Scheduler', $config['backLabel']);
        $this->assertSame('ig_portrait', $open(['id' => $id, 'size' => 'ig_portrait'])['openSize'], 'its own size: nothing to switch, still a known key');
        // only a known size key, only for a design that is open
        foreach (['nope', 'STORY', '../story', 'ig_portrait.width', 'story/x', '', '0'] as $bad) {
            $this->assertNull($open(['id' => $id, 'size' => $bad])['openSize'], 'refused: ' . json_encode($bad));
        }
        $this->assertNull($open(['id' => $id, 'size' => ['story']])['openSize']);
        $this->assertNull($open(['id' => $id])['openSize']);
        $this->assertNull($open(['size' => 'story'])['openSize'], 'the start step picks its own size');
        $this->assertNull($open(['embed' => 1, 'size' => 'story'])['openSize'], 'the AI post maker makes it in one size');
        // the page switches through the Size list's own path, with a word on what to do next
        $ui = file_get_contents(public_path('studio-app/js/studio-design-ui.js'));
        $this->assertStringContainsString('setSize(C.openSize)', $ui);
        $this->assertStringContainsString('it picks up the new picture', $ui);
    }

    public function test_the_post_page_opens_the_designer_with_a_way_back_to_it(): void
    {
        // studio-post-item.js: "Edit design" / "Open design" go to the designer in the same tab, with ?back= the post (and its file)
        $js = file_get_contents(public_path('studio-app/js/studio-post-item.js'));
        $this->assertStringContainsString("'back=' + encodeURIComponent(", $js);
        $this->assertStringContainsString("'#file-' + f.id", $js);
    }

    public function test_patriotic_templates_use_ribbons_never_the_flags_sun_and_stars(): void
    {
        // RA 8491 and the NHCP keep the flag and its elements (the sun, the three stars) out of
        // advertising: the civic days draw blue, red and yellow ribbons and doves instead
        $ph = file_get_contents(public_path('studio-app/js/studio-design-ph.js'));
        $blocks = file_get_contents(public_path('studio-app/js/studio-design-blocks.js'));

        $this->assertStringNotContainsString("motif: 'sun'", $ph);
        $this->assertSame(7, substr_count($ph, "tone: 'proud', motif: 'ribbons'"), 'EDSA, Kagitingan, Labor, Independence, Heroes, Bonifacio and Rizal use the ribbons');
        $this->assertStringContainsString('D.motifs.ribbons = function', $blocks);
        $motifs = strtok(strstr($blocks, 'D.MOTIFS = ['), "\n");
        $this->assertStringContainsString("['ribbons', 'Ribbons and doves']", $motifs);
        $this->assertStringNotContainsString("['sun',", $motifs, 'the sun is not offered for new designs');
    }
}
