<?php

use App\Modules\SeoManager\Services\Plans\TaskGroups;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager > Action plan (2026-12-20): one analysis is one batch, its things in task groups.
 *
 *  - seo_plan_items.taskGroup: the kind of work (TaskGroups::ALL), filled for the things there are.
 *  - the open batches an analysis was cut into until now become one again: its first open one gets
 *    the things of the others, which are marked deleted. A batch marked done stays as it is.
 *
 * Safe to run twice. (seo_plans.batchSize is not used any more.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_plan_items')) {
            return;
        }
        if (!Schema::hasColumn('seo_plan_items', 'taskGroup')) {
            Schema::table('seo_plan_items', function (Blueprint $table) {
                $table->string('taskGroup', 12)->nullable();
            });
        }

        DB::table('seo_plan_items')->whereNull('taskGroup')->orderBy('id')->chunkById(200, function ($rows) {
            $ids = $rows->flatMap(fn ($r) => json_decode($r->issueIds ?: '[]', true) ?: [])->unique()->values();
            $codes = DB::table('seo_issues')->whereIn('id', $ids)->pluck('code', 'id');
            foreach ($rows as $r) {
                $mine = array_values(array_filter(array_map(fn ($id) => $codes[$id] ?? null, json_decode($r->issueIds ?: '[]', true) ?: [])));
                $check = json_decode($r->checkRule ?: '[]', true)['type'] ?? null;
                DB::table('seo_plan_items')->where('id', $r->id)->update(['taskGroup' => TaskGroups::of($mine, $r->area, $check)]);
            }
        });

        $place = TaskGroups::order();
        $open = DB::table('seo_plan_batches')->where('status', 'open')->where('delete_status', 'active')->orderBy('number')->orderBy('id')->get();
        foreach ($open->groupBy('planId') as $batches) {
            if ($batches->count() < 2) {
                continue;
            }
            $first = $batches->first();
            $number = $batches->pluck('number', 'id');
            DB::transaction(function () use ($batches, $first, $number, $place) {
                $items = DB::table('seo_plan_items')->whereIn('batchId', $batches->pluck('id'))->where('delete_status', 'active')->get(['id', 'batchId', 'itemOrder', 'taskGroup'])
                    ->sortBy(fn ($i) => [$place[$i->taskGroup] ?? 99, $number[$i->batchId], $i->itemOrder, $i->id])->values();
                foreach ($items as $n => $i) {
                    DB::table('seo_plan_items')->where('id', $i->id)->update(['batchId' => $first->id, 'itemOrder' => $n + 1]);
                }
                DB::table('seo_plan_batches')->where('id', $first->id)->update(['startedAt' => $batches->pluck('startedAt')->filter()->min(), 'updated_at' => now()]);
                DB::table('seo_plan_batches')->whereIn('id', $batches->pluck('id')->slice(1))->update(['delete_status' => 'deleted', 'updated_at' => now()]);
            });
        }
    }

    public function down(): void
    {
        // the joined batches stay joined
        if (Schema::hasColumn('seo_plan_items', 'taskGroup')) {
            Schema::table('seo_plan_items', function (Blueprint $table) {
                $table->dropColumn('taskGroup');
            });
        }
    }
};
