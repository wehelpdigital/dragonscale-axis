<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder flows: when the flow's emails go out (2026-12-17).
 *
 *  - reading (default, every flow switches to it): each lead's first email and follow-ups go
 *            only in that lead's reading time, the morning hours when its kind of business
 *            wakes up and checks email (Services/Flows/SendTime: a starting guess per kind,
 *            then the hour its opens show). Replies to people who wrote back keep to the
 *            sending hours.
 *  - hours:  any time in the sending hours of Settings > Sending (as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outreach_flows') && !Schema::hasColumn('outreach_flows', 'sendTimes')) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->string('sendTimes', 10)->default('reading')->after('weekends');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_flows') && Schema::hasColumn('outreach_flows', 'sendTimes')) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->dropColumn('sendTimes');
            });
        }
    }
};
