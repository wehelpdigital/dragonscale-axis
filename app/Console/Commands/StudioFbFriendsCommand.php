<?php

namespace App\Console\Commands;

use App\Models\FbfSetting;
use App\Services\FbFriends\FbFriends;
use App\Services\FbFriends\FbFriendScore;
use Illuminate\Console\Command;

/**
 * Facebook > Friend finder (2026-12-17): the work done here rather than in the
 * extension. The people whose profile was read are scored by the AI against their
 * batch's "who to look for" (FbFriendScore: a few AI calls a run), and steps handed
 * to the extension that never reported are given back. Every five minutes, from the
 * scheduler (Kernel).
 *
 *   php artisan studio:fb-friends
 */
class StudioFbFriendsCommand extends Command
{
    protected $signature = 'studio:fb-friends';

    protected $description = 'Facebook friend finder: score the people read with the AI, give back steps that never reported';

    public function handle(): int
    {
        if (! FbFriends::installed()) {
            $this->info('The friend finder is not installed yet (php artisan migrate).');

            return self::SUCCESS;
        }
        $now = FbFriends::now();
        foreach (FbfSetting::active()->pluck('usersId') as $uid) {
            FbFriends::expireStale((int) $uid, $now);
        }
        $scored = FbFriendScore::run($now);
        $this->info('Scored ' . $scored . ' ' . ($scored === 1 ? 'person' : 'people') . '.');

        return self::SUCCESS;
    }
}
