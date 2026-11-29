<?php

namespace App\Services\Studio;

use App\Models\StudioMedia;
use App\Models\StudioUpload;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Big files arrive in 5 MiB chunks (a two-minute 1080p video is 100+ MB, far
 * over any single request's limit). On the bucket each chunk becomes a part
 * of an S3 multipart upload, sent straight on, so it does not matter which
 * server a chunk lands on. On a local disk the chunks are appended to a
 * ".part" file that is renamed when the last one is in.
 *
 * Chunks carry their index: one already stored (a retry after a lost answer)
 * is acknowledged and skipped, one out of order is refused.
 */
class StudioUploads
{
    public static function begin(StudioMedia $media, int $totalBytes, string $ext): StudioUpload
    {
        $chunk = (int) config('studio.upload.chunk_bytes', 5 * 1024 * 1024);
        $path = StudioStorage::newPath($media->usersId, $ext);
        $driver = StudioStorage::onBucket() ? 's3' : 'local';
        $s3UploadId = null;

        if ($driver === 's3') {
            $res = StudioStorage::s3()->createMultipartUpload([
                'Bucket' => StudioStorage::bucket(),
                'Key' => StudioStorage::key($path),
                'ContentType' => $media->mime ?: 'application/octet-stream',
            ]);
            $s3UploadId = (string) $res['UploadId'];
        } else {
            $full = StudioStorage::localPath($path) . '.part';
            File::ensureDirectoryExists(dirname($full));
            if (file_put_contents($full, '') === false) {
                throw new RuntimeException('The upload could not be started on this server\'s disk.');
            }
        }

        $media->forceFill(['path' => $path, 'status' => 'uploading'])->save();

        return StudioUpload::create([
            'usersId' => $media->usersId,
            'mediaId' => $media->id,
            'uploadKey' => Str::random(48),
            'driver' => $driver,
            'path' => $path,
            's3UploadId' => $s3UploadId,
            'parts' => [],
            'chunkSize' => $chunk,
            'totalBytes' => $totalBytes,
            'receivedBytes' => 0,
            'nextPart' => 1,
            'status' => 'open',
            'expiresAt' => now('Asia/Manila')->addHours((int) config('studio.upload.expire_hours', 24)),
            'delete_status' => 'active',
        ]);
    }

    /** Stores chunk $index (0-based). Returns the bytes received so far. */
    public static function chunk(StudioUpload $u, int $index, string $bytes): int
    {
        if ($u->status !== 'open') {
            throw new RuntimeException('This upload is already ' . $u->status . '.');
        }
        $partNumber = $index + 1;
        if ($partNumber < $u->nextPart) {
            return (int) $u->receivedBytes; // already stored: a retry
        }
        if ($partNumber !== $u->nextPart) {
            throw new RuntimeException('Chunk ' . $index . ' came out of order (expected ' . ($u->nextPart - 1) . ').');
        }
        $last = $partNumber === $u->totalParts();
        $expected = $last ? $u->totalBytes - ($u->chunkSize * $index) : $u->chunkSize;
        if (strlen($bytes) !== $expected) {
            throw new RuntimeException('Chunk ' . $index . ' is ' . strlen($bytes) . ' bytes; ' . $expected . ' were expected.');
        }

        $parts = (array) $u->parts;
        if ($u->driver === 's3') {
            $res = StudioStorage::s3()->uploadPart([
                'Bucket' => StudioStorage::bucket(),
                'Key' => StudioStorage::key($u->path),
                'UploadId' => $u->s3UploadId,
                'PartNumber' => $partNumber,
                'Body' => $bytes,
            ]);
            $parts[] = ['PartNumber' => $partNumber, 'ETag' => (string) $res['ETag']];
        } else {
            $full = StudioStorage::localPath($u->path) . '.part';
            if (file_put_contents($full, $bytes, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('The chunk could not be written to this server\'s disk.');
            }
        }

        // Moved on only if nobody else did meanwhile (two tabs, a double send).
        $received = (int) $u->receivedBytes + strlen($bytes);
        $moved = StudioUpload::where('id', $u->id)->where('nextPart', $partNumber)
            ->update(['nextPart' => $partNumber + 1, 'receivedBytes' => $received, 'parts' => json_encode($parts), 'updated_at' => now('Asia/Manila')]);
        if ($moved !== 1) {
            throw new RuntimeException('This chunk was stored twice at the same time; refresh and upload again.');
        }
        $u->forceFill(['nextPart' => $partNumber + 1, 'receivedBytes' => $received, 'parts' => $parts]);

        return $received;
    }

    /** Closes the upload; the media is "ready" with its path and size. */
    public static function finish(StudioUpload $u, array $media = []): StudioMedia
    {
        if ($u->status !== 'open') {
            throw new RuntimeException('This upload is already ' . $u->status . '.');
        }
        if ((int) $u->receivedBytes !== (int) $u->totalBytes) {
            throw new RuntimeException('Only ' . $u->receivedBytes . ' of ' . $u->totalBytes . ' bytes arrived; the upload is not complete.');
        }

        if ($u->driver === 's3') {
            $parts = collect((array) $u->parts)->sortBy('PartNumber')->values()->all();
            StudioStorage::s3()->completeMultipartUpload([
                'Bucket' => StudioStorage::bucket(),
                'Key' => StudioStorage::key($u->path),
                'UploadId' => $u->s3UploadId,
                'MultipartUpload' => ['Parts' => $parts],
            ]);
        } else {
            $full = StudioStorage::localPath($u->path);
            if (! @rename($full . '.part', $full)) {
                throw new RuntimeException('The uploaded file could not be put in place.');
            }
        }

        $u->forceFill(['status' => 'done'])->save();
        $file = $u->media;
        $file->forceFill(array_merge([
            'path' => $u->path,
            'sizeBytes' => $u->totalBytes,
            'status' => 'ready',
        ], $media))->save();

        return $file;
    }

    public static function abort(StudioUpload $u): void
    {
        if ($u->status === 'open') {
            try {
                if ($u->driver === 's3' && $u->s3UploadId) {
                    StudioStorage::s3()->abortMultipartUpload(['Bucket' => StudioStorage::bucket(), 'Key' => StudioStorage::key($u->path), 'UploadId' => $u->s3UploadId]);
                } else {
                    @unlink(StudioStorage::localPath($u->path) . '.part');
                }
            } catch (\Throwable $e) {
                // The bucket forgets abandoned parts by itself in time.
            }
        }
        $u->forceFill(['status' => 'aborted'])->save();
        $media = $u->media;
        if ($media && $media->status === 'uploading') {
            $media->forceFill(['status' => 'failed', 'delete_status' => 'deleted'])->save();
        }
    }

    /** Uploads nobody finished, thrown away (studio:run). Returns how many. */
    public static function abortExpired(): int
    {
        $n = 0;
        StudioUpload::where('status', 'open')->where('expiresAt', '<', now('Asia/Manila'))->limit(50)->get()
            ->each(function (StudioUpload $u) use (&$n) {
                self::abort($u);
                $n++;
            });

        return $n;
    }
}
