<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachBatch;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use App\Modules\OutreachEngine\Services\GooglePlacesService;
use App\Modules\OutreachEngine\Services\GridScrapeService;
use App\Modules\OutreachEngine\Services\LeadEnrichmentService;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Lead Finder: a region sweep turns Google Maps listings into leads. */
class LeadFinderScrapeTest extends OutreachTestCase
{
    private function firstCell(string $batchId): OutreachSearchGrid
    {
        return OutreachSearchGrid::query()->forBatch($batchId)->orderBy('id')->firstOrFail();
    }

    public function test_a_saturated_cell_becomes_leads_with_phone_and_website_and_splits_into_quadrants(): void
    {
        $settings = $this->settings();
        $batchId = (new GridScrapeService($settings))->queueRegion($this->admin()->id, 'resort', 'La Union', 30.0);
        $cell = $this->firstCell($batchId);

        $page1 = $this->page(1, 20, 'token-2');
        $page1['places'][6]['businessStatus'] = 'CLOSED_PERMANENTLY'; // place 7

        Http::fake([
            'places.googleapis.com/*' => Http::sequence()
                ->push($page1)
                ->push($this->page(21, 40, 'token-3'))
                ->push($this->page(41, 60)),
        ]);

        $result = (new GridScrapeService($settings))->processGrid($cell);

        $this->assertNull($result['error']);
        $this->assertFalse($result['fatal']);
        $this->assertSame(60, $result['results']);
        $this->assertSame(59, $result['new'], 'the permanently closed place is not a lead');
        $this->assertTrue($result['split']);

        // What reaches the lead row comes straight from Google, no second lookup.
        $lead = OutreachLead::where('placeId', 'ChIJplace0001')->firstOrFail();
        $this->assertSame('Sunset Resort 1', $lead->businessName);
        $this->assertSame('0917 555 0001', $lead->phone);
        $this->assertSame('https://sunset1.example.ph/', $lead->website);
        $this->assertSame('Bauang', $lead->city);
        $this->assertSame('La Union', $lead->province);
        $this->assertSame('resort_hotel', $lead->category);
        $this->assertSame(121, (int) $lead->userRatingsTotal);
        $this->assertSame($batchId, $lead->batchId);
        $this->assertSame(OutreachLead::ENRICHMENT_PENDING, $lead->enrichmentStatus);
        $this->assertFalse(OutreachLead::where('placeId', 'ChIJplace0007')->exists());

        // The cell split into four half-size quadrants that tile its square.
        $cell->refresh();
        $this->assertSame(OutreachSearchGrid::STATUS_SPLIT, $cell->status);
        $children = OutreachSearchGrid::where('parentId', $cell->id)->get();
        $this->assertCount(4, $children);
        foreach ($children as $child) {
            $this->assertSame(15.0, (float) $child->radiusKm);
            $this->assertSame(1, (int) $child->depth);
            $this->assertSame(OutreachSearchGrid::STATUS_PENDING, $child->status);
        }

        // Three pages, each restricted to the same square, the later two carrying the token.
        $requests = Http::recorded()->map(function ($pair) {
            return $pair[0];
        })->values();
        $this->assertCount(3, $requests);

        $first = $requests[0];
        $this->assertSame(GooglePlacesService::SEARCH_ENDPOINT, $first->url());
        $this->assertSame('test-places-key', $first->header('X-Goog-Api-Key')[0]);
        $this->assertStringContainsString('places.websiteUri', $first->header('X-Goog-FieldMask')[0]);
        $this->assertStringContainsString('nextPageToken', $first->header('X-Goog-FieldMask')[0]);
        $this->assertSame('resort', $first['textQuery']);
        $this->assertArrayNotHasKey('pageToken', $first->data());

        $rectangle = $first['locationRestriction']['rectangle'];
        $halfLat = 30 / 110.574;
        $this->assertEqualsWithDelta((float) $cell->latitude - $halfLat, $rectangle['low']['latitude'], 0.0001);
        $this->assertEqualsWithDelta((float) $cell->latitude + $halfLat, $rectangle['high']['latitude'], 0.0001);
        $this->assertLessThan((float) $cell->longitude, $rectangle['low']['longitude']);
        $this->assertGreaterThan((float) $cell->longitude, $rectangle['high']['longitude']);

        $this->assertSame('token-2', $requests[1]['pageToken']);
        $this->assertSame('token-3', $requests[2]['pageToken']);
        $this->assertSame($first['locationRestriction'], $requests[2]['locationRestriction']);
        Sleep::assertSleptTimes(2);
    }

