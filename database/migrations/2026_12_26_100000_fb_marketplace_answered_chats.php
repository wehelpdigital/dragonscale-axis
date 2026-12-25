<?php

use App\Services\FbMarketplace\FbmEngine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-26, the user: "it still says needs you even if i already sent a
 * message and it worked"). Answering a chat that needed you (from DS AXIS or on Facebook) left it at "Needs you"
 * and in the waiting number. From now on answering it takes it out of Needs you and makes it yours (no flow
 * answers it; their next message makes it need you again: FbmEngine::youAnswered). The chats already answered
 * are put right here (FbmEngine::putRightAnswered). Nothing changes in the tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbm_threads') || ! Schema::hasTable('fbm_messages') || ! Schema::hasTable('fbm_settings')
            || ! Schema::hasColumn('fbm_threads', 'archivedAt')) {
            return;
        }
        foreach (DB::table('fbm_settings')->pluck('usersId')->unique() as $uid) {
            try {
                FbmEngine::putRightAnswered((int) $uid);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function down(): void
    {
        // the chats put right stay as they are
    }
};
