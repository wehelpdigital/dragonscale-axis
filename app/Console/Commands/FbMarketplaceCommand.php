<?php

namespace App\Console\Commands;

use App\Models\FbmSetting;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\FbMarketplace\FbmEngine;
use Illuminate\Console\Command;

/**
 * Facebook > Marketplace manager, every minute: the chats whose reply flow is due move on
 * (AI replies, decisions, follow-ups: App\Services\FbMarketplace\FbmEngine), and steps the
 * Sharer extension took and never reported are given back.
 */
class FbMarketplaceCommand extends Command
{
    protected $signature = 'fb:marketplace';

    protected $description = 'Marketplace manager: move the reply flows on and give back steps never reported';

    public function handle(): int
    {
        if (! FbMarketplace::installed()) {
            $this->line('Marketplace manager: not installed yet (php artisan migrate).');

            return self::SUCCESS;
        }
        $now = FbMarketplace::now();
        foreach (FbmSetting::pluck('usersId') as $uid) {
            try {
                FbMarketplace::expireStale((int) $uid, $now);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $r = (new FbmEngine())->run($now);
        $this->line('Marketplace manager: ' . $r['moved'] . ' chat(s) moved on.');

        return self::SUCCESS;
    }
}
