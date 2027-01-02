<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioLibraryFile;
use App\Models\StudioLibraryPost;
use App\Models\StudioMedia;
use App\Models\StudioPostPillar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Post library (2026-12-07): ready-made posts per company, sorted by
 * pillar, each a small project with one file per platform.
 *
 *   starter files   database/data/studio-library/<brandKey>/batch-NN.json:
 *                   arrays of { key, pillar, title, words, thinking, sources,
 *                   image (a free-licence photo, credit resolved), alt,
 *                   captions { facebook, instagram, linkedin, x } }; a caption
 *                   writes the company's site as {website} (the brand's Website)
 *   files           one per platform the company posts to (filePlatforms:
 *                   2026-12-09 per company; X is off, so its captions are
 *                   ignored); Pinterest and Reddit captions are made from the
 *                   others (derivedCaptions) and follow them while untouched
 *   loadStarter     adds a company's ready-made posts to an admin's library
 *                   (seedKey: never twice, not even after one was deleted)
 *   refreshStarter  when the files are rewritten (2026-12-08: easier Taglish),
 *                   brings the admin's copies up to date, but only the words
 *                   and captions still exactly as an earlier version had them
 *                   (fingerprints in database/data/studio-library-history,
 *                   made by `php artisan studio:library-history` BEFORE the
 *                   files are replaced); anything the admin edited, a design
 *                   already made, a file already scheduled stays as it is
 *   PH celebrations a pillar of one post per celebration; such a post names
 *                   its `occasion` (config studio.library.occasions)
 *   fetchPhotos     copies the posts' photos into the admin's Studio library
 *                   (source "stock"), a few at a time: from the page while it
 *                   is open, and from studio:run --ai every minute
 *
 * The designs themselves are built in the browser from the words, the photo
 * and the template (public/studio-app/js/studio-design-library.js).
 */
class StudioPostLibrary
{
    public const PILLAR_CODES = [
        'edu' => 'educational', 'opi' => 'critical_opinion', 'wow' => 'amazing_share', 'quo' => 'quotes',
        'tip' => 'tips', 'sto' => 'stories', 'ask' => 'questions', 'myt' => 'myth_fact', 'cel' => 'ph_celebrations',
        'tri' => 'trivia', // 2027-01-02
    ];

    /** The error code of a photo that will never copy (moved, gone, not allowed): not tried again. */
    private const REFUSED = 410;

    /** The error code of "the photo site is busy" (429/503): all copies pause, the post keeps its tries. */
    private const BUSY = 429;

    private const BUSY_KEY = 'studio-library-photos-paused';

    /** The words a post can put on its picture (body and cta since 2026-12-09: the AI post maker's layouts; kept last so old fingerprints stay the same). */
    public const WORDS = ['label', 'headline', 'sub', 'quote', 'name', 'quoteType', 'points', 'body', 'cta'];

