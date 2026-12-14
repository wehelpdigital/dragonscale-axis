<?php

namespace App\Console\Commands;

use App\Services\Linkedin\LinkedinEngage;
use App\Services\Linkedin\LinkedinReplyEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * The LinkedIn module's server-side work, every minute (App\Console\Kernel):
 * writes the AI replies the comment rules asked for, the comment flow's AI comments on
 * people's posts and the answers to replies under them, and moves people through the
 * LinkedIn flows that are on (LinkedinFlowEngine: their connect notes and messages too). Everything else is done by the Chrome extension. (It also
 * published scheduled posts until 2026-12-02; Studio's scheduler does that now.)
 */
class LinkedinRunCommand extends Command
{
    protected $signature = 'linkedin:run {--drafts=10 : AI replies to write at most}';

    protected $description = 'LinkedIn: write pending AI comment replies and AI comments on prospects posts';

    public function handle(): int
    {
        if (! Schema::hasTable('linkedin_posts')) {
            $this->warn('The LinkedIn tables are not installed (php artisan migrate).');

            return self::SUCCESS;
        }

        // Campaigns and Engage moved into Flows (2026-12-15): anything the migration left over.
        if (\App\Services\Linkedin\Flows\LinkedinFlowConversion::needed()) {
            \App\Services\Linkedin\Flows\LinkedinFlowConversion::run();
        }
        $drafted = LinkedinReplyEngine::draftPending(max(0, (int) $this->option('drafts')));
        // The comment flow's comments and answers (Engage's pipeline). Connect notes and welcome
        // messages are written by the people flows' steps (LinkedinFlowEngine), not ahead here.
        $comments = LinkedinEngage::draftPending(max(0, (int) $this->option('drafts')));
        $answers = \App\Services\Linkedin\LinkedinEngageReplies::draftPending(max(0, (int) $this->option('drafts')));
        // LinkedIn flows (LinkedIn > Flows): people in, people moved on, their AI steps written.
        $flows = \App\Services\Linkedin\Flows\LinkedinFlowEngine::tickAll();
        $this->info('Wrote ' . $drafted . ' AI repl' . ($drafted === 1 ? 'y' : 'ies')
            . ', ' . $comments . ' AI comment(s) on people\'s posts'
            . ', ' . $answers . ' AI answer(s) to replies under your comments; flows: ' . $flows['entered'] . ' went in, ' . $flows['moved'] . ' looked at.');

        return self::SUCCESS;
    }
}
