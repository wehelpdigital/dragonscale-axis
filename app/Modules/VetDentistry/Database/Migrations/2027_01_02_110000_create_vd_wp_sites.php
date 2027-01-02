<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Veterinary Dentistry's WordPress sites (2027-01-02): the main website (the DS AXIS SEO
 * Connector plugin) and the course site (the DS AXIS Course Connector plugin, LearnDash + Keap).
 * See resources/wordpress/CONTRACT.md.
 *
 *   role        main | course
 *   siteKey     ws_ + 24 (the plugin's X-DSAXIS-Site); secret: encrypted, the HMAC key both sides share
 *   status      new (code not pasted yet) | connected | error
 *   info        the plugin's last ping (versions, SEO plugin, LearnDash, Keap bridge)
 *   seoSiteId   the SEO Manager site it is (seo_sites.id), for a main site
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vd_wp_sites')) {
            return;
        }
        Schema::create('vd_wp_sites', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('role', 10)->default('main');
            $table->string('name', 120);
            $table->string('url', 255);
            $table->string('siteKey', 40)->unique();
            $table->text('secret');
            $table->string('status', 12)->default('new');
            $table->timestamp('lastSeenAt')->nullable();
            $table->string('lastError', 500)->nullable();
            $table->text('info')->nullable();
            $table->unsignedBigInteger('seoSiteId')->nullable();
            $table->unsignedBigInteger('createdBy')->nullable();
            $table->string('delete_status', 10)->default('active');
            $table->timestamps();
            $table->index(['role', 'delete_status'], 'vd_wp_sites_role');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vd_wp_sites');
    }
};
