<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder sender DNS (2026-12-17, the user: "have dmarc settings and instructions as well
 * to set it up per company email").
 *
 * outreach_sender_domains: one row per sending domain (a company's own address, or the main
 * mailbox's): where its mail and its DNS are (for the instructions), the DKIM selector to
 * check, the DMARC policy the owner wants (none | quarantine | reject, a percentage, the
 * reports address), and the last DNS check (SPF, DKIM, DMARC, MX) as JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outreach_sender_domains')) {
            return;
        }

        Schema::create('outreach_sender_domains', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->string('domain', 190);
            $table->string('mailProvider', 20)->nullable();
            $table->string('dnsHost', 20)->nullable();
            $table->string('dkimSelector', 63)->nullable();
            $table->string('dmarcPolicy', 10)->default('none');
            $table->unsignedTinyInteger('dmarcPct')->default(100);
            $table->string('dmarcReportEmail', 190)->nullable();
            $table->dateTime('checkedAt')->nullable();
            $table->longText('checkResult')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();

            $table->unique(['usersId', 'domain'], 'outreach_sender_domains_user_domain_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_sender_domains');
    }
};
