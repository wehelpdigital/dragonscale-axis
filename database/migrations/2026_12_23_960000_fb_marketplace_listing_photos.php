<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): after the Sharer extension 1.13.4 brought in all of
 * the user's listings, some had no photo ("the images on some are not pulled"): the ones the AI
 * found from the page's words came in without one, a sold listing is not on the Marketplace profile
 * (so its page, with its photos, was never read), and a card whose photo had not loaded when it was
 * first seen kept none. 1.13.5 sends every listing photo on Your listings with the words after it.
 * Every import with a listing brought in from Facebook that has no photo reads Your listings again
 * as soon as the extension 1.13.5 asks for work (nothing is taken out: the listings are matched).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_listings') || ! Schema::hasColumn('fbm_listings', 'importedAt') || ! Schema::hasColumn('fbm_settings', 'importState')) {
            return;
        }
        $users = [];
        foreach (DB::table('fbm_listings')->whereNotNull('importedAt')->where('delete_status', 'active')->whereNull('photoUrls')->get(['usersId', 'photos']) as $l) {
            if (! (array) json_decode((string) $l->photos, true)) {
                $users[(int) $l->usersId] = true;
            }
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        foreach (DB::table('fbm_settings')->whereNotNull('importState')->whereIn('usersId', array_keys($users) ?: [0])->get(['id', 'usersId', 'values']) as $row) {
            $v = (array) json_decode((string) $row->values, true);
            unset($v['mineProfile'], $v['mineSeen'], $v['mineAi']);
            DB::table('fbm_settings')->where('id', $row->id)->update(['importState' => 'listings', 'importStepAt' => null, 'importTries' => 0, 'importNote' => null,
                'importDoneAt' => null, 'values' => json_encode($v ?: new \stdClass()), 'updated_at' => $now]);
            if (Schema::hasTable('fbm_log')) {
                DB::table('fbm_log')->insert(['usersId' => $row->usersId, 'kind' => 'import', 'created_at' => $now, 'updated_at' => $now,
                    'message' => 'Some listings brought in from Facebook have no photo yet: Your listings are read again for their photos once the Sharer extension 1.13.5 asks for work.']);
            }
        }
    }

    public function down(): void
    {
        // nothing to take back: it only reads Facebook again
    }
};
