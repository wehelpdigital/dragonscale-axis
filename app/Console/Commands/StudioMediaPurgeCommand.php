<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioMediaTrash;
use Illuminate\Console\Command;

/**
 * Studio files deleted more than 30 days ago (Media library > Recently
 * deleted) lose their bytes in storage: the video or photo and its thumbnail.
 * A file a post on its way or a Meet recording still uses, or whose stored
 * file another one shares, is kept. Daily, from the scheduler (Kernel).
 *
 *   php artisan studio:media-purge             --days=30 --limit=500
 *   php artisan studio:media-purge --dry-run   only counts
 */
class StudioMediaPurgeCommand extends Command
{
    protected $signature = 'studio:media-purge {--days=30 : Deleted at least this many days ago} {--limit=500 : Files at most} {--dry-run : Only count them}';

    protected $description = 'Studio: remove the stored bytes of files deleted over 30 days ago';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        [$purged, $kept] = StudioMediaTrash::purgeOld($days, max(1, (int) $this->option('limit')), (bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? 'Would remove ' : 'Removed ') . $purged . ' file(s) deleted over ' . $days . ' days ago; kept ' . $kept . ' still in use.');

        return self::SUCCESS;
    }
}
