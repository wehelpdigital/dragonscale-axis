<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager > the desktop app (2026-12-21): a batch of the action plan can be switched "ready to
 * be fixed"; the "DS AXIS Desktop" app on the admin's computer then fixes it with the local Claude
 * in the sites' own git folders and pushes, on the days set in Settings (a missed day runs when the
 * computer is on again). DS AXIS analyzes every company by itself on its own days, and sends each
 * changed site's sitemap to Google again. Safe to run twice.
 */
return new class extends Migration
{
    private function add(string $table, string $column, callable $make): void
    {
        if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
            Schema::table($table, function (Blueprint $t) use ($make) {
                $make($t);
            });
        }
    }

    public function up(): void
    {
        // a batch the admin says may be fixed by itself
        $this->add('seo_plan_batches', 'readyToFix', fn (Blueprint $t) => $t->boolean('readyToFix')->default(false));
        $this->add('seo_plan_batches', 'readyAt', fn (Blueprint $t) => $t->dateTime('readyAt')->nullable());
        $this->add('seo_plan_batches', 'readyBy', fn (Blueprint $t) => $t->string('readyBy', 120)->nullable());

        // what the desktop app did with a thing: fixed | not_possible | failed | held
        $this->add('seo_plan_items', 'agentState', fn (Blueprint $t) => $t->string('agentState', 20)->nullable());
        $this->add('seo_plan_items', 'agentNote', fn (Blueprint $t) => $t->text('agentNote')->nullable());
        $this->add('seo_plan_items', 'agentAt', fn (Blueprint $t) => $t->dateTime('agentAt')->nullable());
        $this->add('seo_plan_items', 'agentTries', fn (Blueprint $t) => $t->unsignedTinyInteger('agentTries')->default(0));
        $this->add('seo_plan_items', 'agentCommit', fn (Blueprint $t) => $t->string('agentCommit', 64)->nullable());

        // the app's key (only its sha256), what it last said, the days it fixes and DS AXIS analyzes
        $this->add('seo_settings', 'appTokenHash', fn (Blueprint $t) => $t->string('appTokenHash', 64)->nullable()->index());
        $this->add('seo_settings', 'appTokenHint', fn (Blueprint $t) => $t->string('appTokenHint', 16)->nullable());
        $this->add('seo_settings', 'appPairedAt', fn (Blueprint $t) => $t->dateTime('appPairedAt')->nullable());
        $this->add('seo_settings', 'appSeenAt', fn (Blueprint $t) => $t->dateTime('appSeenAt')->nullable());
        $this->add('seo_settings', 'appVersion', fn (Blueprint $t) => $t->string('appVersion', 20)->nullable());
        $this->add('seo_settings', 'appMachine', fn (Blueprint $t) => $t->string('appMachine', 80)->nullable());
        $this->add('seo_settings', 'appSites', fn (Blueprint $t) => $t->json('appSites')->nullable());
        $this->add('seo_settings', 'autoFix', fn (Blueprint $t) => $t->boolean('autoFix')->default(true));
        $this->add('seo_settings', 'fixDays', fn (Blueprint $t) => $t->string('fixDays', 20)->nullable());
        $this->add('seo_settings', 'fixTime', fn (Blueprint $t) => $t->string('fixTime', 5)->nullable());
        $this->add('seo_settings', 'fixRequestedAt', fn (Blueprint $t) => $t->dateTime('fixRequestedAt')->nullable());
        $this->add('seo_settings', 'readyNew', fn (Blueprint $t) => $t->boolean('readyNew')->default(false));
        $this->add('seo_settings', 'autoAnalyze', fn (Blueprint $t) => $t->boolean('autoAnalyze')->default(true));
        $this->add('seo_settings', 'analyzeDays', fn (Blueprint $t) => $t->string('analyzeDays', 20)->nullable());
        $this->add('seo_settings', 'analyzeTime', fn (Blueprint $t) => $t->string('analyzeTime', 5)->nullable());
        $this->add('seo_settings', 'lastAutoAnalyzeAt', fn (Blueprint $t) => $t->dateTime('lastAutoAnalyzeAt')->nullable());

        // the sitemap sent to Google again after a change went live
        $this->add('seo_sites', 'sitemapDueAt', fn (Blueprint $t) => $t->dateTime('sitemapDueAt')->nullable()->index());
        $this->add('seo_sites', 'sitemapTries', fn (Blueprint $t) => $t->unsignedTinyInteger('sitemapTries')->default(0));
        $this->add('seo_sites', 'sitemapSentAt', fn (Blueprint $t) => $t->dateTime('sitemapSentAt')->nullable());
        $this->add('seo_sites', 'sitemapError', fn (Blueprint $t) => $t->string('sitemapError', 300)->nullable());

        if (Schema::hasTable('seo_settings') && !Schema::hasTable('seo_app_runs')) {
            Schema::create('seo_app_runs', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('usersId')->index();
                $t->string('trigger', 20)->default('schedule');   // schedule | now
                $t->string('status', 20)->default('running');     // running | done | failed | stopped
                $t->string('machine', 80)->nullable();
                $t->string('appVersion', 20)->nullable();
                $t->dateTime('startedAt')->nullable();
                $t->dateTime('beatAt')->nullable();
                $t->dateTime('finishedAt')->nullable();
                $t->json('stats')->nullable();
                $t->mediumText('log')->nullable();
                $t->string('error', 500)->nullable();
                $t->enum('delete_status', ['active', 'deleted'])->default('active');
                $t->timestamps();
                $t->index(['usersId', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_app_runs');
        $drop = [
            'seo_plan_batches' => ['readyToFix', 'readyAt', 'readyBy'],
            'seo_plan_items' => ['agentState', 'agentNote', 'agentAt', 'agentTries', 'agentCommit'],
            'seo_settings' => ['appTokenHash', 'appTokenHint', 'appPairedAt', 'appSeenAt', 'appVersion', 'appMachine', 'appSites', 'autoFix', 'fixDays', 'fixTime',
                'fixRequestedAt', 'readyNew', 'autoAnalyze', 'analyzeDays', 'analyzeTime', 'lastAutoAnalyzeAt'],
            'seo_sites' => ['sitemapDueAt', 'sitemapTries', 'sitemapSentAt', 'sitemapError'],
        ];
        foreach ($drop as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $has = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
            if ($table === 'seo_settings' && in_array('appTokenHash', $has, true)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex(['appTokenHash']));
            }
            if ($table === 'seo_sites' && in_array('sitemapDueAt', $has, true)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex(['sitemapDueAt']));
            }
            if ($has) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($has));
            }
        }
    }
};
