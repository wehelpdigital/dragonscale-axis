<?php

namespace App\Services\Studio;

use App\Models\StudioMedia;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Free music and sound effects for the editor, from Openverse (WordPress's
 * open catalogue of Creative Commons audio: Jamendo, Freesound, Wikimedia).
 * Kevin MacLeod's catalogue is the other source (StudioIncompetech); the
 * browser makes the third, music written on the spot (studio-music.js).
 *
 * Only what may be used by a business AND put under a video is asked for
 * (license_type=commercial,modification: CC0, public domain, CC BY, CC BY-SA).
 * CC BY tracks need a credit; Openverse's own credit line is kept with the
 * file and offered when the post is scheduled. "No credit needed" asks for
 * CC0 and public domain only (on Openverse those are Freesound's tunes and
 * loops: its Jamendo songs all ask for credit).
 *
 * No key is needed (1,000 searches a day for this server, 240 results per
 * search); with STUDIO_OPENVERSE_CLIENT_ID / _SECRET set, the app's own token
 * is sent for more. Results are cached for ten minutes. A chosen track is
 * downloaded into the admin's library, so the editor reads it from this app.
 */
class StudioMusic
{
    /** Where Openverse's audio files live; nothing else is downloaded. */
    private const HOSTS = ['jamendo.com', 'freesound.org', 'wikimedia.org', 'ccmixter.org', 'openverse.org'];

    public const MAX_BYTES = 60 * 1024 * 1024;

    public const PER_PAGE = 20;

    /**
     * The moods offered as chips, for both catalogues. q: the one word
     * Openverse searches best for it (its words are AND-ed, so one word);
     * feels / genres / instruments / words: how Kevin MacLeod's catalogue is
     * filtered (each given rule must hold; within a rule any one is enough).
     */
    public const MOODS = [
        'happy' => ['label' => 'Happy', 'q' => 'happy', 'feels' => ['Bright', 'Bouncy', 'Uplifting']],
        'upbeat' => ['label' => 'Upbeat', 'q' => 'upbeat', 'feels' => ['Driving', 'Grooving', 'Bouncy']],
        'chill' => ['label' => 'Chill', 'q' => 'chill', 'feels' => ['Relaxed', 'Calming']],
        'inspiring' => ['label' => 'Inspiring', 'q' => 'inspiring', 'feels' => ['Uplifting', 'Epic']],
        'corporate' => ['label' => 'Business', 'q' => 'corporate', 'feels' => ['Bright', 'Uplifting', 'Relaxed', 'Grooving'], 'genres' => [5, 13, 16]],
        'epic' => ['label' => 'Epic', 'q' => 'epic', 'feels' => ['Epic', 'Intense', 'Action']],
        'funny' => ['label' => 'Funny', 'q' => 'funny', 'feels' => ['Humorous']],
        'romantic' => ['label' => 'Romantic', 'q' => 'romantic', 'words' => '/\b(love|romanc|tender|sweet|heart|gentle|beautiful)/i'],
        'sad' => ['label' => 'Sad', 'q' => 'sad', 'feels' => ['Somber']],
        'mystery' => ['label' => 'Mysterious', 'q' => 'mysterious', 'feels' => ['Mysterious', 'Suspenseful', 'Mystical']],
        'holiday' => ['label' => 'Christmas', 'q' => 'christmas', 'genres' => [9]],
        'tropical' => ['label' => 'Summer / tropical', 'q' => 'summer', 'genres' => [2, 12, 18, 21]],
        'electronic' => ['label' => 'Electronic', 'q' => 'electronic', 'genres' => [6, 7]],
        'acoustic' => ['label' => 'Acoustic', 'q' => 'acoustic', 'instruments' => '/guitar|ukulele|banjo|mandolin/i', 'feels' => ['Relaxed', 'Bright', 'Calming', 'Bouncy', 'Uplifting']],
        'jazz' => ['label' => 'Jazz', 'q' => 'jazz', 'genres' => [3, 11]],
        'rock' => ['label' => 'Rock', 'q' => 'rock', 'genres' => [19]],
        'hiphop' => ['label' => 'Hip hop / funk', 'q' => 'hip hop', 'genres' => [8, 26]],
    ];

    /** Track lengths, the same for both catalogues (Openverse's own buckets). */
    public const LENGTHS = ['short' => 'Under 2 min', 'medium' => '2 to 10 min', 'long' => 'Over 10 min'];

    /** What the music pickers offer (moods and lengths), for the page's JavaScript. */
    public static function options(): array
    {
        return [
            'moods' => collect(self::MOODS)->map(fn ($m, $k) => ['key' => $k, 'label' => $m['label']])->values()->all(),
            'lengths' => collect(self::LENGTHS)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values()->all(),
            'tempos' => collect(StudioIncompetech::TEMPOS)->map(fn ($t, $k) => ['key' => $k, 'label' => $t[0]])->values()->all(),
        ];
    }

    /** Back-compatible search: the results only (Meet's music picker reads these). */
    public static function search(string $q, string $category = 'music', int $page = 1): array
    {
        return self::find(['q' => $q, 'category' => $category, 'page' => $page])['results'];
    }

