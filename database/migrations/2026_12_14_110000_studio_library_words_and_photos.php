<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-14 (the user: "i can't create a post with just text, or multiple images"):
 * a Post library post can be words only, and each platform file can carry more
 * photos after its drawn picture (a carousel / album).
 *
 * - studio_library_posts.format: "picture" (the drawn picture per platform, as before)
 *   or "words" (no picture: only the captions are posted).
 * - studio_library_files.mediaIds: more photos (studio_media ids, in order) that go
 *   after the file's drawn picture. Null = only the picture.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_library_posts') && ! Schema::hasColumn('studio_library_posts', 'format')) {
            Schema::table('studio_library_posts', function (Blueprint $table) {
                $table->string('format', 10)->default('picture')->after('template');
            });
        }
        if (Schema::hasTable('studio_library_files') && ! Schema::hasColumn('studio_library_files', 'mediaIds')) {
            Schema::table('studio_library_files', function (Blueprint $table) {
                $table->json('mediaIds')->nullable()->after('mediaId');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_library_files') && Schema::hasColumn('studio_library_files', 'mediaIds')) {
            Schema::table('studio_library_files', function (Blueprint $table) {
                $table->dropColumn('mediaIds');
            });
        }
        if (Schema::hasTable('studio_library_posts') && Schema::hasColumn('studio_library_posts', 'format')) {
            Schema::table('studio_library_posts', function (Blueprint $table) {
                $table->dropColumn('format');
            });
        }
    }
};
