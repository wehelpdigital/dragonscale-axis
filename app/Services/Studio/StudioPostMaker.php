<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioMedia;
use App\Models\StudioPostPillar;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The AI post maker (/studio-make, 2026-12-09): from a photo (optional), a
 * company and a few words about the post, the AI writes three post ideas (the
 * words that go on the picture, each a different kind of post) and, for each
 * platform the company posts to, two captions to choose from, each one
 * rewritable with an instruction. Everything is written in a Filipino coach's
 * newsletter style (VOICE): we borrow the style, never his name, stories or
 * lines (his name never goes into a prompt). Since 2026-12-14 the captions are
 * long-form where the platform rewards it (RULES: Facebook 180-350 words,
 * LinkedIn 150-300, Instagram 120-220 plus hashtags, Reddit long and plain).
 * The browser turns the ideas into designs (studio-make.js) and the chosen one
 * into a Post library post with a file per platform and a reel.
 */
class StudioPostMaker
{
    /** The kinds of post an idea can be, with the words each puts on the picture. */
    public const TYPES = [
        'statement' => 'a lesson, insight or striking point: label (optional), headline, sub',
        'tips' => 'a practical how-to: label, headline, points = exactly 3 short tips or steps',
        'question' => 'a conversation starter: label (e.g. YOUR TURN), headline = the question, points = 0 or 2 answers (A and B)',
        'myth' => 'bust a common belief: label (e.g. MYTH VS FACT), headline = the topic, points = [the myth, the fact]',
        'quote' => 'a line worth saving: quote, name (an original line in the brand\'s voice signed with the brand name, unless the brief gives a real person\'s quote)',
        'announce' => 'news or an offer the brief gives: label, headline, body, cta (a button: 2-3 words)',
    ];

    /** The pillar an idea goes under when the AI names none we know. */
    public const TYPE_PILLAR = [
        'statement' => 'educational', 'tips' => 'tips', 'question' => 'questions', 'myth' => 'myth_fact', 'quote' => 'quotes', 'announce' => 'amazing_share',
    ];

    /** Every platform a caption can be written for (photo files, and the reel's YouTube and TikTok). */
    public const PLATFORMS = ['facebook', 'instagram', 'linkedin', 'pinterest', 'reddit', 'youtube', 'tiktok'];

    /**
     * How each platform's caption is written. 2026-12-14, the user: "AI writing
     * results for social media are too short": long-form, story-led and
     * practical, in short paragraphs with blank lines between them.
     */
    private const RULES = [
        // 2026-12-09, the user: Facebook posts came out as one block with no emoji; laid out for reading now
        'facebook' => 'Facebook: LONG-FORM, 180 to 350 words (count them; never fewer than 180). The hook on the first line, starting with one emoji that fits. Story-led and practical: a short everyday story or scene that sets up the problem, the turn, the lesson said plainly on a line of its own, then 3 to 5 steps, tips or key points, each on a line of its own starting with an emoji marker (✅, 👉, 💡, 📌 or one that fits the topic). One or two short sentences per line, with an EMPTY LINE between every paragraph so the post breathes. A clear point to close, then one question or a soft call to action with an emoji (👇 or 💬). 4 to 8 emoji in all, never several in a row. 0 to 3 hashtags on the very last line, after an empty line. About 20 to 45 percent of the words in Filipino (easy Taglish).',
        'instagram' => 'Instagram: 120 to 220 words before the hashtags (never fewer than 120), at most 2,100 characters in all. A hook in the first line (it shows before "more"), then a short story or scene, the lesson on a line of its own and 2 to 4 practical points, in short paragraphs with an EMPTY LINE between them; 3 to 6 emoji. End with a save / share / comment / tag call to action, then a blank line and 5 to 12 hashtags (the brand\'s own plus topic tags). About 20 to 45 percent of the words in Filipino (easy Taglish).',
        'linkedin' => 'LinkedIn: 150 to 300 words (never fewer than 150), at most 2,800 characters. Mostly English with at most a light Filipino touch. A first line that earns the click on "see more". Story- or insight-led: what happened or what most people believe, the turn, the takeaway said plainly, then 3 to 5 practical points, each on its own line. Short paragraphs with an EMPTY LINE between them, 0 to 3 emoji. End with a question. 2 or 3 hashtags at the end.',
        'pinterest' => 'Pinterest pin description: 250 to 480 characters (never more than 480), mostly English: what the pin is about and what the reader gets from it, in the words people would search for, in two or three short sentences. 2 or 3 hashtags at the end. No call to comment.',
        'reddit' => 'Reddit post body: LONG and plain, 200 to 400 words, mostly English, written like a member of the community sharing something useful, honest and specific: the situation, what was learned, the practical details as plain lines, and an honest question to the community at the end. Short paragraphs with an EMPTY LINE between them. No hashtags, no emoji, no sales talk, no links.',
        'youtube' => 'YouTube Shorts: the FIRST LINE is the video title (at most 90 characters, no hashtags, no quotes around it), then a blank line, a description of 60 to 150 words (mostly English or easy Taglish): what the video shows, the one lesson, and a question or a call to subscribe, in short lines with EMPTY LINES between thoughts, then a blank line and #Shorts plus 2 or 3 hashtags.',
        'tiktok' => 'TikTok: 50 to 120 words, at most 1,500 characters: a hook line, the point in two to four short lines (easy Taglish), a question or a call to comment, then 3 to 5 hashtags.',
    ];

