<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Account work (2026-12-24, the user: "why can't ds axis do it if ds axis can code locally using our .exe? or
 * manage using our extensions? we want as much as possible less friction"). Things DS AXIS had left to the
 * admin ("The rest needs you") had steps such as "Ask your developer to add the Google tag to /dashboard",
 * "fix /planner (301 redirect)", a Google Analytics setting it can change itself (enhanced measurement's page
 * changes) and "copy the easier keywords from your research". AccountWork now gives the website work to the
 * desktop app as things of their own, makes the changes the looks show are needed, and reads its own research.
 * The open ones are asked again, so the next minute's work does them by the new rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_plan_items') || !Schema::hasColumn('seo_plan_items', 'acctState')) {
            return;
        }
        $open = DB::table('seo_plan_batches')->where('delete_status', 'active')->where('status', 'open')->pluck('id')->all();
        if (!$open) {
            return;
        }
        DB::table('seo_plan_items')->where('delete_status', 'active')->where('status', 'todo')->where('acctState', 'person')->whereIn('batchId', $open)
            ->update(['acctState' => 'asked', 'acctTries' => 0, 'acctAt' => now('Asia/Manila')->format('Y-m-d H:i:s'), 'updated_at' => now('Asia/Manila')->format('Y-m-d H:i:s')]);
    }

    public function down(): void
    {
        // nothing to take back: a thing asked again ends as it would have
    }
};
