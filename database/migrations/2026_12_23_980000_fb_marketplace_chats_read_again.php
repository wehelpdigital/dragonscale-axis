<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-23, the user: "the inbox was pulled but when i opened it, it did
 * not show the message as well as the item being referred to. also it is not arranged, it says 19 minutes
 * ago on the latest but those are old inbox items"):
 *  - the chats with no address of their own were found by a LIKE on their context's JSON text, which MySQL
 *    keeps with a space after each ":", so on the live database none was ever opened and read;
 *  - Sharer 1.14.0 took the "19m" on a buyer's picture (when they were last active) for the chat's time.
 * Every import reads the inbox again as soon as Sharer 1.14.1 asks for work (each chat's time put right,
 * in the inbox's order; what is found counts as from before: nothing is answered), and every chat with
 * no message read (never read, a read that did not work, or one that found none) is read again, quietly.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_settings') || ! Schema::hasColumn('fbm_settings', 'importState') || ! Schema::hasTable('fbm_threads')) {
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

            // every chat with no message read yet: read again, quietly (what was written before is not answered)
            $again = DB::table('fbm_threads')->where('usersId', $row->usersId)->where('delete_status', 'active')
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('fbm_messages')->whereColumn('fbm_messages.threadId', 'fbm_threads.id'))
                ->update(['needsRead' => true, 'importRead' => true, 'readTries' => 0, 'stepAt' => null, 'updated_at' => $now]);
            if (Schema::hasTable('fbm_log')) {
                DB::table('fbm_log')->insert(['usersId' => $row->usersId, 'kind' => 'import', 'created_at' => $now, 'updated_at' => $now,
                    'message' => 'Your Marketplace inbox is read again once the Sharer extension 1.14.1 asks for work: each chat\'s time as Facebook shows it, in your inbox\'s order'
                        . ($again ? '; ' . $again . ' chat(s) with no message read yet are opened and read one by one' : '') . '. Nothing from before is answered.']);
            }
        }
    }

    public function down(): void
    {
        // nothing to take back: it only reads Facebook again
    }
};
