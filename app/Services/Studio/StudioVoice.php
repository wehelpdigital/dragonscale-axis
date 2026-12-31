<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioPost;
use App\Models\StudioSetting;
use App\Models\StudioVoiceSample;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * The AI writer's library of the admin's own writing (2026-12-18, the user: "for the content,
 * we want to have a button to tag it as custom. custom posts are technically saved for
 * learning in the library of the AI writer so that it slowly learns and follows how i
 * personally create my posts and know it").
 *
 * - A Scheduler post or a Post library post tagged "Custom" keeps its captions here
 *   (syncPost / syncLibrary; the same words are kept once); Studio > My writing shows them,
 *   takes posts pasted by hand and removes any.
 * - learn(): the AI reads the newest samples and writes short notes on how the admin writes
 *   (hooks, line length, language mix, emoji and styled letters, hashtags, endings). They are
 *   written again by `studio:run --ai` after new samples (learnIfDue), or with "Learn again".
 * - block(): what the caption writers (StudioText::caption, StudioPostMaker::captions) add to
 *   their prompt: the notes, and a few of the admin's own posts as examples (the same company
 *   and platform first), to follow over the general VOICE where they differ.
 * - (2026-12-29) Facebook > Comments manager: a reply the admin wrote or changed before approving
 *   it is kept here too (source comment, with the comment it answered in context: addComment).
 *   Replies are no examples of posts: they are left out of the posts' notes and examples, have
 *   notes of their own (how the admin talks to people in comments: learnComments, voice.commentNotes)
 *   and are what commentBlock() gives the AI that writes the replies, with the posts' notes.
 * - (2026-12-31) Each admin's writing is their own: the notes are kept per admin (key(): voice.notes.u{id}...),
 *   learnIfDue() learns each admin's from their own samples, and replies to LinkedIn comments (LinkedIn >
 *   Comments) are kept too (platform linkedin), the examples a reply's prompt gets coming from the same
 *   network (commentBlock($uid, 'linkedin')).
 */
class StudioVoice
{
    /** Examples a prompt gets, and how much of each. */
    public const EXAMPLES = 4;

    public const EXAMPLE_CHARS = 1500;

    /** Samples needed before the notes are written. */
    public const MIN_FOR_NOTES = 3;

    /** Samples the AI reads to write the notes. */
    public const NOTES_FROM = 14;

    /** Words a sample needs (a line or two is no example of a post). */
    public const MIN_WORDS = 8;

    /** Words a comment reply needs ("Salamat po!" says how they answer, too). */
    public const MIN_COMMENT_WORDS = 2;

    /** Comment replies the AI reads to write their notes, and the examples a reply's prompt gets. */
    public const COMMENT_NOTES_FROM = 25;

    public const COMMENT_EXAMPLES = 8;

    public static function installed(): bool
    {
        try {
            return Schema::hasTable('studio_voice_samples');
        } catch (Throwable $e) {
            return false;
        }
    }

    // ------------------------------------------------------------------
    // Keeping the samples
    // ------------------------------------------------------------------

    /**
     * A Scheduler post's captions (its main caption and each platform's own) as samples when it
     * is tagged Custom; its samples go when the tag is taken off. Returns how many it keeps.
     */
    public static function syncPost(StudioPost $post): int
    {
        if (! self::installed()) {
            return 0;
        }
        $texts = [];
        if ($post->custom && $post->delete_status === 'active') {
            $texts[] = [null, (string) $post->caption];
            foreach ($post->targets()->get() as $t) {
                $texts[] = [(string) $t->platform, (string) $t->caption];
            }
        }

        return self::replace((int) $post->usersId, 'post', (int) $post->id, $post->brandId ? (int) $post->brandId : null, $texts);
    }

    /** A Post library post's captions (one per file) when it is tagged Custom. */
    public static function syncLibrary(StudioLibraryPost $post): int
    {
        if (! self::installed()) {
            return 0;
        }
        $texts = [];
        if ($post->custom && $post->delete_status === 'active') {
            foreach (StudioLibraryFile::where('postId', $post->id)->where('delete_status', 'active')->orderBy('sortOrder')->get() as $f) {
                $texts[] = [(string) $f->platform, (string) $f->caption];
            }
        }

        return self::replace((int) $post->usersId, 'library', (int) $post->id, $post->brandId ? (int) $post->brandId : null, $texts);
    }

