<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioGroupRank;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioAccountStats;
use App\Services\Studio\StudioBestTime;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioProfileShares;
use App\Services\Studio\StudioPostLibrary;
use App\Services\Studio\StudioPublisher;
use App\Services\Studio\StudioUploads;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The Studio's server-side work, every minute (App\Console\Kernel):
 *   studio:run          scheduled posts that are due go out, unfinished ones
 *                       (Instagram containers, TikTok and YouTube processing)
 *                       are checked, abandoned uploads are thrown away,
 *                       Facebook Page posts that went live get their share to
 *                       the admin's profile planned (and its words written),
 *                       the Facebook groups' scores worked out (hourly:
 *                       StudioGroupRank) and the day's shares into the
 *                       companies' Facebook Groups planned in rank order
 *                       (and their words written),
 *                       published posts' views/likes are read back,
 *                       each connected account's followers and daily
 *                       numbers are read once a day (Page growth), and
 *                       Best-time posts still waiting are moved to a clearly
 *                       better time once a day (StudioBestTime::repickDue);
 *   studio:run --ai     AI pictures/videos whose page closed before they were
 *                       made get made (a separate run: a video can take minutes,
 *                       and must not hold up the posts), and the Post library's
 *                       free photos are copied into the library.
 */
class StudioRunCommand extends Command
{
    protected $signature = 'studio:run {--ai : Make the AI pictures/videos still waiting} {--limit=10 : Posts to start at most}';

    protected $description = 'Studio: publish scheduled posts, follow up uploads still processing, make pending AI media';

    public function handle(): int
    {
        if (! Schema::hasTable('studio_post_targets')) {
            $this->warn('The Studio tables are not installed (php artisan migrate).');

            return self::SUCCESS;
        }

        if ($this->option('ai')) {
            $made = StudioAi::runPending(2);
            $this->info('Made ' . $made . ' AI file(s).');
            // 2026-12-07: the Post library's free photos, copied into the library a few at a time
            if (Schema::hasTable('studio_library_posts')) {
                try {
                    $photos = StudioPostLibrary::fetchPhotos(max(1, (int) config('studio.library.photo_batch_cron', 20)));
                    $this->info('Post library photos: copied ' . $photos['done'] . ', failed ' . $photos['failed'] . ', ' . $photos['left'] . ' waiting.');
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            // 2026-12-18: what the AI learned from the admin's own posts (Custom), written again after new ones
            try {
                if (\App\Services\Studio\StudioVoice::learnIfDue()) {
                    $this->info('My writing: the AI learned the writing style again.');
                }
            } catch (\Throwable $e) {
                report($e);
            }

            return self::SUCCESS;
        }

        $recovered = StudioPublisher::recoverStuck();
        $started = StudioPublisher::publishDue(max(1, (int) $this->option('limit')));
        $checked = StudioPublisher::checkProcessing();
        $dropped = StudioUploads::abortExpired();
        $this->info('Started ' . $started . ', checked ' . $checked . ', recovered ' . $recovered . ' post target(s); dropped ' . $dropped . ' unfinished upload(s).');

        // after the posts, so a slow AI or platform answer never holds them up
        try {
            $shares = StudioProfileShares::run();
            $this->info('Profile shares: planned ' . $shares['planned'] . ', words written for ' . $shares['written'] . '.');
        } catch (\Throwable $e) {
            report($e);
        }
        // 2026-12-15: the Facebook groups' scores, standings and rests, once an hour (also after every result)
        try {
            $ranked = StudioGroupRank::recomputeDue();
            if ($ranked) {
                $this->info('Group scores worked out for ' . $ranked . ' admin(s).');
            }
        } catch (\Throwable $e) {
            report($e);
        }
        // 2026-12-04: Page posts shared into the companies' Facebook Groups (planned, words written)
        try {
            $groups = StudioGroupShares::run();
            $this->info('Group shares: planned ' . $groups['planned'] . ', words written for ' . $groups['written'] . '.');
        } catch (\Throwable $e) {
            report($e);
        }
        try {
            $this->info('Stats read for ' . StudioInsights::refreshDue(8) . ' post target(s).');
        } catch (\Throwable $e) {
            report($e);
        }
        // 2026-12-09: Page growth, each connected account's followers and daily numbers, once a day
        try {
            $this->info('Page numbers read for ' . StudioAccountStats::snapshotDue(3) . ' account(s).');
        } catch (\Throwable $e) {
            report($e);
        }
        // 2026-12-14: Best-time posts still waiting move to a clearly better time, once a day
        try {
            $this->info('Best-time posts moved: ' . StudioBestTime::repickDue() . '.');
        } catch (\Throwable $e) {
            report($e);
        }

        return self::SUCCESS;
    }
}
