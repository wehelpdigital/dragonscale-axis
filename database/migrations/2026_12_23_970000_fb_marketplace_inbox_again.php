<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23, the user: "the inbox is not being pulled as well in the
 * marketplace manager, make sure everything works"; "cards are too big it looks bad and blurry"):
 * the Sharer extension 1.13.x read only the chats that link to their own page, so an inbox whose
 * rows open the chat in a small box (or whose chats are in Messenger) gave none. 1.14.0 reads those
 * rows, Messenger's "Marketplace" chats, and lets the AI read the page's words when no row can be
 * picked out. Every import that is past the inbox reads it again as soon as 1.14.0 asks for work
 * (what is found counts as from before: nothing is answered), and the listings brought in with
 * only the small cover of Your listings have their own page read again for its bigger photos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_settings') || ! Schema::hasColumn('fbm_settings', 'importState')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        foreach (DB::table('fbm_settings')->whereNotNull('importState')->get(['id', 'usersId', 'importState', 'values']) as $row) {
            $v = (array) json_decode((string) $row->values, true);
            unset($v['inboxSource'], $v['inboxAi'], $v['inboxAiHash'], $v['inboxSeen'], $v['inboxStepAt']);
            $set = ['values' => json_encode($v ?: new \stdClass()), 'inboxReadAt' => null, 'updated_at' => $now];
            if (in_array($row->importState, ['chats', 'done'], true)) {
                $set += ['importState' => 'inbox', 'importStepAt' => null, 'importTries' => 0, 'importNote' => null, 'importDoneAt' => null];
            }
            DB::table('fbm_settings')->where('id', $row->id)->update($set);

            // the listings with only Facebook's small cover: their own page again, for its photos
            $again = 0;
            if (Schema::hasColumn('fbm_listings', 'needsDetails')) {
                foreach (DB::table('fbm_listings')->where('usersId', $row->usersId)->where('delete_status', 'active')->whereNotNull('importedAt')->whereNotNull('fbListingId')
                    ->where('needsDetails', false)->get(['id', 'photos']) as $l) {
                    $photos = (array) json_decode((string) $l->photos, true);
                    $cover = count($photos) <= 1 && collect($photos)->every(fn ($p) => str_starts_with((string) ($p['name'] ?? ''), 'facebook-'));
                    if ($cover) {
                        DB::table('fbm_listings')->where('id', $l->id)->update(['needsDetails' => true, 'detailsTries' => 0, 'detailsStepAt' => null, 'updated_at' => $now]);
                        $again++;
                    }
                }
            }
            if (Schema::hasTable('fbm_log')) {
                DB::table('fbm_log')->insert(['usersId' => $row->usersId, 'kind' => 'import', 'created_at' => $now, 'updated_at' => $now,
                    'message' => 'Your Marketplace inbox is read again once the Sharer extension 1.14.0 asks for work: it now reads chats that open in a small box, and Messenger\'s Marketplace chats'
                        . ($again ? '; ' . $again . ' listing(s) with only a small cover photo have their page read again for bigger photos' : '') . '. Nothing from before is answered.']);
            }
        }
    }

    public function down(): void
    {
        // nothing to take back: it only reads Facebook again
    }
};
