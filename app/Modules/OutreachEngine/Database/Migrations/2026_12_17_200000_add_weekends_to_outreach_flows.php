<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder flows: what a flow does on Saturday and Sunday (Philippine time).
 *
 *  - run    (default, as before): the flow runs every day; its emails still go out only
 *           on the sending days in Settings > Sending.
 *  - nosend: no emails from this flow on weekends; the rest goes on (waits, the AI sorting
 *           replies, drafts for your OK) and the emails go out from Monday.
 *  - pause:  the whole flow rests on weekends: nobody goes in, no step runs, no email goes
 *           out; whatever came due then happens from Monday.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outreach_flows') && !Schema::hasColumn('outreach_flows', 'weekends')) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->string('weekends', 10)->default('run')->after('replyTarget');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_flows') && Schema::hasColumn('outreach_flows', 'weekends')) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->dropColumn('weekends');
            });
        }
    }
};
