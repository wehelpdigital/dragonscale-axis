<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Services\Studio\StudioAi;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Claude for SEO Manager: the check's plain-English findings and "what to do" list, and the
 * new titles / descriptions the Approve button applies. The key saved in SEO Manager >
 * Settings comes first; without it, the Claude key saved in Studio > Settings (or the AI
 * settings it falls back to), then Lead Finder's. source() says which one was used.
 *
 * Same wire format as the rest of DS AXIS (raw HTTP to the Messages API, as LlmService and
 * StudioText do): structured output (output_config.format, a JSON schema), adaptive
 * thinking with an effort level, and the server-side refusal fallback.
 */
final class SeoAi
{
    const API = 'https://api.anthropic.com/v1/messages';
    const TIMEOUT = 150;
    const FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];
    const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    private ?string $key;
    private ?string $source;
    private string $model;
    private string $effort;

    public function __construct(SeoSetting $settings)
    {
        [$this->key, $this->source] = self::findKey($settings);
        $this->model = $settings->model();
        $this->effort = $settings->effort();
    }

    /** [key, where it came from] - where in words for the page: "SEO Manager", "Studio", "Lead Finder". */
    public static function findKey(SeoSetting $settings): array
    {
        if ($k = $settings->aiKey()) {
            return [$k, 'SEO Manager'];
        }
        try {
            if (class_exists(StudioAi::class) && ($k = StudioAi::key('claude'))) {
                return [$k, 'Studio'];
            }
        } catch (\Throwable $e) {
            // Studio's tables may not be on this server
        }
        try {
            $lf = OutreachSetting::query()->where('usersId', $settings->usersId)->where('delete_status', 'active')->first();
            if ($lf && $lf->llmProvider === OutreachSetting::PROVIDER_CLAUDE && $lf->llmApiKey) {
                return [$lf->llmApiKey, 'Lead Finder'];
            }
        } catch (\Throwable $e) {
            // Lead Finder's tables may not be on this server
        }

        return [null, null];
    }

    public function ready(): bool
    {
        return $this->key !== null && $this->key !== '';
    }

    public function source(): ?string
    {
        return $this->source;
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * Ask for a JSON answer that fits $schema (a JSON Schema object). Throws a RuntimeException
     * in plain words when it can't (no key, HTTP error, refusal, cut off, not JSON).
     */
    public function json(string $system, string $user, array $schema, int $maxTokens = 16000, ?string $effort = null, int $timeout = self::TIMEOUT): array
    {
        if (!$this->ready()) {
            throw new RuntimeException('Add your Claude API key in SEO Manager > Settings first.');
        }
        $headers = ['x-api-key' => $this->key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'];
        $body = [
            'model' => $this->model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
            'output_config' => [
                'effort' => $effort ?: $this->effort,
                'format' => ['type' => 'json_schema', 'schema' => $schema],
            ],
        ];
        if (in_array($this->model, self::FALLBACK_MODELS, true)) {
            $headers['anthropic-beta'] = self::FALLBACK_BETA;
            $body['fallbacks'] = 'default';
        }

        $res = Http::withHeaders($headers)->timeout($timeout)->post(self::API, $body);
        if (!$res->successful()) {
            $msg = data_get($res->json(), 'error.message') ?: mb_substr(trim($res->body()), 0, 300);
            throw new RuntimeException('Claude answered HTTP ' . $res->status() . ': ' . $msg);
        }
        $json = (array) $res->json();
        $stop = (string) ($json['stop_reason'] ?? '');
        if ($stop === 'refusal') {
            throw new RuntimeException('Claude declined this request' . (data_get($json, 'stop_details.explanation') ? ': ' . data_get($json, 'stop_details.explanation') : '.'));
        }
        $text = collect((array) ($json['content'] ?? []))->where('type', 'text')->pluck('text')->implode('');
        if (trim($text) === '' && $stop === 'max_tokens') {
            throw new RuntimeException('Claude ran out of room (' . $maxTokens . ' tokens) before answering.');
        }
        $data = json_decode(self::stripFences($text), true);
        if (!is_array($data)) {
            throw new RuntimeException('Claude\'s answer was not the JSON asked for.');
        }

        return $data;
    }

    /** A one-line check that the key and model work (Settings > Test). */
    public function test(): string
    {
        $out = $this->json(
            'You check that an API key works. Answer with the JSON asked for.',
            'Say ok.',
            ['type' => 'object', 'properties' => ['ok' => ['type' => 'string']], 'required' => ['ok'], 'additionalProperties' => false],
            2000,
            'low'
        );

        return (string) ($out['ok'] ?? 'ok');
    }

    private static function stripFences(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $raw, $m)) {
            return $m[1];
        }
        $a = strpos($raw, '{');
        $b = strrpos($raw, '}');

        return $a !== false && $b !== false && $b > $a ? substr($raw, $a, $b - $a + 1) : $raw;
    }
}
