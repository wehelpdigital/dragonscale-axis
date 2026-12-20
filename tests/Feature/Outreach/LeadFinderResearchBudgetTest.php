<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\ApiUsageService;
use App\Modules\OutreachEngine\Services\LlmService;
use App\Modules\OutreachEngine\Services\SpendGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder: the AI research of leads has a budget in US dollars that follows the Claude
 * credits, counted from the day they renew (the 15th unless changed) to that day a month later.
 */
class LeadFinderResearchBudgetTest extends OutreachTestCase
{
    private function claude(array $over = []): OutreachSetting
    {
        return $this->settings(array_merge([
            'llmProvider' => 'claude',
            'llmApiKey' => 'sk-ant-test-key',
            'aiResearchBudgetUsd' => 150,
        ], $over));
    }

    private function queued(int $n): OutreachLead
    {
        $lead = new OutreachLead();
        $lead->forceFill([
            'usersId' => $this->admin()->id,
            'placeId' => 'ChIJlead' . $n,
            'businessName' => 'Sunset Resort ' . $n,
            'city' => 'Bauang',
            'province' => 'La Union',
            'enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED,
            'aiSearchStatus' => OutreachLead::AI_SEARCH_QUEUED,
            'delete_status' => 'active',
        ])->save();

        return $lead->fresh();
    }

    /** Research that cost this many dollars on a Manila day: web searches at $10 per 1,000. */
    private function spent(string $at, float $usd, string $purpose = OutreachApiUsage::PURPOSE_RESEARCH): void
    {
        $now = Carbon::now('Asia/Manila');
        $this->travelTo(Carbon::parse($at, 'Asia/Manila'));
        ApiUsageService::record($this->admin()->id, OutreachApiUsage::API_AI_WEB_SEARCH, 'claude-haiku-5-5', (int) round($usd * 100), 0, 0, $purpose);
        $this->travelTo($now);
    }

    private function answer(int $n): array
    {
        return [
            'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => json_encode(['email' => 'info@sunset' . $n . '.ph', 'sources' => [], 'notes' => 'Own website.'])]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 45000, 'output_tokens' => 1800, 'server_tool_use' => ['web_search_requests' => 3]],
        ];
    }

    private function formFields(array $over = []): array
    {
        return array_merge([
            'llmProvider' => 'claude', 'smtpEncryption' => 'tls', 'imapEncryption' => 'ssl', 'dailySendCap' => 20,
            'sendWindowStart' => '08:30', 'sendWindowEnd' => '17:00', 'sendDays' => [1, 2, 3, 4, 5],
            'minDelayMinutes' => 3, 'maxDelayMinutes' => 17, 'defaultGridRadiusKm' => 30, 'minGridRadiusKm' => 0.25,
            'maxSubdivisionDepth' => 7, 'warmupStartCap' => 5, 'warmupIncrementPerDay' => 2, 'aiWebSearchEnabled' => 1,
        ], $over);
    }

    public function test_the_cycle_runs_from_the_reset_day_to_the_same_day_a_month_later(): void
    {
        $guard = new SpendGuard($this->claude());
        $cycle = fn (string $at) => array_map(
            fn (Carbon $day) => $day->format('Y-m-d H:i'),
            $guard->researchCycle(Carbon::parse($at, 'Asia/Manila'))
        );

        $this->assertSame(['2026-12-15 00:00', '2027-01-15 00:00'], $cycle('2026-12-20 10:00'));
        $this->assertSame(['2026-12-15 00:00', '2027-01-15 00:00'], $cycle('2026-12-15 00:00'));
        $this->assertSame(['2026-12-15 00:00', '2027-01-15 00:00'], $cycle('2027-01-14 23:59'));
        $this->assertSame(['2026-11-15 00:00', '2026-12-15 00:00'], $cycle('2026-12-14 23:59'));
        $this->assertSame(['2027-02-15 00:00', '2027-03-15 00:00'], $cycle('2027-03-01 00:00'));
        // 5 PM on the 14th in UTC is already the 15th in Manila.
        $this->assertSame(
            '2026-12-15',
            $guard->researchCycle(Carbon::parse('2026-12-14 17:00', 'UTC'))[0]->toDateString()
        );

        $other = new SpendGuard((clone OutreachSetting::first())->forceFill(['aiResearchResetDay' => 28]));
        $this->assertSame('2027-02-28', $other->researchCycle(Carbon::parse('2027-03-05', 'Asia/Manila'))[0]->toDateString());
    }

