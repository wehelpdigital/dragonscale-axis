<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): the Sharer extension 1.13.0 found no listing on
 * Facebook's "Your listings" page (it only knew the cards by their link or their "Mark as sold"
 * button). 1.13.1 finds them by their photo and price too, and looks at the Marketplace profile
 * when that page shows none. Every import that brought in no listing goes back to reading the
 * listings (then the inbox again, where the chats already here are only matched), as soon as
 * the extension 1.13.1 asks for work.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_settings') || ! Schema::hasColumn('fbm_settings', 'importState') || ! Schema::hasTable('fbm_listings')) {
            return;
        }
        foreach (DB::table('fbm_settings')->whereIn('importState', ['inbox', 'chats', 'done'])->get(['id', 'usersId']) as $row) {
            $some = DB::table('fbm_listings')->where('usersId', $row->usersId)->whereNotNull('importedAt')->where('delete_status', 'active')->exists();
            if ($some) {
                continue;
            }
            DB::table('fbm_settings')->where('id', $row->id)->update([
                'importState' => 'listings', 'importStepAt' => null, 'importTries' => 0, 'importNote' => null, 'importDoneAt' => null,
                'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public function down(): void
    {
        // nothing to take back: the next "Check Facebook again" starts it anyway
    }
};
