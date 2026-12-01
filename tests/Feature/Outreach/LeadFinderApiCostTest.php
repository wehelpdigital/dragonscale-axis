<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use App\Modules\OutreachEngine\Services\ApiPricing;
use App\Modules\OutreachEngine\Services\ApiUsageService;
use App\Modules\OutreachEngine\Services\GridScrapeService;
use App\Modules\OutreachEngine\Services\LlmService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Lead Finder: every paid API call is metered and the dashboard prices it. */
class LeadFinderApiCostTest extends OutreachTestCase
{
    private function usage(string $api, string $model = ''): ?OutreachApiUsage
    {
        return OutreachApiUsage::query()->where('api', $api)->where('model', $model)->first();
    }

    public function test_each_answered_places_page_is_one_metered_search_and_a_refused_one_is_not(): void
    {
        $settings = $this->settings();
        $service = new GridScrapeService($settings);
        $batchId = $service->queueRegion($this->admin()->id, 'resort', 'La Union', 30.0);
        [$first, $second] = OutreachSearchGrid::query()->forBatch($batchId)->orderBy('id')->take(2)->get()->all();

        Http::fake([
            'places.googleapis.com/*' => Http::sequence()
                ->push($this->page(1, 20, 'token-2'))
                ->push($this->page(21, 25))
                ->push($this->googleError(403, 'PERMISSION_DENIED', 'API_KEY_HTTP_REFERRER_BLOCKED', 'Requests from referer <empty> are blocked.'), 403),
        ]);

        $service->processGrid($first);
        $service->processGrid($second);

        $row = $this->usage(OutreachApiUsage::API_PLACES);
        $this->assertSame(2, $row->calls, 'two answered pages; the refused request is not billed');
        $this->assertSame($this->admin()->id, $row->usersId);
        $this->assertSame('2026-12-01', $row->usageDate->format('Y-m-d'));
        $this->assertFalse($row->isEstimate);
    }

