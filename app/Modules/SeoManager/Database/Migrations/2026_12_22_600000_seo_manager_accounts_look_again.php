<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Things DS AXIS left to the admin ("This needs you") before it could do the looking itself
 * (2026-12-22, 08:15: Google Analytics reports and the Google tag on the pages, AccountWork LOOKS):
 * asked once more, so the looking they ask for is done by DS AXIS and only what Google keeps to its
 * own screens stays with the admin (the user: "Find and remove robot or broken visits" came back as
 * five steps, three of them only looking). Only things still to do in an open batch, with nothing
 * found yet. Nothing changes in the accounts by this; the next minute's work (seo:work) decides again.
 */
return new class extends Migration
{
    private const BEFORE = '2026-12-22 08:20:00';   // Asia/Manila, as the app keeps its times

    public function up(): void
    {
        if (!Schema::hasTable('seo_plan_items') || !Schema::hasColumn('seo_plan_items', 'acctState') || !Schema::hasTable('seo_plan_batches')) {
            return;
        }
        $open = DB::table('seo_plan_batches')->where('status', 'open')->where('delete_status', 'active')->pluck('id')->all();
        if (!$open) {
            return;
        }
        $ids = [];
        foreach (DB::table('seo_plan_items')->where('acctState', 'person')->where('status', 'todo')->where('delete_status', 'active')->whereIn('batchId', $open)
            ->where('acctAt', '<', self::BEFORE)->get(['id', 'acctSteps']) as $row) {
            $steps = json_decode((string) $row->acctSteps, true);
            if (empty($steps['found'])) {
                $ids[] = $row->id;
            }
        }
        if ($ids) {
            DB::table('seo_plan_items')->whereIn('id', $ids)->update(['acctState' => 'asked', 'acctTries' => 0, 'acctAt' => now('Asia/Manila')->format('Y-m-d H:i:s')]);
        }
    }

    public function down(): void
    {
        // nothing to put back: asking again changed nothing in the accounts
    }
};
