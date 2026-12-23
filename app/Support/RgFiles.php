<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Where the Resort Guru admin keeps the files it uploads: builder images and videos, tourist spot
 * photos, the media library, author photos and page editor images. Content stores them as
 * root-relative /storage/{path} URLs, which the Tourist Guide PH site serves.
 *
 * - With the site's bucket set (services.resort_guru.bucket_config = the site environment's
 *   LARAVEL_CLOUD_DISK_CONFIG, or the RG_BUCKET_* keys), a file goes to that bucket and nowhere
 *   else. The site sends /storage/{path} there when the file is not in its deploy, and its rg_media
 *   row carries meta_json {"disk": "bucket"} so the site's pages know the photo exists.
 * - Without it, the file goes to the site's storage/app/public folder (RG_FRONTEND_STORAGE_PATH,
 *   else the XAMPP install beside this app), as before, and ships with the site's next deploy.
 */
class RgFiles
{
    private const XAMPP_ROOT = 'C:\\xampp\\htdocs\\resortguruph\\storage\\app\\public';

    private static ?Filesystem $disk = null;

    /** The site's bucket as an s3 disk config, or null when it is not set. */
    public static function bucketConfig(): ?array
    {
        $raw = config('services.resort_guru.bucket_config');
        $disks = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $cloud = [];
        if (is_array($disks)) {
            foreach ($disks as $d) {
                if (is_array($d) && !empty($d['is_default'])) { $cloud = $d; break; }
            }
            $cloud = $cloud ?: (is_array($disks[0] ?? null) ? $disks[0] : []);
        }
        $own = (array) config('services.resort_guru.bucket', []);
        $cfg = [
            'driver' => 's3',
            'key' => ($own['key'] ?? null) ?: ($cloud['access_key_id'] ?? null),
            'secret' => ($own['secret'] ?? null) ?: ($cloud['access_key_secret'] ?? null),
            'region' => 'auto',
            'bucket' => ($own['name'] ?? null) ?: ($cloud['bucket'] ?? null),
            'url' => ($own['url'] ?? null) ?: ($cloud['url'] ?? null),
            'endpoint' => ($own['endpoint'] ?? null) ?: ($cloud['endpoint'] ?? null),
            'use_path_style_endpoint' => (bool) ($cloud['use_path_style_endpoint'] ?? false),
            'throw' => true,
            'report' => false,
        ];
        return $cfg['key'] && $cfg['secret'] && $cfg['bucket'] && $cfg['endpoint'] ? $cfg : null;
    }

    public static function usesBucket(): bool
    {
        return self::bucketConfig() !== null;
    }

    /** The site's storage/app/public folder, for when there is no bucket. */
    public static function localRoot(): string
    {
        $cfg = (string) config('services.resort_guru.frontend_storage_path');
        if ($cfg !== '') return rtrim($cfg, '/\\');
        return is_dir(self::XAMPP_ROOT) ? self::XAMPP_ROOT : storage_path('app/public');
    }

    public const BUCKET_DISK = 'rg_site_bucket';

    public static function disk(): Filesystem
    {
        if (self::$disk) return self::$disk;
        if ($cfg = self::bucketConfig()) {
            // a named disk, so tests can Storage::fake() it
            if (!config('filesystems.disks.' . self::BUCKET_DISK)) config(['filesystems.disks.' . self::BUCKET_DISK => $cfg]);
            return self::$disk = Storage::disk(self::BUCKET_DISK);
        }
        return self::$disk = Storage::build(['driver' => 'local', 'root' => self::localRoot(), 'throw' => true, 'report' => false]);
    }

    /** Forget the disk picked for this process (after a config change). */
    public static function reset(): void
    {
        self::$disk = null;
    }

    /**
     * Save an upload under $folder ("rg-blocks/2026/12") and return what an rg_media row needs:
     * path (relative, no leading slash), mime, size, width and height (images), and meta_json.
     */
    public static function store(UploadedFile $file, string $folder, string $filename): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: 'bin');
        // the MIME type and size before the temp file goes anywhere
        $mime = '';
        try { $mime = (string) ($file->getMimeType() ?: ''); } catch (\Throwable $e) { $mime = ''; }
        if ($mime === '') {
            $mime = in_array($ext, ['mp4', 'webm', 'mov'], true) ? 'video/' . $ext : 'image/' . ($ext === 'jpg' ? 'jpeg' : ($ext ?: 'jpeg'));
        }
        $width = $height = null;
        if (str_starts_with($mime, 'image/') && ($info = @getimagesize($file->getRealPath()))) {
            [$width, $height] = [$info[0], $info[1]];
        }
        $size = (int) ($file->getSize() ?: @filesize($file->getRealPath()));
        $folder = trim(str_replace('\\', '/', $folder), '/');
        $path = $folder . '/' . $filename;

        $stream = fopen($file->getRealPath(), 'rb');
        try {
            self::disk()->writeStream($path, $stream, [
                'ContentType' => $mime,
                'CacheControl' => 'public, max-age=31536000, immutable',
            ]);
        } finally {
            if (is_resource($stream)) fclose($stream);
        }

        return [
            'path' => $path,
            'mime' => $mime,
            'size' => $size,
            'width' => $width,
            'height' => $height,
            'meta_json' => self::usesBucket() ? json_encode(['disk' => 'bucket']) : null,
        ];
    }

    /** Remove a stored file; a path that is a full URL or not ours is left alone. */
    public static function delete(?string $path): void
    {
        $path = ltrim((string) preg_replace('~^/?storage/~', '', (string) $path), '/');
        if ($path === '' || preg_match('~^https?://~i', $path) || str_contains($path, '..')) return;
        try { self::disk()->delete($path); } catch (\Throwable $e) {}
    }

    /** The URL content stores: root-relative, served by the site. */
    public static function url(string $path): string
    {
        return '/storage/' . ltrim($path, '/');
    }

    /** "My Photo (1).JPG" -> "my-photo-1-a3f9c2.jpg": safe, short and unique. */
    public static function safeName(string $original, string $extFallback = 'jpg'): string
    {
        $base = pathinfo($original, PATHINFO_FILENAME);
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION) ?: $extFallback);
        $base = trim((string) preg_replace('~[^A-Za-z0-9._-]+~', '-', $base), '-_.');
        if ($base === '') $base = 'upload';
        return strtolower(substr($base, 0, 60)) . '-' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . preg_replace('~[^a-z0-9]~', '', $ext);
    }
}