    /**
     * opt: q, category (music | sfx), page, mood (a MOODS key), length (a
     * LENGTHS key), credit ('none': CC0 and public domain only).
     * Gives { results, hasMore, total }.
     */
    public static function find(array $opt): array
    {
        $category = ($opt['category'] ?? 'music') === 'sfx' ? 'sfx' : 'music';
        $mood = self::MOODS[$opt['mood'] ?? ''] ?? null;
        $q = trim((string) ($opt['q'] ?? ''));
        if ($mood && $category === 'music') {
            $q = trim($q . ' ' . $mood['q']);
        }
        $noCredit = ($opt['credit'] ?? '') === 'none';
        if ($q === '') {
            $q = $category === 'sfx' ? 'whoosh' : ($noCredit ? 'music' : 'upbeat');
        }
        $page = max(1, min(12, (int) ($opt['page'] ?? 1)));
        $params = ['q' => mb_substr($q, 0, 200), 'page_size' => self::PER_PAGE, 'page' => $page];
        if ($noCredit) {
            $params['license'] = 'cc0,pdm';
        } else {
            $params['license_type'] = 'commercial,modification';
        }
        if ($category === 'sfx') {
            $params['source'] = 'freesound'; // Freesound results carry no category
            $params['length'] = 'shortest,short';
        } elseif ($noCredit) {
            $params['source'] = 'freesound'; // the only CC0 music there: tunes and loops, no category
        } else {
            $params['category'] = 'music';
        }
        $length = match ($opt['length'] ?? '') {
            'short' => 'shortest,short',
            'medium' => 'medium',
            'long' => 'long',
            default => null,
        };
        if ($length) {
            $params['length'] = $length;
        }

        return Cache::remember('studio.music.' . md5(json_encode($params)), 600, function () use ($params) {
            $res = self::openverse()->get((string) config('studio.music.openverse_url'), $params);
            self::failed($res);
            $results = array_values(array_filter(array_map([self::class, 'row'], (array) $res->json('results', []))));

            return ['results' => $results, 'hasMore' => $params['page'] < (int) $res->json('page_count', 0), 'total' => (int) $res->json('result_count', count($results))];
        });
    }

    /** Tracks Openverse finds like one (its /related/ list), fit for business use. */
    public static function related(string $openverseId): array
    {
        if (! preg_match('/^[0-9a-f-]{20,40}$/i', $openverseId)) {
            throw new RuntimeException('That track id is not one from the music library.');
        }

        return Cache::remember('studio.music.related.' . $openverseId, 600, function () use ($openverseId) {
            $res = self::openverse()->get(rtrim((string) config('studio.music.openverse_url'), '/') . '/' . $openverseId . '/related/');
            self::failed($res);
            $rows = array_values(array_filter(array_map([self::class, 'row'], (array) $res->json('results', []))));

            return ['results' => array_slice($rows, 0, self::PER_PAGE), 'hasMore' => false, 'total' => count($rows)];
        });
    }

    private static function failed($res): void
    {
        if ($res->status() === 429) {
            throw new RuntimeException('The free music library is busy (too many searches). Try again in a minute.');
        }
        if (! $res->successful()) {
            throw new RuntimeException('The free music library did not answer (' . $res->status() . '). Try again shortly.');
        }
    }

    /** An Openverse request: the app's own token when one is set up, else anonymous. */
    private static function openverse()
    {
        $http = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->acceptJson()->timeout(25);
        $token = self::token();

        return $token ? $http->withToken($token) : $http;
    }