    public function test_a_website_restricted_key_leaves_every_cell_waiting_and_says_how_to_fix_it(): void
    {
        $settings = $this->settings();
        $batchId = (new GridScrapeService($settings))->queueRegion($this->admin()->id, 'resort', 'La Union', 30.0);
        $cells = OutreachSearchGrid::query()->forBatch($batchId)->count();
        $this->assertGreaterThan(1, $cells);

        Http::fake([
            'places.googleapis.com/*' => Http::sequence()
                ->push($this->googleError(
                    403,
                    'PERMISSION_DENIED',
                    'API_KEY_HTTP_REFERRER_BLOCKED',
                    'Requests from referer <empty> are blocked.'
                ), 403)
                ->push($this->page(1, 3)),
        ]);

        Artisan::call('outreach:scrape-grids', ['--limit' => 3]);

        // One refused call is enough to know - the rest of the claim is handed back.
        Http::assertSentCount(1);
        $this->assertSame($cells, OutreachSearchGrid::query()->forBatch($batchId)->where('status', 'pending')->where('attempts', 0)->count());

        $error = (string) $this->firstCell($batchId)->lastError;
        $this->assertStringStartsWith('REQUEST_DENIED:', $error);
        $this->assertStringContainsString('HTTP referrer', $error);
        $this->assertStringContainsString('Application restrictions to None', $error);

        // The scraper screen shows it while the sweep waits.
        $this->actingAs($this->admin())
            ->getJson(route('outreach.scraper.progress', ['batchId' => $batchId]))
            ->assertOk()
            ->assertJsonPath('data.finished', false)
            ->assertJsonPath('data.lastError', $error);

        // Fixed key (the sequence's second answer): the very same sweep carries on.
        $result = (new GridScrapeService($settings))->processGrid($this->firstCell($batchId));
        $this->assertSame(3, $result['new']);
        $this->assertSame(OutreachSearchGrid::STATUS_COMPLETED, $this->firstCell($batchId)->status);
    }

    public function test_a_quota_stall_is_retried_and_only_fails_the_cell_after_three_tries(): void
    {
        $settings = $this->settings();
        $batchId = (new GridScrapeService($settings))->queueRegion($this->admin()->id, 'resort', 'Siargao', 30.0);
        $cell = $this->firstCell($batchId);

        Http::fake([
            'places.googleapis.com/*' => Http::response($this->googleError(
                429,
                'RESOURCE_EXHAUSTED',
                'RATE_LIMIT_EXCEEDED',
                'Quota exceeded for quota metric.'
            ), 429),
        ]);

        $service = new GridScrapeService($settings);

        foreach ([1 => 'pending', 2 => 'pending', 3 => 'failed'] as $attempt => $status) {
            $result = $service->processGrid($cell->fresh());
            $this->assertFalse($result['fatal']);
            $this->assertStringStartsWith('OVER_QUERY_LIMIT:', $result['error']);
            $this->assertSame($status, $cell->fresh()->status, 'after attempt ' . $attempt);
            $this->assertSame($attempt, (int) $cell->fresh()->attempts);
        }
    }

    public function test_the_scraper_screen_starts_a_sweep_and_runs_it_into_leads(): void
    {
        $this->settings();

        $start = $this->actingAs($this->admin())->postJson(route('outreach.scraper.start'), [
            'businessType' => 'resort',
            'regionLabel' => 'Siargao',
            'radiusKm' => 30,
            'maxLeads' => 0,
        ])->assertOk()->assertJsonPath('success', true);

        $batchId = $start->json('data.batchId');
        $cells = (int) $start->json('data.gridCount');
        $this->assertSame(3, $cells);
        $this->assertTrue(OutreachBatch::where('batchId', $batchId)->exists());

        Http::fake([
            'places.googleapis.com/*' => Http::sequence()
                ->push($this->page(1, 3))
                ->push($this->page(4, 5))
                ->push(['places' => []]),
        ]);

        $run = $this->actingAs($this->admin())
            ->postJson(route('outreach.scraper.run'), ['batchId' => $batchId])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.finished', true)
            ->assertJsonPath('data.leadsTotal', 5)
            ->assertJsonPath('data.lastError', null);

        $this->assertSame(5, count($run->json('data.recentLeads')));
        $this->assertNotEmpty($run->json('data.recentLeads.0.phone'));
        $this->assertNotEmpty($run->json('data.recentLeads.0.website'));
    }

