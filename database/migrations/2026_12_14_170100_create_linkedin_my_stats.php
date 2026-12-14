<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin's own LinkedIn follower and connection counts (2026-12-14: "In the page growth,
 * linkedin follower count are not tracked down"). LinkedIn's API gives a member's follower
 * count only to apps approved for its Community Management API (r_member_profileAnalytics),
 * so the LinkedIn extension (1.8.0) reads it once a day from the admin's own signed-in
 * LinkedIn (task read_my_stats) and Studio > Page growth shows it for the LinkedIn profile.
 *
 *  - linkedin_my_stats: one row a day per admin (from the first read; no backfill).
 *  - linkedin_settings.myFollowers / myConnections / myStatsAt: the latest read;
 *    myStatsTriedAt / myStatsNote: the last try and, when it failed, why.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_my_stats')) {
            Schema::create('linkedin_my_stats', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->date('statDate');
                $table->unsignedInteger('followers')->nullable();
                $table->unsignedInteger('connections')->nullable();
                $table->string('via', 10)->nullable();                  // api | page
                $table->dateTime('readAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'statDate'], 'linkedin_my_stats_day_unique');
            });
        }
        if (Schema::hasTable('linkedin_settings')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('linkedin_settings', 'myFollowers')) {
                    $table->unsignedInteger('myFollowers')->nullable();
                }
                if (! Schema::hasColumn('linkedin_settings', 'myConnections')) {
                    $table->unsignedInteger('myConnections')->nullable();
                }
                if (! Schema::hasColumn('linkedin_settings', 'myStatsAt')) {
                    $table->dateTime('myStatsAt')->nullable();
                }
                if (! Schema::hasColumn('linkedin_settings', 'myStatsTriedAt')) {
                    $table->dateTime('myStatsTriedAt')->nullable();
                }
                if (! Schema::hasColumn('linkedin_settings', 'myStatsNote')) {
                    $table->string('myStatsNote', 300)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('linkedin_my_stats');
        if (Schema::hasTable('linkedin_settings')) {
            foreach (['myFollowers', 'myConnections', 'myStatsAt', 'myStatsTriedAt', 'myStatsNote'] as $c) {
                if (Schema::hasColumn('linkedin_settings', $c)) {
                    Schema::table('linkedin_settings', function (Blueprint $table) use ($c) {
                        $table->dropColumn($c);
                    });
                }
            }
        }
    }
};
