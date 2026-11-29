<?php

namespace App\Services\Studio;

use App\Models\StudioMedia;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Free music and sound effects for the editor, from Openverse (WordPress's
 * open catalogue of Creative Commons audio: Jamendo, Freesound, Wikimedia).
 *
 * Only what may be used by a business AND put under a video is asked for
 * (license_type=commercial,modification: CC0, public domain, CC BY, CC BY-SA).
 * CC BY tracks need a credit; Openverse's own credit line is kept with the
 * file and offered when the post is scheduled.
 *
 * No key is needed (100 searches a minute, 1000 a day for this server);
 * results are cached for ten minutes. A chosen track is downloaded into the
 * admin's library, so the editor reads it from this app.
 */
class StudioMusic
{
    /** Where Openverse's audio files live; nothing else is downloaded. */
    private const HOSTS = ['jamendo.com', 'freesound.org', 'wikimedia.org', 'ccmixter.org', 'openverse.org'];

    private const MAX_BYTES = 60 * 1024 * 1024;

    public static function search(string $q, string $category = 'music', int $page = 1): array
    {
        $params = [
            'q' => mb_substr(trim($q) !== '' ? trim($q) : ($category === 'sfx' ? 'whoosh' : 'upbeat'), 0, 200),
            'license_type' => 'commercial,modification',
            'page_size' => 20,
            'page' => max(1, min(12, $page)),
        ];
        if ($category === 'sfx') {
            $params['source'] = 'freesound'; // Freesound results carry no category
            $params['length'] = 'shortest,short';
        } else {
            $params['category'] = 'music';
        }
        $key = 'studio.music.' . md5(json_encode($params));

        return Cache::remember($key, 600, function () use ($params) {
            $res = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->acceptJson()->timeout(25)
                ->get((string) config('studio.music.openverse_url'), $params);
            if ($res->status() === 429) {
                throw new RuntimeException('The free music library is busy (too many searches). Try again in a minute.');
            }
            if (! $res->successful()) {
                throw new RuntimeException('The free music library did not answer (' . $res->status() . '). Try again shortly.');
            }

            return array_values(array_filter(array_map([self::class, 'row'], (array) $res->json('results', []))));
        });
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

        return [
            'id' => (string) $r['id'],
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

    /** Downloads a track into the admin's library. */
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

        $res = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->acceptJson()->timeout(25)
            ->get(rtrim((string) config('studio.music.openverse_url'), '/') . '/' . $openverseId . '/');
        if (! $res->successful()) {
            throw new RuntimeException('The music library could not find that track any more.');
        }
        $row = self::row($res->json());
        if (! $row) {
            throw new RuntimeException('That track\'s licence does not allow business use.');
        }
        $url = $row['previewUrl'];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowed = collect(self::HOSTS)->contains(fn ($h) => $host === $h || str_ends_with($host, '.' . $h));
        if (! str_starts_with($url, 'https://') || ! $allowed) {
            throw new RuntimeException('That track is stored somewhere this server does not download from.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'stm');
        try {
            $file = Http::withHeaders(['User-Agent' => (string) config('studio.music.user_agent')])->timeout(120)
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
            'name' => mb_substr($row['title'] . ($row['creator'] ? ' — ' . $row['creator'] : ''), 0, 190),
            'path' => $path,
            'mime' => $mime,
            'sizeBytes' => $size,
            'durationMs' => $row['duration'] ? (int) ($row['duration'] * 1000) : null,
            'status' => 'ready',
            'meta' => [
                'openverseId' => $openverseId,
                'license' => $row['licenseLabel'],
                'licenseCode' => $row['license'],
                'attribution' => $row['needsCredit'] ? ($row['attribution'] ?: ('"' . $row['title'] . '" by ' . $row['creator'] . ', ' . $row['licenseLabel'])) : null,
                'creator' => $row['creator'],
                'landingUrl' => $row['landingUrl'],
                'sourceSite' => $row['source'],
            ],
            'delete_status' => 'active',
        ]);
    }
}
