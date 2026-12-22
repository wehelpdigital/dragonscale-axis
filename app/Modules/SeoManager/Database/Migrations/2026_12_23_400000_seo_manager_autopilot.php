<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autopilot (2026-12-23; the user: "with the combination of AI, analytics, ubersuggest, and the browser
 * extensions, we want the seo manager to do its own things regularly to make sure everything is good and seo
 * is improved overtime. to create more and more contents").
 *
 * seo_settings.autoApprove: the titles and descriptions Claude wrote for the pages DS AXIS keeps (TouristGuide.ph,
 * anee.io) are put on the pages by DS AXIS itself (Services\AutoApprove), with Undo, as Approve does.
 * seo_settings.readyNew is switched on: a new batch of the action plan is "Ready to be fixed" by itself, so the
 * desktop app takes it on its next run without waiting for the switch (Settings can turn it off again). The content
 * growth's open batches are switched ready too: their anee.io and TouristGuide.ph articles waited for that switch
 * (or Publish) and now go up by themselves, with Undo.
 * seo_index_checks: the pages DS AXIS wrote or added, and each site's busiest pages, asked of Google's URL
 * Inspection now and then (Services\IndexWatch): a page Google has not taken in becomes a problem in the plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_settings') && !Schema::hasColumn('seo_settings', 'autoApprove')) {
            Schema::table('seo_settings', fn (Blueprint $t) => $t->boolean('autoApprove')->default(true));
        }
        if (Schema::hasTable('seo_settings') && Schema::hasColumn('seo_settings', 'readyNew')) {
            DB::table('seo_settings')->where('readyNew', false)->update(['readyNew' => true]);
        }
        if (Schema::hasTable('seo_plan_batches') && Schema::hasColumn('seo_plan_batches', 'madeBy')) {
            DB::table('seo_plan_batches')->where('madeBy', 'DS AXIS content growth')->where('status', 'open')->where('delete_status', 'active')
                ->where(fn ($q) => $q->where('readyToFix', false)->orWhereNull('readyToFix'))
                ->update(['readyToFix' => true, 'readyAt' => now('Asia/Manila')->format('Y-m-d H:i:s'), 'readyBy' => 'automatic (autopilot)']);
        }
        if (!Schema::hasTable('seo_index_checks')) {
            Schema::create('seo_index_checks', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->unsignedBigInteger('siteId');
                $t->string('url', 500);
                $t->char('urlHash', 40);
                $t->string('source', 12);                         // article | page | thing | top
                $t->unsignedBigInteger('refId')->nullable();      // the seo_contents / seo_page_changes / seo_plan_items row
                $t->string('state', 12)->default('waiting');      // waiting | indexed | not_indexed | error
                $t->string('verdict', 24)->nullable();            // Google's PASS / NEUTRAL / FAIL / PARTIAL
                $t->string('coverage', 160)->nullable();          // "Submitted and indexed", "Crawled - currently not indexed", ...
                $t->string('link', 500)->nullable();              // the page's URL Inspection in Search Console
                $t->string('note', 500)->nullable();
                $t->timestamp('firstAt')->nullable();             // when it went on the website
                $t->timestamp('lastCrawlAt')->nullable();
                $t->timestamp('inspectedAt')->nullable();
                $t->timestamp('nextAt')->nullable();
                $t->timestamp('indexedAt')->nullable();
                $t->unsignedSmallInteger('tries')->default(0);
                $t->string('delete_status', 10)->default('active');
                $t->timestamps();
                $t->unique(['siteId', 'urlHash']);
                $t->index(['state', 'nextAt']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_index_checks');
        if (Schema::hasTable('seo_settings') && Schema::hasColumn('seo_settings', 'autoApprove')) {
            Schema::table('seo_settings', fn (Blueprint $t) => $t->dropColumn('autoApprove'));
        }
        // (readyNew stays as it is: what each admin had before is not known any more)
    }
};