    public function test_the_research_stops_at_its_budget_and_carries_on_when_the_credits_renew(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Asia/Manila'));
        $this->claude(['aiResearchBudgetUsd' => 20]);
        $this->spent('2026-12-14 23:00', 500);   // the cycle before: not counted
        $this->spent('2026-12-15 00:10', 19.95);
        foreach ([1, 2, 3, 4] as $n) {
            $this->queued($n);
        }

        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->answer(1))->push($this->answer(2))->push($this->answer(3))->push($this->answer(4))]);

        // $0.0354 a lead: the first two take it over $20, so the third does not start.
        Artisan::call('outreach:ai-search', ['--seconds' => 30]);

        $this->assertSame(2, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_FOUND)->count());
        $this->assertSame(2, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)->count());

        $page = $this->actingAs($this->admin())->getJson(route('outreach.leads.aiProgress'))->assertOk()->json('data');
        $this->assertStringStartsWith('SPEND_CAP: Paused - the AI research used its budget of US$20.00 for Dec 15 to Jan 14. It carries on by itself on Jan 15', $page['waiting']);

        $meter = $this->getJson(route('outreach.spend'))->assertOk()->json('data.research');
        $this->assertTrue($meter['blocked']);
        $this->assertSame('Dec 15 to Jan 14', $meter['cycle']);
        $this->assertSame('Jan 15', $meter['resetsOn']);
        $this->assertSame(26, $meter['daysLeft']);
        $this->assertSame(2, $meter['waiting']);
        $this->assertEqualsWithDelta(20.0208, $meter['usd'], 0.0001);

        // Still the 14th: nothing. From the 15th the waiting leads go on by themselves.
        $this->travelTo(Carbon::parse('2027-01-14 23:50', 'Asia/Manila'));
        Artisan::call('outreach:ai-search', ['--seconds' => 30]);
        $this->assertSame(2, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)->count());

        $this->travelTo(Carbon::parse('2027-01-15 00:01', 'Asia/Manila'));
        Artisan::call('outreach:ai-search', ['--seconds' => 30]);
        $this->assertSame(0, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)->count());
        $this->assertSame(4, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_FOUND)->count());
    }

    public function test_raising_the_budget_or_moving_the_day_takes_effect_at_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Asia/Manila'));
        $settings = $this->claude(['aiResearchBudgetUsd' => 20]);
        $this->spent('2026-12-16 09:00', 25);
        $this->assertTrue((new SpendGuard($settings))->researchBlocked());

        $this->actingAs($this->admin())->postJson(route('outreach.settings.save'), $this->formFields(['aiResearchBudgetUsd' => '150', 'aiResearchResetDay' => '15']))
            ->assertOk();
        $this->assertFalse((new SpendGuard(OutreachSetting::first()))->researchBlocked());

        // From the 18th on nothing was spent yet, so even a small budget is open.
        $this->postJson(route('outreach.settings.save'), $this->formFields(['aiResearchBudgetUsd' => '20', 'aiResearchResetDay' => '18']))->assertOk();
        $saved = OutreachSetting::first();
        $this->assertSame(18, $saved->aiResearchResetDay);
        $this->assertFalse((new SpendGuard($saved))->researchBlocked());

        // Blank takes the budget away; a day that some months do not have is refused.
        $this->postJson(route('outreach.settings.save'), $this->formFields(['aiResearchBudgetUsd' => '']))->assertOk();
        $this->assertNull(OutreachSetting::first()->aiResearchBudgetUsd);
        $this->assertSame(18, OutreachSetting::first()->aiResearchResetDay);
        $this->postJson(route('outreach.settings.save'), $this->formFields(['aiResearchResetDay' => '31']))
            ->assertStatus(422)->assertJsonPath('message', 'The day the research budget starts again must be from 1 to 28.');

        $this->get(route('outreach.settings', ['tab' => 'spending']))->assertOk()
            ->assertSee('AI research budget')->assertSee('name="aiResearchBudgetUsd"', false)->assertSee('name="aiResearchResetDay"', false);
    }

    public function test_the_budget_and_the_ai_limit_do_not_stop_each_other(): void
    {
        $settings = $this->claude(['aiMonthlyLimitPhp' => 100]);
        $userId = $this->admin()->id;

        // $50 of research is far over the PHP 100 limit, and counts only in its own budget.
        $this->spent('2026-12-01 09:00', 50);
        $guard = new SpendGuard($settings);
        $this->assertFalse($guard->aiBlocked());
        $this->assertFalse($guard->researchBlocked());
        $this->assertEqualsWithDelta(0.0, $guard->status()['ai']['usd'], 0.000001);

        // The other AI work reaching its limit leaves the research alone.
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'claude-opus-5-5', 1, 1000000, 0);
        $this->assertTrue($guard->aiBlocked());
        $this->assertFalse($guard->researchBlocked());

        // And a research budget that is used up leaves the other AI work alone.
        $settings->update(['aiMonthlyLimitPhp' => null, 'aiResearchBudgetUsd' => 50]);
        $guard = new SpendGuard($settings->fresh());
        $this->assertTrue($guard->researchBlocked());
        $this->assertFalse($guard->aiBlocked());
        Http::fake(['api.anthropic.com/*' => Http::response(['model' => 'claude-opus-5-5', 'content' => [['type' => 'text', 'text' => 'OK']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]])]);
        $this->assertSame('OK', (new LlmService($settings->fresh()))->complete('System', 'User'));
    }

    public function test_without_a_budget_the_research_counts_in_the_ai_limit_as_before(): void
    {
        $settings = $this->claude(['aiResearchBudgetUsd' => null, 'aiMonthlyLimitPhp' => 100]);
        $this->spent('2026-12-01 09:00', 5);

        $guard = new SpendGuard($settings);
        $this->assertTrue($guard->aiBlocked());
        $this->assertTrue($guard->researchBlocked());
        $this->assertStringContainsString('AI spending this month reached its limit of PHP 100.00', $guard->reason(SpendGuard::RESEARCH));
        $this->assertNull($guard->status()['research']['budgetUsd']);
        $this->assertFalse($guard->status()['ai']['withoutResearch']);
    }

    public function test_the_meter_says_how_many_leads_the_rest_still_pays_for(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Asia/Manila'));
        $this->claude();
        $this->spent('2026-12-16 09:00', 79.20);
        $this->queued(1);

        $meter = $this->actingAs($this->admin())->getJson(route('outreach.spend'))->assertOk()->json('data.research');
        $this->assertFalse($meter['blocked']);
        $this->assertEqualsWithDelta(70.80, $meter['leftUsd'], 0.001);
        $this->assertSame(2000, $meter['leadsLeft'], '$70.80 at $0.0354 a lead');
        $this->assertSame(1, $meter['waiting']);
        $this->assertTrue($meter['on']);

        $preview = $this->postJson(route('outreach.leads.enrichBatch'))->assertOk()->json('data');
        $this->assertEquals(150, $preview['research']['budgetUsd']);
        $this->assertSame(2000, $preview['research']['leadsLeft']);
        $this->assertFalse($preview['aiBlocked']);
    }

    public function test_no_credits_left_at_anthropic_keeps_the_leads_waiting(): void
    {
        $this->claude();
        $this->queued(1);
        $this->queued(2);

        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => [
            'type' => 'invalid_request_error',
            'message' => 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.',
        ]], 400)]);

        Artisan::call('outreach:ai-search', ['--seconds' => 30]);

        $this->assertSame(2, OutreachLead::where('aiSearchStatus', OutreachLead::AI_SEARCH_QUEUED)->count(), 'nothing is marked failed');
        Http::assertSentCount(1);
        $waiting = $this->actingAs($this->admin())->getJson(route('outreach.leads.aiProgress'))->assertOk()->json('data.waiting');
        $this->assertStringContainsString('credit balance is too low', $waiting);
        $this->assertStringContainsString('carries on by itself', $waiting);
    }

    public function test_spend_metered_before_the_budget_existed_is_told_apart_by_its_web_searches(): void
    {
        $userId = $this->admin()->id;
        $this->claude();
        $row = fn (string $day, string $api, string $model) => [
            'usersId' => $userId, 'usageDate' => $day, 'api' => $api, 'model' => $model, 'purpose' => '', 'isEstimate' => false,
            'calls' => 10, 'inputTokens' => 1000, 'outputTokens' => 100, 'delete_status' => 'active',
        ];
        DB::table('outreach_api_usage')->insert([
            $row('2026-11-20', 'llm', 'claude-haiku-5-5'),
            $row('2026-11-20', 'ai_web_search', 'claude-haiku-5-5'),
            $row('2026-11-20', 'llm', 'claude-opus-5-5'),
            $row('2026-11-21', 'llm', 'claude-haiku-5-5'),
            $row('2026-11-21', 'places_text_search', ''),
        ]);

        // The table as it was before: no purpose, the old key.
        Schema::table('outreach_api_usage', fn ($table) => $table->dropUnique('outreach_api_usage_purpose_unique'));
        Schema::table('outreach_api_usage', fn ($table) => $table->dropColumn('purpose'));
        Schema::table('outreach_api_usage', fn ($table) => $table->unique(['usersId', 'usageDate', 'api', 'model', 'isEstimate'], 'outreach_api_usage_day_unique'));

        (require base_path('app/Modules/OutreachEngine/Database/Migrations/2026_12_20_400000_ai_research_budget.php'))->up();

        $this->assertSame(
            ['2026-11-20 ai_web_search claude-haiku-5-5', '2026-11-20 llm claude-haiku-5-5'],
            DB::table('outreach_api_usage')->where('purpose', 'research')->orderBy('api')->get()
                ->map(fn ($r) => substr($r->usageDate, 0, 10) . ' ' . $r->api . ' ' . $r->model)->all()
        );

        // The same day's research and other work now keep separate rows.
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'claude-haiku-5-5', 1, 10, 1);
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'claude-haiku-5-5', 1, 10, 1, OutreachApiUsage::PURPOSE_RESEARCH);
        ApiUsageService::record($userId, OutreachApiUsage::API_LLM, 'claude-haiku-5-5', 1, 10, 1, OutreachApiUsage::PURPOSE_RESEARCH);
        $this->assertSame([1, 2], DB::table('outreach_api_usage')->where('usageDate', 'like', '2026-12-01%')->orderBy('purpose')->pluck('calls')->map(fn ($n) => (int) $n)->all());
    }
}
