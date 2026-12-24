<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-24, the user: "in the flow and inbox, when replying add option to reply
 * images as well"). A reply of ours may carry photos: the admin's own from the Inbox (uploaded, or the listing's),
 * a flow's "Send a message" step (the listing's photos it ticks and photos added to the step) and an AI reply step
 * when the buyer asks for pictures. The Sharer extension 1.16.0 attaches them in the Facebook chat.
 *
 *   fbm_messages  photos: [{path, mime, name, sizeBytes}] (Studio storage, folder marketplace), or null; body may be
 *                 empty when the message is photos only
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fbm_messages') && ! Schema::hasColumn('fbm_messages', 'photos')) {
            Schema::table('fbm_messages', function (Blueprint $table) {
                $table->json('photos')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fbm_messages') && Schema::hasColumn('fbm_messages', 'photos')) {
            Schema::table('fbm_messages', function (Blueprint $table) {
                $table->dropColumn('photos');
            });
        }
    }
};
