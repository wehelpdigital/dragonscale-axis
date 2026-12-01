<?php

namespace Tests\Feature\Outreach;

use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\LlmService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Lead Finder: the AI provider (Claude) answers the settings test and the cron jobs. */
class LeadFinderAiTest extends OutreachTestCase
{
    private function claudeSettings(array $over = [])
    {
        return $this->settings(array_merge([
            'llmProvider' => 'claude',
            'llmApiKey' => 'sk-ant-test-key',
            'llmModel' => null,
        ], $over));
    }

    public function test_the_ai_test_passes_with_claude_on_the_default_model(): void
    {
        $this->claudeSettings();

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'id' => 'msg_1',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-opus-5-5',
                // A thinking block can come before the text: the answer is not always content.0.
                'content' => [
                    ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
                    ['type' => 'text', 'text' => 'OK'],
                ],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => 30, 'output_tokens' => 4],
            ]),
        ]);

        $this->actingAs($this->admin())->postJson(route('outreach.settings.testLlm'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.model', 'claude-opus-5-5');

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-ant-test-key')
                && $request->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01')
                && $body['model'] === 'claude-opus-5-5'
                && !array_key_exists('temperature', $body)
                && $body['max_tokens'] >= LlmService::CLAUDE_MIN_MAX_TOKENS
                && $body['output_config'] === ['effort' => 'low']
                && $body['fallbacks'] === 'default';
        });

        $this->assertSame(OutreachSetting::STATUS_SUCCESS, OutreachSetting::query()->first()->lastTestStatus);
    }

    public function test_a_retired_model_is_named_in_the_test_result(): void
    {
        $this->claudeSettings(['llmModel' => 'claude-sonnet-4-20250514']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'type' => 'error',
                'error' => [
                    'type' => 'not_found_error',
                    'message' => 'model: claude-sonnet-4-20250514 was not found. It was retired on 2026-06-15.',
                ],
            ], 404),
        ]);

        $response = $this->actingAs($this->admin())->postJson(route('outreach.settings.testLlm'))
            ->assertOk()
            ->assertJsonPath('success', false);

        $this->assertStringContainsString('HTTP 404', $response->json('message'));
        $this->assertStringContainsString('It was retired on 2026-06-15', $response->json('message'));

        $saved = OutreachSetting::query()->first();
        $this->assertSame(OutreachSetting::STATUS_FAILED, $saved->lastTestStatus);
        $this->assertStringContainsString('was not found', (string) $saved->lastTestError);
    }

    public function test_an_older_claude_model_gets_neither_effort_nor_fallbacks(): void
    {
        $settings = $this->claudeSettings(['llmModel' => 'claude-haiku-4-5-20251001']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'text', 'text' => '{"email": "info@sunset1.example.ph"}']],
                'stop_reason' => 'end_turn',
            ]),
        ]);

        $answer = (new LlmService($settings))->completeJson('Find the email.', 'Page text', 200);
        $this->assertSame(['email' => 'info@sunset1.example.ph'], $answer);

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return !$request->hasHeader('anthropic-beta')
                && !array_key_exists('output_config', $body)
                && !array_key_exists('fallbacks', $body)
                && !array_key_exists('temperature', $body);
        });
    }

    public function test_a_reply_cut_off_before_any_text_reports_why(): void
    {
        $settings = $this->claudeSettings();

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']],
                'stop_reason' => 'max_tokens',
            ]),
        ]);

        $llm = new LlmService($settings);
        $this->assertSame('', $llm->complete('System', 'User', 16));
        $this->assertStringContainsString('token limit before writing an answer', (string) $llm->lastError());
    }
}
