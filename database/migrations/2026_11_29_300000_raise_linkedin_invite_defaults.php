<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn (2026-11-29): more connect requests a day, at the same human pace.
 * The admin found 15 a day / 80 a week too few. New defaults 25 a day / 120 a
 * week (LinkedIn's own weekly cap is about 100-200), and a settings row still
 * on the OLD defaults moves to the new ones; a limit the admin set by hand is
 * left alone. (The daily plan now also uses 80-100% of what the limits allow,
 * not 60-100%: LinkedinDailyPlan.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_settings')) {
            return;
        }
        Schema::table('linkedin_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('dailyInviteLimit')->default(25)->change();
            $table->unsignedSmallInteger('weeklyInviteLimit')->default(120)->change();
        });
        DB::table('linkedin_settings')->where('dailyInviteLimit', 15)->where('weeklyInviteLimit', 80)
            ->update(['dailyInviteLimit' => 25, 'weeklyInviteLimit' => 120]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('linkedin_settings')) {
            return;
        }
        Schema::table('linkedin_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('dailyInviteLimit')->default(15)->change();
            $table->unsignedSmallInteger('weeklyInviteLimit')->default(80)->change();
        });
    }
};
