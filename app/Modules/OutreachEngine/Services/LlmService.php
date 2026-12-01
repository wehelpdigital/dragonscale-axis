<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * One provider-agnostic door to Claude / OpenAI / Gemini for the whole module.
 *
 * The wire formats mirror App\Services\AniSenso\CommunityAiAnswerService, which is
 * already proven against these three APIs in this codebase - only the settings
 * source and the failure contract differ.
 *
 * Failure contract: this service NEVER throws. Every caller runs inside cron (email
 * discovery, template rephrasing) where a provider outage must degrade the feature,
 * not abort the run - so complete() returns '' and completeJson() returns [], and
 * the caller falls back to its non-AI path.
 */
class LlmService
{
    /**
     * Model used when the user left llmModel blank, per provider.
     *
     * The Claude default used to be claude-sonnet-4-20250514, which Anthropic retired
     * on 2026-06-15: every call then came back 404 and the test said "no answer".
     */
    const DEFAULT_MODELS = [
        OutreachSetting::PROVIDER_CLAUDE => 'claude-opus-5-5',
        OutreachSetting::PROVIDER_OPENAI => 'gpt-4o-mini',
        OutreachSetting::PROVIDER_GEMINI => 'gemini-2.0-flash',
    ];

    /** Seconds to wait on a provider. Generous: these are cron calls, not page loads. */
    const TIMEOUT_SECONDS = 60;

    /** Low temperature for completeJson() - JSON answers want determinism, not flair. */
    const JSON_TEMPERATURE = 0.2;

    /**
     * Floor for Claude's max_tokens. Current Claude models think before answering and
     * the thinking counts against max_tokens, so a 16- or 200-token cap can be spent
     * before any answer is written. Only generated tokens are billed, so a higher
     * ceiling costs nothing by itself.
     */
    const CLAUDE_MIN_MAX_TOKENS = 4096;

    /**
     * Claude models that take the server-side refusal fallback: if a safety check
     * declines the request, Anthropic re-runs it on a fallback model in the same call.
     */
    const CLAUDE_FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    const CLAUDE_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    protected OutreachSetting $settings;

    /** Why the last complete() call came back empty, for the settings test to show. */
    protected ?string $lastError = null;

    /** Did the last complete() stop at the month's AI spending limit (not a fault)? */
    protected bool $spendCapped = false;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Do we have both a provider and a key?
     */
    public function isConfigured(): bool
    {
        return $this->settings->hasLlm();
    }

    /**
     * The provider to call. An unknown value in the column falls back to the same
     * default the migration uses, so a hand-edited row can never reach a match arm
     * that does not exist.
     */
    public function provider(): string
    {
        $provider = (string) $this->settings->llmProvider;

        return array_key_exists($provider, self::DEFAULT_MODELS)
            ? $provider
            : OutreachSetting::PROVIDER_GEMINI;
    }

    /**
     * The model id to send, honouring the user's override.
     */
    public function model(): string
    {
        $model = trim((string) $this->settings->llmModel);

        return $model !== '' ? $model : self::DEFAULT_MODELS[$this->provider()];
    }

    /**
     * Why the last complete() came back empty, in the provider's own words
     * (for example "model: x was not found"), or null when it did not fail.
     */
    public function lastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * True when the last complete() was not sent because the month's AI spending
     * limit is reached. Callers should leave their work waiting, not mark it failed.
     */
    public function spendCapped(): bool
    {
        return $this->spendCapped;
    }

    /**
     * Free-text completion. Returns '' on any failure - never throws.
     * The reason for a failure is kept for lastError().
     */
    public function complete(string $system, string $user, int $maxTokens = 600, float $temperature = 0.7): string
    {
        $this->lastError = null;
        $this->spendCapped = false;

        if (!$this->isConfigured()) {
            $this->lastError = 'No AI provider or API key is saved.';
            Log::warning('[OutreachEngine] LLM call skipped: no provider or key configured.', [
                'usersId' => $this->settings->usersId,
            ]);
            return '';
        }

        // The accessor decrypts; a rotated APP_KEY makes it null rather than throwing.
        $key = trim((string) $this->settings->llmApiKey);
        if ($key === '') {
            $this->lastError = 'The saved API key could not be read on this server. Paste it again and save.';
            Log::warning('[OutreachEngine] LLM call skipped: the stored key could not be read on this server.', [
                'usersId' => $this->settings->usersId,
            ]);
            return '';
        }

        $guard = new SpendGuard($this->settings);
        if ($guard->aiBlocked()) {
            $this->spendCapped = true;
            $this->lastError = $guard->reason(SpendGuard::AI);

            return '';
        }

        $provider = $this->provider();
        $model = $this->model();
        $maxTokens = max(1, $maxTokens);

        try {
            $text = match ($provider) {
                OutreachSetting::PROVIDER_OPENAI => $this->askOpenAi($key, $model, $system, $user, $maxTokens, $temperature),
                OutreachSetting::PROVIDER_CLAUDE => $this->askClaude($key, $model, $system, $user, $maxTokens, $temperature),
                default => $this->askGemini($key, $model, $system, $user, $maxTokens, $temperature),
            };
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            Log::error('[OutreachEngine] LLM completion failed: ' . $e->getMessage(), [
                'usersId' => $this->settings->usersId,
                'provider' => $provider,
                'model' => $model,
            ]);
            return '';
        }

        return trim($text);
    }

