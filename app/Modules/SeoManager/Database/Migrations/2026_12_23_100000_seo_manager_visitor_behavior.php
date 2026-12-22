<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visitor behaviour for every SEO Manager site but TouristGuide.ph (which records it itself, in its
 * rg_bh_* tables, read through App\Support\RgInsights). The snippet public/seo-app/dsbh.js posts to
 * /api/seo-bh/v1/c?k=<seo_sites.bhKey> (Services\Behavior\Recorder); SEO Manager > Visitor behavior
 * reads them (Services\Behavior\BehaviorReports). The same columns as the site's rg_bh_* tables, in
 * camelCase, each row with its siteId. Times are UTC, like the site's. No cookies, no IP addresses:
 * a visitor is a random id kept in the browser. Old rows go with seo:bh-prune (clicks after 120 days,
 * the rest after 400). Raw records: no delete_status.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seo_bh_visits')) {
            Schema::create('seo_bh_visits', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('siteId');
                $t->string('sid', 24);
                $t->string('vid', 24);
                $t->boolean('isNew')->default(false);
                $t->dateTime('startedAt');
                $t->dateTime('lastAt');
                $t->string('landingPath', 255);
                $t->string('referrerHost', 120)->nullable();
                $t->string('source', 16)->default('direct');
                $t->string('sourceName', 60)->nullable();
                $t->string('utmSource', 80)->nullable();
                $t->string('utmMedium', 80)->nullable();
                $t->string('utmCampaign', 120)->nullable();
                $t->string('device', 8)->default('desktop');
                $t->string('os', 16)->nullable();
                $t->string('browser', 20)->nullable();
                $t->char('country', 2)->nullable();
                $t->string('lang', 8)->nullable();
                $t->unsignedSmallInteger('screenW')->nullable();
                $t->boolean('member')->default(false);
                $t->unsignedSmallInteger('views')->default(0);
                $t->unsignedInteger('engagedS')->default(0);
                $t->unsignedSmallInteger('events')->default(0);
                $t->unique(['siteId', 'sid']);
                $t->index(['siteId', 'startedAt']);
                $t->index(['siteId', 'lastAt']);
                $t->index(['siteId', 'vid']);
                $t->index('lastAt');
            });
        }

        if (!Schema::hasTable('seo_bh_views')) {
            Schema::create('seo_bh_views', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('visitId')->index();
                $t->string('pid', 24);
                $t->unsignedSmallInteger('seq')->default(1);
                $t->string('path', 255);
                $t->string('pageType', 24)->nullable();
                $t->string('title', 200)->nullable();
                $t->string('prevPath', 255)->nullable();
                $t->dateTime('created_at');
                $t->dateTime('updated_at')->nullable();
                $t->unsignedInteger('engagedS')->default(0);
                $t->unsignedTinyInteger('scrollPct')->default(0);
                $t->unsignedInteger('docH')->nullable();
                $t->unsignedSmallInteger('vw')->nullable();
                $t->unsignedSmallInteger('vh')->nullable();
                $t->string('device', 8)->default('desktop');
                $t->unsignedSmallInteger('clicks')->default(0);
                $t->unsignedInteger('loadMs')->nullable();
                // [[section heading, seconds read, reached 0|1], ...] in page order
                $t->json('sections')->nullable();
                $t->unique(['siteId', 'pid']);
                $t->index(['siteId', 'created_at']);
                $t->index(['siteId', 'path', 'created_at']);
                $t->index('created_at');
            });
        }

        if (!Schema::hasTable('seo_bh_clicks')) {
            Schema::create('seo_bh_clicks', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('viewId')->index();
                $t->string('path', 255);
                $t->string('device', 8);
                $t->dateTime('created_at');
                $t->unsignedInteger('x');
                $t->unsignedInteger('y');
                $t->unsignedSmallInteger('vw');
                $t->unsignedInteger('docH');
                // element path (#id>tag.n>...) and the point inside it (0 to 1000), so a click lands on
                // the same element at any screen width
                $t->string('sel', 255)->nullable();
                $t->unsignedSmallInteger('rx')->nullable();
                $t->unsignedSmallInteger('ry')->nullable();
                $t->string('tag', 12)->nullable();
                $t->string('text', 80)->nullable();
                $t->string('href', 255)->nullable();
                $t->boolean('rage')->default(false);
                $t->index(['siteId', 'path', 'device', 'created_at']);
                $t->index(['siteId', 'created_at']);
                $t->index('created_at');
            });
        }

        if (!Schema::hasTable('seo_bh_events')) {
            Schema::create('seo_bh_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('siteId');
                $t->unsignedBigInteger('visitId')->index();
                $t->unsignedBigInteger('viewId')->nullable();
                $t->string('path', 255);
                $t->string('name', 40);
                $t->string('label', 160)->nullable();
                $t->integer('value')->nullable();
                $t->dateTime('created_at');
                $t->index(['siteId', 'name', 'created_at']);
                $t->index(['siteId', 'path', 'created_at']);
                $t->index(['siteId', 'created_at']);
                $t->index('created_at');
            });
        }

        if (Schema::hasTable('seo_sites') && !Schema::hasColumn('seo_sites', 'bhKey')) {
            Schema::table('seo_sites', function (Blueprint $t) {
                $t->string('bhKey', 40)->nullable()->unique();
                $t->dateTime('bhSeenAt')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('seo_sites') && Schema::hasColumn('seo_sites', 'bhKey')) {
            Schema::table('seo_sites', function (Blueprint $t) {
                $t->dropUnique(['bhKey']);
            });
            Schema::table('seo_sites', fn (Blueprint $t) => $t->dropColumn(['bhKey', 'bhSeenAt']));
        }
        foreach (['seo_bh_events', 'seo_bh_clicks', 'seo_bh_views', 'seo_bh_visits'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
