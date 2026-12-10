<?php

namespace App\Services\Studio;

use App\Models\StudioMedia;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Deleted Studio files (2026-12-10, the Media library). A delete only hides a
 * file (delete_status = deleted, the time in updated_at): it waits in
 * "Recently deleted" for DAYS days, where it can be put back. After that
 * studio:media-purge removes its bytes (and thumbnail) from storage, or the
 * admin does it at once with "Delete forever". The row stays, marked
 * meta.purgedAt, so old posts and logs still know what it was.
 */
class StudioMediaTrash
{
    public const DAYS = 30;

    public static function isPurged(StudioMedia $m): bool
    {
        return ! empty(((array) $m->meta)['purgedAt']);
    }

    /** When a file in Recently deleted is removed for good. */
    public static function goneOn(StudioMedia $m): Carbon
    {
        return Carbon::parse($m->updated_at)->addDays(self::DAYS);
    }

    /**
     * Why the bytes of a deleted file must stay, or null when they can go:
     * a post on its way or a Meet recording still points at it, or another
     * file uses the same stored file.
     */
    public static function keepReason(StudioMedia $m, ?array $uses = null): ?string
    {
        if ($m->delete_status !== 'deleted') {
            return 'It is not deleted.';
        }
        // $uses: StudioMediaUses::forUser() of its admin, when many files are checked at once
        $block = StudioMediaUses::blocking($uses !== null ? ($uses[$m->id] ?? []) : StudioMediaUses::of($m));
        if ($block) {
            return $block['label'];
        }
        foreach (array_filter([$m->path, $m->thumbPath]) as $path) {
            $shared = StudioMedia::where('id', '!=', $m->id)
                ->where(fn ($q) => $q->where('path', $path)->orWhere('thumbPath', $path))
                ->get(['id', 'meta'])->contains(fn ($o) => ! self::isPurged($o));
            if ($shared) {
                return 'Another file uses the same stored file.';
            }
        }

        return null;
    }

    /** Removes the bytes for good. True when they went (or were gone already). */
    public static function purge(StudioMedia $m, ?array $uses = null): bool
    {
        if (self::isPurged($m)) {
            return true;
        }
        if (self::keepReason($m, $uses) !== null) {
            return false;
        }
        StudioStorage::delete($m->path);
        StudioStorage::delete($m->thumbPath);
        $meta = (array) $m->meta;
        $meta['purgedAt'] = now('Asia/Manila')->format('Y-m-d H:i:s');
        // updated_at stays the time it was deleted
        $m->timestamps = false;
        $m->forceFill(['meta' => $meta])->save();
        $m->timestamps = true;

        return true;
    }

    /** Every file deleted more than $days days ago: its bytes go. Returns [purged, kept]. */
    public static function purgeOld(int $days = self::DAYS, int $limit = 500, bool $dryRun = false): array
    {
        if (! Schema::hasTable('studio_media')) {
            return [0, 0];
        }
        $purged = 0;
        $kept = 0;
        $uses = []; // per admin, worked out once
        StudioMedia::where('delete_status', 'deleted')->where('updated_at', '<', now('Asia/Manila')->subDays($days))
            ->chunkById(300, function ($rows) use (&$purged, &$kept, &$uses, $limit, $dryRun) {
                foreach ($rows as $m) {
                    if (self::isPurged($m)) {
                        continue;
                    }
                    if ($purged + $kept >= $limit) {
                        return false;
                    }
                    $uid = (int) $m->usersId;
                    $uses[$uid] ??= StudioMediaUses::forUser($uid);
                    if ($dryRun) {
                        self::keepReason($m, $uses[$uid]) === null ? $purged++ : $kept++;
                    } else {
                        self::purge($m, $uses[$uid]) ? $purged++ : $kept++;
                    }
                }
            });

        return [$purged, $kept];
    }
}
