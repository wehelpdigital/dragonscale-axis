<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioInsights;
use App\Services\Studio\StudioProfileShares;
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
 *                       the day's shares into the companies' Facebook Groups
 *                       planned (and their words written),
 *                       and published posts' views/likes are read back;
 *   studio:run --ai     AI pictures/videos whose page closed before they were
 *                       made get made (a separate run: a video can take minutes,
 *                       and must not hold up the posts).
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

        return self::SUCCESS;
    }
}
