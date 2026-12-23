<?php

namespace App\Console\Commands;

use App\Models\FbmSetting;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\FbMarketplace\FbmEngine;
use App\Services\FbMarketplace\FbmImport;
use App\Services\FbMarketplace\FbmScan;
use Illuminate\Console\Command;

/**
 * Facebook > Marketplace manager, every minute: the chats whose reply flow is due move on
 * (AI replies, decisions, follow-ups: App\Services\FbMarketplace\FbmEngine), steps the
 * Sharer extension took and never reported are given back, and the photos of the listings
 * brought in from Facebook are downloaded from Facebook's servers (FbmImport, a few a minute),
 * and the AI reads the words of "Your listings" the extension sent (FbmImport::aiReads, 1.13.4), and of the inbox when no chat could be picked out of it (1.14.0),
 * and (2026-12-24) what the extension's check of Facebook's pages saw (FbmScan::aiRun: the words the readers should learn).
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
        $read = 0;
        try {
            $read = FbmImport::aiReads($now);
        } catch (\Throwable $e) {
            report($e);
        }
        $scans = 0;
        try {
            $scans = FbmScan::aiRun($now);
        } catch (\Throwable $e) {
            report($e);
        }
        $r = (new FbmEngine())->run($now);
        $photos = 0;
        try {
            $photos = FbmImport::fetchPhotos();
        } catch (\Throwable $e) {
            report($e);
        }
        $this->line('Marketplace manager: ' . $r['moved'] . ' chat(s) moved on' . ($photos ? ', ' . $photos . ' photo(s) brought in from Facebook' : '')
            . ($read ? ', the AI read ' . $read . ' listings page(s)' : '') . ($scans ? ', the AI checked Facebook\'s pages for ' . $scans . ' admin(s)' : '') . '.');

        return self::SUCCESS;
    }
}
