<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager > Action plan (2026-12-21): seo_plan_items.aiNote, the admin's own instruction for
 * the AI on one thing to do (PlanNotes). Apart from `note`, which is what they say when they mark
 * it done or skip it. Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_plan_items') && !Schema::hasColumn('seo_plan_items', 'aiNote')) {
            Schema::table('seo_plan_items', function (Blueprint $table) {
                $table->text('aiNote')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('seo_plan_items') && Schema::hasColumn('seo_plan_items', 'aiNote')) {
            Schema::table('seo_plan_items', function (Blueprint $table) {
                $table->dropColumn('aiNote');
            });
        }
    }
};
