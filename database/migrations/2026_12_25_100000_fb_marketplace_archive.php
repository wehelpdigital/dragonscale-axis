<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Marketplace manager (2026-12-25, the user: "in the market manager add option to not follow any inbox meaning
 * to archive it since its not relevant anymore"). A chat can be archived: out of the Inbox, the counts and the number
 * waiting for an answer, out of its flow, never read from Facebook again, answered or looked at (its buyer's profile);
 * a new message from the buyer is only noted (context.archivedNew). Inbox > Archived lists them and brings one back.
 *
 *   fbm_threads  archivedAt: when it was archived, or null
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fbm_threads') && ! Schema::hasColumn('fbm_threads', 'archivedAt')) {
            Schema::table('fbm_threads', function (Blueprint $table) {
                $table->dateTime('archivedAt')->nullable();
                $table->index(['usersId', 'archivedAt'], 'fbm_threads_archived');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fbm_threads') && Schema::hasColumn('fbm_threads', 'archivedAt')) {
            Schema::table('fbm_threads', function (Blueprint $table) {
                $table->dropIndex('fbm_threads_archived');
                $table->dropColumn('archivedAt');
            });
        }
    }
};
