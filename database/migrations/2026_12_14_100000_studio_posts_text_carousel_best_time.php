<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-14: Studio posts can be words only, or several photos (a carousel),
 * can go to several companies' accounts from one composer, can have their own
 * finished files per platform, and can let the best-time engine pick (and
 * later move) the time.
 *
 * - studio_posts.mediaIds: the post's files in order (null = only mediaId, or none).
 *   mediaId stays the first file, so older code keeps working. No file at all = words only.
 * - studio_posts.groupKey: posts made together in one composer (one per company).
 * - studio_posts.autoTime: "Let the AI pick the best time" was chosen.
 * - studio_post_targets.mediaIds: this platform's own finished files (null = the post's).
 * - studio_post_targets.autoTime / timeReason: the time came from the best-time engine, and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_posts', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_posts', 'mediaIds')) {
                $table->json('mediaIds')->nullable()->after('mediaId');
            }
            if (! Schema::hasColumn('studio_posts', 'groupKey')) {
                $table->string('groupKey', 36)->nullable()->after('mediaIds');
                $table->index('groupKey');
            }
            if (! Schema::hasColumn('studio_posts', 'autoTime')) {
                $table->boolean('autoTime')->default(false)->after('scheduledAt');
            }
        });

        Schema::table('studio_post_targets', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_post_targets', 'mediaIds')) {
                $table->json('mediaIds')->nullable()->after('options');
            }
            if (! Schema::hasColumn('studio_post_targets', 'autoTime')) {
                $table->boolean('autoTime')->default(false)->after('scheduledAt');
            }
            if (! Schema::hasColumn('studio_post_targets', 'timeReason')) {
                $table->string('timeReason', 255)->nullable()->after('autoTime');
            }
        });
    }

    public function down(): void
    {
        Schema::table('studio_post_targets', function (Blueprint $table) {
            foreach (['timeReason', 'autoTime', 'mediaIds'] as $col) {
                if (Schema::hasColumn('studio_post_targets', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('studio_posts', function (Blueprint $table) {
            if (Schema::hasColumn('studio_posts', 'groupKey')) {
                $table->dropIndex(['groupKey']);
            }
            foreach (['autoTime', 'groupKey', 'mediaIds'] as $col) {
                if (Schema::hasColumn('studio_posts', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
