<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-17: the Scheduler's "Priority (AI picks the next time)".
 *
 * - studio_posts.priority: the post was scheduled as a priority post (the composer reads it
 *   to open the post on the right choice; autoTime is true too).
 * - studio_post_targets.priority: this platform's time is a priority time. It took the
 *   account's nearest AI time and the AI-picked posts after it moved back
 *   (App\Services\Studio\StudioPriority). The daily re-pick never moves it, and a later
 *   priority post never pushes it back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_posts', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_posts', 'priority')) {
                $table->boolean('priority')->default(false)->after('autoDay');
            }
        });
        Schema::table('studio_post_targets', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_post_targets', 'priority')) {
                $table->boolean('priority')->default(false)->after('autoTime');
            }
        });
    }

    public function down(): void
    {
        Schema::table('studio_post_targets', function (Blueprint $table) {
            if (Schema::hasColumn('studio_post_targets', 'priority')) {
                $table->dropColumn('priority');
            }
        });
        Schema::table('studio_posts', function (Blueprint $table) {
            if (Schema::hasColumn('studio_posts', 'priority')) {
                $table->dropColumn('priority');
            }
        });
    }
};