    public function test_claude_tokens_are_metered_per_model_including_refusals_and_fallbacks(): void
    {
        $settings = $this->settings(['llmProvider' => 'claude', 'llmApiKey' => 'sk-ant-test-key']);

        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push([
                    'model' => 'claude-opus-5-5',
                    'content' => [['type' => 'text', 'text' => 'OK']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 1200, 'output_tokens' => 300],
                ])
                ->push([
                    'model' => 'claude-opus-5-5',
                    'content' => [],
                    'stop_reason' => 'refusal',
                    'usage' => ['input_tokens' => 800, 'output_tokens' => 20],
                ])
                ->push([
                    'model' => 'claude-sonnet-5-5',
                    'content' => [['type' => 'text', 'text' => 'OK']],
                    'stop_reason' => 'end_turn',
                    'usage' => [
                        'input_tokens' => 500,
                        'output_tokens' => 40,
                        'iterations' => [
                            ['type' => 'message', 'model' => 'claude-opus-5-5', 'input_tokens' => 500, 'output_tokens' => 10],
                            ['type' => 'fallback_message', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 500, 'output_tokens' => 40],
                        ],
                    ],
                ])
                ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
        ]);

        $llm = new LlmService($settings);
        $this->assertSame('OK', $llm->complete('System', 'User'));
        $this->assertSame('', $llm->complete('System', 'User'), 'a refusal answers nothing but still bills');
        $this->assertSame('OK', $llm->complete('System', 'User'));
        $this->assertSame('', $llm->complete('System', 'User'), 'an error is not billed');

        $opus = $this->usage(OutreachApiUsage::API_LLM, 'claude-opus-5-5');
        $this->assertSame(3, $opus->calls);
        $this->assertSame(1200 + 800 + 500, $opus->inputTokens);
        $this->assertSame(300 + 20 + 10, $opus->outputTokens);

        $sonnet = $this->usage(OutreachApiUsage::API_LLM, 'claude-sonnet-5-5');
        $this->assertSame(1, $sonnet->calls);
        $this->assertSame(500, $sonnet->inputTokens);
        $this->assertSame(40, $sonnet->outputTokens);
    }

    public function test_list_prices_apply_the_free_allowances_and_volume_bands(): void
    {
        $this->assertSame(0.0, ApiPricing::placesMonthCost(1000));
        $this->assertEqualsWithDelta(17.50, ApiPricing::placesMonthCost(1500), 0.000001);
        $this->assertEqualsWithDelta(99000 * 0.035 + 500 * 0.028, ApiPricing::placesMonthCost(100500), 0.000001);

        $this->assertSame(0.0, ApiPricing::customSearchDayCost(100));
        $this->assertEqualsWithDelta(0.25, ApiPricing::customSearchDayCost(150), 0.000001);

        $this->assertEqualsWithDelta(24.0, ApiPricing::llmCost('claude-opus-5-5', 1000000, 1000000), 0.000001);
        $this->assertEqualsWithDelta(0.6, ApiPricing::llmCost('claude-haiku-5-5', 1000000, 1000000), 0.000001);
        $this->assertSame([5.0, 25.0], ApiPricing::llmRates('claude-opus-5-20261101'), 'a dated snapshot prices as its alias');
        $this->assertNull(ApiPricing::llmCost('gpt-4o-mini', 1000, 1000));
    }

    public function test_the_dashboard_shows_this_month_and_all_time_at_list_prices(): void
    {
        $userId = $this->admin()->id;
        $other = $this->admin('someone-else@example.test')->id;

        $this->travelTo(Carbon::parse('2026-11-20 09:00:00', 'Asia/Manila'));
        ApiUsageService::record($userId, OutreachApiUsage::API_PLACES, '', 2000);

        $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'Asia/Manila'));
        ApiUsageService::record($userId, OutreachApiUsage::API_PLACES, '', 1400);
        ApiUsageService::record($userId, OutreachApiUsage::API_PLACES, '', 100);
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'claude-opus-5-5', 10, 100000, 10000);
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'gpt-4o-mini', 1, 500, 50);
        ApiUsageService::record($other, OutreachApiUsage::API_PLACES, '', 9000);

        $this->assertSame(1, OutreachApiUsage::query()->where('usersId', $userId)->where('api', OutreachApiUsage::API_PLACES)->whereDate('usageDate', '2026-12-01')->count(),
            'one row a day, added to in place');

        $cost = $this->actingAs($this->admin())->getJson(route('outreach.dashboard.data'))
            ->assertOk()
            ->json('data.apiCost');

        // Places: 1,500 this month = 500 paid = $17.50; November's 2,000 = 1,000 paid = $35.
        // Opus 5.5: 100K in at $4/M + 10K out at $20/M = $0.60. gpt-4o-mini has no price on file.
        $this->assertSame('December 2026', $cost['monthLabel']);
        $this->assertEqualsWithDelta(18.10, $cost['monthTotal'], 0.000001);
        $this->assertEqualsWithDelta(53.10, $cost['allTimeTotal'], 0.000001);
        $this->assertTrue($cost['hasUnpriced']);
        $this->assertSame(['used' => 1000, 'allowance' => 1000, 'events' => 1500], $cost['placesFree']);
        $this->assertSame('2026-11-20', $cost['since']);
        $this->assertNull($cost['estimatedBefore']);

        $places = collect($cost['lines'])->firstWhere('api', OutreachApiUsage::API_PLACES);
        $this->assertSame(1500, $places['month']['calls']);
        $this->assertSame(3500, $places['allTime']['calls'], "another account's usage is not counted");

        $claude = collect($cost['lines'])->firstWhere('model', 'claude-opus-5-5');
        $this->assertSame('AI: claude-opus-5-5', $claude['label']);
        $this->assertEqualsWithDelta(0.60, $claude['month']['cost'], 0.000001);
        $this->assertNull(collect($cost['lines'])->firstWhere('model', 'gpt-4o-mini')['month']['cost']);
    }

    public function test_the_backfill_rebuilds_earlier_calls_once_and_marks_them_as_estimates(): void
    {
        $settings = $this->settings(['llmProvider' => 'claude', 'llmApiKey' => 'sk-ant-test-key']);
        $userId = $this->admin()->id;
        $batchId = (new GridScrapeService($settings))->queueRegion($userId, 'resort', 'La Union', 30.0);
        $cells = OutreachSearchGrid::query()->forBatch($batchId)->orderBy('id')->pluck('id')->all();

        // 60 results = 3 pages; 25 = 2; an empty cell still cost 1; a failed one with nothing cost 0.
        $states = [['split', 60], ['completed', 25], ['completed', 0], ['failed', 0]];
        foreach ($states as $i => [$status, $results]) {
            DB::table('outreach_search_grids')->where('id', $cells[$i])->update([
                'status' => $status,
                'resultsCount' => $results,
                'processedAt' => '2026-12-01 08:0' . $i . ':00',
            ]);
        }

        // 30 categorised leads = 2 AI calls; one lead the AI read for an email.
        for ($n = 1; $n <= 30; $n++) {
            DB::table('outreach_leads')->insert([
                'usersId' => $userId,
                'placeId' => 'ChIJbackfill' . $n,
                'businessName' => 'Sunset Resort ' . $n,
                'categoryStatus' => 'categorized',
                'categorizedAt' => '2026-12-01 08:30:00',
                'enrichmentStatus' => $n === 1 ? 'failed' : 'pending',
                'enrichmentError' => $n === 1 ? 'Read 2 page(s); no business contact email found.' : null,
                'created_at' => '2026-12-01 08:00:00',
                'updated_at' => '2026-12-01 08:40:00',
            ]);
        }

        $backfill = base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_01_000020_backfill_outreach_api_usage.php');
        (require $backfill)->up();
        (require $backfill)->up();

        $places = OutreachApiUsage::query()->where('api', OutreachApiUsage::API_PLACES)->get();
        $this->assertCount(1, $places, 'running it twice adds nothing');
        $this->assertSame(3 + 2 + 1 + 0, $places->first()->calls);
        $this->assertTrue($places->first()->isEstimate);

        $ai = OutreachApiUsage::query()->where('api', OutreachApiUsage::API_LLM)->firstOrFail();
        $this->assertSame('claude-opus-5-5', $ai->model, 'a blank model is the default the calls went to');
        $this->assertSame(2 + 1, $ai->calls);
        $this->assertGreaterThan(5000, $ai->inputTokens);

        // Metering after the backfill keeps its own row, so the estimate stays labelled.
        ApiUsageService::record($userId, OutreachApiUsage::API_PLACES);
        $this->assertSame(2, OutreachApiUsage::query()->where('api', OutreachApiUsage::API_PLACES)->count());

        $summary = ApiUsageService::summary($userId);
        $this->assertSame(7, collect($summary['lines'])->firstWhere('api', OutreachApiUsage::API_PLACES)['month']['calls']);
        $this->assertTrue(collect($summary['lines'])->firstWhere('api', OutreachApiUsage::API_PLACES)['estimated']);
        $this->assertSame('2026-12-01 10:00', $summary['estimatedBefore']);
    }
}
