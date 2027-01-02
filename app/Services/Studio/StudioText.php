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

    /**
     * How long each platform's caption runs, in words (2026-12-14, the user:
     * "AI writing results for social media are too short"). Long-form where
     * the platform rewards it; shorter but still saying something on the video
     * platforms; Pinterest and X are held by their character limits.
     */
    public const LENGTHS = [
        'facebook' => [180, 350],
        'fbprofile' => [180, 350],
        'fbgroup' => [150, 300], // 2027-01-02: a post written for a Facebook group
        'linkedin' => [150, 300],
        'linkedin_page' => [150, 300],
        'instagram' => [120, 220],
        'reddit' => [200, 400],
        'youtube' => [60, 150],
        'tiktok' => [50, 120],
        'pinterest' => [40, 75],
        'x' => [15, 40],
    ];

    /**
     * How many emoji a caption carries (2026-12-18, the user: "the ability to do a post that is
     * 'text only' as well as a post with emojis"): none = text only, some = as the platform's
     * rule says, many = one on most lines.
     */
    public const EMOJI = ['some', 'many', 'none'];

    /** The emoji rule for a caption, to put after the platform's own (empty for "some"). */
    public static function emojiRule(string $emoji): string
    {
        return match ($emoji) {
            'none' => "\nEMOJI: NONE AT ALL. This is a text-only post: no emoji and no emoji markers anywhere. Mark points with a dash (-) or numbers. This overrides every emoji rule above.",
            'many' => "\nEMOJI: generous. Start the hook and most lines and points with an emoji that fits (10 to 18 in all for a long post, fewer for a short one), never several in a row and never a wall of them. This overrides the emoji counts above.",
            default => '',
        };
    }

    /** The words with every emoji taken out (a text-only post), the spacing kept tidy. */
    public static function noEmoji(string $text): string
    {
        $text = (string) preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $text);
        $text = (string) preg_replace('/^[ \t]+/mu', '', $text);
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);

        return trim((string) preg_replace("/[ \t]+\n/u", "\n", $text));
    }

    /** Platforms whose captions are mostly English; the others take easy Taglish. */
    private const ENGLISH_FIRST = ['linkedin', 'linkedin_page', 'pinterest', 'reddit', 'youtube', 'x'];

    /**
     * A caption for a post on $platforms, in the brand's voice (the house
     * VOICE of StudioPostMaker). One caption fits every platform given: it is
     * as long as the most demanding of them wants, within the strictest one's
     * character limit (so a post that also goes to Pinterest stays within 500
     * characters; ask for Pinterest on its own for full-length Facebook words).
     */
    public static function caption(string $about, ?StudioBrand $brand, array $platforms, string $emoji = 'some'): string
    {
        $emoji = in_array($emoji, self::EMOJI, true) ? $emoji : 'some';
        $platforms = array_values(array_unique(array_filter(array_map('strval', $platforms)))) ?: ['instagram'];
        $limit = min(array_map(fn ($p) => (int) config('studio.platforms.' . $p . '.captionMax', 2200), $platforms));
        [$low, $high] = self::wordRange($platforms, $limit);
        $onlyReddit = ! array_diff($platforms, ['reddit']);
        $chars = max(200, $limit - ($limit > 1000 ? 100 : 20));

        $notes = '';
        if (in_array('pinterest', $platforms, true) && count($platforms) > 1) {
            $notes .= "\nPinterest takes the same words, so they must also read as a pin description: say plainly what the reader gets.";
        }
        if (in_array('reddit', $platforms, true) && ! $onlyReddit) {
            $notes .= "\nReddit gets the same words without hashtags, so the text must read well without them.";
        }
        if (($brand && $brand->isPersonal()) || array_intersect($platforms, ['fbprofile'])) {
            $notes .= "\nThis is a person's own profile: write in the first person (\"I\"), in their own voice, not as a company. Never make up things they did or experienced.";
        }
        $taglish = array_diff($platforms, self::ENGLISH_FIRST);
        $english = array_intersect($platforms, self::ENGLISH_FIRST);
        $language = match (true) {
            $taglish && ! $english => "\nLanguage: easy Taglish, about 20 to 45 percent of the words in Filipino, unless the brief asks for English only.",
            $taglish && $english => "\nLanguage: mostly English with a light, easy Taglish touch (about 10 to 25 percent Filipino words), unless the brief asks for English only.",
            default => "\nLanguage: mostly English; at most a light Filipino touch.",
        };

        if ($onlyReddit) {
            $style = "\nTHIS CAPTION: a Reddit post body, LONG and plain: " . $low . ' to ' . $high . ' words (never fewer than ' . $low . '), at most ' . $chars . ' characters.'
                . ' Written like a member of the community sharing something useful, honest and specific: the situation, what was learned, the practical details as plain lines, and an honest question to the community at the end.'
                . ' Short paragraphs with an EMPTY LINE between them. No hashtags, no emoji, no sales talk, no links.';
        } elseif ($high < 90) {
            $style = "\nTHIS CAPTION: " . $low . ' to ' . $high . ' words, at most ' . $chars . ' characters in all, counting the hashtags.'
                . ' A hook line with one emoji that fits, the point in two or three short sentences (what the reader gets from it, in words people would search for), a short call to action, then 2 or 3 hashtags.';
        } else {
            $style = "\nTHIS CAPTION: LONG-FORM, " . $low . ' to ' . $high . ' words (count them; never fewer than ' . $low . '), at most ' . $chars . ' characters in all with the hashtags. Story-led and practical, laid out to read easily on a phone:'
                . "\n- The hook on the first line, starting with one emoji that fits: a question, a confession or a sharp observation."
                . "\n- A short everyday story or scene that sets up the problem, then the turn: what most people think, and why it is not the whole story."
                . "\n- The lesson, said plainly on a line of its own."
                . "\n- The practical part: 3 to 5 steps, tips or key points, each on its own line starting with an emoji marker (✅, 👉, 💡 or 📌)."
                . "\n- A clear point to close, then one question or a call to action with an emoji (👇 or 💬)."
                . "\n- Short paragraphs of one to three short lines, with an EMPTY LINE between paragraphs. 3 to 8 emoji in all, never several in a row."
                . "\n- Then an empty line and 3 to 6 relevant hashtags on the last line.";
        }

        $system = 'You write social media captions for posts with photos, videos, or words only.'
            . ($brand ? "\nTHE BRAND: " . $brand->name . '. ' . trim((string) $brand->description)
                . ($brand->defaultHashtags && ! $onlyReddit ? "\nIts usual hashtags: " . $brand->defaultHashtags : '')
                . "\nAbout the brand itself say only what this description says: never invent features, results, prices, dates or customers." : '')
            . "\n\n" . StudioPostMaker::VOICE
            . "\n" . $style . $language . $notes . ($onlyReddit ? '' : self::emojiRule($emoji))
            // 2026-12-18: the admin's own posts tagged Custom, and what the AI learned from them
            . StudioVoice::block($brand, $platforms)
            . "\nNever invent facts the brief does not give. Plain text, no markdown, no **bold**. Answer with the caption only.";
        $text = trim(self::complete($system, 'What the post is about: ' . trim($about) . "\nPlatforms: " . implode(', ', $platforms), 3000, 0.8, [], 90, 'medium'));
        $text = trim((string) preg_replace('/^"(.*)"$/su', '$1', $text));
        $text = (string) preg_replace("/[ \t]+\n/", "\n", str_replace(["\r\n", "\r"], "\n", $text));
        $text = StudioPostMaker::spaced((string) preg_replace("/\n{3,}/", "\n\n", $text));
        $text = str_replace(['**', '__'], '', $text);
        if ($onlyReddit) {
            $text = trim((string) preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $text));
        }
        if ($emoji === 'none') {
            $text = self::noEmoji($text);
        }

        return StudioPostMaker::fit($text, $limit);
    }

    /**
     * [fewest, most] words for one caption on $platforms: the most demanding
     * platform's range, brought down to what fits the strictest character limit
     * (about 7 characters a word, with room for hashtags).
     */
    public static function wordRange(array $platforms, int $limit): array
    {
        $low = 120;
        $high = 0;
        foreach ($platforms as $p) {
            [$l, $h] = self::LENGTHS[$p] ?? [120, 220];
            if ($h > $high) {
                [$low, $high] = [$l, $h];
            }
        }
        $fits = (int) floor(max(0, $limit - 150) / 7);
        if ($fits < $high) {
            $high = max(15, $fits);
            if ($low > $high * 0.7) {
                $low = (int) round($high * 0.6);
            }
        }

        return [$low, $high];
    }

    /** Longest words for a share to the admin's own Facebook profile. */
    public const SHARE_MAX = 400;

    /**
     * The few words the admin adds when sharing their company's Facebook Page
     * post to their own profile: first person, like talking to friends, not
     * the Page's caption again. $earlier: their last shares' words (so the
     * openings vary).
     */
    public static function profileShare(\App\Models\StudioPost $post, ?StudioBrand $brand, ?string $voice, array $earlier = [], ?string $note = null): string
    {
        $about = trim((string) $voice);
        $system = 'You write the few words a person adds when they share their own company\'s Facebook Page post to their PERSONAL Facebook profile.'
            . "\nAbout the person: " . ($about !== '' ? $about : 'They own or run ' . ($brand ? $brand->name : 'the company') . '.')
            . ($brand ? "\nThe company: " . $brand->name . '. ' . trim((string) $brand->description) . ($brand->website ? ' (' . $brand->website . ')' : '') : '')
            . "\nRules:"
            . "\n- First person, warm and natural, like the person talking to their friends and family. Not the company's voice, not an ad."
            . "\n- One to three short sentences, at most 280 characters in all."
            . "\n- Say why it matters to them, or who it could help. They may invite friends to take a look, comment or share. Never pushy: no \"buy now\", no prices, dates or facts that the post does not give."
            . "\n- Do not repeat or reword the Page's caption. Do not start with \"Excited to share\", \"Check out\" or \"Proud to announce\"."
            . "\n- At most one emoji, only if it fits. No hashtags. No links (the shared post carries them)."
            . "\n- Write in the language of the Page's caption (English, Filipino or Taglish, as it is)."
            . "\nAnswer with the words only.";
        // 2026-12-14: a post may be words only, or several photos
        $ids = $post->mediaIdList();
        if ($ids === []) {
            $what = 'words only (no photo or video)';
        } elseif (count($ids) > 1) {
            $what = count($ids) . ' photos together (an album)';
        } else {
            $media = (int) $post->mediaId === $ids[0] && $post->media ? $post->media : \App\Models\StudioMedia::find($ids[0]);
            $what = 'a ' . ($media && $media->kind === 'image' ? 'photo' : 'video') . ($media && $media->name ? ' ("' . $media->name . '")' : '');
        }
        $user = "The Page's caption:\n" . (trim((string) $post->caption) !== '' ? trim((string) $post->caption) : '(no caption)')
            . "\n\nWhat was posted: " . $what . '.';
        $earlier = array_values(array_filter(array_map(fn ($t) => trim((string) $t), $earlier)));
        if ($earlier) {
            $user .= "\n\nTheir last shares (start differently from these):\n- " . implode("\n- ", array_map(fn ($t) => mb_substr($t, 0, 160), array_slice($earlier, 0, 5)));
        }
        // 2026-12-24: what the admin asked for these words (it comes before the rules above, never against the facts)
        if ($note !== null && trim($note) !== '') {
            $user .= "\n\nWhat they want these words to say (follow it, over the rules above where they differ, adding no facts the post does not give): " . trim($note);
        }
        $text = trim(self::complete($system, $user, 400, 0.9));
        $text = trim((string) preg_replace('/^"(.*)"$/su', '$1', $text));
        $text = trim(str_replace(['**', '__'], '', $text));
        if (mb_strlen($text) > self::SHARE_MAX) {
            // whole sentences only
            $cut = mb_substr($text, 0, self::SHARE_MAX);
            $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0);
            $text = $end > 40 ? mb_substr($cut, 0, $end + 1) : rtrim($cut) . '…';
        }

        return $text;
    }

    /**
     * One answer from the chosen AI. $images (2026-12-09, the AI post maker):
     * pictures the AI looks at with the message, [['mime' => 'image/jpeg', 'data' => base64]].
     * $effort (2026-12-14): how hard current Claude models work at it (low | medium | high);
     * long captions ask for medium. $max is the room for the answer itself: models
     * that think first get their thinking room on top of it, so long answers are
     * not cut off.
     */
    public static function complete(string $system, string $user, int $max, float $temp, array $images = [], int $timeout = self::TIMEOUT, string $effort = 'low'): string
    {
        $provider = self::provider();
        if (! $provider) {
            throw new RuntimeException('Add an AI key (Claude, OpenAI or Gemini) in Studio > Settings first.');
        }
        $key = (string) StudioAi::key($provider);
        $model = StudioSetting::get('ai.text.model') ?: (string) config('studio.ai.text_default_models.' . $provider);
        // Current models think before they write, and the thinking counts against the
        // output limit: they get room for it. Current Claude models answer 400 to a
        // temperature, and reasoning OpenAI models to anything but the default.
        $room = 4096;
        if ($provider === 'claude') {
            $headers = ['x-api-key' => $key, 'anthropic-version' => '2023-06-01'];
            $content = $images
                ? array_merge(array_map(fn ($im) => ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $im['mime'], 'data' => $im['data']]], $images), [['type' => 'text', 'text' => $user]])
                : $user;
            // the 5.x models think before every answer, and the thinking counts against max_tokens
            $body = ['model' => $model, 'max_tokens' => $max + $room, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $content]]];
            if (preg_match('/^claude-(fable|mythos)-|^claude-(opus|sonnet|haiku)-([5-9]|[1-9]\d)(\D|$)|^claude-opus-4-[5-9]|^claude-sonnet-4-6/', $model)) {
                $body['output_config'] = ['effort' => in_array($effort, ['low', 'medium', 'high'], true) ? $effort : 'low'];
            }
            if (in_array($model, ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'], true)) {
                $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01'; // a declined request is re-run on a fallback model
                $body['fallbacks'] = 'default';
            }
            $res = Http::withHeaders($headers)->timeout($timeout)->post('https://api.anthropic.com/v1/messages', $body);
            $text = collect((array) $res->json('content', []))->where('type', 'text')->pluck('text')->implode('');
            if ($res->successful() && $res->json('stop_reason') === 'refusal') {
                throw new RuntimeException('Claude declined to write this. Try other words.');
            }
        } elseif ($provider === 'openai') {
            $reasoning = (bool) preg_match('/^(o\d|gpt-5)/i', $model);
            $content = $images
                ? array_merge([['type' => 'text', 'text' => $user]], array_map(fn ($im) => ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $im['mime'] . ';base64,' . $im['data']]], $images))
                : $user;
            $res = Http::withToken($key)->timeout($timeout)->post('https://api.openai.com/v1/chat/completions', array_merge([
                'model' => $model, 'max_completion_tokens' => $reasoning ? $max + $room : $max,
                'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $content]],
            ], $reasoning ? [] : ['temperature' => $temp]));
            $text = (string) $res->json('choices.0.message.content', '');
        } else {
            $config = ['maxOutputTokens' => preg_match('/^gemini-(2\.5|[3-9])/i', $model) ? $max + $room : $max];
            if (! preg_match('/^gemini-[3-9]/i', $model)) {
                $config['temperature'] = $temp;
            }
            $parts = array_merge(array_map(fn ($im) => ['inline_data' => ['mime_type' => $im['mime'], 'data' => $im['data']]], $images), [['text' => $user]]);
            $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout($timeout)->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
                'system_instruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => $parts]],
                'generationConfig' => $config,
            ]);
            $text = collect((array) $res->json('candidates.0.content.parts', []))->reject(fn ($part) => ! empty($part['thought']))->pluck('text')->filter()->implode('');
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
