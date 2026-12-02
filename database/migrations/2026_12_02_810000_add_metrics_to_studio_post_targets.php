<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: each published post's numbers, read back from its platform by
 * studio:run (StudioInsights): {views, reach, likes, comments, shares, saves},
 * when they were read, when to read them next, and why some are missing
 * (a permission the sign-in does not have, a platform that gives none).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_post_targets') && ! Schema::hasColumn('studio_post_targets', 'metrics')) {
            Schema::table('studio_post_targets', function (Blueprint $table) {
                $table->json('metrics')->nullable();
                $table->dateTime('metricsAt')->nullable();
                $table->dateTime('metricsNextAt')->nullable()->index();
                $table->string('metricsNote', 300)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_post_targets') && Schema::hasColumn('studio_post_targets', 'metrics')) {
            Schema::table('studio_post_targets', function (Blueprint $table) {
                $table->dropIndex(['metricsNextAt']);
                $table->dropColumn(['metrics', 'metricsAt', 'metricsNextAt', 'metricsNote']);
            });
        }
    }
};
