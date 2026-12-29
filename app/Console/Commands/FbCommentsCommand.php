<?php

namespace App\Console\Commands;

use App\Services\FbComments\FbComments;
use Illuminate\Console\Command;

/**
 * Facebook > Comments manager and Invite people (2026-12-29), every minute: steps the Sharer
 * extension took and never reported are given back, the AI writes the replies of the comments
 * whose post was read (a few a minute; they wait for your OK), reads the Comments manager's
 * words when the extension could not pick the comments out of them, and plans the day's pace
 * once a day (App\Services\FbComments\FbcPace).
 */
class FbCommentsCommand extends Command
{
    protected $signature = 'fb:comments';

    protected $description = 'Comments manager: the AI writes the replies to approve and plans the day\'s pace';

    public function handle(): int
    {
        if (! FbComments::installed()) {
            $this->line('Comments manager: not installed yet (php artisan migrate).');

            return self::SUCCESS;
        }
        $r = FbComments::run(FbComments::now());
        $this->line('Comments manager: ' . $r['drafted'] . ' repl' . ($r['drafted'] === 1 ? 'y' : 'ies') . ' written by the AI'
            . ($r['read'] ? ', ' . $r['read'] . ' comment(s) read from the page\'s words' : '') . ($r['planned'] ? ', the day planned' : '') . '.');

        return self::SUCCESS;
    }
}
