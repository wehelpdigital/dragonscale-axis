<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Content growth (2026-12-24, the user: "for the new pages to write if i click on publish i get an error, and
 * that should be automatically be marked as done and written if the fix runs"). On the live database every
 * written article for anee.io and TouristGuide.ph had been refused, and was never tried again:
 *  - TouristGuide.ph: "did not read back as it was written" (MySQL keeps the post's JSON column its own way);
 *  - anee.io: blocks with fields its editor does not keep, pictures it does not have, or a search another
 *    page has as its own already.
 * DS AXIS now puts right what it can before it publishes (GrowthPlacer::publish, AneePages::fit,
 * TgBlogPosts::fit) and leaves out a second page on one search. The reason kept on each written one is
 * cleared, so the next minutes publish them (batches "Ready to be fixed") and mark their things done.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_contents') || !Schema::hasColumn('seo_contents', 'error')) {
            return;
        }
        DB::table('seo_contents')->where('delete_status', 'active')->where('status', 'written')->whereIn('format', ['anee', 'tg'])->whereNotNull('error')
            ->update(['error' => null, 'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s')]);
    }

    public function down(): void
    {
        // nothing to take back: the reasons come again if they are still true
    }
};
