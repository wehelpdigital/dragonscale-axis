<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Engage (2026-12-02): comments on target customers' posts can
 * bring in, lightly, how the admin's work helps ("not sellish, but how it can
 * help"). engageServices: what they offer and how it helps; engageMention:
 * always | fits (only when the post is about something they help with) | off.
 * New rows start off; the rows that exist now are the admin who asked for it
 * in every comment, so they move to always.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_settings')) {
            return;
        }
        $added = ! Schema::hasColumn('linkedin_settings', 'engageMention');
        Schema::table('linkedin_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('linkedin_settings', 'engageServices')) {
                $table->text('engageServices')->nullable()->after('engageInstructions');
            }
            if (! Schema::hasColumn('linkedin_settings', 'engageMention')) {
                $table->string('engageMention', 10)->default('off')->after('engageServices');
            }
        });
        if ($added) {
            DB::table('linkedin_settings')->update(['engageMention' => 'always']);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('linkedin_settings')) {
            return;
        }
        Schema::table('linkedin_settings', function (Blueprint $table) {
            foreach (['engageMention', 'engageServices'] as $column) {
                if (Schema::hasColumn('linkedin_settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
