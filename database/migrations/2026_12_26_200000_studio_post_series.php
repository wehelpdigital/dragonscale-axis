<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-26: reels in parts. The user: "have multiple reels feature on where to post like
 * for example if i upload 8 videos, it will auto append part 1 part 2 and so on on the titles and
 * upload all in just one schedule".
 *
 * studio_posts.series (json, null for an ordinary post):
 *   a part of a series     {key, part, of, every, label, place}: the series' id (every part has it),
 *                          this post's part number, how many parts, the minutes between two parts,
 *                          how the part is written ("part" Part 1, "partOf" Part 1 of 8, "slash" 1/8)
 *                          and where (end / start of the title)
 *   a draft still to split {parts: true, every, label, place}: one draft with every video, made
 *                          into its parts when it is scheduled
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_posts') || Schema::hasColumn('studio_posts', 'series')) {
            return;
        }
        Schema::table('studio_posts', function (Blueprint $table) {
            $table->json('series')->nullable()->after('custom');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_posts') && Schema::hasColumn('studio_posts', 'series')) {
            Schema::table('studio_posts', function (Blueprint $table) {
                $table->dropColumn('series');
            });
        }
    }
};
