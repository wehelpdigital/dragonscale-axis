<?php

namespace Tests\Feature\Studio;

use App\Models\StudioProject;
use App\Models\User;

/**
 * The Scheduler can only post a file, so a design or video made in the Studio
 * but never exported is offered too: "Export & schedule" opens it, exports it
 * and comes back to the Scheduler with the new file picked.
 */
class StudioSchedulerPickTest extends StudioTestCase
{
    private function project(array $over = []): StudioProject
    {
        return StudioProject::create(array_merge([
            'usersId' => $this->admin()->id, 'name' => 'Rice tips', 'kind' => 'design', 'presetKey' => 'ig_square',
            'width' => 1080, 'height' => 1080, 'fps' => 30, 'brandId' => $this->brand()->id, 'delete_status' => 'active',
        ], $over));
    }

    private function pageData(): array
    {
        $html = $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/window\.STUDIO_SCHED = (\{.*?\});\s*<\/script>/s', $html, $m), 'the page hands its data to the script');

        return json_decode($m[1], true);
    }

    public function test_a_design_never_exported_is_offered_with_export_and_schedule(): void
    {
        $design = $this->project();
        $video = $this->project(['name' => 'Planting reel', 'kind' => 'video', 'presetKey' => 'tiktok', 'width' => 1080, 'height' => 1920]);
        $exported = $this->project(['name' => 'Done already']);
        $exported->forceFill(['lastExportId' => $this->media('image', 600, ['projectId' => $exported->id])->id])->save();
        $gone = $this->project(['name' => 'Export deleted']);
        $gone->forceFill(['lastExportId' => $this->media('image', 600, ['delete_status' => 'deleted'])->id])->save();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => bcrypt('x')]);
        $this->project(['usersId' => $other->id, 'name' => 'Not mine']);

        $data = $this->pageData();
        $names = array_column($data['unexported'], 'name');
        sort($names);
        $this->assertSame(['Export deleted', 'Planting reel', 'Rice tips'], $names);

        $byName = array_column($data['unexported'], null, 'name');
        $this->assertSame(route('studio-design.index', ['id' => $design->id]) . '&export=jpg&schedule=1', $byName['Rice tips']['url']);
        $this->assertSame(route('studio-editor.index', ['id' => $video->id]) . '&export=video&schedule=1', $byName['Planting reel']['url']);
        $this->assertTrue($byName['Rice tips']['design']);
        $this->assertFalse($byName['Planting reel']['design']);
        $this->assertCount(1, $data['media'], 'the exported one is picked as a file, as before');

        // the composer shows each company with its logo
        $anee = collect($data['brands'])->firstWhere('name', 'anee.io');
        $this->assertSame([asset('studio-app/brands/anee-mark.png'), 'A'], [$anee['icon'], $anee['initials']]);
        // 2026-12-14: the composer is in steps, its script in its own file (studio-scheduler.js)
        $this->actingAs($this->admin())->get(route('studio-scheduler.index'))->assertOk()
            ->assertSee('id="schAccounts"', false)->assertSee('id="schSteps"', false)->assertSee('studio-scheduler.js?v=', false)->assertSee('studio-scheduler.css?v=', false);
        $js = file_get_contents(public_path('studio-app/js/studio-scheduler.js'));
        foreach (['function frame(thumb, kind, inner)', 'function renderSummary()', 'function renderAccounts()', 'function renderShares()', 'function renderFinish()', 'function fetchPicks(mode)', 'function aiMode(when)'] as $fn) {
            $this->assertStringContainsString($fn, $js);
        }
    }

    public function test_the_designer_and_editor_export_by_themselves_when_sent_from_the_scheduler(): void
    {
        $design = file_get_contents(public_path('studio-app/js/studio-design-ui.js'));
        $this->assertStringContainsString("const kind = q.get('export');", $design);
        $this->assertStringContainsString('exportImage(kind, thenSchedule)', $design);
        $editor = file_get_contents(public_path('studio-app/js/studio-editor-ui.js'));
        $this->assertStringContainsString("if (q.get('export') !== 'video') return;", $editor);
        $this->assertStringContainsString('setTimeout(openExport, 600)', $editor);

        // the Studio's first page offers it too, for a project with no export
        $this->project(['name' => 'Fresh design']);
        $this->actingAs($this->admin())->get(route('studio.index'))->assertOk()->assertSee('&export=jpg&schedule=1', false)->assertSee('Export &amp; schedule', false);
    }
}
