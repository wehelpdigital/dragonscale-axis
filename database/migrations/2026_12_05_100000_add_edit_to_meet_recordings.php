<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meet "Edit a copy" (2026-12-05): a saved recording can be edited into a
 * copy (cuts, muted parts, blurred boxes) in the browser.
 *
 * - edit             the draft (JSON, App\Services\Meet\MeetEdit): {version, cuts, mutes, blurs, updatedAt}
 * - editedMediaId    the copy made from it (a Studio library video; the original is never touched)
 * - editedAt         when that copy was linked
 * - episodeUsesEdit  the public episode page plays the copy instead of the original
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meet_recordings')) {
            return;
        }
        if (! Schema::hasColumn('meet_recordings', 'edit')) {
            Schema::table('meet_recordings', function (Blueprint $table) {
                $table->longText('edit')->nullable();
            });
        }
        if (! Schema::hasColumn('meet_recordings', 'editedMediaId')) {
            Schema::table('meet_recordings', function (Blueprint $table) {
                $table->unsignedBigInteger('editedMediaId')->nullable();
            });
        }
        if (! Schema::hasColumn('meet_recordings', 'editedAt')) {
            Schema::table('meet_recordings', function (Blueprint $table) {
                $table->dateTime('editedAt')->nullable();
            });
        }
        if (! Schema::hasColumn('meet_recordings', 'episodeUsesEdit')) {
            Schema::table('meet_recordings', function (Blueprint $table) {
                $table->boolean('episodeUsesEdit')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('meet_recordings')) {
            return;
        }
        foreach (['episodeUsesEdit', 'editedAt', 'editedMediaId', 'edit'] as $column) {
            if (Schema::hasColumn('meet_recordings', $column)) {
                Schema::table('meet_recordings', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