    /** A post the admin wrote, pasted on Studio > My writing. */
    public static function addManual(int $uid, ?int $brandId, ?string $platform, string $text): StudioVoiceSample
    {
        $text = self::tidy($text);
        if (self::words($text) < self::MIN_WORDS) {
            throw new RuntimeException('Paste a whole post you wrote (at least ' . self::MIN_WORDS . ' words), so the AI has something to learn from.');
        }
        $hash = self::hash($text);
        $same = StudioVoiceSample::active()->forUser($uid)->where('textHash', $hash)->first();
        if ($same) {
            throw new RuntimeException('These words are in your writing already (' . (StudioVoiceSample::SOURCES[$same->source] ?? $same->source) . ').');
        }
        $row = StudioVoiceSample::create([
            'usersId' => $uid, 'brandId' => $brandId, 'platform' => $platform ?: null, 'text' => $text, 'textHash' => $hash,
            'source' => 'manual', 'sourceId' => null, 'words' => self::words($text), 'delete_status' => 'active',
        ]);
        self::changed($uid);

        return $row;
    }

    /**
     * (2026-12-29) A reply to a Facebook comment the admin wrote or changed (Comments manager),
     * with what it answered. False when it is too short or kept already. (2026-12-31) Also a reply
     * to a LinkedIn comment ($platform linkedin), both on the admin's own personal account.
     */
    public static function addComment(int $uid, string $text, ?int $commentId, string $context, string $platform = 'fbprofile'): bool
    {
        if (! self::installed()) {
            return false;
        }
        $text = self::tidy($text);
        if (self::words($text) < self::MIN_COMMENT_WORDS) {
            return false;
        }
        $hash = self::hash($text);
        if (StudioVoiceSample::active()->forUser($uid)->where('textHash', $hash)->exists()) {
            return false;
        }
        $personal = StudioBrand::personalFor($uid);
        $fill = [
            'usersId' => $uid, 'brandId' => $personal?->id, 'platform' => $platform === 'linkedin' ? 'linkedin' : 'fbprofile', 'text' => $text, 'textHash' => $hash,
            'source' => 'comment', 'sourceId' => $commentId, 'words' => self::words($text), 'delete_status' => 'active',
        ];
        if (self::hasContext()) {
            $fill['context'] = mb_substr(trim($context), 0, 2000) ?: null;
        }
        StudioVoiceSample::create($fill);
        StudioSetting::put(self::key('commentStale', $uid), '1');

        return true;
    }

    private static ?bool $context = null;