    /** The Openverse app token (client credentials, kept until shortly before it runs out); null without a key. */
    public static function token(): ?string
    {
        $id = (string) config('studio.music.openverse_client_id');
        $secret = (string) config('studio.music.openverse_client_secret');
        if ($id === '' || $secret === '') {
            return null;
        }
        $key = 'studio.music.ov-token.' . md5($id);
        if ($t = Cache::get($key)) {
            return $t;
        }
        try {
            $res = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->asForm()->acceptJson()->timeout(20)
                ->post((string) config('studio.music.openverse_token_url'), ['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $secret]);
        } catch (\Throwable $e) {
            return null; // anonymous still works
        }
        $token = (string) $res->json('access_token');
        if (! $res->successful() || $token === '') {
            return null;
        }
        Cache::put($key, $token, max(60, (int) $res->json('expires_in', 36000) - 300));

        return $token;
    }

    /** One Openverse result as the editor shows it. */
    public static function row($r): ?array
    {
        if (! is_array($r) || empty($r['id']) || empty($r['url'])) {
            return null;
        }
        $license = strtolower((string) ($r['license'] ?? ''));
        if (str_contains($license, 'nc') || str_contains($license, 'nd') || str_contains($license, 'sampling')) {
            return null; // not for business use under a video
        }
        $genres = array_values(array_filter(array_map('strval', (array) ($r['genres'] ?? []))));

        return [
            'id' => (string) $r['id'],
            'from' => 'openverse',
            'title' => mb_substr((string) ($r['title'] ?? 'Untitled'), 0, 150),
            'creator' => mb_substr((string) ($r['creator'] ?? ''), 0, 120),
            'duration' => isset($r['duration']) ? round(((int) $r['duration']) / 1000, 1) : null,
            'license' => $license,
            'licenseLabel' => self::licenseLabel($license, (string) ($r['license_version'] ?? '')),
            'needsCredit' => ! in_array($license, ['cc0', 'pdm'], true),
            'attribution' => (string) ($r['attribution'] ?? ''),
            'previewUrl' => (string) $r['url'],
            'landingUrl' => (string) ($r['foreign_landing_url'] ?? ''),
            'source' => (string) ($r['source'] ?? $r['provider'] ?? ''),
            'tags' => mb_substr(implode(', ', array_slice($genres, 0, 3)), 0, 80),
        ];
    }

    public static function licenseLabel(string $license, string $version): string
    {
        return match ($license) {
            'cc0' => 'CC0 (free, no credit)',
            'pdm' => 'Public domain',
            default => 'CC ' . strtoupper($license) . ($version ? ' ' . $version : '') . ' (credit needed)',
        };
    }

    /** Downloads an Openverse track into the admin's library. */
    public static function import(int $userId, string $openverseId, ?int $projectId = null): StudioMedia
    {
        if (! preg_match('/^[0-9a-f-]{20,40}$/i', $openverseId)) {
            throw new RuntimeException('That track id is not one from the music library.');
        }
        $existing = StudioMedia::active()->forUser($userId)->where('source', 'library')->where('status', 'ready')
            ->where('meta->openverseId', $openverseId)->first();
        if ($existing) {
            return $existing;
        }

        $res = self::openverse()->get(rtrim((string) config('studio.music.openverse_url'), '/') . '/' . $openverseId . '/');
        if (! $res->successful()) {
            throw new RuntimeException('The music library could not find that track any more.');
        }
        $row = self::row($res->json());
        if (! $row) {
            throw new RuntimeException('That track\'s licence does not allow business use.');
        }

        return self::store($userId, $projectId, $row['previewUrl'], self::HOSTS, $row, [
            'openverseId' => $openverseId,
            'license' => $row['licenseLabel'],
            'licenseCode' => $row['license'],
            'attribution' => $row['needsCredit'] ? ($row['attribution'] ?: ('"' . $row['title'] . '" by ' . $row['creator'] . ', ' . $row['licenseLabel'])) : null,
            'creator' => $row['creator'],
            'landingUrl' => $row['landingUrl'],
            'sourceSite' => $row['source'],
        ]);
    }

    /**
     * Downloads a track from one of `hosts` (https only, at most MAX_BYTES)
     * into the library. row: title, creator, duration. meta: kept with it.
     */
    public static function store(int $userId, ?int $projectId, string $url, array $hosts, array $row, array $meta): StudioMedia
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowed = collect($hosts)->contains(fn ($h) => $host === $h || str_ends_with($host, '.' . $h));
        if (! str_starts_with($url, 'https://') || ! $allowed) {
            throw new RuntimeException('That track is stored somewhere this server does not download from.');
        }

        // incompetech.com sends its 320 kbps files slowly at times (9 MB took
        // from 12 seconds to 2 minutes in a test): the request may run long
        @set_time_limit(300);
        ignore_user_abort(true);
        $tmp = tempnam(sys_get_temp_dir(), 'stm');
        try {
            $file = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->connectTimeout(20)->timeout(240)
                ->withOptions(['sink' => $tmp, 'allow_redirects' => ['max' => 3, 'protocols' => ['https']]])->get($url);
            if (! $file->successful()) {
                throw new RuntimeException('The track could not be downloaded (' . $file->status() . ').');
            }
            $size = (int) filesize($tmp);
            if ($size <= 0 || $size > self::MAX_BYTES) {
                throw new RuntimeException('The track file is empty or too big.');
            }
            $mime = strtolower(trim(explode(';', (string) $file->header('Content-Type'))[0]));
            if (! str_starts_with($mime, 'audio/') && $mime !== 'application/ogg') {
                $mime = 'audio/mpeg';
            }
            $ext = match (true) {
                str_contains($mime, 'ogg') => 'ogg',
                str_contains($mime, 'wav') => 'wav',
                str_contains($mime, 'flac') => 'flac',
                str_contains($mime, 'mp4'), str_contains($mime, 'aac') => 'm4a',
                default => 'mp3',
            };
            $path = StudioStorage::newPath($userId, $ext, 'music');
            StudioStorage::putLocalFile($path, $tmp, $mime);
        } finally {
            @unlink($tmp);
        }

        return StudioMedia::create([
            'usersId' => $userId,
            'projectId' => $projectId,
            'kind' => 'audio',
            'source' => 'library',
            'name' => mb_substr($row['title'] . (! empty($row['creator']) ? ' — ' . $row['creator'] : ''), 0, 190),
            'path' => $path,
            'mime' => $mime,
            'sizeBytes' => $size,
            'durationMs' => ! empty($row['duration']) ? (int) ($row['duration'] * 1000) : null,
            'status' => 'ready',
            'meta' => $meta,
            'delete_status' => 'active',
        ]);
    }
}
