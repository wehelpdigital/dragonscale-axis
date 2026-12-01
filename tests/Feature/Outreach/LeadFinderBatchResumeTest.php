<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use App\Modules\OutreachEngine\Services\GridScrapeService;
use Illuminate\Support\Facades\DB;

/** Lead Finder: Batch Search tells a working sweep from a stopped one, and can continue it. */
class LeadFinderBatchResumeTest extends OutreachTestCase
{
    /** A queued sweep for the admin, with its cell ids in order. */
    private function sweep(?int $userId = null): array
    {
        $userId = $userId ?? $this->admin()->id;
        $settings = $this->settings(['usersId' => $userId]);
        $batchId = (new GridScrapeService($settings))->queueRegion($userId, 'resort', 'La Union', 30.0);
        $cells = OutreachSearchGrid::query()->forBatch($batchId)->orderBy('id')->pluck('id')->all();

        return [$batchId, $cells, OutreachBatch::where('batchId', $batchId)->firstOrFail()];
    }

    private function rowFor(string $batchId): array
    {
        $rows = $this->actingAs($this->admin())->getJson(route('outreach.batches.data'))
            ->assertOk()
            ->json('data.data');

        return collect($rows)->firstWhere('batchId', $batchId);
    }

    public function test_the_list_says_searching_while_cells_move_and_stalled_once_they_stop(): void
    {
        [$batchId, $cells] = $this->sweep();
        $this->assertGreaterThan(3, count($cells));

        // Two minutes ago the scheduler searched a cell: the sweep is working.
        DB::table('outreach_search_grids')->where('id', $cells[0])->update([
            'status' => 'completed',
            'resultsCount' => 12,
            'processedAt' => '2026-12-01 09:58:00',
        ]);

        $row = $this->rowFor($batchId);
        $this->assertSame('searching', $row['activity']['state']);
        $this->assertSame('2026-12-01 09:58:00', $row['activity']['lastActivityAt']);
        $this->assertSame(2, $row['activity']['minutesSinceActivity']);
        $this->assertStringContainsString('last cell 2 min ago', $row['activity']['text']);
        $this->assertStringContainsString((count($cells) - 1) . ' cells left', $row['activity']['text']);
        $this->assertFalse($row['activity']['canContinue']);
        $this->assertSame(count($cells) - 1, $row['pendingCells'], 'the count is read live, not from the cache');

        // Forty minutes later nothing else has moved: stalled, and Continue is offered.
        $this->travelTo(now('Asia/Manila')->addMinutes(40));

        $row = $this->rowFor($batchId);
        $this->assertSame('stalled', $row['activity']['state']);
        $this->assertStringContainsString('Nothing searched for 42 min', $row['activity']['text']);
        $this->assertTrue($row['activity']['canContinue']);

        // A waiting cell's reason is what the stall says.
        DB::table('outreach_search_grids')->where('id', $cells[1])->update([
            'lastError' => 'REQUEST_DENIED: Google refused this key.',
            'updated_at' => now('Asia/Manila'),
        ]);
        $this->assertStringContainsString('REQUEST_DENIED: Google refused this key.', $this->rowFor($batchId)['activity']['text']);

        // A spending cap is a pause, not a stall.
        DB::table('outreach_search_grids')->where('id', $cells[1])->update([
            'lastError' => 'SPEND_CAP: Google spending reached P500 of the P500 monthly limit.',
        ]);
        $row = $this->rowFor($batchId);
        $this->assertSame('paused', $row['activity']['state']);
        $this->assertStringContainsString('Paused: spending limit reached', $row['activity']['text']);
    }