    /**
     * How the posts sound: a Filipino coach's newsletter style (the library
     * kit's VOICE.md, condensed). Also used by StudioText::caption. The coach's
     * name never goes into a prompt or a caption.
     */
    public const VOICE = <<<'TXT'
THE VOICE (borrowed from a Filipino coach's newsletters: never name him, copy his lines or use his stories, sign-off or communities):
- Talk to ONE person, like a friend. Open straight into it: a question, a confession, a sharp observation. No warm-up, no "In this post".
- One thought per line. Short lines and lots of white space; a paragraph is one to three short lines. An ellipsis at the end of a line can pull the reader on ("But here's the thing...").
- Easy Taglish, the way Filipinos text: English carries most of each sentence, everyday Filipino words carry the feeling and the glue (lang, naman, kasi, diba, 'yung, talaga, grabe, pa, na, ba, kaya, pero, sige). Never deep, formal or textbook Tagalog: use the plain English word instead.
- A turn: set up what most people believe, then flip it ("Sounds simple, right? But...").
- The lesson stands alone on its own line, often as a contrast.
- Everyday Filipino life and analogies (jeepney, kapitbahay, palengke, sari-sari store, barkada).
- Humble, honest, a little funny. Never brags, no hype.
- Short imperative steps when it is time to act.
- Warm belief in the reader, without hype. Rhetorical questions keep them nodding ("Think about it...").
- Emphasis by a line on its own or CAPITALS on one or two words. Emoji as the platform's rule says (Facebook: as line markers and with the hook), never emoji walls; on the picture none.
NEVER: corporate or AI-sounding words (delve, unlock, elevate, game-changer, embark, realm, tapestry, synergy, seamless, revolutionize, "in today's fast-paced world", "testament to", bustling, navigate the complex); hype ("INSANE", "you won't believe"); made-up first-person experiences, customers, results, testimonials, numbers, prices or dates the brief does not give; politics, religion debates, tragedies for engagement, medical, legal or financial promises; more than two em dashes.
TXT;

    public static function available(): bool
    {
        return StudioText::available();
    }

    /**
     * Three post ideas for the brief: {title, alt, ideas: [{type, pillar, angle, words{}}]}.
     * $more: ideas already shown (their headlines), so new ones differ.
     */
    public static function ideas(StudioBrand $brand, string $brief, ?StudioMedia $photo = null, string $language = 'taglish', array $more = []): array
    {
        $pillars = self::pillars();
        $types = implode("\n", array_map(fn ($k, $v) => '- ' . $k . ': ' . $v, array_keys(self::TYPES), self::TYPES));
        $pillarList = implode("\n", array_map(fn ($p) => '- ' . $p['key'] . ': ' . $p['name'] . ($p['description'] ? ' (' . $p['description'] . ')' : ''), $pillars));
        $system = 'You design social media IMAGE posts and write the words that go ON the picture.'
            . "\n" . self::brandBlock($brand)
            . "\n\n" . self::VOICE
            . "\n\nKINDS OF POST:\n" . $types
            . "\n\nPILLARS (pick the one each idea belongs to):\n" . $pillarList
            . "\n\nON-PICTURE WORDS (a stranger scrolling must get them in two seconds):"
            . "\n- " . ($language === 'english' ? 'English only.' : 'Mostly English or very simple Taglish (at most about 40 percent Filipino words).')
            . "\n- label: at most 24 characters, CAPITALS. headline: at most 70 characters (questions and opinions 80, tips and myth topics 60) with exactly ONE short phrase wrapped in *asterisks* (it gets the brand's highlight). sub: at most 120. body: at most 160. cta: at most 22. points: at most 60 each (a myth 80, its fact 100, answers 45). quote: at most 160. name: at most 50."
            . "\n- No hashtags, links or emoji on the picture. Only the headline takes *asterisks*."
            . "\n- Only say what the brief and the photo give, plus well-known general knowledge stated carefully. About the brand, only what its description says."
            . "\n\nWrite THREE ideas that are clearly different from each other: different kinds of post when the brief allows (for news or an offer, all three may be \"announce\" with different angles), different hooks. Fill only the words the kind uses; leave the others out."
            . "\nAnswer ONLY with JSON: {\"title\": \"a short internal name for the post, at most 70 characters\", \"alt\": \"" . ($photo ? 'what the photo shows, for people who cannot see it, at most 200 characters' : '') . "\", \"ideas\": [{\"type\": \"one of the kinds\", \"pillar\": \"one of the pillar keys\", \"angle\": \"one short line: why this idea works for this audience\", \"words\": {\"label\": \"\", \"headline\": \"\", \"sub\": \"\", \"body\": \"\", \"cta\": \"\", \"points\": [], \"quote\": \"\", \"name\": \"\"}}]}";
        $user = 'The brief (what the post is about): ' . trim($brief);
        if ($photo) {
            $user .= "\n\nThe photo the post will use is attached: the words must fit what it shows.";
        }
        if ($more) {
            $user .= "\n\nIdeas already shown (write different ones):\n- " . implode("\n- ", array_map(fn ($h) => mb_substr((string) $h, 0, 120), array_slice($more, 0, 9)));
        }
        $text = StudioText::complete($system, $user, 1600, 0.85, self::images($photo), 90);
        $json = self::object($text);
        if (! is_array($json) || ! is_array($json['ideas'] ?? null)) {
            throw new RuntimeException('The AI did not give usable ideas. Try again, or say a little more about the post.');
        }
        $keys = array_column($pillars, 'key');
        $ideas = [];
        foreach ($json['ideas'] as $idea) {
            if (! is_array($idea)) {
                continue;
            }
            $type = array_key_exists((string) ($idea['type'] ?? ''), self::TYPES) ? (string) $idea['type'] : 'statement';
            $words = self::words((array) ($idea['words'] ?? []), $type, $brand);
            if (($words['headline'] ?? '') === '' && ($words['quote'] ?? '') === '') {
                continue;
            }
            $pillar = (string) ($idea['pillar'] ?? '');
            if (! in_array($pillar, $keys, true)) {
                $pillar = in_array(self::TYPE_PILLAR[$type], $keys, true) ? self::TYPE_PILLAR[$type] : ($keys[0] ?? '');
            }
            $ideas[] = [
                'type' => $type,
                'pillar' => $pillar,
                'angle' => self::clean(mb_substr(trim((string) ($idea['angle'] ?? '')), 0, 200)),
                'words' => $words,
            ];
        }
        if (! $ideas) {
            throw new RuntimeException('The AI did not give usable ideas. Try again, or say a little more about the post.');
        }

        return [
            'title' => self::clean(mb_substr(trim(str_replace('*', '', (string) ($json['title'] ?? ''))), 0, 120)) ?: mb_substr(trim($brief), 0, 80),
            'alt' => $photo ? self::clean(mb_substr(trim((string) ($json['alt'] ?? '')), 0, 290)) : '',
            'ideas' => array_slice($ideas, 0, 4),
        ];
    }

    /**
     * Captions for one platform: two to choose from, or with $rewrite
     * ['text' => the caption, 'how' => what to change] one rewritten caption.
     * $words: the words on the chosen picture, so the caption fits it.
     *
     * @return list<string>
     */
    public static function captions(StudioBrand $brand, string $platform, string $brief, ?StudioMedia $photo = null, string $language = 'taglish', ?array $rewrite = null, array $words = [], string $emoji = 'some'): array
    {
        // 2026-12-18: emoji as asked ("text only" = none), the admin's own writing (StudioVoice)
        $emoji = in_array($emoji, StudioText::EMOJI, true) ? $emoji : 'some';
        if (! in_array($platform, self::PLATFORMS, true)) {
            throw new RuntimeException('Captions are written for Facebook, Instagram, LinkedIn, Pinterest, Reddit, YouTube and TikTok.');
        }
        $max = (int) config('studio.platforms.' . $platform . '.captionMax', 2200);
        $site = $brand->website ? preg_replace('#^https?://(www\.)?#', '', rtrim((string) $brand->website, '/')) : '';
        $who = $brand->isPersonal() || $platform === 'fbprofile'
            ? 'It is posted on ' . $brand->name . '\'s OWN profile: write in the first person ("I"), as ' . $brand->name . ', not as a company. Never make up things they did or experienced.'
            : 'It is posted on ' . $brand->name . '\'s page: speak as the brand ("we" or no pronoun). Opinions may say "our take"; never made-up experiences.';
        $system = 'You write social media captions.'
            . "\n" . self::brandBlock($brand)
            . "\n" . $who
            . "\n\n" . self::VOICE
            . "\n\nTHIS CAPTION: " . self::RULES[$platform]
            . ($platform === 'reddit' ? '' : StudioText::emojiRule($emoji))
            . StudioVoice::block($brand, [$platform])
            . ($language === 'english' ? "\nWrite it in English only (the brief asked for English)." : '')
            . ($site !== '' && in_array($platform, ['facebook', 'linkedin', 'pinterest'], true) ? "\nThe brand's website is " . $site . ': you may mention it once at the end as a soft call to action when it fits, never as the hook.' : "\nNo web addresses.")
            . "\nOnly say what the brief, the photo and the words on the picture give, plus well-known general knowledge stated carefully. No photo credits (they are added later). Plain text, no markdown, no **bold**."
            . "\nAnswer ONLY with JSON: {\"options\": [\"the caption\"" . ($rewrite ? '' : ', "a second caption with a different hook and angle"') . ']}';
        $user = 'The brief (what the post is about): ' . trim($brief);
        $w = array_filter([
            'Label' => $words['label'] ?? '', 'Headline' => isset($words['headline']) ? str_replace('*', '', (string) $words['headline']) : '', 'Line under it' => $words['sub'] ?? '',
            'Words' => $words['body'] ?? '', 'Points' => implode(' / ', (array) ($words['points'] ?? [])), 'Quote' => $words['quote'] ?? '',
        ], fn ($v) => trim((string) $v) !== '');
        if ($w) {
            $user .= "\n\nThe words on the picture:\n" . implode("\n", array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($w), $w));
        }
        if ($photo) {
            $user .= "\n\nThe post's photo is attached.";
        }
        if ($rewrite) {
            $user .= "\n\nThe caption now:\n" . mb_substr(trim((string) ($rewrite['text'] ?? '')), 0, 6000)
                . "\n\nRewrite it. " . (trim((string) ($rewrite['how'] ?? '')) !== '' ? 'What to change: ' . mb_substr(trim((string) $rewrite['how']), 0, 600) : 'Make it better: a stronger hook, tighter lines.');
        } else {
            $user .= "\n\nWrite two different captions for " . ucfirst($platform) . '.';
        }
        // two long captions in JSON: room enough that the answer is never cut off (2026-12-14)
        $text = StudioText::complete($system, $user, 4000, 0.85, self::images($photo), 120, 'medium');
        $json = self::object($text);
        $list = is_array($json) ? (array) ($json['options'] ?? []) : [];
        if (! $list && ! is_array($json) && trim($text) !== '' && $rewrite) {
            $list = [trim($text)]; // an answer that forgot the JSON: the caption itself
        }
        $out = [];
        foreach ($list as $c) {
            $c = self::caption((string) $c, $platform);
            if ($emoji === 'none') {
                $c = StudioText::noEmoji($c);
            }
            if ($c !== '') {
                $out[] = self::fit($c, $max);
            }
        }
        if (! $out) {
            throw new RuntimeException('The AI did not give a usable caption. Try again.');
        }

        return array_slice($out, 0, $rewrite ? 1 : 2);
    }

    // ------------------------------------------------------------------

    /** The brand, as the AI should know it. */
    private static function brandBlock(StudioBrand $brand): string
    {
        $about = trim((string) $brand->description);

        return 'THE BRAND: ' . $brand->name . '. ' . ($about !== '' ? $about : '')
            . ($brand->defaultHashtags ? "\nIts own hashtags: " . $brand->defaultHashtags : '')
            . "\nAbout the brand itself say only what this description says: never invent features, results, prices, dates, episodes, guests or customers.";
    }

    /** The pillars, for the AI and the page. */
    public static function pillars(): array
    {
        return StudioPostPillar::active()->ordered()->get()->map->toClient()->values()->all();
    }

    /** The words of an idea: only the ones its kind uses, cut to their room. */
    private static function words(array $in, string $type, StudioBrand $brand): array
    {
        $limits = ['label' => 30, 'headline' => 90, 'sub' => 140, 'body' => 180, 'cta' => 26, 'quote' => 180, 'name' => 60];
        $use = match ($type) {
            'tips' => ['label', 'headline', 'points'],
            'question' => ['label', 'headline', 'points'],
            'myth' => ['label', 'headline', 'points'],
            'quote' => ['quote', 'name'],
            'announce' => ['label', 'headline', 'body', 'cta'],
            default => ['label', 'headline', 'sub'],
        };
        $out = [];
        foreach ($use as $k) {
            if ($k === 'points') {
                $pts = array_values(array_filter(array_map(fn ($p) => self::clean(mb_substr(trim(str_replace('*', '', (string) $p)), 0, 110)), (array) ($in['points'] ?? [])), fn ($p) => $p !== ''));
                $pts = array_slice($pts, 0, $type === 'tips' ? 3 : 2);
                if ($pts && ! ($type === 'question' && count($pts) === 1)) {
                    $out['points'] = $pts;
                }
                continue;
            }
            $v = self::clean(mb_substr(trim((string) ($in[$k] ?? '')), 0, $limits[$k]));
            if ($k !== 'headline') {
                $v = str_replace('*', '', $v);
            } elseif ($v !== '' && substr_count($v, '*') < 2) {
                // the brand highlight goes on one phrase: the last word when the AI marked none
                $v = (string) preg_replace("/([\\p{L}\\p{N}'’-]+)([^\\p{L}\\p{N}]*)$/u", '*$1*$2', str_replace('*', '', $v), 1);
            }
            if ($k === 'label') {
                $v = mb_strtoupper($v);
            }
            if ($v !== '') {
                $out[$k] = $v;
            }
        }
        if ($type === 'quote') {
            $out['name'] = $out['name'] ?? $brand->name;
            // a line signed by the brand is its own; a named person's comes from the brief
            $out['quoteType'] = mb_strtolower((string) preg_replace('/^[\s—-]+|[\s—-]+$/u', '', (string) $out['name'])) === mb_strtolower($brand->name) ? 'original' : 'verified';
        }
        if ($type === 'myth' && count($out['points'] ?? []) < 2) {
            unset($out['points']);
        }

        return $out;
    }

    /** A caption as posted: no markdown, no wrapping quotes, tidy blank lines. */
    private static function caption(string $c, string $platform): string
    {
        $c = trim(str_replace(["\r\n", "\r", '**', '__'], ["\n", "\n", '', ''], $c));
        $c = trim((string) preg_replace('/^"(.*)"$/su', '$1', $c));
        $c = (string) preg_replace("/[ \t]+\n/", "\n", $c);
        $c = (string) preg_replace("/\n{3,}/", "\n\n", $c);
        $c = self::spaced($c);
        if ($platform === 'reddit') {
            $c = trim((string) preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $c));
        }

        return self::clean($c);
    }