    /**
     * Completion parsed as JSON. Returns [] on any failure - never throws.
     * Markdown fences and any prose the model wrapped the object in are stripped first.
     */
    public function completeJson(string $system, string $user, int $maxTokens = 600): array
    {
        $raw = $this->complete($system, $user, $maxTokens, self::JSON_TEMPERATURE);

        if (trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($this->stripJsonFences($raw), true);

        if (!is_array($decoded)) {
            Log::warning('[OutreachEngine] LLM returned unparseable JSON.', [
                'usersId' => $this->settings->usersId,
                'provider' => $this->provider(),
                // Truncated: a runaway answer must not bloat the log file.
                'raw' => mb_substr($raw, 0, 500),
            ]);
            return [];
        }

        return $decoded;
    }

    /**
     * Pull the JSON out of whatever the model actually said.
     *
     * Handles ```json fences, bare ``` fences, and the very common
     * "Sure! Here is the JSON: {...}" preamble by keeping the outermost
     * brace/bracket pair, whichever opens first.
     */
    protected function stripJsonFences(string $raw): string
    {
        $text = trim($raw);

        if (preg_match('/```(?:json)?\s*(.+?)\s*```/is', $text, $matches)) {
            $text = trim($matches[1]);
        } else {
            // An unterminated fence - the model hit the token cap mid-answer.
            $text = trim((string) preg_replace('/^```(?:json)?\s*/i', '', $text));
            $text = trim((string) preg_replace('/\s*```$/', '', $text));
        }

        $candidates = [];

        $objectStart = strpos($text, '{');
        $objectEnd = strrpos($text, '}');
        if ($objectStart !== false && $objectEnd !== false && $objectEnd > $objectStart) {
            $candidates[$objectStart] = substr($text, $objectStart, $objectEnd - $objectStart + 1);
        }

        $arrayStart = strpos($text, '[');
        $arrayEnd = strrpos($text, ']');
        if ($arrayStart !== false && $arrayEnd !== false && $arrayEnd > $arrayStart) {
            $candidates[$arrayStart] = substr($text, $arrayStart, $arrayEnd - $arrayStart + 1);
        }

        if (!empty($candidates)) {
            ksort($candidates);
            return trim((string) reset($candidates));
        }

        return $text;
    }

    /**
     * Anthropic Messages API.
     *
     * No temperature: current Claude models reject it ("`temperature` is deprecated
     * for this model", HTTP 400), so $temp is not sent. The answer is every text
     * block joined: a thinking or fallback block can come first, so content.0 is
     * not always the text.
     */
    protected function askClaude(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $headers = [
            'x-api-key' => $key,
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ];

        $body = [
            'model' => $model,
            'max_tokens' => max($max, self::CLAUDE_MIN_MAX_TOKENS),
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];

        // Email lookups, categorising and rephrasing are short, simple jobs: low effort
        // keeps the thinking (and the bill) small. Older models reject the parameter.
        if ($this->claudeAcceptsEffort($model)) {
            $body['output_config'] = ['effort' => 'low'];
        }

        if (in_array($model, self::CLAUDE_FALLBACK_MODELS, true)) {
            $headers['anthropic-beta'] = self::CLAUDE_FALLBACK_BETA;
            $body['fallbacks'] = 'default';
        }

        $res = Http::withHeaders($headers)
            ->timeout(self::TIMEOUT_SECONDS)
            ->post('https://api.anthropic.com/v1/messages', $body);

        if (!$res->successful()) {
            throw new \RuntimeException('Claude refused the request (HTTP ' . $res->status() . '): ' . $this->providerErrorMessage($res));
        }

        $json = (array) $res->json();

        // Metered before the refusal and token-limit checks: both still bill tokens.
        $this->meterClaude($json, $model);

        $text = collect((array) ($json['content'] ?? []))->where('type', 'text')->pluck('text')->implode('');
        $stop = (string) ($json['stop_reason'] ?? '');

        if ($stop === 'refusal') {
            throw new \RuntimeException('Claude declined to answer this request'
                . (data_get($json, 'stop_details.explanation') ? ': ' . data_get($json, 'stop_details.explanation') : '.'));
        }

        if (trim($text) === '' && $stop === 'max_tokens') {
            throw new \RuntimeException('Claude used up its ' . $body['max_tokens'] . '-token limit before writing an answer.');
        }

        return $text;
    }

    /**
     * Record what this Claude answer bills.
     *
     * With a refusal fallback, usage.iterations lists every attempt with its own
     * tokens and the top-level usage covers only the last, so the attempts are
     * metered one by one, each at the model that ran it. Thinking tokens are
     * already inside output_tokens.
     */
    protected function meterClaude(array $json, string $requested): void
    {
        $usage = (array) ($json['usage'] ?? []);
        $served = trim((string) ($json['model'] ?? '')) ?: $requested;

        $attempts = isset($usage['iterations']) && is_array($usage['iterations']) && $usage['iterations'] !== []
            ? $usage['iterations']
            : [$usage];

        foreach ($attempts as $attempt) {
            if (!is_array($attempt)) {
                continue;
            }

            $input = (int) ($attempt['input_tokens'] ?? 0)
                + (int) ($attempt['cache_creation_input_tokens'] ?? 0)
                + (int) ($attempt['cache_read_input_tokens'] ?? 0);

            $this->meter(
                trim((string) ($attempt['model'] ?? '')) ?: $served,
                $input,
                (int) ($attempt['output_tokens'] ?? 0)
            );
        }
    }

    /**
     * One billed AI call on the usage meter.
     */
    protected function meter(string $model, int $inputTokens, int $outputTokens): void
    {
        ApiUsageService::record(
            (int) $this->settings->usersId,
            OutreachApiUsage::API_LLM,
            $model,
            1,
            $inputTokens,
            $outputTokens
        );
    }

    /**
     * Does this Claude model take output_config.effort? Claude 4.5 Opus, 4.6 and every
     * 5-generation model do; Haiku 4.5 and Sonnet 4.5 answer 400. Anything unrecognised
     * gets no effort, which is always accepted.
     */
    protected function claudeAcceptsEffort(string $model): bool
    {
        return (bool) preg_match(
            '/^claude-(fable|mythos)-|^claude-(opus|sonnet|haiku)-([5-9]|[1-9]\d)(\D|$)|^claude-opus-4-[5-9]|^claude-sonnet-4-6/',
            $model
        );
    }

    /**
     * The provider's own error message ("model: x was not found ..."), falling back
     * to the start of the raw body. All three providers put it at error.message.
     */
    protected function providerErrorMessage(\Illuminate\Http\Client\Response $res): string
    {
        $message = data_get($res->json(), 'error.message');

        return is_string($message) && trim($message) !== ''
            ? mb_substr(trim($message), 0, 500)
            : mb_substr(trim($res->body()), 0, 500);
    }

    /**
     * OpenAI Chat Completions API.
     */
    protected function askOpenAi(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $res = Http::withToken($key)->timeout(self::TIMEOUT_SECONDS)->post('https://api.openai.com/v1/chat/completions', [
            'model' => $model,
            'max_tokens' => $max,
            'temperature' => $temp,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ]);

        if (!$res->successful()) {
            throw new \RuntimeException('OpenAI refused the request (HTTP ' . $res->status() . '): ' . $this->providerErrorMessage($res));
        }

        $this->meter(
            trim((string) data_get($res->json(), 'model', '')) ?: $model,
            (int) data_get($res->json(), 'usage.prompt_tokens', 0),
            (int) data_get($res->json(), 'usage.completion_tokens', 0)
        );

        return (string) data_get($res->json(), 'choices.0.message.content', '');
    }

    /**
     * Google Gemini generateContent API. The key rides in the query string.
     */
    protected function askGemini(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':generateContent?key=' . urlencode($key);

        $res = Http::timeout(self::TIMEOUT_SECONDS)->post($url, [
            'system_instruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            'generationConfig' => ['maxOutputTokens' => $max, 'temperature' => $temp],
        ]);

        if (!$res->successful()) {
            throw new \RuntimeException('Gemini refused the request (HTTP ' . $res->status() . '): ' . $this->providerErrorMessage($res));
        }

        // Gemini bills its thinking tokens as output but counts them separately.
        $this->meter(
            trim((string) data_get($res->json(), 'modelVersion', '')) ?: $model,
            (int) data_get($res->json(), 'usageMetadata.promptTokenCount', 0),
            (int) data_get($res->json(), 'usageMetadata.candidatesTokenCount', 0)
                + (int) data_get($res->json(), 'usageMetadata.thoughtsTokenCount', 0)
        );

        return (string) data_get($res->json(), 'candidates.0.content.parts.0.text', '');
    }
}
