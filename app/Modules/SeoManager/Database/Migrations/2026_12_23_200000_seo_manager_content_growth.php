<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content growth (2026-12-23; the user: "a process in weekly regular interval to research keywords with high
 * traffic and potential ... looping on the process until you collect a good amount of keywords ... research as
 * well possible inquiries or statements ... using our SEO rules (yoast) and complete setup like image alt and
 * desc and titles, schema, meta tags ... create contents for these collected keywords for seo, aeo, geo, aio ...
 * a loop once a week so that it will grow and grow").
 *
 * seo_growth_runs: one week's growth of one website (keywords → questions → ideas → articles → the plan).
 * seo_growth_keywords: every keyword it judged, with Ubersuggest's numbers (one row per site and keyword, so a
 * keyword is never judged twice). seo_growth_questions: what people ask (Google's suggestions, Search Console,
 * what they ask AI assistants). seo_contents: the article ideas and the articles written from them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_growth_runs')) {
            Schema::create('seo_growth_runs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->unsignedBigInteger('siteId');
                $t->date('week');                                   // the Monday of its week (Manila)
                $t->string('trigger', 12)->default('auto');         // auto | now
                $t->string('status', 12)->default('queued');        // queued | running | done | failed
                $t->string('step', 12)->default('research');        // research | questions | plan | write | place | done
                $t->json('steps')->nullable();                      // {key: {label, state, note}}
                $t->unsignedTinyInteger('rounds')->default(0);
                $t->unsignedSmallInteger('lookups')->default(0);    // Ubersuggest searches spent
                $t->unsignedSmallInteger('found')->default(0);      // keywords judged
                $t->unsignedSmallInteger('picked')->default(0);     // good ones
                $t->unsignedSmallInteger('questions')->default(0);
                $t->unsignedSmallInteger('ideas')->default(0);
                $t->unsignedSmallInteger('written')->default(0);
                $t->unsignedBigInteger('batchId')->nullable();
                $t->json('log')->nullable();
                $t->text('error')->nullable();
                $t->timestamp('startedAt')->nullable();
                $t->timestamp('beatAt')->nullable();
                $t->timestamp('finishedAt')->nullable();
                $t->string('delete_status', 10)->default('active');
                $t->timestamps();
                $t->index(['siteId', 'week']);
                $t->index(['status', 'id']);
            });
        }
        if (!Schema::hasTable('seo_growth_keywords')) {
            Schema::create('seo_growth_keywords', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('runId')->nullable()->index();
                $t->string('keyword', 190);
                $t->unsignedInteger('volume')->nullable();
                $t->unsignedTinyInteger('sd')->nullable();          // Ubersuggest's SEO difficulty, 0-100
                $t->decimal('cpc', 10, 2)->nullable();
                $t->string('intent', 30)->nullable();
                $t->string('seed', 190)->nullable();
                $t->string('place', 10)->nullable();                // ph | world: where the numbers are from
                $t->unsignedTinyInteger('round')->default(1);
                $t->decimal('score', 12, 2)->default(0);
                $t->string('status', 10)->default('good');          // good | weak | off | used
                $t->string('why', 300)->nullable();
                $t->unsignedBigInteger('contentId')->nullable();
                $t->string('delete_status', 10)->default('active');
                $t->timestamps();
                $t->unique(['siteId', 'keyword']);
                $t->index(['siteId', 'status', 'score']);
            });
        }
        if (!Schema::hasTable('seo_growth_questions')) {
            Schema::create('seo_growth_questions', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('runId')->nullable()->index();
                $t->char('hash', 40);
                $t->string('text', 300);
                $t->string('kind', 12)->default('question');       // question | comparison | statement | prompt
                $t->string('source', 16)->default('google');       // google | search_console | ai
                $t->string('keyword', 190)->nullable();
                $t->unsignedBigInteger('contentId')->nullable();
                $t->string('delete_status', 10)->default('active');
                $t->timestamps();
                $t->unique(['siteId', 'hash']);
            });
        }
        if (!Schema::hasTable('seo_contents')) {
            Schema::create('seo_contents', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('runId')->nullable()->index();
                $t->unsignedBigInteger('itemId')->nullable()->index();   // its thing in the action plan
                $t->unsignedBigInteger('batchId')->nullable();
                $t->string('status', 12)->default('idea');          // idea | writing | written | published | placed | failed | skipped | undone
                $t->string('format', 10)->default('article');       // anee | tg | article
                $t->string('kind', 16)->default('guide');
                $t->string('focusKeyword', 190);
                $t->unsignedInteger('volume')->nullable();
                $t->json('keywords')->nullable();                   // [{keyword, volume, sd}]
                $t->json('questions')->nullable();                  // [text]
                $t->text('angle')->nullable();                      // what it answers, for whom
                $t->unsignedTinyInteger('priority')->default(5);
                $t->string('title', 255)->nullable();
                $t->string('slug', 190)->nullable();
                $t->json('page')->nullable();                       // the article as written (its format's shape)
                $t->json('checks')->nullable();                     // ContentRules: [{key, group, label, state, note}]
                $t->unsignedTinyInteger('score')->nullable();
                $t->json('sources')->nullable();
                $t->json('job')->nullable();                        // anee.io's writer: {id, startedAt, polls}
                $t->string('target', 500)->nullable();              // its address once it is on the website
                $t->string('pageRef', 80)->nullable();              // as_site_pages / rg_blog_posts id
                $t->unsignedBigInteger('changeId')->nullable();     // seo_page_changes (anee.io: Undo)
                $t->unsignedTinyInteger('tries')->default(0);
                $t->text('error')->nullable();
                $t->timestamp('writtenAt')->nullable();
                $t->timestamp('publishedAt')->nullable();
                $t->string('delete_status', 10)->default('active');
                $t->timestamps();
                $t->index(['siteId', 'status']);
            });
        }
        if (Schema::hasTable('seo_settings') && !Schema::hasColumn('seo_settings', 'growth')) {
            Schema::table('seo_settings', fn (Blueprint $t) => $t->json('growth')->nullable());
        }
        if (Schema::hasTable('seo_sites') && !Schema::hasColumn('seo_sites', 'growthOn')) {
            Schema::table('seo_sites', fn (Blueprint $t) => $t->boolean('growthOn')->default(true));
        }
    }

    public function down(): void
    {
        foreach (['seo_contents', 'seo_growth_questions', 'seo_growth_keywords', 'seo_growth_runs'] as $t) {
            Schema::dropIfExists($t);
        }
        if (Schema::hasTable('seo_settings') && Schema::hasColumn('seo_settings', 'growth')) {
            Schema::table('seo_settings', fn (Blueprint $t) => $t->dropColumn('growth'));
        }
        if (Schema::hasTable('seo_sites') && Schema::hasColumn('seo_sites', 'growthOn')) {
            Schema::table('seo_sites', fn (Blueprint $t) => $t->dropColumn('growthOn'));
        }
    }
};
