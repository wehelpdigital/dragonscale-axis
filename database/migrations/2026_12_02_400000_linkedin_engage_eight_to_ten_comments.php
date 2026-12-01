<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Engage (2026-12-02): "the goal is to do a comment for at least
 * 8-10 per day". The day's plan takes between 8 and 10 comments, for the
 * settings there are now that plan fewer. (The feed is read for them:
 * LinkedinPlanner::findPostToComment.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_settings') || ! Schema::hasColumn('linkedin_settings', 'dailyCommentMax')) {
            return;
        }
        DB::table('linkedin_settings')->where('dailyCommentMax', '<', 10)->update(['dailyCommentMin' => 8, 'dailyCommentMax' => 10]);
    }

    public function down(): void
    {
        // The earlier numbers are not kept; nothing to undo.
    }
};
