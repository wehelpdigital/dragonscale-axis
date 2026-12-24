<?php

use App\Services\FbMarketplace\FbmImport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-24, the user: "marketplace manager captured notification not from
 * marketplace, deeply check again"). Facebook's "New notification" pop-up at the bottom left of the inbox page
 * ("New notification" / "Your ad for ... is scheduled or running." / "1m", with a picture) looked like a chat row
 * to the Sharer extension 1.14.0-1.17.0 and came in as a chat. Sharer 1.17.1 reads only the inbox's own rows and
 * DS AXIS refuses such rows from any extension (FbmImport::notChat); the ones already in are taken out here
 * (FbmImport::takeOutNotices: the chat and its messages, each logged). Nothing changes in the tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_threads') || ! Schema::hasTable('fbm_messages') || ! Schema::hasTable('fbm_settings')) {
            return;
        }
        foreach (DB::table('fbm_settings')->pluck('usersId')->unique() as $uid) {
            try {
                FbmImport::takeOutNotices((int) $uid);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function down(): void
    {
        // the notifications taken out stay out
    }
};
