<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager (2026-12-21): the action plan is the one list of things to do, the Problems page is
 * gone. seo_issues.plannedAt = when the plan first knew the problem (put in a batch, or left out
 * on purpose by an analysis); empty = new, PlanIntake puts it in the plan.
 *
 * What a plan knows already is marked here, so only what was found since comes in. A company that
 * was never analyzed gets all its open problems. Running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_issues') || Schema::hasColumn('seo_issues', 'plannedAt')) {
            return;
        }
        Schema::table('seo_issues', function (Blueprint $table) {
            $table->timestamp('plannedAt')->nullable();
            $table->index(['status', 'plannedAt']);
        });
        if (!Schema::hasTable('seo_plan_items') || !Schema::hasTable('seo_plans') || !Schema::hasTable('seo_sites')) {
            return;
        }

        $now = now();
        DB::table('seo_plan_items')->whereNotNull('issueIds')->orderBy('id')->select('id', 'issueIds')->chunk(500, function ($rows) use ($now) {
            $ids = $rows->flatMap(fn ($r) => (array) json_decode((string) $r->issueIds, true))->map(fn ($v) => (int) $v)->filter()->unique();
            foreach ($ids->chunk(500) as $c) {
                DB::table('seo_issues')->whereIn('id', $c->values())->update(['plannedAt' => $now]);
            }
        });
        // an analysis read every problem there was then; what is in no batch it left out on purpose
        $last = DB::table('seo_plans')->where('status', 'done')->where('delete_status', 'active')->orderBy('id')->get(['usersId', 'businessKey', 'collectedAt', 'finishedAt'])
            ->keyBy(fn ($p) => $p->usersId . '|' . $p->businessKey);
        foreach ($last as $p) {
            $sites = DB::table('seo_sites')->where('usersId', $p->usersId)->where('businessKey', $p->businessKey)->pluck('id');
            DB::table('seo_issues')->whereIn('siteId', $sites)->whereNull('plannedAt')->where('created_at', '<=', $p->collectedAt ?: $p->finishedAt)->update(['plannedAt' => $now]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('seo_issues') && Schema::hasColumn('seo_issues', 'plannedAt')) {
            Schema::table('seo_issues', function (Blueprint $table) {
                $table->dropIndex(['status', 'plannedAt']);
                $table->dropColumn('plannedAt');
            });
        }
    }
};