    private static function hasContext(): bool
    {
        try {
            return self::$context ??= Schema::hasColumn('studio_voice_samples', 'context');
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function remove(int $uid, int $id): bool
    {
        $row = StudioVoiceSample::active()->forUser($uid)->whereKey($id)->first();
        if (! $row) {
            return false;
        }
        $row->update(['delete_status' => 'deleted']);
        if ($row->source === 'comment') {
            StudioSetting::put(self::key('commentStale', $uid), '1');
        } else {
            self::changed($uid);
        }

        return true;
    }

    /**
     * The samples of one source become these words: new words are added, words no longer there
     * go, and words already kept from somewhere else are not kept twice.
     *
     * @param  list<array{0: ?string, 1: string}>  $texts  [platform, words]
     */
    private static function replace(int $uid, string $source, int $sourceId, ?int $brandId, array $texts): int
    {
        $want = [];
        foreach ($texts as [$platform, $text]) {
            $text = self::tidy($text);
            if (self::words($text) < self::MIN_WORDS) {
                continue;
            }
            $hash = self::hash($text);
            $want[$hash] ??= [$platform ?: null, $text];
        }
        $have = StudioVoiceSample::active()->forUser($uid)->where('source', $source)->where('sourceId', $sourceId)->get()->keyBy('textHash');
        $changed = false;
        foreach ($have as $hash => $row) {
            if (! isset($want[$hash])) {
                $row->update(['delete_status' => 'deleted']);
                $changed = true;
            }
        }
        foreach ($want as $hash => [$platform, $text]) {
            if ($have->has($hash)) {
                continue;
            }
            // the same words kept already (the main caption of each company's post made together)
            if (StudioVoiceSample::active()->forUser($uid)->where('textHash', $hash)->exists()) {
                continue;
            }
            StudioVoiceSample::create([
                'usersId' => $uid, 'brandId' => $brandId, 'platform' => $platform, 'text' => $text, 'textHash' => $hash,
                'source' => $source, 'sourceId' => $sourceId, 'words' => self::words($text), 'delete_status' => 'active',
            ]);
            $changed = true;
        }
        if ($changed) {
            self::changed($uid);
        }

        return StudioVoiceSample::active()->forUser($uid)->where('source', $source)->where('sourceId', $sourceId)->count();
    }

    /** The admin's notes are written again on the next AI run. */
    private static function changed(int $uid): void
    {
        StudioSetting::put(self::key('stale', $uid), '1');
    }

    /**
     * (2026-12-31) Where one admin's notes are kept: voice.{name}.u{id} (the signed-in admin's when none
     * is given). Before, one set was everyone's (voice.{name}); it became the first admin's.
     */
    public static function key(string $name, ?int $uid = null): string
    {
        $uid ??= Auth::id();

        return 'voice.' . $name . ($uid ? '.u' . (int) $uid : '');
    }

    // ------------------------------------------------------------------
    // What the AI learned
    // ------------------------------------------------------------------

    /** {text, at, from} of the admin's last notes, or null. */
    public static function notes(?int $uid = null): ?array
    {
        $text = trim((string) StudioSetting::get(self::key('notes', $uid)));
        if ($text === '') {
            return null;
        }

        return ['text' => $text, 'at' => StudioSetting::get(self::key('notesAt', $uid)), 'from' => (int) StudioSetting::get(self::key('notesFrom', $uid))];
    }

    public static function stale(?int $uid = null): bool
    {
        return StudioSetting::get(self::key('stale', $uid)) === '1';
    }

    /**
     * Has the AI read the newest samples and write notes on how the admin writes. Returns the
     * notes; throws when there are too few samples or the AI cannot be reached.
     */
    public static function learn(?int $uid = null): string
    {
        $uid ??= Auth::id();
        if (! $uid) {
            throw new RuntimeException('Whose writing? Sign in first.');
        }
        $rows = self::pool($uid)->sortByDesc('id')->take(self::NOTES_FROM)->values();
        if ($rows->count() < self::MIN_FOR_NOTES) {
            throw new RuntimeException('Tag at least ' . self::MIN_FOR_NOTES . ' posts you wrote as Custom (or add them on this page) first. ' . ($rows->count() ? 'There ' . ($rows->count() === 1 ? 'is 1' : 'are ' . $rows->count()) . ' so far.' : 'There are none yet.'));
        }
        $brands = StudioBrand::whereIn('id', $rows->pluck('brandId')->filter()->unique())->get()->keyBy('id');
        $posts = $rows->map(function (StudioVoiceSample $s, $i) use ($brands) {
            $b = $s->brandId ? $brands->get($s->brandId) : null;
            $where = trim(($b ? $b->name . ($b->isPersonal() ? ' (their own profile)' : ' (a company page)') : '') . ($s->platform ? ', ' . (config('studio.platforms.' . $s->platform . '.label') ?: $s->platform) : ''), ', ');

            return '--- POST ' . ($i + 1) . ($where !== '' ? ' (' . $where . ')' : '') . " ---\n" . mb_substr($s->text, 0, 2500);
        })->implode("\n\n");
        $system = 'You study how one person writes their social media posts, so another writer can write new posts the way they do.'
            . "\nRead their posts and describe THEIR way of writing in 8 to 12 short bullet points, each starting with \"- \": how they open (hooks), sentence and line length, paragraphs and white space, the mix of English and Filipino (Taglish) and how deep the Filipino goes, tone and humour, how they address the reader, how they list points, emoji (how many, which, where), styled letters (bold or italic Unicode letters) and CAPITALS, hashtags, links, and how they close (questions, calls to action, sign-offs)."
            . "\nIf their own profile and their company pages read differently, say how in one point."
            . "\nDescribe habits, never topics or facts. Quote at most three words at a time. Plain text, no headings, no markdown, no bold.";
        $text = trim(StudioText::complete($system, "Their posts:\n\n" . $posts, 1200, 0.3, [], 90, 'medium'));
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', str_replace(['**', '__'], '', $text)) ?: []), fn ($l) => $l !== ''));
        $lines = array_map(fn ($l) => '- ' . ltrim((string) preg_replace('/^(\d+[.)]|[-*•])\s*/u', '', $l)), array_slice($lines, 0, 14));
        $notes = mb_substr(implode("\n", $lines), 0, 3000);
        if ($notes === '') {
            throw new RuntimeException('The AI did not describe the writing. Try again.');
        }
        StudioSetting::put(self::key('notes', $uid), $notes);
        StudioSetting::put(self::key('notesAt', $uid), now('Asia/Manila')->format('Y-m-d H:i:s'));
        StudioSetting::put(self::key('notesFrom', $uid), (string) $rows->count());
        StudioSetting::put(self::key('stale', $uid), null);

        return $notes;
    }

    /** {text, at, from} of the notes on how the admin answers comments, or null. */
    public static function commentNotes(?int $uid = null): ?array
    {
        $text = trim((string) StudioSetting::get(self::key('commentNotes', $uid)));
        if ($text === '') {
            return null;
        }

        return ['text' => $text, 'at' => StudioSetting::get(self::key('commentNotesAt', $uid)), 'from' => (int) StudioSetting::get(self::key('commentNotesFrom', $uid))];
    }

    /**
     * (2026-12-29) Has the AI read the newest comment replies (each with what it answered) and write
     * notes on how the admin answers people. Throws when there are too few or the AI cannot be reached.
     */
    public static function learnComments(?int $uid = null): string
    {
        $uid ??= Auth::id();
        if (! $uid) {
            throw new RuntimeException('Whose replies? Sign in first.');
        }
        $rows = self::commentPool($uid)->take(self::COMMENT_NOTES_FROM)->values();
        if ($rows->count() < self::MIN_FOR_NOTES) {
            throw new RuntimeException('Approve at least ' . self::MIN_FOR_NOTES . ' comment replies in your own words first (' . $rows->count() . ' so far).');
        }
        $both = $rows->contains(fn ($s) => $s->platform === 'linkedin') && $rows->contains(fn ($s) => $s->platform !== 'linkedin');
        $list = $rows->map(fn (StudioVoiceSample $s, $i) => '--- REPLY ' . ($i + 1) . ($s->platform === 'linkedin' ? ' (on LinkedIn)' : ' (on Facebook)') . " ---\n"
            . (trim((string) $s->context) !== '' ? 'What it answered: ' . mb_substr((string) $s->context, 0, 900) . "\n" : '')
            . 'Their reply: ' . mb_substr($s->text, 0, 800))->implode("\n\n");
        $system = 'You study how one person answers the comments people leave on their own Facebook and LinkedIn posts, so another writer can answer new comments the way they do.'
            . "\nRead their replies (each with the comment it answered) and describe THEIR way of answering in 6 to 10 short bullet points, each starting with \"- \": length, how they greet or address the person (name, po/opo, bro, sis), the mix of English and Filipino (Taglish), tone and humour, how they thank, answer a question, take a compliment, handle a complaint or a question they cannot answer in public, emoji (how many, which), whether they ask something back, and how they end."
            . ($both ? "\nIf they answer differently on LinkedIn and on Facebook, say how in one point." : '')
            . "\nDescribe habits, never topics or facts. Quote at most three words at a time. Plain text, no headings, no markdown, no bold.";
        $text = trim(StudioText::complete($system, "Their replies:\n\n" . $list, 900, 0.3, [], 90, 'medium'));
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', str_replace(['**', '__'], '', $text)) ?: []), fn ($l) => $l !== ''));
        $lines = array_map(fn ($l) => '- ' . ltrim((string) preg_replace('/^(\d+[.)]|[-*•])\s*/u', '', $l)), array_slice($lines, 0, 12));
        $notes = mb_substr(implode("\n", $lines), 0, 2500);
        if ($notes === '') {
            throw new RuntimeException('The AI did not describe the replies. Try again.');
        }
        StudioSetting::put(self::key('commentNotes', $uid), $notes);
        StudioSetting::put(self::key('commentNotesAt', $uid), now('Asia/Manila')->format('Y-m-d H:i:s'));
        StudioSetting::put(self::key('commentNotesFrom', $uid), (string) $rows->count());
        StudioSetting::put(self::key('commentStale', $uid), null);

        return $notes;
    }

    /**
     * `studio:run --ai`: the notes again after new samples (at most every ten minutes, never
     * while the AI has no key). True when it wrote some. (2026-12-29: the comment replies' notes too;
     * 2026-12-31: each admin's own, from their own samples.)
     */
    public static function learnIfDue(): bool
    {
        if (! self::installed() || ! StudioText::available()) {
            return false;
        }
        $wrote = false;
        foreach (StudioVoiceSample::active()->whereNotNull('usersId')->distinct()->pluck('usersId') as $uid) {
            $uid = (int) $uid;
            if (StudioSetting::get(self::key('commentStale', $uid)) === '1' && self::commentPool($uid)->count() >= self::MIN_FOR_NOTES
                && Cache::add('studio-voice-learn-comments.u' . $uid, 1, 600)) {
                try {
                    self::learnComments($uid);
                } catch (Throwable $e) {
                    Log::warning('Studio: the AI could not learn how comments are answered', ['user' => $uid, 'error' => $e->getMessage()]);
                }
            }
            if (! self::stale($uid) || self::pool($uid)->count() < self::MIN_FOR_NOTES || ! Cache::add('studio-voice-learn.u' . $uid, 1, 600)) {
                continue;
            }
            try {
                self::learn($uid);
                $wrote = true;
            } catch (Throwable $e) {
                Log::warning('Studio: the AI could not learn the writing style', ['user' => $uid, 'error' => $e->getMessage()]);
            }
        }

        return $wrote;
    }

    // ------------------------------------------------------------------
    // What the caption writers get
    // ------------------------------------------------------------------

    /**
     * The admin's own posts the AI follows for this post: the notes and up to EXAMPLES posts
     * (the same company first, then the same platform, then the newest). '' when there are none.
     */
    public static function block(?StudioBrand $brand, array $platforms, ?int $uid = null): string
    {
        if (! self::installed()) {
            return '';
        }
        $uid ??= Auth::id();
        try {
            $examples = self::examples($brand, $platforms, $uid);
            $notes = self::notes($uid);
            // (2026-12-29) how they talk to people in comments says something about their personality too
            $talk = self::commentNotes($uid);
        } catch (Throwable $e) {
            Log::warning('Studio: the admin\'s own writing could not be read', ['error' => $e->getMessage()]);

            return '';
        }
        if (! $examples && ! $notes) {
            return $talk ? "\n\nHOW THE ADMIN TALKS (learned from the replies they wrote to comments on their posts): let it shape this post's voice (their warmth, humour, mix of English and Filipino, how they address people). THIS CAPTION's length and the platform's rules still hold. Never copy their sentences.\n" . $talk['text'] : '';
        }
        $out = "\n\nHOW THE ADMIN WRITES (learned from posts they wrote themselves): follow their way of writing over THE VOICE above wherever the two differ: their hooks, line lengths, rhythm, mix of English and Filipino, emoji habits, styled letters, hashtags and endings. THIS CAPTION's length and the platform's rules still hold. Never copy their sentences, stories, names or facts: write new words for this post.";
        if ($notes) {
            $out .= "\nWhat the AI learned about their writing:\n" . $notes['text'];
        }
        if ($talk) {
            $out .= "\nHow they talk to people in their comments (their personality; their posts' own habits above come first):\n" . $talk['text'];
        }
        foreach ($examples as $i => $e) {
            $out .= "\n\n--- THEIR OWN POST " . ($i + 1) . ($e['where'] !== '' ? ' (' . $e['where'] . ')' : '') . " ---\n" . $e['text'];
        }

        return $out . "\n--- END OF THEIR POSTS ---";
    }

    /** @return list<array{text: string, where: string, id: int}> */
    public static function examples(?StudioBrand $brand, array $platforms, ?int $uid = null, int $n = self::EXAMPLES): array
    {
        $rows = self::pool($uid);
        if ($rows->isEmpty()) {
            return [];
        }
        $platforms = array_values(array_filter(array_map('strval', $platforms)));
        $family = fn (?string $p) => match ($p) {
            'fbprofile' => 'facebook',
            'linkedin_page' => 'linkedin',
            default => $p,
        };
        $families = array_map($family, $platforms);
        $brands = StudioBrand::whereIn('id', $rows->pluck('brandId')->filter()->unique())->get()->keyBy('id');
        $personal = $brand && $brand->isPersonal();
        $newest = (int) $rows->max('id');
        $scored = $rows->map(function (StudioVoiceSample $s) use ($brand, $platforms, $families, $family, $brands, $personal, $newest) {
            $b = $s->brandId ? $brands->get($s->brandId) : null;
            $score = 0.0;
            if ($brand && (int) $s->brandId === (int) $brand->id) {
                $score += 4;
            } elseif ($b && $brand && $b->isPersonal() === $personal) {
                $score += 1.5;
            }
            if ($s->platform && in_array($s->platform, $platforms, true)) {
                $score += 3;
            } elseif ($s->platform && in_array($family($s->platform), $families, true)) {
                $score += 2;
            } elseif (! $s->platform) {
                $score += 1;
            }
            $score += 1.5 * ($newest > 0 ? $s->id / $newest : 0); // newer first among equals

            return ['row' => $s, 'score' => $score, 'b' => $b];
        })->sortByDesc('score')->values();

        $out = [];
        $starts = [];
        foreach ($scored as $x) {
            $s = $x['row'];
            $start = mb_strtolower(mb_substr($s->text, 0, 40));
            if (isset($starts[$start])) {
                continue; // two posts that open alike teach nothing new
            }
            $starts[$start] = true;
            $text = $s->text;
            if (mb_strlen($text) > self::EXAMPLE_CHARS) {
                $text = rtrim(mb_substr($text, 0, self::EXAMPLE_CHARS)) . ' […]';
            }
            $where = trim(($x['b'] ? $x['b']->name : '') . ($s->platform ? ', ' . (config('studio.platforms.' . $s->platform . '.label') ?: $s->platform) : ''), ', ');
            $out[] = ['text' => $text, 'where' => $where, 'id' => (int) $s->id];
            if (count($out) >= $n) {
                break;
            }
        }

        return $out;
    }

    /**
     * The admin's own posts (the signed-in admin's; since 2026-12-31 nobody's when no admin is given,
     * never every admin's together). Comment replies are no posts: they are left out (commentPool).
     */
    private static function pool(?int $uid)
    {
        $uid ??= Auth::id();
        if (! $uid) {
            return collect();
        }

        return StudioVoiceSample::active()->where('source', '!=', 'comment')->where('usersId', $uid)->orderByDesc('id')->limit(300)->get();
    }

    /** The admin's comment replies, newest first; with a network (linkedin, or fbprofile for Facebook), only its own. */
    private static function commentPool(?int $uid, ?string $platform = null)
    {
        $uid ??= Auth::id();
        if (! $uid) {
            return collect();
        }

        return StudioVoiceSample::active()->where('source', 'comment')->where('usersId', $uid)
            ->when($platform === 'linkedin', fn ($q) => $q->where('platform', 'linkedin'))
            ->when($platform !== null && $platform !== 'linkedin', fn ($q) => $q->where(fn ($w) => $w->whereNull('platform')->orWhere('platform', '!=', 'linkedin')))
            ->orderByDesc('id')->limit(200)->get();
    }

    /**
     * (2026-12-29) What the AI that answers comments gets: how the admin writes (the posts' notes),
     * how they answer people (the replies' notes) and some of their own replies with what each
     * answered (the newest first). '' when there is nothing yet. (2026-12-31) The replies shown are
     * the ones on the same network: Facebook's (fbprofile) or LinkedIn's (linkedin).
     */
    public static function commentBlock(?int $uid = null, string $platform = 'fbprofile'): string
    {
        if (! self::installed()) {
            return '';
        }
        $uid ??= Auth::id();
        try {
            $notes = self::notes($uid);
            $talk = self::commentNotes($uid);
            $replies = self::commentPool($uid, $platform)->take(self::COMMENT_EXAMPLES)->values();
        } catch (Throwable $e) {
            Log::warning('Studio: the admin\'s own replies could not be read', ['error' => $e->getMessage()]);

            return '';
        }
        if (! $notes && ! $talk && $replies->isEmpty()) {
            return '';
        }
        $out = "\n\nHOW THE OWNER WRITES AND ANSWERS PEOPLE (learned from their own words): sound like them. Never copy a reply word for word: write a new one for this comment.";
        if ($talk) {
            $out .= "\nHow they answer comments:\n" . $talk['text'];
        }
        if ($notes) {
            $out .= "\nHow they write their posts (their personality):\n" . $notes['text'];
        }
        foreach ($replies as $i => $s) {
            $out .= "\n\n--- THEIR OWN REPLY " . ($i + 1) . " ---\n" . (trim((string) $s->context) !== '' ? mb_substr((string) $s->context, 0, 500) . "\n" : '') . 'They answered: ' . mb_substr($s->text, 0, 600);
        }

        return $out . ($replies->isNotEmpty() ? "\n--- END OF THEIR REPLIES ---" : '');
    }

    // ------------------------------------------------------------------

    public static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace("/[ \t]+\n/u", "\n", $text);

        return trim((string) preg_replace("/\n{3,}/u", "\n\n", $text));
    }

    public static function words(string $text): int
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    private static function hash(string $text): string
    {
        return sha1(mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($text))));
    }
}
