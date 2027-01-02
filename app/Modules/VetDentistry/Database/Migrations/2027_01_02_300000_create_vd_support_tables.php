<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Veterinary Dentistry > Email support (2027-01-02): the support mailbox's tickets, with the AI's
 * drafts and proposed actions that wait for a person's approval.
 *
 *   vd_support_settings   the mailbox (IMAP + SMTP), the Keap key, the course site, the AI's switches (secrets encrypted)
 *   vd_support_tickets    one conversation with a customer: number VD-000123, status, priority, assignee, tags
 *   vd_support_messages   its emails (kind in | out) and internal notes (kind note); messageId without <>
 *   vd_support_drafts     a reply waiting for approval (the AI's or a person's): draft, sending, sent, failed, unknown, discarded
 *   vd_support_actions    a change in Keap or on the course site (or the ticket) the AI or a person proposed:
 *                         proposed, running, done, failed, unknown, rejected
 *   vd_support_events     who did what, per ticket (ticketId null: done from the Keap explorer or the access checker)
 *   vd_support_templates  reply templates with merge fields
 *   vd_support_prompts    what the AI is taught (kind about: the one "About us and our tone" entry; rule: the others)
 *   vd_support_seen       the mailbox's UIDs already read (with their UIDVALIDITY)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vd_support_settings')) {
            Schema::create('vd_support_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('settingKey', 80)->unique();
                $table->longText('settingValue')->nullable();
                $table->boolean('isSecret')->default(false);
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vd_support_tickets')) {
            Schema::create('vd_support_tickets', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('number', 30)->nullable()->unique();
                $table->string('subject', 255)->default('');
                $table->string('customerEmail', 190);
                $table->string('customerName', 190)->nullable();
                $table->string('status', 10)->default('new');
                $table->string('priority', 10)->default('normal');
                $table->unsignedBigInteger('assigneeId')->nullable();
                $table->text('tags')->nullable();
                $table->string('lastFrom', 10)->default('customer');
                $table->timestamp('lastMessageAt')->nullable();
                $table->timestamp('lastCustomerAt')->nullable();
                $table->timestamp('lastAgentAt')->nullable();
                $table->boolean('unread')->default(true);
                $table->unsignedInteger('messageCount')->default(0);
                $table->string('keapContactId', 30)->nullable();
                $table->unsignedBigInteger('followUpOf')->nullable();
                $table->string('aiState', 12)->nullable();
                $table->timestamp('aiStartedAt')->nullable();
                $table->unsignedBigInteger('aiForMessage')->nullable();
                $table->string('aiError', 500)->nullable();
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['status', 'delete_status'], 'vd_st_status');
                $table->index('customerEmail', 'vd_st_email');
                $table->index('lastMessageAt', 'vd_st_last');
            });
        }

        if (! Schema::hasTable('vd_support_messages')) {
            Schema::create('vd_support_messages', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticketId');
                $table->string('kind', 6)->default('in');
                $table->string('messageId', 255)->nullable();
                $table->string('inReplyTo', 255)->nullable();
                $table->text('references')->nullable();
                $table->string('fromEmail', 190)->nullable();
                $table->string('fromName', 190)->nullable();
                $table->string('toEmail', 190)->nullable();
                $table->text('cc')->nullable();
                $table->string('subject', 255)->nullable();
                $table->longText('bodyText')->nullable();
                $table->longText('bodyHtml')->nullable();
                $table->timestamp('at')->nullable();
                $table->string('uid', 40)->nullable();
                $table->string('uidValidity', 40)->nullable();
                $table->unsignedBigInteger('draftId')->nullable();
                $table->unsignedBigInteger('usersId')->nullable();
                $table->unsignedBigInteger('approvedBy')->nullable();
                $table->timestamp('approvedAt')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['ticketId', 'delete_status'], 'vd_sm_ticket');
                $table->index('messageId', 'vd_sm_msgid');
            });
        }

        if (! Schema::hasTable('vd_support_drafts')) {
            Schema::create('vd_support_drafts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticketId');
                $table->string('source', 6)->default('agent');
                $table->string('status', 10)->default('draft');
                $table->string('subject', 255)->nullable();
                $table->longText('body')->nullable();
                $table->text('cc')->nullable();
                $table->string('statusAfter', 10)->nullable();
                $table->string('note', 500)->nullable();
                $table->text('summary')->nullable();
                $table->longText('research')->nullable();
                $table->unsignedBigInteger('forMessage')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->string('error', 1000)->nullable();
                $table->unsignedBigInteger('sentMessageId')->nullable();
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->unsignedBigInteger('approvedBy')->nullable();
                $table->timestamp('approvedAt')->nullable();
                $table->timestamp('sendingAt')->nullable();
                $table->timestamp('sentAt')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['ticketId', 'status'], 'vd_sd_ticket');
            });
        }

        if (! Schema::hasTable('vd_support_actions')) {
            Schema::create('vd_support_actions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticketId')->nullable();
                $table->unsignedBigInteger('draftId')->nullable();
                $table->string('kind', 30);
                $table->text('params')->nullable();
                $table->string('label', 500)->nullable();
                $table->text('why')->nullable();
                $table->string('status', 10)->default('proposed');
                $table->text('result')->nullable();
                $table->string('error', 1000)->nullable();
                $table->string('proposedBy', 6)->default('ai');
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->unsignedBigInteger('approvedBy')->nullable();
                $table->timestamp('approvedAt')->nullable();
                $table->timestamp('doneAt')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['ticketId', 'status'], 'vd_sa_ticket');
            });
        }

        if (! Schema::hasTable('vd_support_events')) {
            Schema::create('vd_support_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('ticketId')->nullable();
                $table->string('kind', 20);
                $table->string('message', 1000);
                $table->text('data')->nullable();
                $table->unsignedBigInteger('usersId')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
                $table->index(['ticketId', 'id'], 'vd_se_ticket');
            });
        }

        if (! Schema::hasTable('vd_support_templates')) {
            Schema::create('vd_support_templates', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('name', 120);
                $table->string('subject', 255)->nullable();
                $table->longText('body');
                $table->boolean('isOn')->default(true);
                $table->unsignedInteger('templateOrder')->default(0);
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vd_support_prompts')) {
            Schema::create('vd_support_prompts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('kind', 6)->default('rule');
                $table->string('title', 160);
                $table->text('whenText')->nullable();
                $table->text('lookText')->nullable();
                $table->text('doText')->nullable();
                $table->text('avoidText')->nullable();
                $table->boolean('isOn')->default(true);
                $table->unsignedInteger('promptOrder')->default(0);
                $table->unsignedBigInteger('createdBy')->nullable();
                $table->unsignedBigInteger('updatedBy')->nullable();
                $table->string('delete_status', 10)->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('vd_support_seen')) {
            Schema::create('vd_support_seen', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('uid', 40);
                $table->string('uidValidity', 40)->default('');
                $table->string('messageId', 255)->nullable();
                $table->string('result', 20)->default('ticket');
                $table->timestamp('seenAt')->nullable();
                $table->unique(['uid', 'uidValidity'], 'vd_ss_uid');
                $table->index('seenAt', 'vd_ss_at');
            });
        }

        $this->seed();
    }

    /** A few starting templates and prompts, only into empty tables. */
    private function seed(): void
    {
        $now = Carbon::now('Asia/Manila');
        if (DB::table('vd_support_templates')->count() === 0) {
            $rows = [
                ['Log in help (password link)', '', "Hi {customer.first_name},\n\nThanks for writing in. You can set a new password for your course account here (the link works for 24 hours):\n\n{password_link}\n\nYour courses: {course.list}\n\nIf it still does not work, just reply to this email and we will look at it together."],
                ['Course access given', '', "Hi {customer.first_name},\n\nThank you for your patience. You now have access to your course. Log in with {customer.email} and you will find it in your account.\n\nHappy learning!"],
                ['We are looking into it', '', "Hi {customer.first_name},\n\nThank you for your email. We are looking into this now and will get back to you soon. Your ticket number is {ticket.number}."],
            ];
            foreach ($rows as $i => [$name, $subject, $body]) {
                DB::table('vd_support_templates')->insert(['name' => $name, 'subject' => $subject, 'body' => $body, 'isOn' => true, 'templateOrder' => $i + 1,
                    'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        if (DB::table('vd_support_prompts')->count() === 0) {
            $rows = [
                ['about', 'About us and our tone', null, null,
                    "We teach veterinary dentistry online (courses on a LearnDash site; sales and tags in Keap). Write warm, short, plain English. Use the customer's first name. One topic per paragraph.",
                    'Never promise refunds, discounts or certificates unless a person wrote so in this thread. Never share another customer\'s details. Never write a password.', true],
                ['rule', 'The customer cannot log in', 'They cannot log in, forgot their password, or the password does not work.',
                    'Look up their account on the course site (wp_user_lookup with their email): is there an account, when did they last log in, which courses can they open.',
                    'If they have an account: send the password link ({password_link}, propose include_password_link). If there is no account with that email: ask which email they bought with.',
                    'Do not make a new account.', true],
                ['rule', 'They bought a course but cannot see it', 'They paid for a course and it is not in their account.',
                    'Find their Keap contact (keap_find_contact), their orders (keap_orders) and their tags; on the course site, the course\'s tags_needed (wp_user_lookup, wp_courses).',
                    'If the order is paid and the tag the course needs is missing: propose keap_apply_tag with that tag, then wp_sync_tags. Write which tag gives which course here, e.g. "Tag 101 Canine Course gives course 501".',
                    'Do not give access without a paid order.', false],
            ];
            foreach ($rows as $i => [$kind, $title, $when, $look, $do, $avoid, $on]) {
                DB::table('vd_support_prompts')->insert(['kind' => $kind, 'title' => $title, 'whenText' => $when, 'lookText' => $look, 'doText' => $do, 'avoidText' => $avoid,
                    'isOn' => $on, 'promptOrder' => $i, 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        foreach (['vd_support_seen', 'vd_support_prompts', 'vd_support_templates', 'vd_support_events', 'vd_support_actions',
            'vd_support_drafts', 'vd_support_messages', 'vd_support_tickets', 'vd_support_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
