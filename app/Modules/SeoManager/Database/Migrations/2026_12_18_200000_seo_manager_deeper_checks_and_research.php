<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SEO Manager (2026-12-18, second step): deeper checks and automatic Ubersuggest research.
 *
 *  - seo_pages.facts: what else the check reads on a page (structured data, Open Graph, lang,
 *    viewport, hreflang, redirects, mixed content, headings, links...).
 *  - seo_settings: a PageSpeed Insights key (encrypted) for Core Web Vitals, and the
 *    automatic Ubersuggest research switch and how often it runs.
 *  - seo_research: one automatic Ubersuggest research of a site (the look-ups it queued, then
 *    the AI's analysis of all of it together); seo_ext_jobs.researchId ties a look-up to it.
 *
 * Only adds what is missing, so it can run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('seo_pages') && !Schema::hasColumn('seo_pages', 'facts')) {
            Schema::table('seo_pages', function (Blueprint $table) {
                $table->json('facts')->nullable()->after('codes');
            });
        }

        if (Schema::hasTable('seo_settings')) {
            Schema::table('seo_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('seo_settings', 'psiKey')) {
                    $table->text('psiKey')->nullable();                       // PageSpeed Insights API key, encrypted
                }
                if (!Schema::hasColumn('seo_settings', 'autoResearch')) {
                    $table->boolean('autoResearch')->default(true);           // research every site on Ubersuggest by itself
                }
                if (!Schema::hasColumn('seo_settings', 'researchDays')) {
                    $table->unsignedTinyInteger('researchDays')->default(7);  // how often
                }
            });
        }

        if (Schema::hasTable('seo_ext_jobs') && !Schema::hasColumn('seo_ext_jobs', 'researchId')) {
            Schema::table('seo_ext_jobs', function (Blueprint $table) {
                $table->unsignedBigInteger('researchId')->nullable()->after('siteId');
                $table->index('researchId');
            });
        }

        if (!Schema::hasTable('seo_research')) {
            Schema::create('seo_research', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('siteId');
                $table->string('trigger', 10)->default('manual');          // manual | auto
                $table->string('status', 12)->default('collecting');       // collecting | analyzing | done | failed
                $table->json('plan')->nullable();                           // the seeds and competitors it looked up
                $table->timestamp('collectedAt')->nullable();
                $table->timestamp('analyzedAt')->nullable();
                $table->text('summary')->nullable();
                $table->json('report')->nullable();                         // the analysis, section by section
                $table->json('stats')->nullable();                          // what Ubersuggest gave (counts)
                $table->string('aiSource', 120)->nullable();
                $table->string('error', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->index(['siteId', 'status']);
                $table->index(['usersId', 'delete_status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_research');
        if (Schema::hasTable('seo_ext_jobs') && Schema::hasColumn('seo_ext_jobs', 'researchId')) {
            Schema::table('seo_ext_jobs', function (Blueprint $table) {
                $table->dropIndex(['researchId']);
                $table->dropColumn('researchId');
            });
        }
        foreach (['psiKey', 'autoResearch', 'researchDays'] as $c) {
            if (Schema::hasTable('seo_settings') && Schema::hasColumn('seo_settings', $c)) {
                Schema::table('seo_settings', fn (Blueprint $table) => $table->dropColumn($c));
            }
        }
        if (Schema::hasTable('seo_pages') && Schema::hasColumn('seo_pages', 'facts')) {
            Schema::table('seo_pages', fn (Blueprint $table) => $table->dropColumn('facts'));
        }
    }
};