    public function test_cells_left_on_processing_by_a_dead_run_are_picked_up_again(): void
    {
        $settings = $this->settings();
        $batchId = (new GridScrapeService($settings))->queueRegion($this->admin()->id, 'resort', 'La Union', 30.0);
        $ids = OutreachSearchGrid::query()->forBatch($batchId)->orderBy('id')->pluck('id')->all();
        $this->assertGreaterThanOrEqual(4, count($ids));

        $longAgo = Carbon::now('Asia/Manila')->subMinutes(20)->format('Y-m-d H:i:s');
        DB::table('outreach_search_grids')->where('id', $ids[0])->update(['status' => 'processing', 'attempts' => 1, 'updated_at' => $longAgo]);
        DB::table('outreach_search_grids')->where('id', $ids[1])->update(['status' => 'processing', 'attempts' => 3, 'updated_at' => $longAgo]);
        DB::table('outreach_search_grids')->where('id', $ids[2])->update(['status' => 'processing', 'attempts' => 1, 'updated_at' => Carbon::now('Asia/Manila')->subMinute()->format('Y-m-d H:i:s')]);

        Http::fake(['places.googleapis.com/*' => Http::response(['places' => []])]);

        Artisan::call('outreach:scrape-grids', ['--limit' => 1]);

        $status = OutreachSearchGrid::whereIn('id', $ids)->pluck('status', 'id');
        $this->assertSame('completed', $status[$ids[0]], 'released, then worked');
        $this->assertSame('failed', $status[$ids[1]], 'out of attempts');
        $this->assertSame('processing', $status[$ids[2]], 'still being worked by a live run');
        $this->assertSame('pending', $status[$ids[3]]);
    }

    public function test_the_settings_places_test_names_the_fix_then_passes_with_a_server_key(): void
    {
        $this->settings();

        Http::fake([
            'places.googleapis.com/*' => Http::sequence()
                ->push($this->googleError(403, 'PERMISSION_DENIED', 'API_KEY_HTTP_REFERRER_BLOCKED', 'Requests from referer <empty> are blocked.'), 403)
                ->push($this->googleError(403, 'PERMISSION_DENIED', 'SERVICE_DISABLED', 'Places API (New) has not been used in project 123 before or it is disabled.'), 403)
                ->push($this->page(1, 2)),
        ]);

        $refused = $this->actingAs($this->admin())->postJson(route('outreach.settings.testPlaces'))
            ->assertOk()->assertJsonPath('success', false);
        $this->assertStringContainsString('server key', $refused->json('message'));

        $disabled = $this->actingAs($this->admin())->postJson(route('outreach.settings.testPlaces'))
            ->assertOk()->assertJsonPath('success', false);
        $this->assertStringContainsString('"Places API (New)" is not enabled', $disabled->json('message'));

        $this->actingAs($this->admin())->postJson(route('outreach.settings.testPlaces'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'The key works. A probe search near Manila returned 2 places.');
    }

    public function test_enrichment_reads_the_website_google_gave_and_skips_when_search_is_refused(): void
    {
        $settings = $this->settings(['googleSearchApiKey' => 'test-search-key', 'googleSearchEngineId' => 'cx-123']);
        $userId = $this->admin()->id;

        $withSite = OutreachLead::create([
            'usersId' => $userId, 'placeId' => 'ChIJsite', 'businessName' => 'Sunset Resort 1',
            'website' => 'https://sunset1.example.ph/', 'city' => 'Bauang', 'province' => 'La Union',
            'enrichmentStatus' => 'pending', 'outreachStatus' => 'uncontacted', 'delete_status' => 'active',
        ]);
        $noSite = OutreachLead::create([
            'usersId' => $userId, 'placeId' => 'ChIJnosite', 'businessName' => 'Hidden Cove',
            'city' => 'Bauang', 'province' => 'La Union',
            'enrichmentStatus' => 'pending', 'outreachStatus' => 'uncontacted', 'delete_status' => 'active',
        ]);

        Http::fake([
            'sunset1.example.ph/*' => Http::response(
                '<html><body><a href="mailto:info@sunset1.example.ph">Email us</a></body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            ),
            'www.googleapis.com/customsearch/*' => Http::response(
                ['error' => ['code' => 403, 'message' => 'Requests from referer <empty> are blocked.']],
                403
            ),
        ]);

        $service = new LeadEnrichmentService($settings);

        $hit = $service->enrich($withSite);
        $this->assertSame('info@sunset1.example.ph', $hit['email']);
        $this->assertSame(OutreachLead::ENRICHMENT_ENRICHED, $withSite->fresh()->enrichmentStatus);

        $miss = $service->enrich($noSite);
        $this->assertNull($miss['email']);
        $this->assertSame(OutreachLead::ENRICHMENT_SKIPPED, $noSite->fresh()->enrichmentStatus);
        $this->assertStringContainsString('refused the lookup (HTTP 403)', (string) $noSite->fresh()->enrichmentError);
    }
}
