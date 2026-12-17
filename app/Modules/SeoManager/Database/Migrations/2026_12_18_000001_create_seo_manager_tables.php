<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager (2026-12-18): our businesses' websites, what Google Search Console, Google
 * Analytics 4, the tracked keywords and Ubersuggest (through the "DS AXIS SEO Helper"
 * extension) say about them, the checks (runs) that turn that into issues, and the fixes.
 *
 * Every table is new; each is made only when missing, so the migration can run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_settings')) {
            Schema::create('seo_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->longText('googleCredentials')->nullable();      // the service account JSON, encrypted
                $table->string('googleEmail', 190)->nullable();         // its client_email, shown so it can be added to GA4 / Search Console
                $table->text('aiKey')->nullable();                      // Claude API key, encrypted
                $table->string('aiModel', 60)->nullable();
                $table->string('aiEffort', 10)->default('medium');
                $table->string('extTokenHash', 64)->nullable();         // sha256 of the extension key
                $table->string('extTokenHint', 12)->nullable();
                $table->timestamp('extSeenAt')->nullable();
                $table->string('extVersion', 20)->nullable();
                $table->boolean('extJobsOn')->default(true);            // the extension may open queued look-ups
                $table->boolean('dailyAnalyze')->default(true);
                $table->unsignedSmallInteger('crawlLimit')->default(30);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['usersId', 'delete_status']);
                $table->index('extTokenHash');
            });
        }

        if (!Schema::hasTable('seo_sites')) {
            Schema::create('seo_sites', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('businessKey', 30);
                $table->string('name', 120);
                $table->string('url', 190);
                $table->string('host', 190);
                $table->string('sitemapUrl', 300)->nullable();
                $table->string('gscProperty', 190)->nullable();
                $table->string('ga4PropertyId', 30)->nullable();
                $table->string('gscStatus', 10)->nullable();            // ok | error
                $table->string('gscError', 300)->nullable();
                $table->timestamp('gscCheckedAt')->nullable();
                $table->string('gaStatus', 10)->nullable();
                $table->string('gaError', 300)->nullable();
                $table->timestamp('gaCheckedAt')->nullable();
                $table->unsignedTinyInteger('score')->nullable();       // 0-100 after a check
                $table->unsignedBigInteger('lastRunId')->nullable();
                $table->timestamp('lastAnalyzedAt')->nullable();
                $table->text('notes')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['usersId', 'delete_status']);
                $table->index(['usersId', 'businessKey']);
            });
        }

        if (!Schema::hasTable('seo_keywords')) {
            Schema::create('seo_keywords', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId');
                $table->string('keyword', 190);
                $table->string('targetUrl', 500)->nullable();
                $table->unsignedInteger('volume')->nullable();
                $table->unsignedTinyInteger('difficulty')->nullable();
                $table->decimal('cpc', 10, 2)->nullable();
                $table->string('source', 20)->default('manual');      // manual | csv | paste | anee | touristguideph | ubersuggest | gsc
                $table->decimal('position', 6, 2)->nullable();          // Search Console's average position, last 28 days
                $table->decimal('previousPosition', 6, 2)->nullable();  // the 28 days before
                $table->unsignedInteger('clicks')->nullable();
                $table->unsignedInteger('impressions')->nullable();
                $table->string('rankingUrl', 500)->nullable();          // the page Google shows for it
                $table->date('positionAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['siteId', 'delete_status']);
                $table->index(['usersId', 'delete_status']);
                $table->index(['siteId', 'keyword']);
            });
        }

        if (!Schema::hasTable('seo_keyword_positions')) {
            Schema::create('seo_keyword_positions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('keywordId');
                $table->unsignedBigInteger('siteId');
                $table->date('day');
                $table->decimal('position', 6, 2)->nullable();
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('impressions')->default(0);
                $table->timestamps();

                $table->unique(['keywordId', 'day']);
                $table->index(['siteId', 'day']);
            });
        }

        if (!Schema::hasTable('seo_daily')) {
            Schema::create('seo_daily', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('siteId');
                $table->date('day');
                // Search Console
                $table->unsignedInteger('gscClicks')->nullable();
                $table->unsignedInteger('gscImpressions')->nullable();
                $table->decimal('gscCtr', 7, 4)->nullable();            // 0.0312 = 3.12%
                $table->decimal('gscPosition', 6, 2)->nullable();
                // Google Analytics 4
                $table->unsignedInteger('gaSessions')->nullable();
                $table->unsignedInteger('gaUsers')->nullable();
                $table->unsignedInteger('gaEngagedSessions')->nullable();
                $table->decimal('gaEngagementRate', 6, 4)->nullable();
                $table->decimal('gaAvgEngagementSec', 8, 1)->nullable();
                $table->unsignedInteger('gaViews')->nullable();
                $table->unsignedInteger('gaKeyEvents')->nullable();
                $table->timestamps();

                $table->unique(['siteId', 'day']);
            });
        }

        if (!Schema::hasTable('seo_runs')) {
            Schema::create('seo_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId');
                $table->string('status', 10)->default('queued');       // queued | running | done | failed
                $table->string('trigger', 10)->default('manual');      // manual | daily
                $table->timestamp('startedAt')->nullable();
                $table->timestamp('finishedAt')->nullable();
                $table->json('steps')->nullable();                      // [{key, label, state, note}]
                $table->text('summary')->nullable();                    // the AI's plain-English findings
                $table->json('actions')->nullable();                    // the ranked "what to do" list
                $table->json('stats')->nullable();                      // counts, GSC / GA totals, keyword <-> behaviour rows
                $table->unsignedTinyInteger('score')->nullable();
                $table->string('aiSource', 60)->nullable();             // which saved key wrote the summary
                $table->string('error', 500)->nullable();
                $table->timestamps();

                $table->index(['siteId', 'status']);
                $table->index(['usersId', 'status']);
            });
        }

        if (!Schema::hasTable('seo_pages')) {
            Schema::create('seo_pages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('siteId');
                $table->unsignedBigInteger('runId')->nullable();
                $table->string('url', 500);
                $table->string('urlHash', 40);
                $table->unsignedSmallInteger('httpStatus')->nullable();
                $table->string('title', 300)->nullable();
                $table->string('metaDescription', 500)->nullable();
                $table->string('h1', 300)->nullable();
                $table->unsignedTinyInteger('h1Count')->default(0);
                $table->string('canonical', 500)->nullable();
                $table->boolean('noindex')->default(false);
                $table->unsignedInteger('words')->default(0);
                $table->unsignedSmallInteger('imagesNoAlt')->default(0);
                $table->json('brokenLinks')->nullable();
                $table->unsignedInteger('loadMs')->nullable();
                $table->unsignedInteger('bytes')->nullable();
                $table->json('codes')->nullable();                      // the issue codes found on it
                $table->timestamp('checkedAt')->nullable();
                $table->timestamps();

                $table->unique(['siteId', 'urlHash']);
            });
        }

        if (!Schema::hasTable('seo_issues')) {
            Schema::create('seo_issues', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId');
                $table->unsignedBigInteger('runId')->nullable();       // the check that first found it
                $table->unsignedBigInteger('lastSeenRunId')->nullable();
                $table->string('fingerprint', 40);                      // sha1(code|url|subject): one issue across checks
                $table->string('code', 40);
                $table->string('category', 20);                         // technical | content | search | visitors | keywords | links
                $table->string('severity', 10);                         // critical | high | medium | low
                $table->string('title', 255);
                $table->text('detail')->nullable();
                $table->string('url', 500)->nullable();
                $table->string('subject', 255)->nullable();             // the search phrase or link it is about
                $table->json('evidence')->nullable();
                $table->string('fixType', 10)->default('manual');      // auto (DS AXIS can change it) | manual
                $table->string('fixer', 60)->nullable();                // e.g. touristguideph.rg_seo_pages
                $table->string('fixField', 30)->nullable();             // title | description
                $table->text('currentValue')->nullable();
                $table->text('proposedValue')->nullable();
                $table->string('proposedBy', 10)->nullable();           // ai | rule | you
                $table->text('instructions')->nullable();               // the change to make by hand
                $table->string('status', 12)->default('open');         // open | applied | manual | done | dismissed | gone
                $table->timestamp('appliedAt')->nullable();
                $table->timestamp('doneAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->unique(['siteId', 'fingerprint']);
                $table->index(['usersId', 'status']);
                $table->index(['siteId', 'status']);
            });
        }

        if (!Schema::hasTable('seo_fix_log')) {
            Schema::create('seo_fix_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId');
                $table->unsignedBigInteger('issueId');
                $table->string('fixer', 60);
                $table->json('target');                                 // {table, id, column, label}
                $table->text('before')->nullable();
                $table->text('after')->nullable();
                $table->string('appliedBy', 80)->nullable();
                $table->timestamp('appliedAt')->nullable();
                $table->timestamp('undoneAt')->nullable();
                $table->timestamps();

                $table->index(['siteId', 'appliedAt']);
                $table->index('issueId');
            });
        }

        if (!Schema::hasTable('seo_ub_captures')) {
            Schema::create('seo_ub_captures', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId')->nullable();
                $table->unsignedBigInteger('jobId')->nullable();
                $table->string('kind', 30);                             // keyword_ideas | competitors | backlinks | backlink_opportunities | top_pages | ...
                $table->string('query', 190)->nullable();               // the keyword or domain it was about
                $table->string('pageUrl', 1000)->nullable();
                $table->string('apiUrl', 1000)->nullable();
                $table->longText('payload')->nullable();                // the raw JSON, kept
                $table->unsignedInteger('rows')->default(0);
                $table->timestamps();

                $table->index(['usersId', 'created_at']);
                $table->index(['siteId', 'kind']);
            });
        }

        if (!Schema::hasTable('seo_ub_items')) {
            Schema::create('seo_ub_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId')->nullable();
                $table->unsignedBigInteger('captureId');
                $table->string('kind', 20);                             // keyword | competitor | backlink | opportunity | top_page
                $table->string('query', 190)->nullable();
                $table->string('keyword', 190)->nullable();
                $table->string('domain', 190)->nullable();
                $table->string('url', 1000)->nullable();
                $table->unsignedInteger('volume')->nullable();
                $table->unsignedTinyInteger('difficulty')->nullable();
                $table->decimal('cpc', 10, 2)->nullable();
                $table->unsignedInteger('traffic')->nullable();
                $table->unsignedSmallInteger('authority')->nullable();
                $table->json('extra')->nullable();
                $table->timestamps();

                $table->index(['siteId', 'kind']);
                $table->index(['usersId', 'kind', 'query']);
                $table->index('captureId');
            });
        }

        if (!Schema::hasTable('seo_ext_jobs')) {
            Schema::create('seo_ext_jobs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId')->nullable();
                $table->string('kind', 30);                             // keyword_ideas | competitors | backlink_opportunities | top_pages | backlinks
                $table->string('query', 190);
                $table->string('url', 1000);                            // the Ubersuggest page the extension opens
                $table->string('status', 10)->default('queued');       // queued | sent | done | failed
                $table->timestamp('sentAt')->nullable();
                $table->timestamp('doneAt')->nullable();
                $table->unsignedInteger('captured')->default(0);
                $table->string('error', 300)->nullable();
                $table->timestamps();

                $table->index(['usersId', 'status']);
            });
        }
    }

    public function down(): void
    {
        foreach (['seo_ext_jobs', 'seo_ub_items', 'seo_ub_captures', 'seo_fix_log', 'seo_issues', 'seo_pages', 'seo_runs', 'seo_daily', 'seo_keyword_positions', 'seo_keywords', 'seo_sites', 'seo_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
