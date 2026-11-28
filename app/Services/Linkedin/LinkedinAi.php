<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The module's AI: writes posts and comment replies with the provider set in
 * LinkedIn > Settings (Claude, GPT or Gemini). The wire formats are the ones
 * Lead Finder's LlmService already uses. Throws RuntimeException with a
 * message fit for the screen; callers decide what to do with it.
 */
class LinkedinAi
{
    private const TIMEOUT = 60;

    public function __construct(private LinkedinSetting $settings)
    {
    }

    public function available(): bool
    {
        return $this->settings->hasAi();
    }

    public function writePost(string $topic, string $tone = 'friendly', string $length = 'medium', string $draft = ''): string
    {
        $words = ['short' => 'about 60 to 100 words', 'medium' => 'about 120 to 200 words', 'long' => 'about 250 to 350 words'][$length] ?? 'about 120 to 200 words';
        $system = $this->voice() . "\n\nYou write LinkedIn posts for this person, in the first person. Plain text only: LinkedIn shows no markdown, so no asterisks, no headings, no bullet symbols other than simple dashes or emoji. Short paragraphs separated by a blank line. Open with a line that makes people stop scrolling. End with a question or a clear next step. Add at most three relevant hashtags on the last line. Never invent facts, numbers, clients or results that the brief does not give. Answer with the post text only.";
        $user = 'Write a ' . $tone . ' LinkedIn post, ' . $words . ".\n\nTopic / brief:\n" . trim($topic);
        if (trim($draft) !== '') {
            $user .= "\n\nImprove and finish this draft rather than starting over:\n" . trim($draft);
        }

        return LinkedinMerge::fit($this->clean($this->complete($system, $user, 1200, 0.8)), 3000);
    }

    public function replyToComment(LinkedinComment $comment, string $postText, ?string $instructions = null): string
    {
        $system = $this->voice() . "\n\nYou reply, as this person, to comments on their own LinkedIn post. One or two short sentences, under 50 words, warm and specific to what the commenter said. Use the commenter's first name once if it reads naturally. No hashtags. Use an emoji only if the commenter used one. Never promise anything, quote prices or invent facts beyond the instructions. Answer with the reply text only.";
        $user = "My post:\n" . mb_substr(trim($postText), 0, 1500)
            . "\n\nComment by " . ($comment->authorName ?: 'a LinkedIn member')
            . ($comment->authorHeadline ? ' (' . $comment->authorHeadline . ')' : '') . ":\n" . trim((string) $comment->body);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHow I want to answer:\n" . trim((string) $instructions);
        }

        return LinkedinMerge::fit($this->clean($this->complete($system, $user, 300, 0.7)), 1250);
    }

    /**
     * A comment on a target customer's post, or "SKIP" when the post is not
     * one to comment on (sensitive news, a job ad, nothing worth adding).
     */
    public function commentOnPost(\App\Models\LinkedinEngagement $e, ?string $instructions = null): string
    {
        $system = $this->voice() . "\n\nYou write, as this person, a comment on someone else's LinkedIn post: a potential customer they want to get to know. One to three sentences, 15 to 60 words, specific to what the post says: add a genuine thought, a short experience or a sincere question. Never generic praise (\"Great post!\", \"Thanks for sharing\"), never selling, no links, no hashtags, no @mentions, at most one emoji and only if it fits. Write in the post's language. If the post is about something sensitive (death, illness, layoffs, tragedy, politics, religion), is a job posting or an ad, or there is nothing meaningful to add, answer exactly SKIP. Otherwise answer with the comment text only.";
        $user = 'Post by ' . ($e->authorName ?: 'a LinkedIn member') . ($e->authorHeadline ? ' (' . $e->authorHeadline . ')' : '') . ":\n" . mb_substr(trim((string) $e->postText), 0, 2500);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHow I like to comment:\n" . trim((string) $instructions);
        }
        $text = $this->clean($this->complete($system, $user, 300, 0.8));
        if (preg_match('/^\W*SKIP\W*$/i', $text)) {
            return 'SKIP';
        }

        return LinkedinMerge::fit($text, 1250);
    }

    /** A one-line answer that proves the key and model work. */
    public function test(): string
    {
        return $this->clean($this->complete('You answer in one short sentence.', 'Say hello to the DS AXIS LinkedIn module.', 60, 0.2));
    }

    private function voice(): string
    {
        $name = $this->settings->myName();
        $voice = trim((string) $this->settings->aiVoice);

        return 'You are writing for ' . ($name !== '' ? $name : 'a business owner') . ' on LinkedIn.'
            . ($voice !== '' ? "\nAbout them and how they write:\n" . $voice : '');
    }

    /** Quotes or a "Here is your post:" line the model wrapped the answer in, taken off. */
    private function clean(string $text): string
    {
        $text = trim($text);
        $text = (string) preg_replace('/^(?:here(?:\'s| is)[^\n]*:\s*\n+)/i', '', $text);
        if (preg_match('/^"(.*)"$/su', $text, $m)) {
            $text = $m[1];
        }

        return trim(str_replace(['**', '__'], '', $text));
    }

    public function complete(string $system, string $user, int $maxTokens, float $temperature): string
    {
        if (! $this->available()) {
            throw new RuntimeException('Set up the AI provider and key in LinkedIn > Settings first.');
        }
        $key = (string) $this->settings->aiApiKey;
        $model = $this->settings->aiModelName();

        try {
            $text = match ((string) $this->settings->aiProvider) {
                'claude' => $this->askClaude($key, $model, $system, $user, $maxTokens, $temperature),
                'openai' => $this->askOpenAi($key, $model, $system, $user, $maxTokens, $temperature),
                default => $this->askGemini($key, $model, $system, $user, $maxTokens, $temperature),
            };
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new RuntimeException('The AI could not be reached: ' . mb_substr($e->getMessage(), 0, 200));
        }
        if (trim($text) === '') {
            throw new RuntimeException('The AI answered with nothing. Try again.');
        }

        return $text;
    }

    private function askClaude(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $res = Http::withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
            ->timeout(self::TIMEOUT)
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => $model,
                'max_tokens' => $max,
                'temperature' => $temp,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ]);
        $this->check($res, 'Claude', 'error.message');

        return collect((array) data_get($res->json(), 'content', []))->where('type', 'text')->pluck('text')->implode("\n");
    }

    private function askOpenAi(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $res = Http::withToken($key)->timeout(self::TIMEOUT)->post('https://api.openai.com/v1/chat/completions', [
            'model' => $model,
            'max_tokens' => $max,
            'temperature' => $temp,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ]);
        $this->check($res, 'OpenAI', 'error.message');

        return (string) data_get($res->json(), 'choices.0.message.content', '');
    }

    private function askGemini(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $res = Http::timeout(self::TIMEOUT)->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode($key), [
            'system_instruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            'generationConfig' => ['maxOutputTokens' => $max, 'temperature' => $temp],
        ]);
        $this->check($res, 'Gemini', 'error.message');

        return (string) data_get($res->json(), 'candidates.0.content.parts.0.text', '');
    }

    private function check($res, string $name, string $path): void
    {
        if ($res->successful()) {
            return;
        }
        $detail = (string) (data_get($res->json(), $path) ?: mb_substr((string) $res->body(), 0, 200));
        throw new RuntimeException($name . ' answered ' . $res->status() . ($detail !== '' ? ': ' . $detail : '.'));
    }
}
