<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-09: replies under the admin's Engage comments are looked for during
 * 10 days after the comment (was 7: "maybe up to 10 days only"). Comments of
 * the last 10 days that are no longer looked at only because the week was
 * over (or were older than a week when replies were added) are looked at
 * again, starting now. Ones let go because the comment kept not being found
 * (repliesMissed 3+) stay let go.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_engagements') || ! Schema::hasColumn('linkedin_engagements', 'repliesCheckAt')) {
            return;
        }
        $now = now('Asia/Manila');
        DB::table('linkedin_engagements')
            ->where('status', 'commented')
            ->where('delete_status', 'active')
            ->whereNull('repliesCheckAt')
            ->where('repliesMissed', '<', 3)
            ->where('commentedAt', '>=', $now->copy()->subDays(10)->format('Y-m-d H:i:s'))
            ->update(['repliesCheckAt' => $now->format('Y-m-d H:i:s')]);
    }

    public function down(): void
    {
        // Nothing to undo: the posts are simply let go at their next look.
    }
};
