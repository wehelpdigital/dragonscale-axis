<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinComment;
use App\Models\LinkedinSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The module's AI: writes comment replies and comments on prospects' posts with the provider set in
 * LinkedIn > Settings (Claude, GPT or Gemini). The wire formats are the ones
 * Lead Finder's LlmService already uses. Throws RuntimeException with a
 * message fit for the screen; callers decide what to do with it.
 */
class LinkedinAi
{
    private const TIMEOUT = 60;

    /** Output tokens for a model that thinks before it writes; the thinking is counted in them. */
    private const THINKING_ROOM = 4096;

    /** Claude models that take the server-side refusal fallback. */
    private const CLAUDE_FALLBACK_MODELS = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'];

    public function __construct(private LinkedinSetting $settings)
    {
    }

    public function available(): bool
    {
        return $this->settings->hasAi();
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

    /** commentOnPost's answer when the post is not one to comment on (sensitive news, a job ad, nothing worth adding). */
    public const SKIP = 'SKIP';

    /** commentOnPost's answer when the admin's work must be in every comment and this post gives no honest way to bring it in. */
    public const NOFIT = 'NOFIT';

    /**
     * A comment on a target customer's post, or SKIP / NOFIT. With engageMention
     * on, the comment also shows, lightly, how the admin's work helps with what
     * the post is about: as a peer's experience, never a pitch.
     */
    public function commentOnPost(\App\Models\LinkedinEngagement $e, ?string $instructions = null): string
    {
        $mode = $this->settings->engageMentionMode();
        [$about, $who] = $this->poster($e);
        $system = $this->voice() . "\n\nYou write, as this person, a comment on someone else's LinkedIn post: " . $who . '. '
            . ($mode === 'off' ? 'One to three sentences, 15 to 60 words' : 'Two to four sentences, 20 to 70 words')
            . ", specific to what the post says: add a genuine thought, a short experience or a sincere question. Never generic praise (\"Great post!\", \"Thanks for sharing\"), never a sales pitch, no links, no hashtags, no @mentions, at most one emoji and only if it fits. Write in the post's language."
            . "\n\nMake it personal to the poster: use their first name once where it reads naturally, respond to a specific detail of their post, and where it fits, connect it to their role, business or place from \"About the poster\". It must not read like a comment that could sit under anyone else's post. Use only what is given about them; never guess facts about them or their business."
            . $this->mentionRules($mode)
            . "\n\nIf the post is about something sensitive (death, illness, layoffs, tragedy, politics, religion), is a job posting or an ad, or there is nothing meaningful to add, answer exactly SKIP. Otherwise answer with the comment text only.";
        $user = "About the poster:\n" . $about . "\n\nTheir post:\n" . mb_substr(trim((string) $e->postText), 0, 2500);
        if (trim((string) $instructions) !== '') {
            $user .= "\n\nHow I like to comment:\n" . trim((string) $instructions);
        }
        // Many comments a week from one account: they must not all sound alike.
        $recent = \App\Models\LinkedinEngagement::active()->forUser($this->settings->usersId)->where('id', '!=', (int) $e->id)
            ->whereIn('status', ['commented', 'queued', 'held'])->whereNotNull('commentText')->where('commentText', '!=', '')
            ->orderByDesc('id')->limit(5)->pluck('commentText');
        if ($recent->isNotEmpty()) {
            $user .= "\n\nMy latest comments on other posts. Say it differently: do not reuse their openings, phrases or the way they bring in my work:\n"
                . $recent->map(fn ($c) => '- ' . str_replace("\n", ' ', mb_substr(trim((string) $c), 0, 300)))->implode("\n");
        }
        $text = $this->clean($this->complete($system, $user, 300, 0.8));
        if (preg_match('/^\W*SKIP\W*$/i', $text)) {
            return self::SKIP;
        }
        if (preg_match('/^\W*NOFIT\b/i', $text)) {
            return $mode === 'always' ? self::NOFIT : self::SKIP;
        }

        return LinkedinMerge::fit($text, 1250);
    }

    /**
     * What is known about the post's author, for a personal comment: their
     * first name, role, business and place, and how the admin knows them.
     *
     * @return array{0: string, 1: string} the "About the poster" lines, and who they are to the admin
     */
    private function poster(\App\Models\LinkedinEngagement $e): array
    {
        $prospect = $e->prospectId ? \App\Models\LinkedinProspect::find($e->prospectId) : null;
        $contact = ! $prospect && $e->contactId ? \App\Models\LinkedinContact::find($e->contactId) : null;
        if ($prospect) {
            $f = LinkedinMerge::forProspect($prospect, $this->settings);
        } else {
            $f = LinkedinMerge::forProspect(new \App\Models\LinkedinProspect([
                'firstName' => $contact?->firstName, 'lastName' => $contact?->lastName,
                'fullName' => $contact ? null : $e->authorName, 'headline' => $contact?->headline ?? $e->authorHeadline,
            ]), $this->settings);
        }
        $lines = array_filter([
            'Name' => trim((string) ($f['full_name'] ?: $e->authorName)),
            'First name' => (string) $f['first_name'],
            'Headline' => (string) ($f['headline'] ?: $e->authorHeadline),
            'Role' => (string) $f['job_title'],
            'Business' => (string) $f['company'],
            'Location' => (string) $f['location'],
        ], fn ($v) => trim((string) $v) !== '');
        $about = collect($lines)->map(fn ($v, $k) => '- ' . $k . ': ' . mb_substr(trim((string) $v), 0, 300))->implode("\n");

        $connected = $contact || ($prospect && in_array($prospect->status, ['connected', 'messaged', 'followed_up', 'replied'], true));
        $who = $contact
            ? 'one of their own LinkedIn connections, someone they want to stay in touch with'
            : ($connected ? 'a potential customer who recently connected with them' : 'a potential customer they want to get to know (not connected yet)');

        return [$about !== '' ? $about : '- (nothing known beyond the post)', $who];
    }

    /** How the comment brings in the admin's work (engageMention), for commentOnPost's instructions. */
    private function mentionRules(string $mode): string
    {
        if ($mode === 'off') {
            return '';
        }
        $offer = trim((string) $this->settings->engageServices);
        $what = "\n\nWhat this person offers and how it helps people:\n" . ($offer !== '' ? $offer : '(see "About them" above)');
        $how = 'the way a peer shares experience: something they have seen while helping people with this, or one practical idea from that work that fits the poster\'s situation. It must read as help, not an ad: no prices, no offers or discounts, no "DM me", "message me", "contact us", "check out", "we offer" or any other call to action, no links, and the business name at most once (leaving it out is fine). The comment still starts by responding to the post itself.';

        if ($mode === 'always') {
            return $what . "\n\nEvery comment also shows, lightly, how that work can help with what the post is about: in one short sentence or clause, " . $how
                . ' If there is no honest, natural way to connect that work to this post, answer exactly NOFIT instead of forcing it.';
        }

        return $what . "\n\nOnly when the post touches on something that work helps with, add one short sentence or clause showing how it helps, " . $how
            . ' When the post has nothing to do with that work, leave the work out completely; never force it.';
    }

    /**
     * The AI comments and replies that failed to be written (a bad key, a model that
     * refused the request) are tried again by linkedin:run: called once the AI
     * settings change or the AI test passes. Returns how many were put back.
     */
    public static function retryFailedDrafts(int $userId): int
    {
        $blank = fn (string $column) => fn ($q) => $q->whereNull($column)->orWhere($column, '');
        $n = 0;
        foreach ([[\App\Models\LinkedinEngagement::class, 'commentText', 'The AI could not write a comment; write one here'],
            [LinkedinComment::class, 'replyText', 'The AI could not write a reply; write one here']] as [$model, $column, $note]) {
            $rows = $model::active()->forUser($userId)->whereIn('status', ['held', 'queued'])->where($blank($column))->where('attempts', '>', 0);
            $n += (clone $rows)->where('statusNote', $note)->update(['attempts' => 0, 'lastError' => null, 'statusNote' => null]);
            $n += $rows->update(['attempts' => 0, 'lastError' => null]);
        }

        return $n;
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

    /**
     * Claude. No temperature: current Claude models answer 400 to it ("`temperature`
     * is deprecated for this model"). Current models think before they write and the
     * thinking counts against max_tokens, so short jobs still get THINKING_ROOM, at
     * low effort to keep it small. The answer is every text block joined: a thinking
     * or fallback block can come first. Same wire format as Lead Finder's LlmService.
     */
    private function askClaude(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $headers = ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'];
        $body = [
            'model' => $model,
            'max_tokens' => max($max, self::THINKING_ROOM),
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];
        if (preg_match('/^claude-(fable|mythos)-|^claude-(opus|sonnet|haiku)-([5-9]|[1-9]\d)(\D|$)|^claude-opus-4-[5-9]|^claude-sonnet-4-6/', $model)) {
            $body['output_config'] = ['effort' => 'low'];
        }
        // If a safety check declines, Anthropic re-runs the request on a fallback model in the same call.
        if (in_array($model, self::CLAUDE_FALLBACK_MODELS, true)) {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $body['fallbacks'] = 'default';
        }
        $res = Http::withHeaders($headers)->timeout(self::TIMEOUT)->post('https://api.anthropic.com/v1/messages', $body);
        $this->check($res, 'Claude', 'error.message');

        $json = (array) $res->json();
        $text = collect((array) ($json['content'] ?? []))->where('type', 'text')->pluck('text')->implode('');
        $stop = (string) ($json['stop_reason'] ?? '');
        if ($stop === 'refusal') {
            throw new RuntimeException('Claude declined to write this' . (data_get($json, 'stop_details.explanation') ? ': ' . data_get($json, 'stop_details.explanation') : '.'));
        }
        if (trim($text) === '' && $stop === 'max_tokens') {
            throw new RuntimeException('Claude used its whole ' . $body['max_tokens'] . '-token limit thinking and wrote nothing. Try again, or pick a lighter model in Settings.');
        }

        return $text;
    }

    /**
     * OpenAI. Reasoning models (o1, o3, o4, gpt-5) take max_completion_tokens, which
     * also covers their reasoning, and refuse any temperature but the default.
     */
    private function askOpenAi(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $reasoning = (bool) preg_match('/^(o\d|gpt-5)/i', $model);
        $body = [
            'model' => $model,
            'max_completion_tokens' => $reasoning ? max($max, self::THINKING_ROOM) : $max,
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ];
        if (! $reasoning) {
            $body['temperature'] = $temp;
        }
        $res = Http::withToken($key)->timeout(self::TIMEOUT)->post('https://api.openai.com/v1/chat/completions', $body);
        $this->check($res, 'OpenAI', 'error.message');

        $refusal = trim((string) data_get($res->json(), 'choices.0.message.refusal', ''));
        if ($refusal !== '') {
            throw new RuntimeException('OpenAI declined to write this: ' . mb_substr($refusal, 0, 200));
        }
        $text = (string) data_get($res->json(), 'choices.0.message.content', '');
        if (trim($text) === '' && data_get($res->json(), 'choices.0.finish_reason') === 'length') {
            throw new RuntimeException('OpenAI used its whole token limit reasoning and wrote nothing. Try again, or pick a lighter model in Settings.');
        }

        return $text;
    }

    /**
     * Gemini. 2.5 and later models think first, and the thinking counts against
     * maxOutputTokens: with a short limit they used it all and sent back no text,
     * so they get THINKING_ROOM. Gemini 3 wants its default temperature. The key goes
     * in a header, not the URL, so it stays out of logs.
     */
    private function askGemini(string $key, string $model, string $system, string $user, int $max, float $temp): string
    {
        $thinks = (bool) preg_match('/^gemini-(2\.5|[3-9])/i', $model);
        $config = ['maxOutputTokens' => $thinks ? max($max, self::THINKING_ROOM) : $max];
        if (! preg_match('/^gemini-[3-9]/i', $model)) {
            $config['temperature'] = $temp;
        }
        $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(self::TIMEOUT)
            ->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
                'generationConfig' => $config,
            ]);
        $this->check($res, 'Gemini', 'error.message');

        $json = (array) $res->json();
        if ($blocked = data_get($json, 'promptFeedback.blockReason')) {
            throw new RuntimeException('Gemini refused the request (' . $blocked . ').');
        }
        $text = collect((array) data_get($json, 'candidates.0.content.parts', []))
            ->reject(fn ($part) => ! empty($part['thought']))->pluck('text')->filter()->implode('');
        $finish = (string) data_get($json, 'candidates.0.finishReason', '');
        if (trim($text) === '' && $finish === 'MAX_TOKENS') {
            throw new RuntimeException('Gemini used its whole token limit thinking and wrote nothing. Try again, or pick a lighter model in Settings.');
        }
        if (trim($text) === '' && $finish !== '' && $finish !== 'STOP') {
            throw new RuntimeException('Gemini stopped without an answer (' . $finish . ').');
        }

        return $text;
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