    public function test_continue_brings_back_cancelled_failed_and_lead_limited_cells(): void
    {
        [$batchId, $cells, $batch] = $this->sweep();
        [$cancelled, $failed, $retired, $searched] = array_slice($cells, 0, 4);

        DB::table('outreach_search_grids')->where('id', $searched)->update([
            'status' => 'completed', 'resultsCount' => 30, 'newLeadsCount' => 30,
            'lastError' => 'Stopped: the sweep hit its lead limit.', 'processedAt' => '2026-12-01 09:00:00',
        ]);
        DB::table('outreach_search_grids')->where('id', $cancelled)->update([
            'delete_status' => 'deleted', 'lastError' => 'Cancelled by user',
        ]);
        DB::table('outreach_search_grids')->where('id', $failed)->update([
            'status' => 'failed', 'attempts' => 3, 'lastError' => 'UNKNOWN_ERROR: Google had a bad day.',
            'processedAt' => '2026-12-01 09:10:00',
        ]);
        DB::table('outreach_search_grids')->where('id', $retired)->update([
            'status' => 'completed', 'lastError' => 'Lead limit reached', 'processedAt' => '2026-12-01 09:00:00',
        ]);
        $batch->forceFill(['maxLeads' => 30, 'stoppedReason' => 'Lead limit reached', 'status' => 'cancelled'])->save();

        $row = $this->rowFor($batchId);
        $this->assertTrue($row['activity']['canContinue']);
        $this->assertSame(1, $row['activity']['cancelledCells']);
        $this->assertSame(1, $row['activity']['failedCells']);
        $this->assertSame(1, $row['activity']['retiredCells']);

        $response = $this->actingAs($this->admin())
            ->postJson(route('outreach.batches.resume'), ['id' => $batch->id])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.restored', 1)
            ->assertJsonPath('data.retried', 1)
            ->assertJsonPath('data.reopened', 1);

        $this->assertStringContainsString('within 2 minutes', $response->json('message'));

        foreach ([$cancelled, $failed, $retired] as $id) {
            $cell = OutreachSearchGrid::findOrFail($id);
            $this->assertSame('pending', $cell->status);
            $this->assertSame('active', $cell->delete_status);
            $this->assertNull($cell->lastError);
            $this->assertNull($cell->processedAt);
        }
        $this->assertSame(0, (int) OutreachSearchGrid::findOrFail($failed)->attempts);
        $this->assertSame('completed', OutreachSearchGrid::findOrFail($searched)->status, 'a searched cell stays searched');

        $batch->refresh();
        $this->assertNull($batch->maxLeads, 'the lead limit is lifted, or the first cell would close the rest again');
        $this->assertNull($batch->stoppedReason);
        $this->assertSame(OutreachBatch::STATUS_SCRAPING, $batch->status);
        $this->assertSame(count($cells) - 1, (int) $batch->pendingCells);

        // The scraper page can continue by the batch's uuid too.
        $this->actingAs($this->admin())
            ->postJson(route('outreach.batches.resume'), ['batchId' => $batchId])
            ->assertOk()
            ->assertJsonPath('data.restored', 0);
    }

    public function test_the_scraper_cancel_can_be_undone_and_progress_reports_activity(): void
    {
        [$batchId, $cells] = $this->sweep();

        $this->actingAs($this->admin())
            ->postJson(route('outreach.scraper.cancel'), ['batchId' => $batchId])
            ->assertOk()
            ->assertJsonPath('data.activity.state', 'stopped')
            ->assertJsonPath('data.activity.canContinue', true);

        $this->actingAs($this->admin())
            ->postJson(route('outreach.batches.resume'), ['batchId' => $batchId])
            ->assertOk()
            ->assertJsonPath('data.restored', count($cells));

        $this->actingAs($this->admin())
            ->getJson(route('outreach.scraper.progress', ['batchId' => $batchId]))
            ->assertOk()
            ->assertJsonPath('data.counts.pending', count($cells))
            ->assertJsonPath('data.activity.state', 'searching')
            ->assertJsonPath('data.lastActivityAt', null);
    }

    public function test_the_scraper_page_carries_the_latest_progress_so_its_buttons_do_not_wait_on_a_live_check(): void
    {
        [$batchId, $cells] = $this->sweep();

        $html = $this->actingAs($this->admin())->get(route('outreach.scraper'))->assertOk()->getContent();

        $this->assertStringContainsString('currentBatchId = "' . $batchId . '"', $html);
        $this->assertStringContainsString('renderProgress({"batchId":"' . $batchId . '"', $html);
        $this->assertStringContainsString('"pending":' . count($cells), $html);
        // Same-origin paths, so the checks cannot be sent to another host.
        $this->assertStringContainsString("url: '/outreach-scraper-progress'", $html);
        $this->assertStringContainsString("url: '/outreach-batches-resume'", $html);
        $this->assertStringContainsString('>Pause', preg_replace('/<i[^>]*><\/i>/', '', $html));
    }

    public function test_another_accounts_search_cannot_be_continued(): void
    {
        $other = $this->admin('someone-else@example.test');
        [, , $batch] = $this->sweep($other->id);

        $this->actingAs($this->admin())
            ->postJson(route('outreach.batches.resume'), ['id' => $batch->id])
            ->assertNotFound();

        $this->actingAs($this->admin())
            ->postJson(route('outreach.batches.resume'), ['batchId' => $batch->batchId])
            ->assertNotFound();
    }
}
