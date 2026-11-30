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

    /** The words an image post's template can take. */
    public const POST_KEYS = ['label', 'headline', 'sub', 'body', 'cta', 'hashtags', 'points', 'number', 'quote', 'name', 'role', 'date', 'details'];

    /**
     * Words for an image post (the Post designer): every key of POST_KEYS, short
     * enough to sit on a picture. $template says which kind of post it is.
     */
    public static function post(string $topic, ?StudioBrand $brand, string $template = ''): array
    {
        $system = 'You write the words that go ON a social media image post (Instagram, Facebook, LinkedIn).'
            . ($brand ? "\nThe brand: " . $brand->name . '. ' . trim((string) $brand->description) . ($brand->defaultHashtags ? "\nIts usual hashtags: " . $brand->defaultHashtags : '') : '')
            . "\nPost style: " . ($template !== '' ? $template : 'general') . '.'
            . "\nRules: very short, punchy words that read at a glance. Wrap the one key word of the headline in *stars* (it is highlighted). Never invent facts, prices, dates or statistics the brief does not give: leave those keys empty instead. Write in the language of the brief."
            . "\nAnswer ONLY with JSON: {\"label\": \"2-3 words, e.g. NEW or TIP\", \"headline\": \"max 60 chars\", \"sub\": \"max 90 chars\", \"body\": \"max 160 chars\", \"cta\": \"max 22 chars, e.g. Learn more\", \"hashtags\": \"3-5 hashtags\", \"points\": [\"3 short items, max 55 chars each: tips, steps, checklist items, two poll answers, or a myth then the fact, whatever the post style needs\"], \"number\": \"a figure only if the brief gives one\", \"quote\": \"max 140 chars, only if the brief has one\", \"name\": \"\", \"role\": \"\", \"date\": \"only if given\", \"details\": \"only if given\"}";
        $text = self::complete($system, 'Brief: ' . trim($topic), 700, 0.7);
        $raw = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $raw, $m)) {
            $raw = trim($m[1]);
        }
        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        $json = ($start !== false && $end !== false) ? json_decode(substr($raw, $start, $end - $start + 1), true) : null;
        if (! is_array($json)) {
            throw new RuntimeException('The AI did not give usable words. Try a clearer brief.');
        }
        $out = [];
        foreach (self::POST_KEYS as $key) {
            $value = $json[$key] ?? '';
            if ($key === 'points') {
                $out[$key] = array_values(array_slice(array_filter(array_map(fn ($p) => mb_substr(trim((string) $p), 0, 90), (array) $value)), 0, 5));
            } else {
                $out[$key] = mb_substr(trim(is_array($value) ? implode(' ', $value) : (string) $value), 0, 240);
            }
        }

        return $out;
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
