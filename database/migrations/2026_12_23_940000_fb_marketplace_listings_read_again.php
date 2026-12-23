<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): the Sharer extension 1.13.2 brought in only 1 of
 * the user's listings ("it only got 1 listing being sold"). 1.13.3 also finds a card by its price
 * (its photo loaded or not) and counts a seller's control before it fades in. Every import reads
 * Your listings again (then the inbox, where the chats already here are only matched) as soon as
 * the extension 1.13.3 asks for work. Nothing is taken out: the listing already here is matched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_settings') || ! Schema::hasColumn('fbm_settings', 'importState')) {
            return;
        }
        foreach (DB::table('fbm_settings')->whereNotNull('importState')->get(['id', 'values']) as $row) {
            $v = (array) json_decode((string) $row->values, true);
            unset($v['mineProfile'], $v['mineSeen']);
            DB::table('fbm_settings')->where('id', $row->id)->update(['importState' => 'listings', 'importStepAt' => null, 'importTries' => 0, 'importNote' => null,
                'importDoneAt' => null, 'values' => json_encode($v ?: new \stdClass()), 'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s')]);
        }
    }

    public function down(): void
    {
        // nothing to take back: it only reads Facebook again
    }
};
