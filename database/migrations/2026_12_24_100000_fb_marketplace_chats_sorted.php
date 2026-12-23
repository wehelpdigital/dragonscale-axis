<?php

use App\Services\FbMarketplace\FbmImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-24, the user: "looks like not chats are get and not arranged in a
 * good way. i cannot even filter it in the marketplace manager inbox"). What the live inbox showed:
 *  - Facebook labels each message for screen readers ("Enter, Message sent 9 December 2026, 04:27 by Lito:
 *    Is this still available?"); Sharer 1.14.1 kept those lines as the messages, every one "yours", with
 *    Facebook's own lines among them (the scam notice, its quick replies, "Sent 7h ago");
 *  - the inbox's days are written day first ("12/12/2025" is 12 December) and were read month first;
 *  - a row without the buyer's name was read one place up (the item as the name, the last message as the item);
 *  - three "listings" were only Facebook's "· Listed on ..." line.
 *
 *   fbm_threads   lastFrom: whose the chat's last message is (them | me), for Inbox > Buyer wrote last;
 *                 unseen: something from the buyer you have not opened here yet (Inbox > Unread)
 *   fbm_messages  facebookAt: when Facebook says it was sent (its line for the message)
 *
 * Then each account's chats are put right from what was kept (FbmImport::tidyChats).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_threads') || ! Schema::hasTable('fbm_messages')) {
            return;
        }
        if (! Schema::hasColumn('fbm_threads', 'lastFrom')) {
            Schema::table('fbm_threads', function (Blueprint $table) {
                $table->string('lastFrom', 10)->nullable();
                $table->boolean('unseen')->default(false);
            });
            // (the chats Facebook shows as unread are unread here too, until opened)
            DB::table('fbm_threads')->where('delete_status', 'active')->where('unread', true)->update(['unseen' => true]);
        }
        if (! Schema::hasColumn('fbm_messages', 'facebookAt')) {
            Schema::table('fbm_messages', function (Blueprint $table) {
                $table->dateTime('facebookAt')->nullable();
            });
        }
        if (! Schema::hasTable('fbm_settings') || ! Schema::hasColumn('fbm_threads', 'importedAt')) {
            return;
        }
        foreach (DB::table('fbm_settings')->pluck('usersId')->unique() as $uid) {
            try {
                $n = FbmImport::tidyChats((int) $uid);
            } catch (\Throwable $e) {
                report($e);

                continue;
            }
            if (Schema::hasTable('fbm_log') && ($n['chats'] || $n['listings'])) {
                $now = now('Asia/Manila')->format('Y-m-d H:i:s');
                DB::table('fbm_log')->insert(['usersId' => (int) $uid, 'kind' => 'import', 'created_at' => $now, 'updated_at' => $now,
                    'message' => 'Your Marketplace chats were put in order: ' . $n['chats'] . ' chat(s) now show who wrote each message and when (Facebook\'s own lines left out)'
                        . ($n['listings'] ? '; ' . $n['listings'] . ' "listing(s)" that were only Facebook\'s "Listed on" line were taken out' : '') . '.']);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fbm_threads') && Schema::hasColumn('fbm_threads', 'lastFrom')) {
            Schema::table('fbm_threads', function (Blueprint $table) {
                $table->dropColumn(['lastFrom', 'unseen']);
            });
        }
        if (Schema::hasTable('fbm_messages') && Schema::hasColumn('fbm_messages', 'facebookAt')) {
            Schema::table('fbm_messages', function (Blueprint $table) {
                $table->dropColumn('facebookAt');
            });
        }
    }
};
