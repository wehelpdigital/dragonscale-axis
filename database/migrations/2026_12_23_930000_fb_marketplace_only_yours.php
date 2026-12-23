<?php

use App\Services\Studio\StudioStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): the Sharer extension 1.13.1 also brought in other
 * sellers' listings (the user: "under listings it showed the listings in the marketplace. we only
 * need to manage what i sell"): it took every card with a photo and a price on the page it read,
 * which can be Facebook's Marketplace feed. Every listing brought in from Facebook is taken out
 * (with the photos downloaded for it; the chats about it stay, no longer tied to it), and every
 * import reads the listings again with 1.13.2, which takes only the cards of your own (a seller's
 * control on them) from Your listings. Listings DS AXIS put up are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_listings') || ! Schema::hasColumn('fbm_listings', 'importedAt') || ! Schema::hasColumn('fbm_settings', 'importState')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        $users = [];
        foreach (DB::table('fbm_listings')->whereNotNull('importedAt')->where('delete_status', 'active')->orderBy('id')->get(['id', 'usersId', 'photos']) as $l) {
            foreach ((array) json_decode((string) $l->photos, true) as $p) {
                try {
                    StudioStorage::delete(is_array($p) ? ($p['path'] ?? null) : null);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            DB::table('fbm_listings')->where('id', $l->id)->update(['delete_status' => 'deleted', 'photos' => json_encode([]), 'photoUrls' => null, 'needsDetails' => false,
                'detailsStepAt' => null, 'updated_at' => $now]);
            DB::table('fbm_threads')->where('listingId', $l->id)->update(['listingId' => null]);
            $users[(int) $l->usersId] = ($users[(int) $l->usersId] ?? 0) + 1;
        }
        foreach (DB::table('fbm_settings')->whereNotNull('importState')->get(['id', 'usersId', 'values']) as $row) {
            $v = (array) json_decode((string) $row->values, true);
            unset($v['mineProfile'], $v['mineSeen']);
            DB::table('fbm_settings')->where('id', $row->id)->update(['importState' => 'listings', 'importStepAt' => null, 'importTries' => 0, 'importNote' => null,
                'importDoneAt' => null, 'importCounts' => null, 'values' => json_encode($v ?: new \stdClass()), 'updated_at' => $now]);
            $n = $users[(int) $row->usersId] ?? 0;
            if ($n > 0 && Schema::hasTable('fbm_log')) {
                DB::table('fbm_log')->insert(['usersId' => $row->usersId, 'kind' => 'import', 'created_at' => $now, 'updated_at' => $now,
                    'message' => $n . ' listing(s) brought in from Facebook were taken out: they included other sellers\' listings. Your own are read again from Your listings once the Sharer extension 1.13.2 asks for work.']);
            }
        }
    }

    public function down(): void
    {
        // the listings taken out were not yours; the next import reads yours again
    }
};
