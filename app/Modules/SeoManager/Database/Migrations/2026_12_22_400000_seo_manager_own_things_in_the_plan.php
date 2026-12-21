<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin's own things in the action plan (Services\Plans\PlanOwn): a batch they made has who made it
 * and, when they gave one, its name. (A thing they wrote is seo_plan_items.writtenBy = 'you'.)
 */
return new class extends Migration
{
    const COLUMNS = ['madeBy' => 120, 'label' => 120];

    public function up(): void
    {
        foreach (self::COLUMNS as $column => $length) {
            if (Schema::hasTable('seo_plan_batches') && !Schema::hasColumn('seo_plan_batches', $column)) {
                Schema::table('seo_plan_batches', fn (Blueprint $t) => $t->string($column, $length)->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasTable('seo_plan_batches') && Schema::hasColumn('seo_plan_batches', $column)) {
                Schema::table('seo_plan_batches', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
