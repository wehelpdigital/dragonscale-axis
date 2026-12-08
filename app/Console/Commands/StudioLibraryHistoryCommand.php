<?php

namespace App\Console\Commands;

use App\Services\Studio\StudioPostLibrary;
use Illuminate\Console\Command;

/**
 * Before the Post library's ready-made posts are rewritten
 * (database/data/studio-library/<brandKey>/*.json), remember the version
 * admins already have, so their untouched copies are brought up to date on
 * their next visit (StudioPostLibrary::refreshStarter):
 *
 *   php artisan studio:library-history                 the current files
 *   php artisan studio:library-history --from=<dir>    a copy of the old files
 *
 * The fingerprints go to database/data/studio-library-history/<brandKey>.json
 * (commit them with the new files).
 */
class StudioLibraryHistoryCommand extends Command
{
    protected $signature = 'studio:library-history {--from= : A copy of the starter folder holding the version to remember}';

    protected $description = 'Studio: remember the ready-made posts admins have now, so a rewrite updates their untouched copies';

    public function handle(): int
    {
        $from = $this->option('from');
        if ($from && ! is_dir($from)) {
            $this->error('No such folder: ' . $from);

            return self::FAILURE;
        }
        $done = StudioPostLibrary::remember($from ?: null);
        if (! $done) {
            $this->warn('No ready-made posts found.');

            return self::FAILURE;
        }
        foreach ($done as $brandKey => $n) {
            $this->line($brandKey . ': ' . $n . ' posts remembered (' . StudioPostLibrary::historyFile($brandKey) . ')');
        }

        return self::SUCCESS;
    }
}
