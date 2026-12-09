<?php

namespace Tests\Feature\Studio;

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
