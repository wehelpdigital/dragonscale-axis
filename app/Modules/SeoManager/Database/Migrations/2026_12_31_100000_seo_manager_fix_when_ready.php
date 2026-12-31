<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desktop app (2026-12-31, the user: "when an action plan is created can we do the .exe fix automatically be
 * triggered to run?"). Settings > Desktop app > "Also as soon as a batch is ready": a batch that becomes
 * "Ready to be fixed" (a new one, or one switched on) starts the app at its next look, a few minutes later,
 * instead of waiting for its days (DesktopApp::readyNow). On for everyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_settings') && !Schema::hasColumn('seo_settings', 'fixWhenReady')) {
            Schema::table('seo_settings', function (Blueprint $t) {
                $t->boolean('fixWhenReady')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('seo_settings') && Schema::hasColumn('seo_settings', 'fixWhenReady')) {
            Schema::table('seo_settings', function (Blueprint $t) {
                $t->dropColumn('fixWhenReady');
            });
        }
    }
};