    /**
     * A caption cut to the platform's limit at a whole line or sentence, the
     * hashtag line kept when there is room (2026-12-14: long captions).
     */
    public static function fit(string $c, int $max): string
    {
        $c = trim($c);
        if ($max <= 0 || mb_strlen($c) <= $max) {
            return $c;
        }
        $tags = '';
        $lines = explode("\n", $c);
        $last = trim((string) end($lines));
        if ($last !== '' && preg_match('/^(#[\p{L}\p{N}_]+\s*)+$/u', $last) && mb_strlen($last) < $max / 3) {
            $tags = $last;
            array_pop($lines);
            $c = rtrim(implode("\n", $lines));
        }
        $room = $max - ($tags !== '' ? mb_strlen($tags) + 2 : 0);
        $cut = mb_substr($c, 0, $room);
        $end = max((int) mb_strrpos($cut, "\n"), (int) mb_strrpos($cut, '. '), (int) mb_strrpos($cut, '! '), (int) mb_strrpos($cut, '? '));
        $body = $end > $room / 2 ? rtrim(mb_substr($cut, 0, $end + 1)) : rtrim(mb_substr($cut, 0, max(0, $room - 1))) . "\u{2026}";

        return $tags !== '' ? $body . "\n\n" . $tags : $body;
    }

