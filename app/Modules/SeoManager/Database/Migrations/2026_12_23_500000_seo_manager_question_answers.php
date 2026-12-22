<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What people ask becomes content (2026-12-23; the user: "are we creating contents for What people ask? ...
 * its not added in the batches being created"). seo_growth_questions.useAs says where each one is answered:
 * article (an article idea answers it), answer (its own short answer page), page (a section added to a page
 * the site has: pageUrl, and itemId once it is a thing in the action plan) or skip (not worth answering).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_growth_questions')) {
            return;
        }
        Schema::table('seo_growth_questions', function (Blueprint $t) {
            if (!Schema::hasColumn('seo_growth_questions', 'useAs')) {
                $t->string('useAs', 10)->nullable()->after('contentId');   // article | answer | page | skip
            }
            if (!Schema::hasColumn('seo_growth_questions', 'pageUrl')) {
                $t->string('pageUrl', 500)->nullable()->after('useAs');
            }
            if (!Schema::hasColumn('seo_growth_questions', 'itemId')) {
                $t->unsignedBigInteger('itemId')->nullable()->after('pageUrl');
            }
        });
        DB::table('seo_growth_questions')->whereNotNull('contentId')->whereNull('useAs')->update(['useAs' => 'article']);
    }

    public function down(): void
    {
        if (!Schema::hasTable('seo_growth_questions')) {
            return;
        }
        foreach (['itemId', 'pageUrl', 'useAs'] as $c) {
            if (Schema::hasColumn('seo_growth_questions', $c)) {
                Schema::table('seo_growth_questions', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
