<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioAi;
use App\Services\Studio\StudioPublisher;
use App\Services\Studio\StudioUploads;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The Studio's server-side work, every minute (App\Console\Kernel):
 *   studio:run          scheduled posts that are due go out, unfinished ones
 *                       (Instagram containers, TikTok and YouTube processing)
 *                       are checked, abandoned uploads are thrown away;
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

        return self::SUCCESS;
    }
}
