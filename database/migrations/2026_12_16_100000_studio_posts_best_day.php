<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-16: the Scheduler's "Best day & time (AI picks)" beside "Best time (AI picks)".
 *
 * - studio_posts.autoDay: the AI picked the best day of the coming week as well as the hour
 *   (autoTime is true too, so everything that reads autoTime, the daily re-pick included,
 *   treats it as an AI-picked time). The composer reads it to open the post on the right choice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_posts', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_posts', 'autoDay')) {
                $table->boolean('autoDay')->default(false)->after('autoTime');
            }
        });
    }

    public function down(): void
    {
        Schema::table('studio_posts', function (Blueprint $table) {
            if (Schema::hasColumn('studio_posts', 'autoDay')) {
                $table->dropColumn('autoDay');
            }
        });
    }
};
