<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-09: reels in the Post library, and the AI post maker.
 *
 * studio_library_files.kind: "photo" (a design drawn per platform, as before)
 * or "reel" (the post's 9:16 video, made in the browser from its design: one
 * row per platform that takes it, Facebook Reels, Instagram Reels, YouTube
 * Shorts and TikTok, each with its own caption; mediaId is the video).
 * studio_library_posts.source may now also be "ai" (made with the AI post
 * maker, /studio-make); the column was already wide enough.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_library_files') && ! Schema::hasColumn('studio_library_files', 'kind')) {
            Schema::table('studio_library_files', function (Blueprint $table) {
                $table->string('kind', 10)->default('photo')->after('platform');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_library_files') && Schema::hasColumn('studio_library_files', 'kind')) {
            Schema::table('studio_library_files', function (Blueprint $table) {
                $table->dropColumn('kind');
            });
        }
    }
};
