<?php

use App\Services\Studio\StudioStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23): the Sharer extension 1.13.3 brought in only some of
 * the user's listings ("it got some but not all", 2 of their 6): a listing shown with its old price
 * crossed out beside the new one ("PHP21,000 PHP23,000") looked like two cards to it and was left
 * out. 1.13.4 reads them, and never takes Facebook's "Tip: Renew your listing?" line for a title.
 * A listing brought in under such a line of Facebook's is taken out (with the photos downloaded for
 * it; the chats about it stay, no longer tied to it), and every import reads Your listings again as
 * soon as the extension 1.13.4 asks for work. The listings already here with their right titles are
 * matched, never brought in twice. Listings DS AXIS put up are not touched.
 */
return new class extends Migration
{
    /** Facebook's own lines on a card of Your listings (as marketplace.js's NOT_TITLE in 1.13.4). */
    private const NOT_TITLE = '/^(tip\b|ⓘ|renew your listing|keep your listings up to date|marking items as sold|promotion (completed|ended|running|active)|promoted\b|boosted\b|listed on marketplace|this listing (is|was|will)|your listing (is|was|will|has)|we (removed|limited)|needs attention|i-?renew)/iu';

    public function up(): void
    {
        if (! Schema::hasTable('fbm_listings') || ! Schema::hasColumn('fbm_listings', 'importedAt') || ! Schema::hasColumn('fbm_settings', 'importState')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        $users = [];
        foreach (DB::table('fbm_listings')->whereNotNull('importedAt')->where('delete_status', 'active')->orderBy('id')->get(['id', 'usersId', 'title', 'photos']) as $l) {
            if (! preg_match(self::NOT_TITLE, trim((string) $l->title))) {
                continue;
            }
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
                'importDoneAt' => null, 'values' => json_encode($v ?: new \stdClass()), 'updated_at' => $now]);
            $n = $users[(int) $row->usersId] ?? 0;
            if ($n > 0 && Schema::hasTable('fbm_log')) {
                DB::table('fbm_log')->insert(['usersId' => $row->usersId, 'kind' => 'import', 'created_at' => $now, 'updated_at' => $now,
                    'message' => $n . ' listing(s) brought in under a line of Facebook\'s (such as "Tip: Renew your listing?") instead of their title were taken out. Your listings are read again once the Sharer extension 1.13.4 asks for work.']);
            }
        }
    }

    public function down(): void
    {
        // nothing to take back: the listings taken out had Facebook's tip for a title; the next import reads them again
    }
};
