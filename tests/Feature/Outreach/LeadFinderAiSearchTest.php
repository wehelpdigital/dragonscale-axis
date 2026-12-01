<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSearchGrid;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\ApiUsageService;
use App\Modules\OutreachEngine\Services\GridScrapeService;
use App\Modules\OutreachEngine\Services\LeadCategorizationService;
use App\Modules\OutreachEngine\Services\LeadEnrichmentService;
use App\Modules\OutreachEngine\Services\LlmService;
use App\Modules\OutreachEngine\Services\SpendGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/** Lead Finder: "Enrich pending" looks leads up with Claude's web search, inside the spending limits. */
class LeadFinderAiSearchTest extends OutreachTestCase
{
    private function claude(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'llmProvider' => 'claude',
            'llmApiKey' => 'sk-ant-test-key',
        ], $over));
    }

    private function lead(int $n, array $over = []): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill(array_merge([
            'usersId' => $this->admin()->id,
            'placeId' => 'ChIJlead' . $n,
            'businessName' => 'Sunset Resort ' . $n,
            'category' => 'resort_hotel',
            'address' => 'National Highway, Bauang, La Union',
            'city' => 'Bauang',
            'province' => 'La Union',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_PENDING,
            'delete_status' => 'active',
        ], $over))->save();

        return $lead->fresh();
    }

    /** A finished Claude answer after two web searches, the JSON split from a cited sentence. */
    private function claudeFound(array $answer = []): array
    {
        $answer = array_merge([
            'email' => 'bookings@sunsetresort1.ph',
            'phone' => '0917 555 0001',
            'facebookUrl' => 'https://www.facebook.com/sunsetresort1',
            'website' => null,
            'otherContacts' => 'Viber 0917 555 0001',
            'sources' => ['https://www.facebook.com/sunsetresort1'],
            'notes' => 'From the Facebook page intro.',
        ], $answer);

        return [
            'model' => 'claude-opus-5-5',
            'content' => [
                ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search', 'input' => ['query' => 'Sunset Resort 1 Bauang contact']],
                ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => [
                    ['type' => 'web_search_result', 'url' => 'https://www.facebook.com/sunsetresort1', 'title' => 'Sunset Resort 1', 'encrypted_content' => 'x'],
                ]],
                ['type' => 'text', 'text' => 'Their Facebook page lists the details. ', 'citations' => [
                    ['type' => 'web_search_result_location', 'url' => 'https://www.facebook.com/sunsetresort1', 'title' => 'Sunset Resort 1', 'cited_text' => 'Email us'],
                ]],
                ['type' => 'text', 'text' => json_encode($answer)],
            ],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 12000, 'output_tokens' => 900, 'server_tool_use' => ['web_search_requests' => 2]],
        ];
    }

    public function test_the_ai_web_search_fills_a_leads_contact_details_and_meters_the_cost(): void
    {
        $settings = $this->claude(['aiSearchModel' => 'claude-opus-5-5']);
        $lead = $this->lead(1);

        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeFound())]);

        $result = (new LeadEnrichmentService($settings))->enrich($lead, true);

        $this->assertSame('bookings@sunsetresort1.ph', $result['email']);
        $lead->refresh();
        $this->assertSame('bookings@sunsetresort1.ph', $lead->email);
        $this->assertSame(OutreachLead::SOURCE_AI_SEARCH, $lead->emailSource);
        $this->assertSame(OutreachLead::ENRICHMENT_ENRICHED, $lead->enrichmentStatus);
        $this->assertSame('0917 555 0001', $lead->phone);
        $this->assertSame('https://www.facebook.com/sunsetresort1', $lead->facebookUrl);
        $this->assertSame(OutreachLead::AI_SEARCH_FOUND, $lead->aiSearchStatus);
        $this->assertStringContainsString('Viber 0917 555 0001', $lead->aiSearchNote);
        $this->assertStringContainsString('Sources: https://www.facebook.com/sunsetresort1', $lead->aiSearchNote);

        // No website, so straight to the AI: Custom Search was not asked.
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $body = $request->data();
            $tools = collect($body['tools']);

            return $body['model'] === 'claude-opus-5-5'
                && $tools->firstWhere('name', 'web_search')['type'] === 'web_search_20260209'
                && $tools->firstWhere('name', 'web_search')['max_uses'] === 3
                && $tools->firstWhere('name', 'web_fetch')['type'] === 'web_fetch_20260209'
                && $body['output_config'] === ['effort' => 'low']
                && str_contains($body['messages'][0]['content'], 'Sunset Resort 1')
                && str_contains($body['messages'][0]['content'], 'Bauang, La Union');
        });

        $tokens = OutreachApiUsage::query()->where('api', OutreachApiUsage::API_LLM)->firstOrFail();
        $this->assertSame([12000, 900], [$tokens->inputTokens, $tokens->outputTokens]);
        $this->assertSame(2, OutreachApiUsage::query()->where('api', OutreachApiUsage::API_AI_WEB_SEARCH)->value('calls'));

        // $4/M in, $20/M out, $10 per 1,000 searches: 0.048 + 0.018 + 0.02.
        $this->assertEqualsWithDelta(0.086, ApiUsageService::monthSpend($this->admin()->id)['aiUsd'], 0.000001);
    }

    public function test_a_paused_server_turn_is_resumed_with_what_it_had_done(): void
    {
        // No AI search model saved: the search runs on Haiku 5.5 whatever the main model is.
        $settings = $this->claude(['llmModel' => 'claude-opus-5-5']);
        $lead = $this->lead(1);
        $paused = [
            'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'server_tool_use', 'id' => 'srvtoolu_9', 'name' => 'web_search', 'input' => ['query' => 'Sunset Resort 1']]],
            'stop_reason' => 'pause_turn',
            'usage' => ['input_tokens' => 3000, 'output_tokens' => 50, 'server_tool_use' => ['web_search_requests' => 1]],
        ];
        $done = array_merge($this->claudeFound(['email' => null, 'phone' => null, 'facebookUrl' => null, 'otherContacts' => null]), ['model' => 'claude-haiku-5-5']);

        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($paused)->push($done)]);

        (new LeadEnrichmentService($settings))->enrich($lead, true);

        $requests = Http::recorded()->map(fn ($pair) => $pair[0]->data())->values();
        $this->assertCount(2, $requests);
        $this->assertCount(1, $requests[0]['messages']);
        $this->assertSame('assistant', $requests[1]['messages'][1]['role']);
        $this->assertSame('srvtoolu_9', $requests[1]['messages'][1]['content'][0]['id']);
        // Haiku 5.5 has no dynamic filtering: the basic web tools.
        $this->assertSame('web_search_20250305', $requests[0]['tools'][0]['type']);

        $lead->refresh();
        $this->assertSame(OutreachLead::AI_SEARCH_NOT_FOUND, $lead->aiSearchStatus);
        $this->assertSame('', (string) $lead->phone, 'nothing found writes nothing');
        $this->assertSame(OutreachLead::ENRICHMENT_FAILED, $lead->enrichmentStatus);
        $this->assertSame(2, OutreachApiUsage::query()->where('api', OutreachApiUsage::API_LLM)->value('calls'));
    }

    public function test_enrich_pending_previews_then_queues_and_the_worker_searches_in_the_background(): void
    {
        $this->claude();
        $this->lead(1);
        $this->lead(2, ['email' => 'info@has-one.ph', 'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED]);
        $this->lead(3, ['enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED, 'enrichmentError' => 'Custom Search refused']);
        $this->lead(4, ['aiSearchStatus' => OutreachLead::AI_SEARCH_NOT_FOUND, 'enrichmentStatus' => OutreachLead::ENRICHMENT_FAILED]);

        $preview = $this->actingAs($this->admin())->postJson(route('outreach.leads.enrichBatch'))
            ->assertOk()
            ->assertJsonPath('data.mode', 'preview')
            ->json('data');

        $this->assertSame(2, $preview['count'], 'leads 1 and 3: no email and not searched yet');
        $this->assertSame('claude-haiku-5-5', $preview['model']);
        // 45K in at $0.10/M + 1.8K out at $0.50/M + 3 searches at $0.01 = $0.0354, at PHP 58 (no live rate in tests).
        $this->assertEqualsWithDelta(2.05, $preview['perLeadPhp'], 0.001);
        $this->assertSame(0, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)->count(), 'a preview queues nothing');

        $this->actingAs($this->admin())->postJson(route('outreach.leads.enrichBatch'), ['confirm' => 1])
            ->assertOk()
            ->assertJsonPath('data.queued', 2);

        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push($this->claudeFound())
                ->push($this->claudeFound(['email' => 'hello@sunsetresort3.ph'])),
        ]);

        Artisan::call('outreach:ai-search', ['--seconds' => 30]);

        $this->assertSame(OutreachLead::AI_SEARCH_FOUND, OutreachLead::where('placeId', 'ChIJlead1')->value('aiSearchStatus'));
        $this->assertSame('hello@sunsetresort3.ph', OutreachLead::where('placeId', 'ChIJlead3')->value('email'));

        $progress = $this->actingAs($this->admin())->getJson(route('outreach.leads.aiProgress'))->assertOk()->json('data');
        $this->assertSame(2, $progress['counts']['found']);
        $this->assertSame(0, $progress['remaining']);
        $this->assertSame(2, $progress['emailsFound']);
        $this->assertCount(2, $progress['recent']);
    }

    public function test_stop_takes_the_waiting_leads_off_the_queue_and_they_stay_off(): void
    {
        $this->claude();
        $this->lead(1, ['aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED, 'enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED]);
        $this->lead(2, ['aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED, 'enrichmentStatus' => OutreachLead::ENRICHMENT_FAILED]);

        $this->actingAs($this->admin())->postJson(route('outreach.leads.aiStop'))
            ->assertOk()
            ->assertJsonPath('data.stopped', 2);

        $this->assertSame(2, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_STOPPED)->count());

        // The automatic queue only takes leads the AI was never asked about.
        Http::fake();
        Artisan::call('outreach:ai-search', ['--seconds' => 5]);
        Http::assertNothingSent();
        $this->assertSame(2, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_STOPPED)->count());

        // "Enrich pending" can still ask for them again.
        $this->actingAs($this->admin())->postJson(route('outreach.leads.enrichBatch'))
            ->assertOk()
            ->assertJsonPath('data.count', 2);
    }

    public function test_with_ai_research_on_every_lead_the_free_pass_missed_is_researched_by_itself(): void
    {
        $this->claude(['googleSearchApiKey' => 'test-search-key', 'googleSearchEngineId' => 'cx-test']);
        $noWebsite = $this->lead(1);
        $facebookOnly = $this->lead(2, ['website' => 'https://www.facebook.com/sunsetresort2']);
        $hasEmail = $this->lead(3, ['email' => 'owner@sunsetresort3.ph', 'enrichmentStatus' => OutreachLead::ENRICHMENT_ENRICHED]);
        $stopped = $this->lead(4, ['enrichmentStatus' => OutreachLead::ENRICHMENT_FAILED, 'aiSearchStatus' => OutreachLead::AI_SEARCH_STOPPED]);

        Http::fake(['api.anthropic.com/*' => Http::response($this->claudeFound([
            'website' => 'https://sunsetresort.ph',
            'contactPerson' => 'Maria Santos',
            'about' => 'A family beach resort with cottages and a pool.',
        ]))]);

        // The free pass: no Custom Search for a lead without a website, no attempt to
        // read a Facebook page; both are left for the AI.
        Artisan::call('outreach:enrich-leads', ['--limit' => 10]);
        Http::assertNothingSent();

        $noWebsite->refresh();
        $this->assertSame(OutreachLead::ENRICHMENT_SKIPPED, $noWebsite->enrichmentStatus);
        $this->assertStringContainsString('handed to the AI research', (string) $noWebsite->enrichmentError);

        $facebookOnly->refresh();
        $this->assertSame(OutreachLead::ENRICHMENT_SKIPPED, $facebookOnly->enrichmentStatus);
        $this->assertStringContainsString('Only a Facebook page', (string) $facebookOnly->enrichmentError);
        $this->assertStringContainsString('facebook.com/sunsetresort2', (string) $facebookOnly->facebookUrl);

        // The AI worker queues them by itself and researches them.
        Artisan::call('outreach:ai-search', ['--seconds' => 30, '--limit' => 10]);
        Http::assertSentCount(2);

        $noWebsite->refresh();
        $this->assertSame(OutreachLead::AI_SEARCH_FOUND, $noWebsite->aiSearchStatus);
        $this->assertSame('bookings@sunsetresort1.ph', $noWebsite->email);

        $facebookOnly->refresh();
        $this->assertSame(OutreachLead::AI_SEARCH_FOUND, $facebookOnly->aiSearchStatus);
        $this->assertSame(OutreachLead::ENRICHMENT_ENRICHED, $facebookOnly->enrichmentStatus);
        $this->assertStringStartsWith('https://sunsetresort.ph', (string) $facebookOnly->website, 'a real website replaces the Facebook page in that column');
        $this->assertStringContainsString('Contact person: Maria Santos', (string) $facebookOnly->aiSearchNote);
        $this->assertStringContainsString('About: A family beach resort', (string) $facebookOnly->aiSearchNote);

        $this->assertNull($hasEmail->fresh()->aiSearchStatus, 'a lead with an email is not researched');
        $this->assertSame(OutreachLead::AI_SEARCH_STOPPED, $stopped->fresh()->aiSearchStatus);

        Http::assertSent(fn (Request $request) => str_contains($request->data()['system'], '"about"')
            && str_contains($request->data()['messages'][0]['content'], 'Research this business'));
    }

    public function test_the_free_pass_cron_leaves_a_lead_the_ai_worker_has(): void
    {
        $this->claude();
        $queued = $this->lead(1, ['website' => 'https://sunsetresort1.ph', 'aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED]);

        Http::fake();
        Artisan::call('outreach:enrich-leads', ['--limit' => 10]);
        Http::assertNothingSent();

        $queued->refresh();
        $this->assertSame(OutreachLead::ENRICHMENT_PENDING, $queued->enrichmentStatus);
        $this->assertSame(0, (int) $queued->enrichmentAttempts);
    }

    public function test_switching_ai_research_off_takes_waiting_leads_off_the_queue(): void
    {
        $this->claude(['aiWebSearchEnabled' => false]);
        $lead = $this->lead(1, ['enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED, 'aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED]);
        $this->lead(2, ['enrichmentStatus' => OutreachLead::ENRICHMENT_FAILED]);

        Http::fake();
        Artisan::call('outreach:ai-search', ['--seconds' => 5]);
        Http::assertNothingSent();

        $this->assertNull($lead->fresh()->aiSearchStatus, 'back to never asked, so switching on again picks it up');
        $this->assertSame(0, OutreachLead::whereNotNull('aiSearchStatus')->count());
    }

    public function test_claude_busy_puts_the_lead_back_in_the_queue(): void
    {
        $settings = $this->claude();
        $lead = $this->lead(1, ['aiSearchStatus' => OutreachLead::AI_SEARCH_PROCESSING]);

        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529)]);

        $result = (new LeadEnrichmentService($settings))->enrich($lead, true);

        $this->assertTrue($result['paused']);
        $lead->refresh();
        $this->assertSame(OutreachLead::AI_SEARCH_QUEUED, $lead->aiSearchStatus);
        $this->assertStringContainsString('busy', $lead->aiSearchNote);
        $this->assertSame(0, OutreachApiUsage::query()->count(), 'an overloaded answer is not billed');
    }

    public function test_the_ai_limit_pauses_every_ai_job_without_failing_anything(): void
    {
        $settings = $this->claude(['aiMonthlyLimitPhp' => 100]);
        $userId = $this->admin()->id;

        // 1M input tokens on Opus 5.5 = $4 = PHP 232 at the fallback rate: over the PHP 100 limit.
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'claude-opus-5-5', 1, 1000000, 0);
        Http::fake();

        $this->assertTrue((new SpendGuard($settings))->aiBlocked());

        $llm = new LlmService($settings);
        $this->assertSame('', $llm->complete('System', 'User'));
        $this->assertTrue($llm->spendCapped());
        $this->assertStringStartsWith('SPEND_CAP', (string) $llm->lastError());

        // Categorising leaves the leads waiting, with no attempt spent.
        $leads = collect([$this->lead(1), $this->lead(2)]);
        $result = (new LeadCategorizationService($settings))->categorizeBatch($leads);
        $this->assertSame(0, $result['failed']);
        $this->assertSame(2, OutreachLead::where('categoryStatus', OutreachLead::CATEGORY_PENDING)->where('categoryAttempts', 0)->count());

        // A queued AI search stays queued.
        $this->lead(3, ['aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED]);
        Artisan::call('outreach:ai-search', ['--seconds' => 30]);
        $this->assertSame(OutreachLead::AI_SEARCH_QUEUED, OutreachLead::where('placeId', 'ChIJlead3')->value('aiSearchStatus'));

        Http::assertNothingSent();

        $spend = $this->actingAs($this->admin())->getJson(route('outreach.spend'))->assertOk()->json('data');
        $this->assertTrue($spend['ai']['blocked']);
        $this->assertEqualsWithDelta(232.0, $spend['ai']['php'], 0.001);
        $this->assertEquals(100, $spend['ai']['limitPhp']);
        $this->assertSame(1000000, $spend['tokens']['input']);
    }

    public function test_the_google_limit_parks_a_sweep_with_its_cells_unspent(): void
    {
        $settings = $this->settings(['googleMonthlyLimitPhp' => 500]);
        $userId = $this->admin()->id;

        // 2,000 searches: 1,000 free + 1,000 at $35 per 1,000 = $35 = PHP 2,030.
        ApiUsageService::record($userId, OutreachApiUsage::API_PLACES, '', 2000);
        Http::fake();

        $service = new GridScrapeService($settings);
        $batchId = $service->queueRegion($userId, 'resort', 'La Union', 30.0);
        $cell = OutreachSearchGrid::query()->forBatch($batchId)->orderBy('id')->firstOrFail();

        $result = $service->processGrid($cell);

        $this->assertTrue($result['fatal']);
        $cell->refresh();
        $this->assertSame(OutreachSearchGrid::STATUS_PENDING, $cell->status);
        $this->assertSame(0, (int) $cell->attempts);
        $this->assertStringStartsWith('SPEND_CAP: Paused - Google API spending', (string) $cell->lastError);
        Http::assertNothingSent();

        // Raising the limit lets it run again.
        $settings->forceFill(['googleMonthlyLimitPhp' => 5000])->save();
        $this->assertFalse((new SpendGuard($settings->fresh()))->googleBlocked());
    }

    public function test_settings_save_the_limits_and_the_web_search_switch(): void
    {
        $this->claude();

        $this->actingAs($this->admin())->postJson(route('outreach.settings.save'), [
            'llmProvider' => 'claude',
            'smtpEncryption' => 'tls',
            'imapEncryption' => 'ssl',
            'dailySendCap' => 20,
            'sendWindowStart' => '08:30',
            'sendWindowEnd' => '17:00',
            'sendDays' => [1, 2, 3, 4, 5],
            'minDelayMinutes' => 3,
            'maxDelayMinutes' => 17,
            'defaultGridRadiusKm' => 30,
            'minGridRadiusKm' => 0.25,
            'maxSubdivisionDepth' => 7,
            'warmupStartCap' => 5,
            'warmupIncrementPerDay' => 2,
            'googleMonthlyLimitPhp' => '1500',
            'aiMonthlyLimitPhp' => '',
            'aiSearchesPerLead' => 2,
            'aiSearchModel' => 'claude-sonnet-5-5',
        ])->assertOk()->assertJsonPath('success', true);

        $saved = OutreachSetting::query()->first();
        $this->assertEquals(1500, $saved->googleMonthlyLimitPhp);
        $this->assertNull($saved->aiMonthlyLimitPhp);
        $this->assertFalse($saved->aiWebSearchEnabled, 'an unticked switch is off');
        $this->assertSame(2, $saved->aiSearchesPerLead);
        $this->assertSame('claude-sonnet-5-5', $saved->aiSearchModel);
    }
}
