<?php

namespace Tests\Feature\Studio;

use App\Models\StudioBrand;
use App\Models\StudioProject;
use App\Services\Studio\StudioTrivia;

/**
 * The video editor's 2026-12-14 additions: ready-made trivia cards per
 * company (database/data/studio-trivia), and turning, mirroring and line
 * height kept with the timeline.
 */
class StudioEditorTriviaTest extends StudioTestCase
{
    private function as(): self
    {
        return $this->actingAs($this->admin());
    }

    public function test_every_company_has_at_least_25_ready_made_trivia_cards_each_with_a_source(): void
    {
        $sets = StudioTrivia::sets();
        $keys = [];
        foreach (['aneeio', 'johntugare', 'dragonscalegames', 'fridaytechtambayan'] as $brandKey) {
            $this->assertArrayHasKey($brandKey, $sets, $brandKey . ' has no trivia file');
            $set = $sets[$brandKey];
            $this->assertGreaterThanOrEqual(25, count($set['items']), $brandKey . ' needs at least 25 cards');
            $topics = array_column($set['topics'], 'key');
            foreach ($set['items'] as $item) {
                $this->assertNotEmpty($item['key'] ?? null);
                $this->assertArrayNotHasKey($item['key'], $keys, 'Two cards share the key ' . $item['key']);
                $keys[$item['key']] = true;
                $this->assertContains($item['topic'], $topics);
                $this->assertNotEmpty($item['source'] ?? null, $item['key'] . ' says where the fact comes from');
                // short enough for a card that pops in
                $this->assertLessThanOrEqual(130, mb_strlen($item['body']), $item['key'] . ' is too long for a card');
                $this->assertLessThanOrEqual(90, mb_strlen($item['answer'] ?? ''), $item['key'] . "'s answer is too long");
                // *highlights* come in pairs (a lone star would eat a letter)
                $this->assertSame(0, substr_count($item['body'], '*') % 2, $item['key'] . ' has an odd number of stars');
                $this->assertSame(0, substr_count($item['answer'] ?? '', '*') % 2, $item['key'] . "'s answer has an odd number of stars");
            }
            // each topic has cards
            foreach ($topics as $topic) {
                $this->assertNotEmpty(array_filter($set['items'], fn ($i) => $i['topic'] === $topic), $brandKey . ' topic ' . $topic . ' is empty');
            }
        }
    }

    public function test_a_card_needs_a_known_topic_and_words(): void
    {
        foreach (StudioTrivia::sets() as $set) {
            foreach ($set['items'] as $item) {
                $this->assertNotSame('', trim($item['body']));
            }
        }
        // the theme keys the files name exist (a topic may use another of the company's themes)
        $themes = \App\Models\StudioTheme::pluck('themeKey')->all();
        foreach (StudioTrivia::sets() as $set) {
            $this->assertContains($set['themeKey'], $themes);
            foreach ($set['topics'] as $topic) {
                if (isset($topic['themeKey'])) {
                    $this->assertContains($topic['themeKey'], $themes);
                }
            }
        }
    }

    public function test_the_editor_gets_each_companys_trivia_under_its_key_and_name(): void
    {
        $brand = StudioBrand::where('brandKey', 'dragonscalegames')->firstOrFail();
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'brandId' => $brand->id, 'name' => 'Salpakan night', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);

        $page = $this->as()->get(route('studio-editor.index', ['id' => $project->id]))->assertOk();
        $config = $page->viewData('config');
        $this->assertSame(['aneeio', 'johntugare', 'dragonscalegames', 'fridaytechtambayan'], array_values(array_intersect(
            ['aneeio', 'johntugare', 'dragonscalegames', 'fridaytechtambayan'],
            array_column($config['trivia'], 'key')
        )));
        $dsg = collect($config['trivia'])->firstWhere('key', 'dragonscalegames');
        $this->assertSame('Dragon Scale Games', $dsg['name']);
        $this->assertSame('salpakan', collect($dsg['topics'])->firstWhere('key', 'salpakan')['themeKey']);
        // the companies carry their key, so the panel opens on the project's own company
        $this->assertSame('dragonscalegames', collect($config['brands'])->firstWhere('id', $brand->id)['key']);
        $page->assertSee('studio-app/js/studio-editor-ui.js', false);
    }

    public function test_turning_mirroring_and_line_height_are_saved_with_the_timeline(): void
    {
        $media = $this->media('video');
        $photo = $this->media('image');
        $project = StudioProject::create(['usersId' => $this->admin()->id, 'name' => 'Turned', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'delete_status' => 'active']);
        $timeline = ['version' => 5, 'width' => 1080, 'height' => 1920, 'fps' => 30, 'tracks' => [
            ['id' => 't_text', 'type' => 'overlay', 'name' => 'Text', 'items' => [
                ['id' => 'x1', 'type' => 'text', 'start' => 0, 'in' => 0, 'out' => 5, 'speed' => 1, 'box' => ['x' => 0.5, 'y' => 0.3, 'w' => 0.86, 'rot' => -12.5],
                    'text' => ['variant' => 'trivia', 'body' => 'Rice is a *grass*.', 'answer' => 'True', 'lineHeight' => 1.6]],
            ]],
            ['id' => 't_over', 'type' => 'overlay', 'name' => 'Overlay', 'items' => [
                ['id' => 'o1', 'type' => 'image', 'mediaId' => $photo->id, 'start' => 0, 'in' => 0, 'out' => 5, 'speed' => 1, 'box' => ['x' => 0.3, 'y' => 0.6, 'w' => 0.4, 'rot' => 90], 'flipX' => true],
                ['id' => 'fr', 'type' => 'frame', 'start' => 0, 'in' => 0, 'out' => 5, 'speed' => 1, 'frame' => ['key' => 'film-strip'], 'flipY' => true],
            ]],
            ['id' => 't_main', 'type' => 'main', 'name' => 'Main video', 'items' => [
                ['id' => 'c1', 'type' => 'video', 'mediaId' => $media->id, 'start' => 0, 'in' => 0, 'out' => 5, 'speed' => 1, 'fit' => 'cover', 'rot' => -90],
            ]],
        ]];
        $this->as()->postJson(route('studio-editor.save'), [
            'id' => $project->id, 'name' => 'Turned', 'width' => 1080, 'height' => 1920, 'fps' => 30, 'durationMs' => 5000, 'timeline' => json_encode($timeline),
        ])->assertOk();

        $saved = collect($project->fresh()->timelineArray()['tracks'])->keyBy('id');
        $this->assertEquals(-90, $saved['t_main']['items'][0]['rot']);
        $this->assertEquals([-12.5, 1.6], [$saved['t_text']['items'][0]['box']['rot'], $saved['t_text']['items'][0]['text']['lineHeight']]);
        $this->assertEquals([90, true], [$saved['t_over']['items'][0]['box']['rot'], $saved['t_over']['items'][0]['flipX']]);
        $this->assertTrue($saved['t_over']['items'][1]['flipY']);
    }
}
