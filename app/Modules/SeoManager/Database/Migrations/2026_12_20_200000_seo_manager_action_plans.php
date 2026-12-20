<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager (2026-12-20): the action plan.
 *
 *  - seo_plans: one analysis of a company (all its websites, all the data together). It writes
 *    everything there is to do.
 *  - seo_plan_batches: those things in batches, numbered per company. A batch marked done keeps
 *    its "before" numbers (baseline) and what changed after it (records, by days after).
 *  - seo_plan_items: one thing to do, with the problems it covers, how to check it was really
 *    done, what the last check saw and when it looks again.
 *
 * Only adds what is missing, so it can run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_plans')) {
            Schema::create('seo_plans', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('businessKey', 30);
                $table->string('status', 12)->default('collecting');      // collecting | analyzing | done | failed
                $table->json('siteIds')->nullable();
                $table->unsignedTinyInteger('batchSize')->default(10);
                $table->json('waits')->nullable();                         // siteId => the check / research it waits for
                $table->longText('work')->nullable();                      // siteId => that site's finished analysis (json), until the plan is made
                $table->json('stats')->nullable();                         // the data used per site, findings, what was left out
                $table->text('summary')->nullable();
                $table->string('aiSource', 120)->nullable();
                $table->string('error', 500)->nullable();
                $table->timestamp('collectedAt')->nullable();
                $table->timestamp('finishedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['usersId', 'businessKey', 'status']);
                $table->index('status');
            });
        }

        if (!Schema::hasTable('seo_plan_batches')) {
            Schema::create('seo_plan_batches', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('businessKey', 30);
                $table->unsignedBigInteger('planId');
                $table->unsignedInteger('number');                         // 1, 2, 3... per company
                $table->string('status', 10)->default('open');             // open | done
                $table->timestamp('startedAt')->nullable();                // the first thing marked done
                $table->timestamp('doneAt')->nullable();
                $table->string('doneBy', 120)->nullable();
                $table->json('baseline')->nullable();                      // the numbers before the batch
                $table->json('records')->nullable();                       // days after => the numbers then
                $table->timestamp('nextRecordAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['usersId', 'businessKey', 'status']);
                $table->index(['status', 'nextRecordAt']);
                $table->index('planId');
            });
        }

        if (!Schema::hasTable('seo_plan_items')) {
            Schema::create('seo_plan_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('planId');
                $table->unsignedBigInteger('batchId');
                $table->unsignedBigInteger('siteId');
                $table->unsignedInteger('itemOrder')->default(0);
                $table->string('title', 255);
                $table->string('area', 20);                                // technical | content | links | schema | social | search | visitors | keywords | goals
                $table->text('what');                                      // the change to make
                $table->text('why')->nullable();                           // the numbers it is based on
                $table->string('url', 500)->nullable();
                $table->string('keyword', 255)->nullable();
                $table->string('impact', 8)->default('medium');            // high | medium | low
                $table->string('effort', 8)->default('medium');            // small | medium | large
                $table->json('issueIds')->nullable();                      // the problems (seo_issues) it covers
                $table->json('sources')->nullable();                       // which data it comes from
                $table->string('writtenBy', 8)->default('rule');           // ai | rule
                $table->json('checkRule')->nullable();                     // how to check it: {type, value}
                $table->json('before')->nullable();                        // the page and keyword as they were
                $table->string('status', 10)->default('todo');             // todo | done | skipped
                $table->timestamp('doneAt')->nullable();
                $table->string('doneBy', 120)->nullable();
                $table->string('resultUrl', 500)->nullable();              // the new page, or the page with the link
                $table->string('note', 1000)->nullable();
                $table->string('checkState', 10)->nullable();              // waiting | ok | changed | missing | back | unseen
                $table->string('checkNote', 600)->nullable();
                $table->json('checkDetails')->nullable();                  // each problem it covers: fixed or not
                $table->unsignedInteger('checks')->default(0);             // how many times it was checked
                $table->timestamp('checkedAt')->nullable();
                $table->timestamp('confirmedAt')->nullable();              // the first time the change was seen
                $table->timestamp('nextCheckAt')->nullable();
                $table->json('history')->nullable();                       // what the checks saw, when it changed
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['batchId', 'delete_status']);
                $table->index(['status', 'nextCheckAt']);
                $table->index(['siteId', 'status']);
                $table->index('planId');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_plan_items');
        Schema::dropIfExists('seo_plan_batches');
        Schema::dropIfExists('seo_plans');
    }
};
