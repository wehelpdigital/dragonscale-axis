<?php

namespace App\Services\Studio;

use App\Models\StudioMedia;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Kevin MacLeod's music (incompetech.com, 2026-12-10): about 1,400 tracks he
 * made himself, free for business use under CC BY 4.0, YouTube monetising
 * included, with a credit in the post's text. He publishes the whole
 * catalogue as JSON for apps (his llms.txt: pieces.json and the MP3 folder);
 * it is read once a day and searched here: words, mood (his "feel"), genre,
 * tempo (BPM) and length.
 *
 * His music is registered with YouTube's Content ID: a video whose
 * description has no credit gets a claim (released when disputed with the
 * credit in place). The credit line is saved with the track and the reel and
 * Scheduler put it at the end of every caption.
 */
class StudioIncompetech
{
    private const HOSTS = ['incompetech.com'];

    private const CACHE = 'studio.music.kevin.v1';

    /** Kept for a month: used when incompetech.com does not answer. */
    private const SPARE = 'studio.music.kevin.spare.v1';

    /** genre.json on incompetech.com (it rarely changes). */
    public const GENRES = [
        2 => 'African', 3 => 'Blues', 4 => 'Classical', 5 => 'Contemporary', 6 => 'Disco', 7 => 'Electronica', 8 => 'Funk',
        9 => 'Holiday', 10 => 'Horror', 11 => 'Jazz', 12 => 'Latin', 13 => 'Modern', 14 => 'Musical', 15 => 'Polka', 16 => 'Pop',
        18 => 'Reggae', 19 => 'Rock', 20 => 'Silent Film Score', 21 => 'Ska', 22 => 'Soundtrack', 23 => 'Stings', 24 => 'Unclassifiable',
        25 => 'World', 26 => 'Urban',
    ];

    /** label, lowest BPM, highest BPM */
    public const TEMPOS = ['slow' => ['Slow (under 90 BPM)', 0, 89], 'medium' => ['Medium (90 to 125)', 90, 125], 'fast' => ['Fast (over 125)', 126, 999]];

    /** What suits a social video comes first when nothing is searched for. */
    private const GOOD = ['Bright' => 2, 'Uplifting' => 2, 'Bouncy' => 2, 'Grooving' => 2, 'Relaxed' => 1, 'Calming' => 1, 'Driving' => 1, 'Humorous' => 1,
        'Dark' => -3, 'Eerie' => -3, 'Unnerving' => -3, 'Aggressive' => -2, 'Somber' => -1];

    private const LOW_GENRES = [10, 15, 20, 23];

    public const LICENSE = 'CC BY 4.0 (credit needed)';

    /** The credit his FAQ asks for, on one line (it goes at the end of a caption). */
    public static function credit(string $title): string
    {
        return '"' . $title . '" by Kevin MacLeod (incompetech.com), licensed under Creative Commons: By Attribution 4.0 (https://creativecommons.org/licenses/by/4.0/)';
    }

    /**
     * The catalogue, compact: [id, title, file, seconds, instruments, genre,
     * bpm, description, feels[], uploaded]. Read from incompetech.com once a day.
     */
    public static function catalog(): array
    {
        $list = Cache::get(self::CACHE);
        if (is_array($list) && $list) {
            return $list;
        }
        try {
            $res = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->acceptJson()->timeout(40)
                ->get((string) config('studio.music.incompetech_catalog'));
            $pieces = $res->successful() ? $res->json() : null;
        } catch (\Throwable $e) {
            $pieces = null;
        }
        $list = is_array($pieces) ? self::compact($pieces) : [];
        if (! $list) {
            $spare = Cache::get(self::SPARE);
            if (is_array($spare) && $spare) {
                Cache::put(self::CACHE, $spare, 3600); // try again in an hour

                return $spare;
            }
            throw new RuntimeException('Kevin MacLeod\'s music list (incompetech.com) did not load. Try again shortly, or search the other free music.');
        }
        Cache::put(self::CACHE, $list, 86400);
        Cache::put(self::SPARE, $list, 86400 * 30);

        return $list;
    }

    private static function compact(array $pieces): array
    {
        $out = [];
        foreach ($pieces as $p) {
            if (! is_array($p) || empty($p['title']) || empty($p['filename']) || ! str_ends_with(strtolower((string) $p['filename']), '.mp3')) {
                continue;
            }
            $file = (string) $p['filename'];
            if (str_contains($file, '/') || str_contains($file, '\\') || str_contains($file, '..')) {
                continue;
            }
            $isrc = strtoupper((string) ($p['isrc'] ?? ''));
            $id = preg_match('/^[A-Z0-9]{8,15}$/', $isrc) ? $isrc : 'K' . strtoupper(substr(md5($file), 0, 11));
            $parts = array_map('intval', explode(':', (string) ($p['length'] ?? '')));
            $secs = count($parts) === 3 ? $parts[0] * 3600 + $parts[1] * 60 + $parts[2] : (count($parts) === 2 ? $parts[0] * 60 + $parts[1] : 0);
            $out[$id] = [
                $id,
                mb_substr((string) $p['title'], 0, 150),
                $file,
                $secs,
                mb_substr((string) ($p['instruments'] ?? ''), 0, 200),
                (int) ($p['genre'] ?? 0),
                (int) ($p['bpm'] ?? 0) ?: null,
                mb_substr(trim((string) ($p['description'] ?? '')), 0, 400),
                array_values(array_filter(array_map('trim', explode(',', (string) ($p['feel'] ?? ''))))),
                (string) ($p['uploaded'] ?? ''),
            ];
        }

        return array_values($out);
    }

