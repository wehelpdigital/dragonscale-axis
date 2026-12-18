<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Games > Website: Salpak Generals! went live on Google Play on 2026-12-19.
 * Its Android platform turns from "soon" to live, with the Play Store
 * address, so the website shows "Get it on Google Play".
 *
 * Only an Android entry still as first seeded (soon, no address) changes:
 * one already edited in Games > Website is kept. A list with no Android entry
 * gets one after the web.
 */
return new class extends Migration
{
    public const PLAY_URL = 'https://play.google.com/store/apps/details?id=com.dragonscalegames.salpakan';

    public function up(): void
    {
        if (! Schema::hasTable('games_site_games')) {
            return;
        }
        $row = DB::table('games_site_games')->where('gameKey', 'salpakan')->where('delete_status', 'active')->first();
        if (! $row) {
            return;
        }

        $platforms = json_decode((string) ($row->platforms ?? ''), true);
        if (! is_array($platforms)) {
            $platforms = [];
        }
        $changed = false;
        $found = false;
        foreach ($platforms as $i => $platform) {
            if (($platform['key'] ?? '') !== 'android') {
                continue;
            }
            $found = true;
            if (($platform['status'] ?? '') === 'soon' && trim((string) ($platform['url'] ?? '')) === '') {
                $platforms[$i] = ['key' => 'android', 'status' => 'live', 'url' => self::PLAY_URL];
                $changed = true;
            }
        }
        if (! $found) {
            $at = 0;
            foreach ($platforms as $i => $platform) {
                if (($platform['key'] ?? '') === 'web') {
                    $at = $i + 1;
                }
            }
            array_splice($platforms, $at, 0, [['key' => 'android', 'status' => 'live', 'url' => self::PLAY_URL]]);
            $changed = true;
        }

        if ($changed) {
            DB::table('games_site_games')->where('id', $row->id)->update([
                'platforms' => json_encode(array_values($platforms), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down(): void
    {
        // Words, not a structure: going back leaves the entry as it is.
    }
};
