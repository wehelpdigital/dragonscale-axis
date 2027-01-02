<?php

use App\Services\FbComments\FbComments;
use App\Services\FbMarketplace\FbmImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager and Comments manager (2027-01-01, the user: "in facebook marketplace manager, there
 * are times it gets chat history and not marketplace chats. also in comments manager it repeatedly gets comments that
 * are already old or already set as ignored").
 *
 *  - Marketplace: the admin's own Messenger chats that came in as Marketplace chats (Messenger's "Marketplace" was
 *    not open yet when its list was read) are taken out (FbmImport::takeOutPersonal: a chat from Messenger that names
 *    no Marketplace item and that nobody wrote in here; each logged). DS AXIS keeps them out from now on
 *    (FbMarketplace::marketplaceRow) and Sharer 1.21.0 reads only Messenger's Marketplace chats.
 *  - Comments manager: a comment kept more than once (a read wrote it another way) keeps the copy the admin did
 *    something with and loses the others still to approve or left aside; a comment still to approve that was already
 *    old when it was first seen is left aside (FbComments::tidy). DS AXIS finds a comment by its id or its words from
 *    now on, and leaves aside the old ones a read sees for the first time.
 *
 * Nothing changes in the tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fbm_threads') && Schema::hasTable('fbm_messages') && Schema::hasTable('fbm_settings')) {
            foreach (DB::table('fbm_settings')->pluck('usersId')->unique() as $uid) {
                try {
                    FbmImport::takeOutPersonal((int) $uid);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
        if (Schema::hasTable('fbc_comments') && Schema::hasTable('fbc_log')) {
            FbComments::forget();
            foreach (DB::table('fbc_comments')->distinct()->pluck('usersId') as $uid) {
                try {
                    FbComments::tidy((int) $uid, FbComments::now());
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }

    public function down(): void
    {
        // what was taken out stays out
    }
};
