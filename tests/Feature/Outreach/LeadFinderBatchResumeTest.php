<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\BatchProgressService;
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

    public function test_after_the_map_search_the_row_shows_the_email_hunt_and_the_ai_research_can_be_paused(): void
    {
        [$batchId, $cells, $batch] = $this->sweep();
        OutreachSetting::query()->firstOrFail()->update(['llmProvider' => 'claude', 'llmApiKey' => 'sk-ant-test-key']);
        DB::table('outreach_search_grids')->whereIn('id', $cells)->update(['status' => 'completed', 'processedAt' => now('Asia/Manila')]);

        $lead = function (int $n, array $over) use ($batchId) {
            $lead = new OutreachLead();
            $lead->forceFill(array_merge([
                'usersId' => $this->admin()->id,
                'batchId' => $batchId,
                'placeId' => 'ChIJhunt' . $n,
                'businessName' => 'Hunt Resort ' . $n,
                'enrichmentStatus' => OutreachLead::ENRICHMENT_PENDING,
                'delete_status' => 'active',
            ], $over))->save();
        };
        $lead(1, ['email' => 'owner@hunt1.ph', 'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED]);
        $lead(2, ['enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED, 'aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED]);
        $lead(3, []);                                                          // website check still to come
        $lead(4, ['enrichmentStatus' => OutreachLead::ENRICHMENT_FAILED]);     // the AI picks it up next minute
        $lead(5, ['enrichmentStatus' => OutreachLead::ENRICHMENT_FAILED, 'aiSearchStatus' => OutreachLead::AI_SEARCH_NOT_FOUND]);

        (new BatchProgressService())->refresh($batch->fresh());
        $this->assertSame(OutreachBatch::STATUS_ENRICHING, $batch->fresh()->status);

        $row = $this->rowFor($batchId);
        $this->assertSame('done', $row['activity']['state'], 'the map search itself is done');
        $this->assertTrue($row['aiResearch']['on']);
        $this->assertSame(5, $row['emails']['leads']);
        $this->assertSame(1, $row['emails']['withEmail']);
        $this->assertSame(1, $row['emails']['checking']);
        $this->assertSame(2, $row['emails']['aiToGo'], 'one queued, one about to be');
        $this->assertSame(3, $row['emails']['remaining']);
        $this->assertSame(2, $row['emails']['done']);
        // Cells 50% + hunt 2/5 of 30% + nothing verified yet = 62%, not stuck near 50%.
        $this->assertSame(62, $row['progress']);

        $progress = $this->actingAs($this->admin())
            ->getJson(route('outreach.scraper.progress', ['batchId' => $batchId]))
            ->assertOk()
            ->json('data');
        $this->assertTrue($progress['finished']);
        $this->assertSame(3, $progress['emails']['remaining']);
        $this->assertTrue($progress['aiResearch']['on']);

        // Pause: the waiting lead leaves the queue, nothing new is queued, the free check carries on.
        $this->actingAs($this->admin())
            ->postJson(route('outreach.aiResearch.switch'), ['enabled' => 0])
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.released', 1);
        $this->assertFalse((bool) OutreachSetting::query()->value('aiWebSearchEnabled'));

        \Illuminate\Support\Facades\Http::fake(['api.anthropic.com/*' => \Illuminate\Support\Facades\Http::response([
            'content' => [['type' => 'text', 'text' => json_encode(['email' => null, 'phone' => null, 'facebookUrl' => null, 'website' => null, 'sources' => [], 'notes' => 'Nothing public.'])]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
        ])]);
        \Illuminate\Support\Facades\Artisan::call('outreach:ai-search', ['--seconds' => 5]);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertSame(0, OutreachLead::whereIn('aiSearchStatus', ['queued', 'processing'])->count());

        $row = $this->rowFor($batchId);
        $this->assertFalse($row['aiResearch']['on']);
        $this->assertFalse($row['aiResearch']['switchOn']);
        $this->assertSame(0, $row['emails']['aiToGo']);
        $this->assertSame(2, $row['emails']['notResearched']);
        $this->assertSame(1, $row['emails']['remaining'], 'only the website check is left');

        // Resume: both are queued again by the worker.
        $this->actingAs($this->admin())
            ->postJson(route('outreach.aiResearch.switch'), ['enabled' => 1])
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.available', true);

        \Illuminate\Support\Facades\Artisan::call('outreach:ai-search', ['--seconds' => 30]);
        \Illuminate\Support\Facades\Http::assertSentCount(2);
        $this->assertSame(OutreachLead::AI_SEARCH_NOT_FOUND, OutreachLead::where('placeId', 'ChIJhunt4')->value('aiSearchStatus'), (string) OutreachLead::where('placeId', 'ChIJhunt4')->value('aiSearchNote'));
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
