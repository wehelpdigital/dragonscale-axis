<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder flows: the open tracker (OpenTracker). openTracked marks the emails that
 * carried its 1x1 picture, so an open rate counts only emails that could show an open
 * (not the ones sent before the tracker, or while Settings > Sending had it off).
 * openedAt / lastOpenedAt / openCount were already there (2026_08_22_000080), unused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outreach_email_logs') && !Schema::hasColumn('outreach_email_logs', 'openTracked')) {
            Schema::table('outreach_email_logs', function (Blueprint $table) {
                $table->boolean('openTracked')->default(false)->after('openCount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_email_logs') && Schema::hasColumn('outreach_email_logs', 'openTracked')) {
            Schema::table('outreach_email_logs', function (Blueprint $table) {
                $table->dropColumn('openTracked');
            });
        }
    }
};
