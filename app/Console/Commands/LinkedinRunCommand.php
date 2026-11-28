<?php

namespace App\Console\Commands;

use App\Services\Linkedin\LinkedinEngage;
use App\Services\Linkedin\LinkedinOfficialApi;
use App\Services\Linkedin\LinkedinReplyEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The LinkedIn module's server-side work, every minute (App\Console\Kernel):
 * publishes the scheduled posts that are due, and writes the AI replies the
 * comment rules asked for. Everything else is done by the Chrome extension.
 */
class LinkedinRunCommand extends Command
{
    protected $signature = 'linkedin:run {--drafts=10 : AI replies to write at most}';

    protected $description = 'LinkedIn: publish scheduled posts and write pending AI comment replies';

    public function handle(): int
    {
        if (! Schema::hasTable('linkedin_posts')) {
            $this->warn('The LinkedIn tables are not installed (php artisan migrate).');

            return self::SUCCESS;
        }

        $published = LinkedinOfficialApi::publishDue();
        $drafted = LinkedinReplyEngine::draftPending(max(0, (int) $this->option('drafts')));
        $comments = LinkedinEngage::draftPending(max(0, (int) $this->option('drafts')));
        $this->info('Published ' . $published . ' post(s), wrote ' . $drafted . ' AI repl' . ($drafted === 1 ? 'y' : 'ies')
            . ' and ' . $comments . ' AI comment(s) on prospects\' posts.');

        return self::SUCCESS;
    }
}
