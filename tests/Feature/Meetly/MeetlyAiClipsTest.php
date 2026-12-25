<?php

namespace Tests\Feature\Meetly;

use App\Services\Meetly\MeetlySettings;

/**
 * AI clips in Meetly's video editor: Meetly > Settings saves the Claude model, its
 * budget per credit cycle, the renew day and the Gemini model after it; GET /site
 * hands them to Meetly; POST /ai-usage keeps what Meetly says it spent, for the
 * Settings page.
 */
class MeetlyAiClipsTest extends MeetlyTestCase
{
    private function usage(array $over = []): array
    {
        return array_replace_recursive([
            'cycle' => ['from' => '2026-12-15T00:00:00+08:00', 'until' => '2027-01-15T00:00:00+08:00'],
            'claude' => ['usd' => 3.456789, 'calls' => 41, 'failed' => 2, 'inputTokens' => 120000, 'outputTokens' => 30000],
            'gemini' => ['usd' => 0.0125, 'calls' => 6, 'failed' => 0, 'inputTokens' => 20000, 'outputTokens' => 3000],
            'keys' => ['claude' => true, 'gemini' => false],
            'minutes' => 95,
            'runs' => 4,
            'claudeOff' => null,
        ], $over);
    }

    public function test_the_site_hands_meetly_the_ai_defaults_then_the_saved_settings(): void
    {
        $this->assertSame(['enabled' => true, 'claudeModel' => 'claude-opus-5-6', 'claudeBudgetUsd' => null, 'renewDay' => 15, 'geminiModel' => 'gemini-flash-latest'],
            $this->signedGet('/api/meetly/v1/site')->assertOk()->json('data.ai'));

        $this->actingAs($this->admin())->post(route('meetly-settings.ai'), [
            'enabled' => '1', 'claudeModel' => ' Claude-Sonnet-5-6 ', 'claudeBudgetUsd' => '25.505', 'renewDay' => 3, 'geminiModel' => 'gemini-3-flash',
        ])->assertRedirect(route('meetly-settings.index').'#ai')->assertSessionHas('success');

        $this->assertSame(['enabled' => true, 'claudeModel' => 'claude-sonnet-5-6', 'claudeBudgetUsd' => 25.51, 'renewDay' => 3, 'geminiModel' => 'gemini-3-flash'],
            $this->signedGet('/api/meetly/v1/site')->json('data.ai'));
    }

    public function test_a_blank_budget_is_no_limit_and_zero_is_gemini_only(): void
    {
        $admin = $this->admin();
        $save = fn (array $over) => $this->actingAs($admin)->post(route('meetly-settings.ai'), $over + ['claudeModel' => 'claude-opus-5-6', 'renewDay' => 15, 'geminiModel' => 'gemini-flash-latest']);

        $save(['claudeBudgetUsd' => '0'])->assertSessionHas('success');
        $this->assertSame(0.0, MeetlySettings::ai()['claudeBudgetUsd']);
        // switched off: the checkbox is not sent
        $this->assertFalse(MeetlySettings::ai()['enabled']);

        $save(['enabled' => '1', 'claudeBudgetUsd' => ''])->assertSessionHas('success');
        $this->assertNull(MeetlySettings::ai()['claudeBudgetUsd']);
        $this->assertTrue(MeetlySettings::ai()['enabled']);
    }

    public function test_settings_refuse_a_wrong_model_day_or_budget(): void
    {
        $admin = $this->admin();
        $good = ['enabled' => '1', 'claudeModel' => 'claude-opus-5-6', 'claudeBudgetUsd' => '10', 'renewDay' => 15, 'geminiModel' => 'gemini-flash-latest'];

        foreach ([
            ['claudeModel' => 'gpt-5', 'The Claude model starts with claude-, like claude-opus-5-6.'],
            ['claudeModel' => 'claude-opus 5', 'The Claude model is letters, digits, dots and dashes, like claude-opus-5-6.'],
            ['geminiModel' => 'claude-opus-5-6', 'The Gemini model starts with gemini-, like gemini-flash-latest.'],
            ['renewDay' => 31, 'The Claude credits renew on a day from 1 to 28.'],
            ['claudeBudgetUsd' => '-1', 'The Claude budget is an amount in US dollars, 0 or more (blank: no limit of its own).'],
        ] as $case) {
            $message = array_pop($case);
            $this->actingAs($admin)->post(route('meetly-settings.ai'), $case + $good)->assertSessionHas('error', $message);
        }
        $this->assertSame(MeetlySettings::AI_DEFAULTS, MeetlySettings::ai());
    }

    public function test_meetly_reports_its_ai_spending_and_settings_show_it(): void
    {
        $this->signedJson('POST', '/api/meetly/v1/ai-usage', $this->usage())->assertOk()->assertExactJson(['data' => ['saved' => true]]);

        $kept = MeetlySettings::aiUsage();
        $this->assertSame(3.456789, $kept['claude']['usd']);
        $this->assertSame(41, $kept['claude']['calls']);
        $this->assertSame(['claude' => true, 'gemini' => false], $kept['keys']);
        $this->assertSame(95, $kept['minutes']);
        $this->assertNotEmpty($kept['receivedAt']);

        MeetlySettings::saveAi(['claudeBudgetUsd' => 3.0]);
        $this->actingAs($this->admin())->get(route('meetly-settings.index'))->assertOk()
            ->assertSeeText('AI clips')
            ->assertSeeText('US$3.46 of US$3.00')
            ->assertSeeText('budget used: Gemini now')
            ->assertSeeText('95 min in 4 runs')
            ->assertSeeText('set in Meetly');
    }

    public function test_a_report_with_the_wrong_shape_is_refused_and_unsigned_ones_never_land(): void
    {
        $this->signedJson('POST', '/api/meetly/v1/ai-usage', $this->usage(['claude' => ['usd' => 'lots']]))->assertStatus(422);
        $bad = $this->usage();
        unset($bad['keys']);
        $this->signedJson('POST', '/api/meetly/v1/ai-usage', $bad)->assertStatus(422);
        $this->postJson('/api/meetly/v1/ai-usage', $this->usage())->assertStatus(401);

        $this->assertNull(MeetlySettings::aiUsage());
    }

    public function test_the_settings_page_waits_for_the_first_report(): void
    {
        $this->actingAs($this->admin())->get(route('meetly-settings.index'))->assertOk()
            ->assertSeeText('Meetly has not reported yet.')
            ->assertSee('claude-opus-5-6');
    }
}