    /**
     * A space after a sentence's end when the next sentence starts right after it
     * ("paghahanda.Ngayon" → "paghahanda. Ngayon"): Facebook turns such a pair into
     * a link (2026-12-09). Addresses (https://, www.) and short marks (e.g., U.S.) stay.
     */
    public static function spaced(string $c): string
    {
        return (string) preg_replace_callback('/\S+/u', function ($m) {
            if (preg_match('~://|^www\.~i', $m[0])) {
                return $m[0];
            }

            return (string) preg_replace('/(\p{Ll}{2,})([.!?…]+)(\p{Lu}\p{Ll})/u', '$1$2 $3', $m[0]);
        }, $c);
    }

    /** Words the house style never lets through. */
    private static function clean(string $t): string
    {
        return trim(strtr($t, ['delve' => 'look', 'Delve' => 'Look', 'game-changer' => 'big help', 'Game-changer' => 'Big help', 'seamless' => 'smooth', 'Seamless' => 'Smooth']));
    }

    /** The first JSON object in an answer (fenced or not). */
    private static function object(string $text): ?array
    {
        $raw = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $raw, $m)) {
            $raw = trim($m[1]);
        }
        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $json = json_decode(substr($raw, $start, $end - $start + 1), true);

        return is_array($json) ? $json : null;
    }

    /**
     * The photo the AI looks at: a JPEG of at most 1024 px, kept an hour so
     * the captions' calls do not read the file again.
     *
     * @return list<array{mime: string, data: string}>
     */
    public static function images(?StudioMedia $photo): array
    {
        if (! $photo || $photo->kind !== 'image' || $photo->status !== 'ready' || ! $photo->path) {
            return [];
        }
        $data = Cache::remember('studio-make-img-' . $photo->id . '-' . md5((string) $photo->path), 3600, function () use ($photo) {
            try {
                $bytes = StudioStorage::disk()->get($photo->path);
            } catch (\Throwable $e) {
                $bytes = null;
            }
            if (! $bytes) {
                return '';
            }
            $im = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
            if (! $im) {
                // no GD (or a format it cannot read): send it as it is when it is small and a kind the AIs take
                return strlen($bytes) <= 4_000_000 && in_array($photo->mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $photo->mime . '|' . base64_encode($bytes) : '';
            }
            $w = imagesx($im);
            $h = imagesy($im);
            $scale = min(1, 1024 / max($w, $h, 1));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $out = imagecreatetruecolor($nw, $nh);
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start();
            imagejpeg($out, null, 82);
            $jpeg = (string) ob_get_clean();
            imagedestroy($im);
            imagedestroy($out);

            return 'image/jpeg|' . base64_encode($jpeg);
        });
        if (! $data || ! str_contains($data, '|')) {
            return [];
        }
        [$mime, $b64] = explode('|', $data, 2);

        return [['mime' => $mime, 'data' => $b64]];
    }
}
