<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio (2026-11-29, later the same day): a project is now either a video
 * (the editor) or a design (the Post designer: one branded still image).
 * Every existing project is a video. Behind hasColumn, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_projects') && ! Schema::hasColumn('studio_projects', 'kind')) {
            Schema::table('studio_projects', function (Blueprint $table) {
                // video | design
                $table->string('kind', 10)->default('video')->after('usersId');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_projects') && Schema::hasColumn('studio_projects', 'kind')) {
            Schema::table('studio_projects', function (Blueprint $table) {
                $table->dropColumn('kind');
            });
        }
    }
};
