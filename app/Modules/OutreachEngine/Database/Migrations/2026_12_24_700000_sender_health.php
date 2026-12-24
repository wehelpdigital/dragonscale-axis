<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder > Flows > Sender health (2026-12-24, the user: "in the flows of lead finder do you
 * think we can have a report of the strength of the email or spam score of our email address
 * like its trust rating and so? like a dynamic report on it similar to the warmup softwares?"):
 *
 *  - outreach_sender_health: one row per mailbox per day, the day's last reading: the score
 *    (0-100), its grade, each part (inbox placement, setup, blocklists, what the receivers
 *    report, our own results, the emails' words) and what Sender health did about it (slow
 *    down, half, pause); resumeUntil = the owner's "Send at full pace anyway".
 *  - outreach_dmarc_reports: the DMARC aggregate reports Google, Microsoft, Yahoo and others
 *    send every day, read from their attachments (they went to the Trash unread before).
 *  - outreach_seed_tests.mailbox / .auto: which mailbox a spam check sent from, and whether
 *    Sender health started it by itself.
 *  - outreach_settings.healthOptions (JSON: autoSlow, autoTests, testsPerWeek) and
 *    spamhausKey (a free Spamhaus Data Query Service key, encrypted).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_sender_health')) {
            Schema::create('outreach_sender_health', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->index();
                $table->string('mailbox', 20);
                $table->string('address', 255)->nullable();
                $table->date('day');
                $table->unsignedTinyInteger('score')->nullable();
                $table->string('grade', 12)->default('unknown');
                $table->string('action', 10)->default('none');
                $table->dateTime('actionSince')->nullable();
                $table->string('actionWhy', 500)->nullable();
                $table->longText('parts')->nullable();
                $table->longText('notes')->nullable();
                $table->dateTime('checkedAt')->nullable();
                $table->dateTime('resumeUntil')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->unique(['usersId', 'mailbox', 'day'], 'osh_user_mailbox_day');
            });
        }

        if (!Schema::hasTable('outreach_dmarc_reports')) {
            Schema::create('outreach_dmarc_reports', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('inboundId')->nullable()->index();
                $table->string('mailbox', 20)->nullable();
                $table->string('state', 12)->default('read');
                $table->string('reporter', 190)->default('');
                $table->string('reportId', 190);
                $table->string('domain', 190)->nullable()->index();
                $table->dateTime('beginAt')->nullable();
                $table->dateTime('endAt')->nullable();
                $table->string('policy', 20)->nullable();
                $table->unsignedInteger('messages')->default(0);
                $table->unsignedInteger('passed')->default(0);
                $table->unsignedInteger('dkimAligned')->default(0);
                $table->unsignedInteger('spfAligned')->default(0);
                $table->longText('sources')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();

                $table->unique(['usersId', 'reporter', 'reportId'], 'odr_user_reporter_report');
            });
        }

        if (Schema::hasTable('outreach_seed_tests')) {
            Schema::table('outreach_seed_tests', function (Blueprint $table) {
                if (!Schema::hasColumn('outreach_seed_tests', 'mailbox')) {
                    $table->string('mailbox', 20)->nullable()->after('usersId');
                }
                if (!Schema::hasColumn('outreach_seed_tests', 'auto')) {
                    $table->boolean('auto')->default(false)->after('mailbox');
                }
            });
        }

        if (Schema::hasTable('outreach_settings')) {
            Schema::table('outreach_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('outreach_settings', 'healthOptions')) {
                    $table->text('healthOptions')->nullable();
                }
                if (!Schema::hasColumn('outreach_settings', 'spamhausKey')) {
                    $table->text('spamhausKey')->nullable();   // encrypted
                }
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_sender_health');
        Schema::dropIfExists('outreach_dmarc_reports');

        if (Schema::hasTable('outreach_seed_tests')) {
            Schema::table('outreach_seed_tests', function (Blueprint $table) {
                foreach (['mailbox', 'auto'] as $column) {
                    if (Schema::hasColumn('outreach_seed_tests', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('outreach_settings')) {
            Schema::table('outreach_settings', function (Blueprint $table) {
                foreach (['healthOptions', 'spamhausKey'] as $column) {
                    if (Schema::hasColumn('outreach_settings', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
