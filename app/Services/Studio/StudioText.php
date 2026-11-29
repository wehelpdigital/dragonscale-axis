<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Words written by AI for the Studio: trivia ideas for the editor's text
 * cards and captions for the scheduler. The provider is Studio > Settings'
 * "text" choice (Claude, GPT or Gemini); the wire formats are the ones the
 * LinkedIn module's LinkedinAi already uses.
 */
class StudioText
{
    private const TIMEOUT = 60;

    public static function provider(): ?string
    {
        $chosen = StudioSetting::get('ai.text.provider');
        foreach (array_filter([$chosen, 'claude', 'openai', 'gemini']) as $p) {
            if (StudioAi::key($p)) {
                return $p;
            }
        }

        return null;
    }

    public static function available(): bool
    {
        return self::provider() !== null;
    }

    /** Six trivia items: [{body, answer}] with *highlights*. */
    public static function trivia(string $topic, ?StudioBrand $brand = null): array
    {
        $system = 'You write short trivia for social media videos (TikTok, Reels, Shorts) where a person talks while the trivia pops up on screen.'
            . ($brand ? "\nThe brand: " . $brand->name . '. ' . trim((string) $brand->description) : '')
            . "\nRules: each item is ONE surprising, TRUE, checkable fact or question, at most 140 characters. Wrap the one or two key words in *stars* (they are highlighted). If it is a question, give the answer in at most 60 characters; if it is a fact, the answer is empty. No hashtags, no emoji. Write in the language of the topic. Never invent numbers you are not sure of."
            . "\nAnswer ONLY with JSON: [{\"body\": \"...\", \"answer\": \"...\"}] with exactly 6 items.";
        $text = self::complete($system, 'Topic: ' . trim($topic), 900, 0.8);
        $json = self::json($text);
        $out = [];
        foreach ((array) $json as $row) {
            $body = trim((string) ($row['body'] ?? ''));
            if ($body !== '') {
                $out[] = ['body' => mb_substr($body, 0, 220), 'answer' => mb_substr(trim((string) ($row['answer'] ?? '')), 0, 120)];
            }
        }
        if (! $out) {
            throw new RuntimeException('The AI did not give usable trivia. Try a clearer topic.');
        }

        return array_slice($out, 0, 8);
    }

    /** A caption for a post on $platforms, in the brand's voice, with a few hashtags. */
    public static function caption(string $about, ?StudioBrand $brand, array $platforms): string
    {
        $limit = 2200;
        foreach ($platforms as $p) {
            $limit = min($limit, (int) config('studio.platforms.' . $p . '.captionMax', 2200));
        }
        $system = 'You write social media captions for short videos and photos.'
            . ($brand ? "\nThe brand: " . $brand->name . '. ' . trim((string) $brand->description) . ($brand->defaultHashtags ? "\nIts usual hashtags: " . $brand->defaultHashtags : '') : '')
            . "\nPlain text. A hook in the first line, one or two short lines after, a clear call to action, then 3 to 6 relevant hashtags on the last line. At most " . min($limit, 600) . ' characters in all. Never invent facts the brief does not give. Answer with the caption only.';
        $text = trim(self::complete($system, 'What the post is about: ' . trim($about) . "\nPlatforms: " . implode(', ', $platforms), 500, 0.8));
        $text = trim((string) preg_replace('/^"(.*)"$/su', '$1', $text));

        return mb_substr(str_replace(['**', '__'], '', $text), 0, $limit);
    }

    public static function complete(string $system, string $user, int $max, float $temp): string
    {
        $provider = self::provider();
        if (! $provider) {
            throw new RuntimeException('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
        }
        $key = (string) StudioAi::key($provider);
        $model = StudioSetting::get('ai.text.model') ?: (string) config('studio.ai.text_default_models.' . $provider);
        if ($provider === 'claude') {
            $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->timeout(self::TIMEOUT)->post('https://api.anthropic.com/v1/messages', [
                'model' => $model, 'max_tokens' => $max, 'temperature' => $temp, 'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ]);
            $text = collect((array) $res->json('content', []))->where('type', 'text')->pluck('text')->implode("\n");
        } elseif ($provider === 'openai') {
            $res = Http::withToken($key)->timeout(self::TIMEOUT)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model, 'max_tokens' => $max, 'temperature' => $temp,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            ]);
            $text = (string) $res->json('choices.0.message.content', '');
        } else {
            $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(self::TIMEOUT)->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
                'generationConfig' => ['maxOutputTokens' => $max, 'temperature' => $temp],
            ]);
            $text = (string) $res->json('candidates.0.content.parts.0.text', '');
        }
        if (! $res->successful()) {
            throw new RuntimeException(ucfirst($provider) . ' answered ' . $res->status() . ': ' . mb_substr((string) ($res->json('error.message') ?: $res->body()), 0, 200));
        }
        if (trim($text) === '') {
            throw new RuntimeException('The AI answered with nothing. Try again.');
        }

        return $text;
    }

    /** The JSON in an answer that may wrap it in ```json fences or a sentence. */
    public static function json(string $text)
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $start = strpos($text, '[');
        $end = strrpos($text, ']');
        if ($start !== false && $end !== false && $end > $start) {
            $text = substr($text, $start, $end - $start + 1);
        }

        return json_decode($text, true);
    }
}
