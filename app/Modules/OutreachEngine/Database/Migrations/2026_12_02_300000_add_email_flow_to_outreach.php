<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The email flow: a template sequence with follow-ups, a slow start, and spam checks.
 *
 *  - outreach_email_templates.waitDays: how many days a follow-up waits after the
 *    previous email when nobody has replied. The enabled templates, in sendOrder,
 *    are the sequence: the first is Email 1, the rest are follow-ups.
 *  - outreach_settings.seedInboxes: the owner's own test inboxes (encrypted JSON).
 *    The spam check sends each template to them and only LOOKS where it landed -
 *    it never opens, moves or answers anything (synthetic engagement is what
 *    Validity's Heatwave blocklist lists, permanently).
 *  - outreach_seed_tests: one row per spam check and where each copy landed.
 *
 * Slow start: an account that has never sent an email is moved to 5 a day, +1 a
 * day, up to 20, and its ramp is reset so it starts on the first real send rather
 * than on the day the settings were saved. Accounts that have already sent keep
 * whatever they have.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outreach_email_templates') && !Schema::hasColumn('outreach_email_templates', 'waitDays')) {
            Schema::table('outreach_email_templates', function (Blueprint $table) {
                $table->unsignedSmallInteger('waitDays')->default(3)->after('sendOrder');
            });
        }

        if (Schema::hasTable('outreach_settings') && !Schema::hasColumn('outreach_settings', 'seedInboxes')) {
            Schema::table('outreach_settings', function (Blueprint $table) {
                $table->text('seedInboxes')->nullable();   // encrypted JSON
            });
        }

        if (!Schema::hasTable('outreach_seed_tests')) {
            Schema::create('outreach_seed_tests', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('templateId')->nullable();
                $table->string('subject', 500)->nullable();
                $table->enum('status', ['checking', 'done', 'failed'])->default('checking');
                $table->longText('results')->nullable();   // JSON: one entry per seed inbox
                $table->text('error')->nullable();
                $table->dateTime('sentAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'created_at'], 'outreach_seed_tests_user_created_idx');
            });
        }

        $this->slowStartForAccountsThatNeverSent();
    }

    private function slowStartForAccountsThatNeverSent(): void
    {
        if (!Schema::hasTable('outreach_settings') || !Schema::hasTable('outreach_email_logs')) {
            return;
        }

        $rows = DB::table('outreach_settings')->where('delete_status', 'active')->get();

        foreach ($rows as $row) {
            $hasSent = DB::table('outreach_email_logs')
                ->where('usersId', $row->usersId)
                ->whereIn('status', ['sent', 'bounced'])
                ->exists();

            if ($hasSent) {
                continue;
            }

            $update = [
                'warmupEnabled' => true,
                'warmupStartCap' => 5,
                'warmupStartedOn' => null,
            ];

            // Only move values still on the old defaults; a number the owner chose stays.
            if ((int) $row->dailySendCap === 30) {
                $update['dailySendCap'] = 20;
            }

            if ((int) $row->warmupIncrementPerDay === 2) {
                $update['warmupIncrementPerDay'] = 1;
            }

            DB::table('outreach_settings')->where('id', $row->id)->update($update);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_seed_tests');

        if (Schema::hasTable('outreach_settings') && Schema::hasColumn('outreach_settings', 'seedInboxes')) {
            Schema::table('outreach_settings', function (Blueprint $table) {
                $table->dropColumn('seedInboxes');
            });
        }

        if (Schema::hasTable('outreach_email_templates') && Schema::hasColumn('outreach_email_templates', 'waitDays')) {
            Schema::table('outreach_email_templates', function (Blueprint $table) {
                $table->dropColumn('waitDays');
            });
        }
    }
};