    public static function dir(?string $brandKey = null): string
    {
        $base = rtrim((string) (config('studio.library.starter_dir') ?: database_path('data/studio-library')), '\/');

        return $brandKey === null ? $base : $base . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9_-]/', '', strtolower($brandKey));
    }

    /** Every ready-made post of a company, in file order. */
    public static function starterPosts(string $brandKey): array
    {
        $dir = self::dir($brandKey);
        if (! is_dir($dir)) {
            return [];
        }
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [];
        sort($files, SORT_NATURAL);
        $out = [];
        $seen = [];
        foreach ($files as $file) {
            $rows = json_decode((string) file_get_contents($file), true);
            if (! is_array($rows)) {
                Log::warning('Studio post library: ' . basename($file) . ' is not a JSON list.');
                continue;
            }
            foreach ($rows as $row) {
                $key = is_array($row) ? trim((string) ($row['key'] ?? '')) : '';
                if ($key === '' || isset($seen[$key]) || empty($row['pillar']) || ! is_array($row['words'] ?? null)) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $row;
            }
        }

        return $out;
    }

    /** How many ready-made posts each company has, by brandKey (cached until a file changes). */
    public static function starterCounts(): array
    {
        $dirs = glob(self::dir() . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
        $stamp = '';
        foreach ($dirs as $d) {
            foreach (glob($d . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
                $stamp .= $f . filemtime($f) . filesize($f);
            }
        }

        return cache()->remember('studio-library-starters-' . md5($stamp), 86400, function () use ($dirs) {
            $out = [];
            foreach ($dirs as $d) {
                $out[basename($d)] = count(self::starterPosts(basename($d)));
            }

            return $out;
        });
    }

    /** A company's ready-made files, as a short fingerprint (changes when one is added, removed or rewritten). */
    public static function stamp(string $brandKey): string
    {
        $parts = [];
        foreach (glob(self::dir($brandKey) . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
            $parts[] = basename($f) . ':' . filesize($f);
        }
        $history = self::historyFile($brandKey);
        if (is_file($history)) {
            $parts[] = 'history:' . filesize($history);
        }
        sort($parts);

        return substr(md5(implode('|', $parts)), 0, 16);
    }

    /**
     * A celebration of the PH celebrations pillar: {key, name, when, tone, span, approx}
     * ("when" is a studio-calendar.js rule; null = any day), or null when unknown.
     */
    public static function occasion($key): ?array
    {
        $key = is_string($key) ? $key : '';
        $o = $key !== '' ? (config('studio.library.occasions')[$key] ?? null) : null;
        if (! is_array($o)) {
            return null;
        }

        return [
            'key' => $key,
            'name' => (string) ($o[0] ?? $key),
            'when' => $o[1] ?? null,
            'tone' => (string) ($o[2] ?? 'festive'),
            'span' => (int) ($o[3] ?? 1),
            'approx' => (bool) ($o[4] ?? false),
        ];
    }

    /** The design template of the Nth post (1-based) of a pillar (a company's own templates first, see library.brand_templates). */
    public static function templateFor(string $pillarKey, int $n, ?string $brandKey = null): string
    {
        $all = (array) config('studio.library.templates', []);
        $own = $brandKey !== null ? (array) config('studio.library.brand_templates.' . $brandKey, []) : [];
        $list = array_values((array) ($own[$pillarKey] ?? $own['*'] ?? $all[$pillarKey] ?? $all['*'] ?? ['libtop']));

        return (string) ($list[max(0, $n - 1) % max(1, count($list))] ?? 'libtop');
    }

    /** platform => sizeKey, every kind of file a post can have (platforms turned off, X since 2026-12-09, never). */
    public static function platforms(): array
    {
        return array_filter((array) config('studio.library.files', []),
            fn ($size, $platform) => ! \App\Services\Studio\Platforms\StudioPlatforms::isOff((string) $platform), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The files a company's posts have (2026-12-09): one per platform it posts
     * to that takes photos, an account platform that posts another one's file
     * mapped through config('studio.library.file_for') (a Facebook profile
     * posts the Facebook file, a LinkedIn Page the LinkedIn one). In the order
     * of config('studio.library.files').
     *
     * @return list<string>
     */
    public static function filePlatforms(StudioBrand $brand): array
    {
        $map = (array) config('studio.library.file_for', []);
        $want = array_map(fn ($p) => (string) ($map[$p] ?? $p), $brand->platformKeys());

        return array_values(array_filter(array_keys(self::platforms()), fn ($k) => in_array($k, $want, true)));
    }

    /**
     * The reel files a company's posts can have (2026-12-09): one per platform
     * it posts to that takes a 9:16 video as a reel (Facebook Reels, Instagram
     * Reels, YouTube Shorts, TikTok), a Facebook profile posting the Facebook
     * one. In the order of config('studio.library.reels').
     *
     * @return list<string>
     */
    public static function reelPlatforms(StudioBrand $brand): array
    {
        $map = (array) config('studio.library.file_for', []);
        $want = array_map(fn ($p) => (string) ($map[$p] ?? $p), $brand->platformKeys());

        return array_values(array_filter((array) config('studio.library.reels', []),
            fn ($k) => in_array($k, $want, true) && ! \App\Services\Studio\Platforms\StudioPlatforms::isOff((string) $k)));
    }

    /**
     * Gives a post its reel: the video (a 9:16 MP4 in the admin's library) on
     * a file per platform. Files it has keep their captions (unless new ones
     * are given) and take the new video; missing ones are made with the given
     * captions, else ones made from its photo captions (reelCaptions).
     * Returns the reel files.
     */
    public static function makeReels(StudioLibraryPost $post, int $mediaId, array $platforms, array $captions = [])
    {
        $post->loadMissing('files');
        $have = $post->reels()->get()->keyBy('platform');
        $photo = $post->files->mapWithKeys(fn (StudioLibraryFile $f) => [$f->platform => (string) $f->caption])->all();
        $derived = self::reelCaptions($photo, $platforms, (string) $post->title);
        $order = 100;
        foreach ($platforms as $platform) {
            $given = trim((string) ($captions[$platform] ?? ''));
            $file = $have->get($platform);
            if ($file) {
                $file->update(['mediaId' => $mediaId] + ($given !== '' ? ['caption' => $given] : []));
            } else {
                StudioLibraryFile::create([
                    'usersId' => $post->usersId,
                    'postId' => $post->id,
                    'platform' => $platform,
                    'kind' => 'reel',
                    'sizeKey' => 'reel',
                    'caption' => ($given !== '' ? $given : trim((string) ($derived[$platform] ?? ''))) ?: null,
                    'mediaId' => $mediaId,
                    'sortOrder' => $order,
                    'delete_status' => 'active',
                ]);
            }
            $order++;
        }
        // a platform the company no longer posts to loses its reel file
        foreach ($have as $platform => $file) {
            if (! in_array($platform, $platforms, true)) {
                $file->update(['delete_status' => 'deleted']);
            }
        }

        return $post->reels()->get();
    }

    /**
     * Captions for a reel made from a post's photo captions: Facebook and
     * Instagram take their own; YouTube the title on the first line (it
     * becomes the video's title), the words without hashtags, then #Shorts;
     * TikTok the opening lines cut to about 300 characters and up to five of
     * the hashtags.
     *
     * @param  array<string, string>  $photo
     * @return array<string, string>
     */
    public static function reelCaptions(array $photo, array $platforms, string $title = ''): array
    {
        $base = '';
        foreach (['instagram', 'facebook', 'linkedin', 'pinterest'] as $from) {
            if (trim((string) ($photo[$from] ?? '')) !== '') {
                $base = trim((string) $photo[$from]);
                break;
            }
        }
        $tags = [];
        $plain = trim((string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace("/[ \t]+\n/", "\n", (string) preg_replace_callback('/(^|\s)#[\p{L}\p{N}_]+/u', function ($m) use (&$tags) {
            $tags[] = trim($m[0]);

            return $m[1];
        }, $base))));
        $tags = array_values(array_unique($tags));
        $out = [];
        foreach ($platforms as $p) {
            if (in_array($p, ['facebook', 'instagram'], true)) {
                $out[$p] = trim((string) ($photo[$p] ?? '')) ?: $base;
            } elseif ($p === 'youtube') {
                $head = trim(str_replace('*', '', $title));
                $head = $head !== '' ? self::cutWords($head, 90) : self::cutWords((string) strtok($plain, "\n"), 90);
                $tail = trim('#Shorts ' . implode(' ', array_slice(array_filter($tags, fn ($t) => strcasecmp($t, '#Shorts') !== 0), 0, 3)));
                $out[$p] = $head . "\n\n" . ($plain !== '' ? self::cutWords($plain, 900) . "\n\n" : '') . $tail;
            } elseif ($p === 'tiktok') {
                $tail = $tags ? "

" . implode(' ', array_slice($tags, 0, 5)) : '';
                $paras = preg_split("/\n\s*\n/", $plain) ?: [];
                $short = trim(implode("\n", array_slice(array_values(array_filter(array_map('trim', $paras))), 0, 2)));
                $out[$p] = trim(self::cutWords($short !== '' ? $short : $plain, max(60, 300 - mb_strlen($tail))) . $tail);
            }
        }

        return array_filter($out, fn ($c) => trim((string) $c) !== '');
    }

    /** The file platform an account posts (its own, or the one it shares: fbprofile → facebook). */
    public static function fileFor(string $accountPlatform): string
    {
        return (string) (((array) config('studio.library.file_for', []))[$accountPlatform] ?? $accountPlatform);
    }

    /**
     * Gives a post the files its company's platforms need and it does not have
     * yet (Pinterest and Reddit came 2026-12-09), their captions made from its
     * other captions. Returns how many were added.
     */
    public static function ensureFiles(StudioLibraryPost $post, StudioBrand $brand): int
    {
        $post->loadMissing('files');
        $missing = array_values(array_diff(self::filePlatforms($brand), $post->files->pluck('platform')->all()));
        if (! $missing) {
            return 0;
        }
        $captions = $post->files->mapWithKeys(fn (StudioLibraryFile $f) => [$f->platform => (string) $f->caption])->all();
        self::makeFiles($post, self::derivedCaptions($captions, $missing, (string) $post->title), $missing, $post->files->count());
        $post->unsetRelation('files');

        return count($missing);
    }

    /**
     * Captions for platforms a post has none for, made from the ones it has
     * (Facebook's first, then Instagram's, then LinkedIn's): Pinterest's is the
     * pin description (500 characters, at most 3 hashtags); Reddit's has no
     * hashtags or emoji-only lines (Reddit frowns on them) and starts with the
     * words, the title going in the post's own title box.
     *
     * @param  array<string, string>  $captions
     * @return array<string, string>
     */
    public static function derivedCaptions(array $captions, array $platforms, string $title = ''): array
    {
        $base = '';
        foreach (['facebook', 'instagram', 'linkedin', 'x'] as $from) {
            if (trim((string) ($captions[$from] ?? '')) !== '') {
                $base = trim((string) $captions[$from]);
                break;
            }
        }
        $out = [];
        foreach ($platforms as $p) {
            if (trim((string) ($captions[$p] ?? '')) !== '' || $base === '') {
                continue;
            }
            if ($p === 'pinterest') {
                $tags = [];
                $text = preg_replace_callback('/(^|\s)#[\p{L}\p{N}_]+/u', function ($m) use (&$tags) {
                    $tags[] = trim($m[0]);

                    return $m[1];
                }, $base);
                $text = trim((string) preg_replace("/[ \t]+\n/", "\n", (string) preg_replace("/\n{3,}/", "\n\n", (string) $text)));
                $tail = $tags ? "\n\n" . implode(' ', array_slice(array_unique($tags), 0, 3)) : '';
                $out[$p] = self::cutWords($text, 500 - mb_strlen($tail)) . $tail;
            } elseif ($p === 'reddit') {
                $lines = array_filter(array_map('rtrim', explode("\n", (string) preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $base))),
                    fn ($l) => trim($l) === '' || preg_match('/[\p{L}\p{N}]/u', $l));
                $out[$p] = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
            } else {
                $out[$p] = $base;
            }
        }

        return $out;
    }

    /** $text cut to $max characters at a word, with "…". */
    private static function cutWords(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, max(1, $max - 1));
        $at = mb_strrpos($cut, ' ');

        return rtrim($at !== false && $at > $max * 0.6 ? mb_substr($cut, 0, $at) : $cut, " ,.;:-\n") . '…';
    }

    /** Only the known word fields, trimmed (points: a list of up to 6 short lines). */
    public static function cleanWords($words): array
    {
        $words = is_array($words) ? $words : [];
        $out = [];
        foreach (self::WORDS as $k) {
            if (! array_key_exists($k, $words)) {
                continue;
            }
            if ($k === 'points') {
                $pts = array_values(array_filter(array_map(fn ($p) => mb_substr(trim((string) $p), 0, 200), (array) $words['points']), fn ($p) => $p !== ''));
                if ($pts) {
                    $out['points'] = array_slice($pts, 0, 6);
                }
                continue;
            }
            $v = mb_substr(trim((string) $words[$k]), 0, $k === 'quote' ? 400 : 240);
            if ($v !== '') {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * A company's ready-made posts into an admin's library.
     *
     * @return array{added: int, skipped: int}
     */
    public static function loadStarter(int $userId, StudioBrand $brand): array
    {
        $rows = self::starterPosts((string) $brand->brandKey);
        $pillars = StudioPostPillar::query()->get()->keyBy('pillarKey');
        $have = StudioLibraryPost::forUser($userId)->whereNotNull('seedKey')->pluck('seedKey')->flip();
        $added = 0;
        $skipped = 0;
        foreach (array_chunk($rows, 25) as $chunk) {
            DB::transaction(function () use ($chunk, $userId, $brand, $pillars, &$have, &$added, &$skipped) {
                foreach ($chunk as $row) {
                    $key = mb_substr((string) $row['key'], 0, 60);
                    $pillar = $pillars->get((string) $row['pillar']);
                    if (isset($have[$key]) || ! $pillar) {
                        $skipped++;
                        continue;
                    }
                    $n = preg_match('/-(\d+)$/', $key, $m) ? (int) $m[1] : 1;
                    $words = self::cleanWords($row['words']);
                    $template = self::templateFor($pillar->pillarKey, $n, (string) $brand->brandKey);
                    $image = is_array($row['image'] ?? null) ? $row['image'] : null;
                    $photo = $image && ! empty($image['url']) ? self::photoFromImage($image) : null;
                    $post = StudioLibraryPost::create([
                        'usersId' => $userId,
                        'brandId' => $brand->id,
                        'pillarId' => $pillar->id,
                        'title' => mb_substr(trim((string) ($row['title'] ?? '')) ?: Str::limit(strip_tags(str_replace('*', '', (string) ($words['headline'] ?? $words['quote'] ?? 'Post'))), 140), 0, 150),
                        'template' => $template,
                        'words' => $words,
                        'thinking' => trim((string) ($row['thinking'] ?? '')) ?: null,
                        'sources' => array_values(array_filter(array_map('strval', (array) ($row['sources'] ?? [])))),
                        'alt' => mb_substr(trim((string) ($row['alt'] ?? '')), 0, 300) ?: null,
                        'photo' => $photo,
                        'source' => 'starter',
                        'seedKey' => $key,
                        'occasion' => self::occasion($row['occasion'] ?? null) ? (string) $row['occasion'] : null,
                        'delete_status' => 'active',
                    ]);
                    $captions = self::withWebsite((array) ($row['captions'] ?? []), (string) $brand->website);
                    $files = self::filePlatforms($brand);
                    self::makeFiles($post, $captions + self::derivedCaptions($captions, $files, (string) $post->title), $files);
                    $have[$key] = true;
                    $added++;
                }
            });
        }

        return ['added' => $added, 'skipped' => $skipped];
    }

    /**
     * Starter captions write the company's site as {website}, so a new domain
     * only needs the brand's Website field changed. No website: the lines that
     * name it are left out.
     */
    public static function withWebsite(array $captions, string $website): array
    {
        $site = rtrim(trim($website), '/');
        foreach ($captions as $platform => $text) {
            $text = (string) $text;
            if (! str_contains($text, '{website}')) {
                continue;
            }
            $captions[$platform] = $site !== ''
                ? str_replace('{website}', $site, $text)
                : trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", array_filter(explode("\n", $text), fn ($l) => ! str_contains($l, '{website}')))));
        }

        return $captions;
    }

    /** The photo record kept on a post (from a starter file's resolved image). */
    public static function photoFromImage(array $image): array
    {
        $keep = ['ref', 'provider', 'sourceId', 'title', 'creator', 'creatorUrl', 'license', 'licenseVersion', 'licenseUrl', 'url', 'pageUrl', 'width', 'height', 'credit', 'attribution'];
        $photo = [];
        foreach ($keep as $k) {
            if (isset($image[$k]) && $image[$k] !== '') {
                $photo[$k] = is_scalar($image[$k]) ? (is_string($image[$k]) ? mb_substr($image[$k], 0, 600) : $image[$k]) : null;
            }
        }
        $photo['status'] = 'pending';
        $photo['tries'] = 0;

        return $photo;
    }

    /** A post's files: one per platform, with its caption. */
    public static function makeFiles(StudioLibraryPost $post, array $captions, ?array $platforms = null, int $order = 0): void
    {
        foreach (self::platforms() as $platform => $sizeKey) {
            if ($platforms !== null && ! in_array($platform, $platforms, true)) {
                continue;
            }
            StudioLibraryFile::create([
                'usersId' => $post->usersId,
                'postId' => $post->id,
                'platform' => $platform,
                'kind' => 'photo',
                'sizeKey' => $sizeKey,
                'caption' => trim((string) ($captions[$platform] ?? '')) ?: null,
                'sortOrder' => $order++,
                'delete_status' => 'active',
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Rewritten ready-made posts
    // ------------------------------------------------------------------

    public static function historyFile(string $brandKey): string
    {
        $base = rtrim((string) (config('studio.library.history_dir') ?: database_path('data/studio-library-history')), '\/');

        return $base . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9_-]/', '', strtolower($brandKey)) . '.json';
    }

    public static function wordsHash($words): string
    {
        return md5((string) json_encode(self::cleanWords($words), JSON_UNESCAPED_UNICODE));
    }

    /** A caption as it was loaded: as written, and with the {website} lines left out (a brand with no website). */
    public static function captionHashes(string $platform, string $raw): array
    {
        $plain = self::withWebsite([$platform => $raw], '')[$platform];

        return array_values(array_unique([md5(trim($raw)), md5(trim($plain))]));
    }

    /**
     * Adds the fingerprints of the ready-made posts in $fromDir (another copy of
     * the starter folder; default: the current files) to each company's history,
     * so their admins' untouched copies can be brought up to date once the files
     * are rewritten. Run it BEFORE replacing the files.
     *
     * @return array<string, int> brandKey => posts remembered
     */
    public static function remember(?string $fromDir = null): array
    {
        $old = config('studio.library.starter_dir');
        if ($fromDir) {
            config(['studio.library.starter_dir' => $fromDir]);
        }
        try {
            $out = [];
            foreach (glob(self::dir() . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $d) {
                $brandKey = basename($d);
                $history = self::history($brandKey);
                $n = 0;
                foreach (self::starterPosts($brandKey) as $row) {
                    $key = mb_substr((string) $row['key'], 0, 60);
                    $h = $history[$key] ?? ['words' => [], 'captions' => []];
                    $h['words'] = array_values(array_unique(array_merge((array) ($h['words'] ?? []), [self::wordsHash($row['words'])])));
                    foreach ((array) ($row['captions'] ?? []) as $platform => $text) {
                        $h['captions'][$platform] = array_values(array_unique(array_merge((array) ($h['captions'][$platform] ?? []), self::captionHashes((string) $platform, (string) $text))));
                    }
                    $history[$key] = $h;
                    $n++;
                }
                $file = self::historyFile($brandKey);
                if (! is_dir(dirname($file))) {
                    mkdir(dirname($file), 0775, true);
                }
                ksort($history);
                file_put_contents($file, json_encode(['about' => 'Fingerprints (md5) of earlier versions of the ready-made posts: StudioPostLibrary::refreshStarter updates a copy only while it still matches one.', 'posts' => $history], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
                $out[$brandKey] = $n;
            }

            return $out;
        } finally {
            config(['studio.library.starter_dir' => $old]);
        }
    }

    /** key => {words: [md5], captions: {platform: [md5]}} of a company's earlier versions. */
    public static function history(string $brandKey): array
    {
        $file = self::historyFile($brandKey);
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data['posts'] ?? null) ? $data['posts'] : [];
    }

    /**
     * Brings an admin's ready-made posts of a company up to the current files:
     * the words while they are exactly an earlier version's and no file was made
     * into a design yet, each caption while it is exactly an earlier version's
     * and that file was never scheduled.
     *
     * @return int posts updated
     */
    public static function refreshStarter(int $userId, StudioBrand $brand): int
    {
        $history = self::history((string) $brand->brandKey);
        if (! $history) {
            return 0;
        }
        $rows = [];
        foreach (self::starterPosts((string) $brand->brandKey) as $row) {
            $rows[mb_substr((string) $row['key'], 0, 60)] = $row;
        }
        $site = rtrim(trim((string) $brand->website), '/');
        $updated = 0;
        StudioLibraryPost::active()->forUser($userId)->where('brandId', $brand->id)->where('source', 'starter')
            ->whereIn('seedKey', array_keys(array_intersect_key($rows, $history)))
            ->with('files')->chunkById(100, function ($posts) use ($rows, $history, $site, &$updated) {
                DB::transaction(function () use ($posts, $rows, $history, $site, &$updated) {
                    foreach ($posts as $post) {
                        $row = $rows[$post->seedKey];
                        $was = $history[$post->seedKey];
                        $changed = false;
                        $words = self::cleanWords($row['words']);
                        $designed = $post->files->contains(fn (StudioLibraryFile $f) => (bool) $f->projectId);
                        if (! $designed && self::wordsHash($post->words) !== self::wordsHash($words)
                            && in_array(self::wordsHash($post->words), (array) ($was['words'] ?? []), true)) {
                            $post->words = $words;
                            $post->save();
                            $changed = true;
                        }
                        $captions = self::withWebsite((array) ($row['captions'] ?? []), $site);
                        $before = $post->files->mapWithKeys(fn (StudioLibraryFile $f) => [$f->platform => trim((string) $f->caption)])->all();
                        foreach ($post->files as $file) {
                            $new = trim((string) ($captions[$file->platform] ?? ''));
                            $now = trim((string) $file->caption);
                            if ($new === '' || $new === $now || $file->lastScheduledAt) {
                                continue;
                            }
                            $seen = [md5($now)];
                            if ($site !== '' && str_contains($now, $site)) {
                                $seen[] = md5(trim(str_replace($site, '{website}', $now)));
                            }
                            if (array_intersect($seen, (array) ($was['captions'][$file->platform] ?? []))) {
                                $file->caption = $new;
                                $file->save();
                                $changed = true;
                            }
                        }
                        // captions made from the others (Pinterest, Reddit: the files have none of their own) follow them while untouched
                        $after = $post->files->mapWithKeys(fn (StudioLibraryFile $f) => [$f->platform => trim((string) $f->caption)])->all();
                        if ($after !== $before) {
                            foreach ($post->files as $file) {
                                if (trim((string) ($captions[$file->platform] ?? '')) !== '' || $file->lastScheduledAt) {
                                    continue;
                                }
                                $others = fn (array $all) => array_diff_key($all, [$file->platform => true]);
                                $old = self::derivedCaptions($others($before), [$file->platform], (string) $post->title)[$file->platform] ?? null;
                                $new = self::derivedCaptions($others($after), [$file->platform], (string) $post->title)[$file->platform] ?? null;
                                if ($old !== null && $new !== null && $new !== $old && trim((string) $file->caption) === $old) {
                                    $file->caption = $new;
                                    $file->save();
                                    $changed = true;
                                }
                            }
                        }
                        $updated += $changed ? 1 : 0;
                    }
                });
            });

        return $updated;
    }

    /**
     * Takes away (soft delete) an admin's ready-made posts of a company that the
     * files no longer have (2026-12-24: John Tugare's library was written again
     * under new keys), but only untouched ones: the words and every caption still
     * exactly a ready-made version's, no file made into a design, given a photo of
     * its own or ever scheduled, no reel, not tagged Custom. Posts the admin
     * changed or used stay. Needs the old files remembered first (remember()).
     *
     * @return int posts taken away
     */
    public static function retireStarter(int $userId, StudioBrand $brand): int
    {
        $history = self::history((string) $brand->brandKey);
        if (! $history) {
            return 0;
        }
        $current = [];
        foreach (self::starterPosts((string) $brand->brandKey) as $row) {
            $current[mb_substr((string) $row['key'], 0, 60)] = true;
        }
        $gone = array_keys(array_diff_key($history, $current));
        if (! $gone) {
            return 0;
        }
        $site = rtrim(trim((string) $brand->website), '/');
        $retired = 0;
        StudioLibraryPost::active()->forUser($userId)->where('brandId', $brand->id)->where('source', 'starter')
            ->whereIn('seedKey', $gone)
            ->chunkById(100, function ($posts) use ($history, $site, &$retired) {
                foreach ($posts as $post) {
                    if (self::touchedStarter($post, (array) ($history[$post->seedKey] ?? []), $site)) {
                        continue;
                    }
                    $post->update(['delete_status' => 'deleted']);
                    $retired++;
                }
            });

        return $retired;
    }

    /** Has the admin changed or used a ready-made post ($was: its history entry)? */
    private static function touchedStarter(StudioLibraryPost $post, array $was, string $site): bool
    {
        if (! in_array(self::wordsHash($post->words), (array) ($was['words'] ?? []), true)) {
            return true;
        }
        if ((int) ($post->timesScheduled ?? 0) > 0 || $post->lastScheduledAt || ! empty($post->custom)) {
            return true;
        }
        $files = StudioLibraryFile::query()->where('postId', $post->id)->where('delete_status', 'active')->get();
        if ($files->contains(fn (StudioLibraryFile $f) => $f->kind !== 'photo' || $f->projectId || $f->mediaId || ! empty($f->mediaIds) || $f->lastScheduledAt || $f->lastPostId)) {
            return true;
        }
        $captions = $files->mapWithKeys(fn (StudioLibraryFile $f) => [$f->platform => trim((string) $f->caption)])->all();
        foreach ($files as $file) {
            $now = trim((string) $file->caption);
            if ($now === '') {
                continue;
            }
            $known = (array) ($was['captions'][$file->platform] ?? []);
            if ($known) {
                $seen = [md5($now)];
                if ($site !== '' && str_contains($now, $site)) {
                    $seen[] = md5(trim(str_replace($site, '{website}', $now)));
                }
                if (! array_intersect($seen, $known)) {
                    return true;
                }
                continue;
            }
            // a caption made from the others (Pinterest, Reddit) is untouched while it still is that
            $made = self::derivedCaptions(array_diff_key($captions, [$file->platform => true]), [$file->platform], (string) $post->title)[$file->platform] ?? null;
            if ($made === null || trim((string) $made) !== $now) {
                return true;
            }
        }

        return false;
    }

    /** True when a photo licence asks for a credit (CC BY). */
    public static function needsCredit(array $photo): bool
    {
        return strtolower((string) ($photo['license'] ?? '')) === 'by';
    }

    // ------------------------------------------------------------------
    // Photos into the library
    // ------------------------------------------------------------------

    /**
     * Copies waiting photos into their admins' libraries.
     *
     * @return array{done: int, failed: int, left: int}
     */
    public static function fetchPhotos(int $limit, ?int $userId = null): array
    {
        $done = 0;
        $failed = 0;
        $now = now('Asia/Manila');
        $q = StudioLibraryPost::active()->whereNull('photoMediaId')->where('photo', 'like', '%"status":"pending"%');
        if ($userId) {
            $q->forUser($userId);
        }
        // a copy that died half-way (the request was killed) is tried again after 10 minutes
        $stale = StudioLibraryPost::active()->whereNull('photoMediaId')->where('photo', 'like', '%"status":"fetching"%')
            ->where('updated_at', '<', $now->copy()->subMinutes(10));
        if ($userId) {
            $stale->forUser($userId);
        }
        foreach ($stale->limit(20)->get() as $p) {
            $photo = (array) $p->photo;
            $photo['status'] = 'pending';
            $p->forceFill(['photo' => $photo])->save();
        }

        $posts = cache()->has(self::BUSY_KEY) ? collect() : $q->orderBy('id')->limit($limit * 3)->get();
        foreach ($posts as $post) {
            if ($done + $failed >= $limit) {
                break;
            }
            $photo = (array) $post->photo;
            if (($photo['status'] ?? '') !== 'pending' || (! empty($photo['nextAt']) && strtotime((string) $photo['nextAt']) > $now->getTimestamp())) {
                continue;
            }
            if (! self::claim($post)) {
                continue;
            }
            if ($done + $failed > 0 && ($gap = (int) config('studio.library.photo_gap_ms', 0)) > 0) {
                usleep(min($gap, 10000) * 1000); // not in bursts
            }
            try {
                $media = self::copyPhoto($post->usersId, (array) $post->photo, $post);
                $photo = (array) $post->photo;
                $photo['status'] = 'ready';
                unset($photo['error'], $photo['nextAt']);
                $post->forceFill(['photoMediaId' => $media->id, 'photo' => $photo])->save();
                $done++;
            } catch (\Throwable $e) {
                $photo = (array) $post->photo;
                if ($e->getCode() === self::BUSY) {
                    // not this photo's fault: it waits with the rest (gives up only after many pauses)
                    $photo['busy'] = (int) ($photo['busy'] ?? 0) + 1;
                    $photo['status'] = $photo['busy'] < 20 ? 'pending' : 'failed';
                    $photo['error'] = mb_substr($e->getMessage(), 0, 240);
                    $failed += $photo['status'] === 'failed' ? 1 : 0;
                    $post->forceFill(['photo' => $photo])->save();
                    break;
                }
                $tries = (int) ($photo['tries'] ?? 0) + 1;
                $photo['tries'] = $tries;
                $photo['error'] = mb_substr($e->getMessage(), 0, 240);
                if ($tries < 3 && $e->getCode() !== self::REFUSED) {
                    $photo['status'] = 'pending';
                    $photo['nextAt'] = $now->copy()->addMinutes(5 * $tries)->format('Y-m-d H:i:s');
                } else {
                    $photo['status'] = 'failed';
                    $failed++;
                }
                $post->forceFill(['photo' => $photo])->save();
                if ($e->getCode() !== self::REFUSED) {
                    Log::info('Studio post library: photo for post ' . $post->id . ' not copied: ' . $e->getMessage());
                }
            }
        }

        $left = StudioLibraryPost::active()->whereNull('photoMediaId')
            ->where(fn ($w) => $w->where('photo', 'like', '%"status":"pending"%')->orWhere('photo', 'like', '%"status":"fetching"%'));
        if ($userId) {
            $left->forUser($userId);
        }

        return ['done' => $done, 'failed' => $failed, 'left' => $left->count()];
    }

    /** Marks a post's photo "fetching" unless another run got there first. */
    private static function claim(StudioLibraryPost $post): bool
    {
        $raw = $post->getRawOriginal('photo');
        $photo = (array) $post->photo;
        $photo['status'] = 'fetching';
        $new = json_encode($photo);
        $n = DB::table('studio_library_posts')->where('id', $post->id)->where('photo', $raw)
            ->update(['photo' => $new, 'updated_at' => now('Asia/Manila')]);
        if ($n !== 1) {
            return false;
        }
        $post->refresh();

        return true;
    }

    /** One photo into the admin's library (the same address is copied once). */
    public static function copyPhoto(int $userId, array $photo, ?StudioLibraryPost $post = null): StudioMedia
    {
        $url = (string) ($photo['url'] ?? '');
        if (! self::allowedUrl($url)) {
            throw new RuntimeException('That photo is stored somewhere this server does not download from.', self::REFUSED);
        }
        // meta.sourceHash: md5 of the address, so the lookup needs no JSON path
        $hash = md5($url);
        $existing = StudioMedia::active()->forUser($userId)->where('source', 'stock')->where('status', 'ready')
            ->where('meta', 'like', '%' . $hash . '%')->get()
            ->first(fn (StudioMedia $m) => (((array) $m->meta)['sourceUrl'] ?? null) === $url);
        if ($existing) {
            return $existing;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'stp');
        $paths = [];
        try {
            $res = Http::withHeaders(['User-Agent' => (string) config('studio.library.user_agent'), 'Accept' => 'image/*'])
                ->timeout(90)
                ->withOptions([
                    'sink' => $tmp,
                    'allow_redirects' => [
                        'max' => 3,
                        'protocols' => ['https'],
                        'on_redirect' => function ($request, $response, $uri) {
                            if (! self::allowedUrl((string) $uri)) {
                                throw new RuntimeException('The photo moved somewhere this server does not download from.', self::REFUSED);
                            }
                        },
                    ],
                ])->get($url);
            if ($res->status() === 429 || $res->status() === 503) {
                // the photo site asks us to slow down: every copy pauses (Retry-After, 1 to 30 minutes)
                $wait = (int) $res->header('Retry-After');
                cache()->put(self::BUSY_KEY, true, max(60, min(1800, $wait > 0 ? $wait : 120)));
                throw new RuntimeException('The photo site asked us to slow down (' . $res->status() . '); copying again in a few minutes.', self::BUSY);
            }
            if ($res->status() === 404 || $res->status() === 410) {
                throw new RuntimeException('The photo is not there any more (' . $res->status() . ').', self::REFUSED);
            }
            if (! $res->successful()) {
                throw new RuntimeException('The photo could not be downloaded (' . $res->status() . ').');
            }
            $size = (int) filesize($tmp);
            if ($size <= 0 || $size > (int) config('studio.library.photo_max_bytes', 25 * 1024 * 1024)) {
                throw new RuntimeException('The photo file is empty or too big.', self::REFUSED);
            }
            $info = @getimagesize($tmp);
            if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                throw new RuntimeException('The download is not a JPEG, PNG or WEBP photo.', self::REFUSED);
            }
            [$file, $mime, $w, $h] = self::normalise($tmp, $info, $size);
            $ext = $mime === 'image/png' ? 'png' : 'jpg';
            $path = StudioStorage::newPath($userId, $ext);
            StudioStorage::putLocalFile($path, $file, $mime);
            $paths[] = $path;
            $thumbPath = null;
            if ($thumb = self::thumb($file, $mime)) {
                $thumbPath = StudioStorage::newPath($userId, 'jpg', 'thumbs');
                StudioStorage::putBytes($thumbPath, $thumb, 'image/jpeg');
                $paths[] = $thumbPath;
            }
            if ($file !== $tmp) {
                @unlink($file);
            }
            $name = trim((string) ($photo['title'] ?? '')) ?: ($post ? $post->title : 'Free photo');

            $media = StudioMedia::create([
                'usersId' => $userId,
                'kind' => 'image',
                'source' => 'stock',
                'name' => mb_substr(preg_replace('/\s+/', ' ', $name), 0, 180) . '.' . $ext,
                'path' => $path,
                'mime' => $mime,
                'sizeBytes' => StudioStorage::size($path),
                'width' => $w,
                'height' => $h,
                'thumbPath' => $thumbPath,
                'status' => 'ready',
                'meta' => [
                    'sourceUrl' => $url,
                    'sourceHash' => $hash,
                    'provider' => $photo['provider'] ?? null,
                    'sourceId' => $photo['sourceId'] ?? null,
                    'pageUrl' => $photo['pageUrl'] ?? null,
                    'title' => $photo['title'] ?? null,
                    'creator' => $photo['creator'] ?? null,
                    'creatorUrl' => $photo['creatorUrl'] ?? null,
                    'license' => self::licenseLabel($photo),
                    'licenseUrl' => $photo['licenseUrl'] ?? null,
                    'credit' => $photo['credit'] ?? null,
                    // a CC BY photo asks for a credit wherever it is posted
                    'attribution' => self::needsCredit($photo) ? ($photo['credit'] ?? $photo['attribution'] ?? null) : null,
                ],
                'delete_status' => 'active',
            ]);
            $paths = [];

            return $media;
        } finally {
            @unlink($tmp);
            foreach ($paths as $p) {
                StudioStorage::delete($p);
            }
        }
    }

    public static function licenseLabel(array $photo): string
    {
        return match (strtolower((string) ($photo['license'] ?? ''))) {
            'by' => trim('CC BY ' . ($photo['licenseVersion'] ?? '')),
            'cc0' => 'CC0',
            'pdm', 'pd' => 'Public domain',
            default => strtoupper((string) ($photo['license'] ?? '')),
        };
    }

    public static function allowedUrl(string $url): bool
    {
        if (! str_starts_with($url, 'https://')) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return false;
        }
        foreach ((array) config('studio.library.photo_hosts', []) as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A photo fit to post: a JPEG at most 2048 px on its long side (a PNG with
     * see-through parts stays a PNG). Turned upright by its EXIF orientation.
     *
     * @return array{0: string, 1: string, 2: int, 3: int} [file, mime, width, height]
     */
    private static function normalise(string $file, array $info, int $size): array
    {
        [$w, $h, $type] = $info;
        $mime = image_type_to_mime_type($type);
        $orientation = 1;
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            $orientation = (int) ($exif['Orientation'] ?? 1);
        }
        $big = max($w, $h) > 2048;
        if ($type === IMAGETYPE_JPEG && ! $big && $orientation === 1 && $size <= 6 * 1024 * 1024) {
            return [$file, 'image/jpeg', $w, $h];
        }
        if (! function_exists('imagecreatetruecolor')) {
            return [$file, $mime, $w, $h];
        }
        $src = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
            default => false,
        };
        if (! $src) {
            if ($type === IMAGETYPE_WEBP) {
                throw new RuntimeException('This server cannot read WEBP photos.', self::REFUSED);
            }

            return [$file, $mime, $w, $h];
        }
        if (in_array($orientation, [3, 6, 8], true)) {
            $rot = imagerotate($src, [3 => 180, 6 => -90, 8 => 90][$orientation], 0);
            if ($rot) {
                imagedestroy($src);
                $src = $rot;
                [$w, $h] = [imagesx($src), imagesy($src)];
            }
        }
        $scale = min(1, 2048 / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        $alpha = $type === IMAGETYPE_PNG && self::hasAlpha($src, $w, $h);
        if ($alpha) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
        } else {
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        $out = tempnam(sys_get_temp_dir(), 'stn');
        $ok = $alpha ? imagepng($dst, $out, 7) : imagejpeg($dst, $out, 86);
        imagedestroy($dst);
        if (! $ok) {
            @unlink($out);

            return [$file, $mime, $w, $h];
        }

        return [$out, $alpha ? 'image/png' : 'image/jpeg', $nw, $nh];
    }

    private static function hasAlpha($im, int $w, int $h): bool
    {
        $step = max(1, (int) floor(max($w, $h) / 60));
        for ($x = 0; $x < $w; $x += $step) {
            for ($y = 0; $y < $h; $y += $step) {
                if (((imagecolorat($im, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A 640 px JPEG for the grids (null when GD cannot read it). */
    private static function thumb(string $file, string $mime): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }
        $src = $mime === 'image/png' ? @imagecreatefrompng($file) : @imagecreatefromjpeg($file);
        if (! $src) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, 640 / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return $bytes !== '' ? $bytes : null;
    }
}
