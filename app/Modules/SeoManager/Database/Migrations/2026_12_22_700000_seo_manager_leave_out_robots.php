<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Robot visits DS AXIS leaves out of its own numbers (seo_sites.gaLeaveOut, Services\Accounts\LeaveOut) and the
 * address the admin uses DS AXIS from (seo_settings.ownerIp, Services\Accounts\OwnerIp), 2026-12-22.
 *
 * Things DS AXIS left to the admin with internal traffic steps, a "what is my IP" step or a Tag Manager check
 * (the user: "can't ai do this") are asked once more, so they get the new steps: Google's filter for the robots
 * DS AXIS found, the address filled in, no check of what DS AXIS has seen already. Only things still to do in an
 * open batch; nothing changes in the accounts by this.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_sites') && !Schema::hasColumn('seo_sites', 'gaLeaveOut')) {
            Schema::table('seo_sites', function (Blueprint $t) {
                $t->json('gaLeaveOut')->nullable();
            });
        }
        if (Schema::hasTable('seo_settings') && !Schema::hasColumn('seo_settings', 'ownerIp')) {
            Schema::table('seo_settings', function (Blueprint $t) {
                $t->string('ownerIp', 45)->nullable();
                $t->dateTime('ownerIpAt')->nullable();
            });
        }

        if (!Schema::hasTable('seo_plan_items') || !Schema::hasColumn('seo_plan_items', 'acctState') || !Schema::hasTable('seo_plan_batches')) {
            return;
        }
        $open = DB::table('seo_plan_batches')->where('status', 'open')->where('delete_status', 'active')->pluck('id')->all();
        if (!$open) {
            return;
        }
        $ids = [];
        foreach (DB::table('seo_plan_items')->where('acctState', 'person')->where('status', 'todo')->where('delete_status', 'active')->whereIn('batchId', $open)
            ->get(['id', 'acctSteps']) as $row) {
            $steps = implode(' ', (array) (json_decode((string) $row->acctSteps, true)['steps'] ?? []));
            if (preg_match('/internal traffic|what\s*is\s*my\s*ip|tags fired|tag assistant/i', $steps)) {
                $ids[] = $row->id;
            }
        }
        if ($ids) {
            DB::table('seo_plan_items')->whereIn('id', $ids)->update(['acctState' => 'asked', 'acctTries' => 0, 'acctAt' => now('Asia/Manila')->format('Y-m-d H:i:s')]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('seo_sites', 'gaLeaveOut')) {
            Schema::table('seo_sites', function (Blueprint $t) {
                $t->dropColumn('gaLeaveOut');
            });
        }
        if (Schema::hasColumn('seo_settings', 'ownerIp')) {
            Schema::table('seo_settings', function (Blueprint $t) {
                $t->dropColumn(['ownerIp', 'ownerIpAt']);
            });
        }
    }
};
