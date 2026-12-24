<?php

namespace App\Services\Studio;

use App\Models\StudioMedia;
use App\Models\StudioSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The Scheduler's "Look at the photo or video first" (2026-12-24, the user: "have an option to read or
 * transcribe the video clip being posted (get a summmary) and get a caption over it with instruction from
 * the write query, so in write in ai, have a checkbox to analyze the content (image or video) + the prompt").
 *
 * The browser takes out what the AI needs (studio-scheduler.js, lookAtFiles): a few frames of the video and
 * the photos, made smaller, and the sound of the video as 16 kHz mono WAV in pieces of 90 seconds (its first
 * 6 minutes), so nothing big is sent and no ffmpeg is needed here. Each piece is written down here (hear():
 * OpenAI's transcription, else Gemini; Claude does not take sound), then the AI the Studio writes with looks
 * at the pictures with what is said (look()) and writes a short account of the post, which the caption writer
 * gets with the admin's own words (StudioAiController::text, "seen").
 */
class StudioLook
{
    /** The most bytes of one sound piece: 90 s of 16 kHz mono WAV is 2.9 MB, under PHP's post_max_size. */
    public const PIECE_MAX = 4_500_000;

    public const FRAMES_MAX = 10;

    /** The most bytes of one frame (a JPEG of at most 1024 px). */
    public const FRAME_BYTES = 900_000;

    public const SAID_MAX = 20000;

    /** The most characters of the account the caption writer gets. */
    public const SEEN_MAX = 4000;

    /** What an answer says when nothing is said in a piece. */
    private const NOTHING = '(nothing said)';

    /** Who writes the sound down: openai | gemini, or null (no key for either: the pictures only). */
    public static function hearer(): ?string
    {
        foreach (['openai', 'gemini'] as $p) {
            if (StudioAi::key($p)) {
                return $p;
            }
        }

        return null;
    }

    /** True when $bytes looks like a WAV file of a sensible size. */
    public static function isWav(string $bytes): bool
    {
        return strlen($bytes) > 44 && strlen($bytes) <= self::PIECE_MAX && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WAVE';
    }

    /** What is said in one WAV piece, word for word ('' when nothing is said). */
    public static function hear(string $wav): string
    {
        $provider = self::hearer();
        if (! $provider) {
            throw new RuntimeException('To hear what is said, add an OpenAI or Gemini key in Studio > Settings > AI.');
        }
        $key = (string) StudioAi::key($provider);
        if ($provider === 'openai') {
            $last = null;
            foreach (['gpt-4o-mini-transcribe', 'whisper-1'] as $model) {
                $res = Http::withToken($key)->timeout(120)->attach('file', $wav, 'sound.wav', ['Content-Type' => 'audio/wav'])
                    ->post('https://api.openai.com/v1/audio/transcriptions', ['model' => $model, 'response_format' => 'json']);
                if ($res->successful()) {
                    return self::said((string) $res->json('text', ''));
                }
                $last = $res;
                // a key or account that cannot use the newer model tries the older one; anything else stops here
                if (! in_array($res->status(), [400, 403, 404], true)) {
                    break;
                }
            }

            throw new RuntimeException('OpenAI could not write down the sound (' . $last->status() . ': ' . mb_substr((string) ($last->json('error.message') ?: $last->body()), 0, 200) . ').');
        }
        $model = StudioSetting::get('ai.text.provider') === 'gemini' && StudioSetting::get('ai.text.model')
            ? (string) StudioSetting::get('ai.text.model') : (string) config('studio.ai.text_default_models.gemini', 'gemini-2.5-flash');
        $res = Http::withHeaders(['x-goog-api-key' => $key])->timeout(120)->post('https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent', [
            'contents' => [['role' => 'user', 'parts' => [
                ['inline_data' => ['mime_type' => 'audio/wav', 'data' => base64_encode($wav)]],
                ['text' => 'Write down word for word what is said in this sound, in the language it is said in (English, Filipino or Taglish, as it is). '
                    . 'No notes, no names of who speaks, no time marks. If nothing is said (only music, noise or silence), answer exactly: ' . self::NOTHING],
            ]]],
            'generationConfig' => ['maxOutputTokens' => 8192],
        ]);
        if (! $res->successful()) {
            throw new RuntimeException('Gemini could not write down the sound (' . $res->status() . ': ' . mb_substr((string) ($res->json('error.message') ?: $res->body()), 0, 200) . ').');
        }

        return self::said(collect((array) $res->json('candidates.0.content.parts', []))->reject(fn ($part) => ! empty($part['thought']))->pluck('text')->filter()->implode(''));
    }

    private static function said(string $text): string
    {
        $text = trim($text);

        return $text === '' || (stripos($text, self::NOTHING) !== false && mb_strlen($text) < 40) ? '' : $text;
    }

    /**
     * The AI looks at the frames and photos with what is said, and writes down what the post shows and says.
     *
     * @param  array<int, array{mime: string, data: string, label: string}>  $frames  base64 JPEGs, in order
     * @param  StudioMedia[]  $files  the files the frames come from
     * @param  string|null  $heard  null when the sound was not written down (no key, no sound), else what is said ('' = nothing)
     */
    public static function look(array $frames, array $files, ?string $heard, string $about = ''): string
    {
        if (! $frames && ! trim((string) $heard)) {
            throw new RuntimeException('There was nothing to look at: the pictures could not be taken out of the file.');
        }
        $system = 'You look at the photos, or frames taken from a video in order, that someone is about to post on social media, with what is said in the video,'
            . ' and you write down for the person who writes the caption what the post shows and says.'
            . "\nRules:"
            . "\n- Only what is seen or heard. Never guess names, places, prices or dates that are not seen or said; say \"maybe\" where you are unsure."
            . "\n- Plain text, no markdown, at most 220 words, in English (keep the Filipino words that are said or shown as they are)."
            . "\n- These lines, in this order:"
            . "\nShows: who and what is in it, the place, what happens (for a video, from start to end)."
            . "\nSaid (for a video only; leave this line out for photos): the main points of what is said, with the names, numbers, offers and calls to action as they are said. Write \"nothing\" when nothing is said, and \"not heard\" when the sound was not written down."
            . "\nText on screen: the words seen in the pictures, as they are written, or \"none\"."
            . "\nFeel: the mood and style (for example funny, a how-to, behind the scenes, an announcement, emotional)."
            . "\nMain point: one sentence on what the post is about."
            . "\n- What is said may be song lyrics or noise written down by mistake: leave out what does not fit the pictures.";

        $what = [];
        foreach ($files as $m) {
            $what[] = $m->kind === 'video'
                ? 'a video' . ($m->durationSeconds() ? ' of ' . self::clock((int) round($m->durationSeconds())) : '') . ' ("' . $m->name . '")'
                : 'a photo ("' . $m->name . '")';
        }
        $video = (bool) array_filter($files, fn ($m) => $m->kind === 'video');
        $user = 'The post carries: ' . ($what ? implode(', ', $what) : 'the pictures below') . '.'
            . ($frames ? "\nThe pictures, in order: " . implode('; ', array_map(fn ($f) => $f['label'], $frames)) . '.' : "\nNo pictures could be taken out of the file.")
            . ($video ? "\n\nWhat is said in the video (written down from its sound):\n"
                . ($heard === null ? '(not heard: the sound was not written down)' : (trim($heard) === '' ? '(nothing is said)' : mb_substr(trim($heard), 0, self::SAID_MAX))) : '')
            . (trim($about) !== '' ? "\n\nWhat the person says about the post (for context only; the caption writer gets it too): " . mb_substr(trim($about), 0, 1500) : '');
        $images = array_map(fn ($f) => ['mime' => $f['mime'], 'data' => $f['data']], $frames);
        $text = trim(StudioText::complete($system, $user, 900, 0.2, $images, 120, 'low'));
        $text = trim(str_replace(['**', '__'], '', $text));

        return mb_substr($text, 0, self::SEEN_MAX);
    }

    /**
     * A frame from the browser ("data:image/jpeg;base64,..."), checked: [mime, base64] or null.
     *
     * @return array{mime: string, data: string}|null
     */
    public static function frame($dataUrl): ?array
    {
        if (! is_string($dataUrl) || ! preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::FRAME_BYTES || @getimagesizefromstring($bytes) === false) {
            return null;
        }

        return ['mime' => 'image/' . $m[1], 'data' => $m[2]];
    }

    /** 75 → "1:15". */
    public static function clock(int $seconds): string
    {
        return intdiv(max(0, $seconds), 60) . ':' . str_pad((string) (max(0, $seconds) % 60), 2, '0', STR_PAD_LEFT);
    }
}