    /**
     * opt: q, mood (StudioMusic::MOODS key), tempo (TEMPOS key), length
     * (StudioMusic::LENGTHS key), page. Gives { results, hasMore, total }.
     */
    public static function find(array $opt): array
    {
        $mood = StudioMusic::MOODS[$opt['mood'] ?? ''] ?? null;
        $tempo = self::TEMPOS[$opt['tempo'] ?? ''] ?? null;
        $length = $opt['length'] ?? '';
        $words = array_values(array_filter(preg_split('/[^\pL\pN]+/u', mb_strtolower(trim((string) ($opt['q'] ?? '')))), fn ($w) => mb_strlen($w) >= 2));
        $page = max(1, min(200, (int) ($opt['page'] ?? 1)));

        $hits = [];
        foreach (self::catalog() as $p) {
            [, $title, , $secs, $instruments, $genre, $bpm, $about, $feels] = $p;
            if ($mood && ! self::moodFits($mood, $p)) {
                continue;
            }
            if ($tempo && (! $bpm || $bpm < $tempo[1] || $bpm > $tempo[2])) {
                continue;
            }
            if (($length === 'short' && $secs > 120) || ($length === 'medium' && ($secs <= 120 || $secs > 600)) || ($length === 'long' && $secs <= 600)) {
                continue;
            }
            $score = 0;
            if ($words) {
                $fields = [[mb_strtolower($title), 6], [mb_strtolower(implode(' ', $feels)), 4], [mb_strtolower(self::GENRES[$genre] ?? ''), 4],
                    [mb_strtolower($instruments), 2], [mb_strtolower($about), 1]];
                foreach ($words as $w) {
                    $got = 0;
                    foreach ($fields as [$text, $weight]) {
                        if (str_contains($text, $w)) {
                            $got = max($got, $weight);
                        }
                    }
                    if (! $got) {
                        continue 2; // every word must be found somewhere
                    }
                    $score += $got;
                }
            }
            $fit = in_array($genre, self::LOW_GENRES, true) ? -4 : 0;
            foreach ($feels as $f) {
                $fit += self::GOOD[$f] ?? 0;
            }
            $hits[] = [$score, $fit, $p];
        }
        usort($hits, fn ($a, $b) => [$b[0], $b[1], $b[2][9]] <=> [$a[0], $a[1], $a[2][9]]);
        $total = count($hits);
        $slice = array_slice($hits, ($page - 1) * StudioMusic::PER_PAGE, StudioMusic::PER_PAGE);

        return ['results' => array_map(fn ($h) => self::row($h[2]), $slice), 'hasMore' => $page * StudioMusic::PER_PAGE < $total, 'total' => $total];
    }

    private static function moodFits(array $mood, array $p): bool
    {
        [, $title, , , $instruments, $genre, , $about, $feels] = $p;
        if (! empty($mood['feels']) && ! array_intersect($mood['feels'], $feels)) {
            return false;
        }
        if (! empty($mood['genres']) && ! in_array($genre, $mood['genres'], true)) {
            return false;
        }
        if (! empty($mood['instruments']) && ! preg_match($mood['instruments'], $instruments)) {
            return false;
        }
        if (! empty($mood['words']) && ! preg_match($mood['words'], $title . ' ' . $about)) {
            return false;
        }

        return true;
    }

    /** One catalogue track as the pickers show it. */
    public static function row(array $p): array
    {
        [$id, $title, $file, $secs, $instruments, $genre, $bpm, $about, $feels] = $p;

        return [
            'id' => $id,
            'from' => 'kevin',
            'title' => $title,
            'creator' => 'Kevin MacLeod',
            'duration' => $secs ?: null,
            'license' => 'by',
            'licenseLabel' => self::LICENSE,
            'needsCredit' => true,
            'attribution' => self::credit($title),
            'previewUrl' => self::fileUrl($file),
            'landingUrl' => 'https://incompetech.com/music/royalty-free/music.html',
            'source' => 'incompetech',
            'tags' => mb_substr(implode(', ', array_filter([self::GENRES[$genre] ?? '', implode(', ', array_slice($feels, 0, 2)), $bpm ? $bpm . ' BPM' : ''])), 0, 80),
            'about' => mb_substr($about, 0, 200),
            'instruments' => mb_substr($instruments, 0, 120),
        ];
    }

    public static function fileUrl(string $file): string
    {
        return rtrim((string) config('studio.music.incompetech_files'), '/') . '/' . rawurlencode($file);
    }

    /** Downloads one of his tracks into the admin's library, with its credit. */
    public static function import(int $userId, string $id, ?int $projectId = null): StudioMedia
    {
        $id = strtoupper(trim($id));
        if (! preg_match('/^[A-Z0-9]{8,15}$/', $id)) {
            throw new RuntimeException('That track id is not one of Kevin MacLeod\'s.');
        }
        $existing = StudioMedia::active()->forUser($userId)->where('source', 'library')->where('status', 'ready')
            ->where('meta->kevinId', $id)->first();
        if ($existing) {
            return $existing;
        }
        $piece = collect(self::catalog())->first(fn ($p) => $p[0] === $id);
        if (! $piece) {
            throw new RuntimeException('That track is not in Kevin MacLeod\'s list any more.');
        }
        $row = self::row($piece);

        return StudioMusic::store($userId, $projectId, $row['previewUrl'], self::HOSTS, $row, [
            'kevinId' => $id,
            'license' => self::LICENSE,
            'licenseCode' => 'by',
            'attribution' => $row['attribution'],
            'creator' => 'Kevin MacLeod',
            'landingUrl' => $row['landingUrl'],
            'sourceSite' => 'incompetech',
        ]);
    }
}
