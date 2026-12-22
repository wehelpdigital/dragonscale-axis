<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * anee.io is the answer (2026-12-23; the user: "check all existing posts, and fix it. note that: we don't want any
 * content that does not recommend anee.io, or any direct solutions").
 *
 * seo_anee_refits: each of anee.io's posts (as_site_pages, the blog and the Farmers' questions) read once by
 * Services\Growth\AneeRefit: does it name the anee.io tool and end with a call to action that names it, and does it
 * hand the farmer a ready amount, rate, product or schedule (Claude reads it)? A post that does not lead to anee.io
 * is rewritten by anee.io's own writer and saved with Undo (seo_page_changes), a "Recommend anee.io on ..." thing in
 * the action plan for each. seo_settings.growth gets "refits" (posts rewritten a day, 0 = off; its own default when
 * it is not there).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_anee_refits')) {
            return;
        }
        Schema::create('seo_anee_refits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('usersId')->index();
            $t->unsignedBigInteger('siteId');
            $t->unsignedBigInteger('pageId');                  // as_site_pages.id
            $t->string('url', 500)->nullable();
            $t->string('title', 255)->nullable();
            $t->string('state', 12)->default('waiting');       // waiting | ok | queued | writing | done | failed | undone | gone
            $t->json('problems')->nullable();                  // what the rule's check found (Promote::aneeProblems)
            $t->json('direct')->nullable();                    // the ready answers Claude found, word for word
            $t->string('tool', 120)->nullable();               // the anee.io tool that fits
            $t->char('pageV', 40)->nullable();                 // the page's version when it was read
            $t->unsignedBigInteger('jobId')->nullable();       // anee.io's writer job
            $t->unsignedSmallInteger('tries')->default(0);
            $t->unsignedSmallInteger('polls')->default(0);
            $t->unsignedBigInteger('changeId')->nullable();    // seo_page_changes
            $t->unsignedBigInteger('itemId')->nullable();      // seo_plan_items
            $t->string('error', 1000)->nullable();
            $t->timestamp('judgedAt')->nullable();
            $t->timestamp('startedAt')->nullable();
            $t->timestamp('doneAt')->nullable();
            $t->string('delete_status', 10)->default('active');
            $t->timestamps();
            $t->unique(['siteId', 'pageId']);
            $t->index(['siteId', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_anee_refits');
    }
};
