<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder: companies, a mailbox per company, the "Hand over to me" step and the Inbox.
 *
 *  - outreach_companies: the businesses Lead Finder emails for (e.g. John Tugare,
 *    TouristGuide.ph). Each one sends from its own mailbox (SMTP + IMAP, passwords
 *    encrypted, its own slow start) or from the main mailbox in Settings > SMTP / IMAP
 *    (mailboxMode = main). Its auto-tag rule says which new searches are its.
 *  - outreach_batch_companies: the companies a search (batch) is tagged with, one or more.
 *  - outreach_flows.companyId: the company a flow emails for (its sender). NULL = the main
 *    mailbox, as every flow did before.
 *  - outreach_email_logs / outreach_inbound_messages: mailbox ('main' or 'c{companyId}')
 *    and companyId. The daily limit, the slow start and the gap between emails count per
 *    mailbox. Every row so far is the main mailbox (the column default fills them).
 *  - outreach_flow_runs.entry / movedFromRunId: 'moved' for a lead moved here from the
 *    Inbox (it has had emails from another flow, and that is allowed for this run).
 *  - outreach_conversations: the Inbox. One row per lead and mailbox once the lead is
 *    the owner's to answer: a "Hand over to me" step, a reply the flow does not handle, a
 *    reply after the flow ended. status = open | done | moved.
 *
 * Leads that already wrote back (and are not in a flow now) get a conversation, so the
 * Inbox keeps showing them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_companies')) {
            Schema::create('outreach_companies', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 120);
                $table->string('website', 190)->nullable();
                $table->string('color', 7)->nullable();
                // Auto-tag new searches: all = every new search, words = when its business
                // type or name has one of autoTagWords, off = only by hand.
                $table->string('autoTag', 10)->default('words');
                $table->text('autoTagWords')->nullable();
                $table->string('mailboxMode', 10)->default('own');     // own | main
                $table->string('fromName', 190)->nullable();
                $table->string('fromEmail', 190)->nullable();
                $table->string('smtpHost', 190)->nullable();
                $table->unsignedSmallInteger('smtpPort')->nullable();
                $table->string('smtpUsername', 190)->nullable();
                $table->text('smtpPassword')->nullable();
                $table->string('smtpEncryption', 10)->default('tls');
                $table->string('imapHost', 190)->nullable();
                $table->unsignedSmallInteger('imapPort')->nullable();
                $table->string('imapUsername', 190)->nullable();
                $table->text('imapPassword')->nullable();
                $table->string('imapEncryption', 10)->default('ssl');
                $table->string('imapFolder', 120)->default('INBOX');
                $table->unsignedSmallInteger('dailySendCap')->default(20);
                $table->boolean('warmupEnabled')->default(true);
                $table->unsignedSmallInteger('warmupStartCap')->default(5);
                $table->unsignedSmallInteger('warmupIncrementPerDay')->default(1);
                $table->date('warmupStartedOn')->nullable();
                $table->text('signature')->nullable();
                $table->string('smtpTestStatus', 10)->nullable();       // success | failed
                $table->string('smtpTestError', 255)->nullable();
                $table->dateTime('smtpTestedAt')->nullable();
                $table->string('imapTestStatus', 10)->nullable();
                $table->string('imapTestError', 255)->nullable();
                $table->dateTime('imapTestedAt')->nullable();
                $table->dateTime('lastFetchAt')->nullable();
                $table->string('lastFetchError', 255)->nullable();
                $table->unsignedInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('outreach_batch_companies')) {
            Schema::create('outreach_batch_companies', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->char('batchId', 36);
                $table->unsignedBigInteger('companyId');
                $table->string('source', 10)->default('auto');          // auto | manual
                $table->timestamps();
                $table->unique(['batchId', 'companyId'], 'outreach_batch_companies_unique');
                $table->index(['usersId', 'companyId'], 'outreach_batch_companies_user_idx');
            });
        }

        if (Schema::hasTable('outreach_flows') && !Schema::hasColumn('outreach_flows', 'companyId')) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->unsignedBigInteger('companyId')->nullable()->index('outreach_flows_company_idx');
            });
        }

        if (Schema::hasTable('outreach_flow_runs')) {
            Schema::table('outreach_flow_runs', function (Blueprint $table) {
                if (!Schema::hasColumn('outreach_flow_runs', 'entry')) {
                    $table->string('entry', 10)->default('new');        // new | moved
                }
                if (!Schema::hasColumn('outreach_flow_runs', 'movedFromRunId')) {
                    $table->unsignedBigInteger('movedFromRunId')->nullable();
                }
            });
        }

        foreach (['outreach_email_logs' => 'outreach_email_logs_mailbox_idx', 'outreach_inbound_messages' => 'outreach_inbound_mailbox_idx'] as $name => $index) {
            if (!Schema::hasTable($name)) {
                continue;
            }

            $addMailbox = !Schema::hasColumn($name, 'mailbox');

            Schema::table($name, function (Blueprint $table) use ($name, $addMailbox) {
                if ($addMailbox) {
                    $table->string('mailbox', 20)->default('main');
                }
                if (!Schema::hasColumn($name, 'companyId')) {
                    $table->unsignedBigInteger('companyId')->nullable();
                }
            });

            if ($addMailbox) {
                Schema::table($name, function (Blueprint $table) use ($index) {
                    $table->index(['usersId', 'mailbox'], $index);
                });
            }
        }

        if (!Schema::hasTable('outreach_conversations')) {
            Schema::create('outreach_conversations', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('leadId');
                $table->unsignedBigInteger('companyId')->nullable();
                $table->string('mailbox', 20)->default('main');
                $table->string('status', 10)->default('open');          // open | done | moved
                $table->string('source', 10)->default('handoff');       // handoff | reply | skip | manual
                $table->unsignedBigInteger('flowId')->nullable();
                $table->unsignedBigInteger('runId')->nullable();
                $table->string('note', 300)->nullable();
                $table->dateTime('handedAt')->nullable();
                $table->dateTime('lastMessageAt')->nullable();
                $table->unsignedBigInteger('movedToFlowId')->nullable();
                $table->unsignedBigInteger('movedRunId')->nullable();
                $table->dateTime('movedAt')->nullable();
                $table->dateTime('doneAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status', 'mailbox'], 'outreach_conversations_list_idx');
                $table->index(['usersId', 'leadId'], 'outreach_conversations_lead_idx');
            });

            $this->backfillConversations();
        }
    }

    /**
     * Leads that wrote back and are not in a flow right now: a conversation each, so the
     * Inbox (which now lists conversations) still shows them. Open when something of
     * theirs is unread or unanswered, else done.
     */
    protected function backfillConversations(): void
    {
        if (!Schema::hasTable('outreach_inbound_messages') || !Schema::hasTable('outreach_leads')) {
            return;
        }

        try {
            $live = Schema::hasTable('outreach_flow_runs')
                ? DB::table('outreach_flow_runs')->whereNotNull('activeLeadId')->pluck('activeLeadId')->map(function ($id) {
                    return (int) $id;
                })->flip()->all()
                : [];

            $rows = DB::table('outreach_inbound_messages')
                ->where('delete_status', 'active')
                ->whereNotNull('leadId')
                ->where('direction', 'inbound')
                ->where('isBounce', false)
                ->groupBy('usersId', 'leadId')
                ->selectRaw('usersId, leadId, MIN(COALESCE(receivedAt, created_at)) as firstAt, MAX(COALESCE(receivedAt, created_at)) as lastAt,'
                    . ' SUM(CASE WHEN readAt IS NULL THEN 1 ELSE 0 END) as unread, SUM(CASE WHEN isReplied = 0 THEN 1 ELSE 0 END) as unanswered')
                ->get();

            $now = Carbon::now('Asia/Manila')->format('Y-m-d H:i:s');
            $made = 0;

            foreach ($rows as $row) {
                if (isset($live[(int) $row->leadId])) {
                    continue;
                }

                $lead = DB::table('outreach_leads')->where('id', $row->leadId)->where('delete_status', 'active')->first(['id']);

                if (!$lead) {
                    continue;
                }

                $open = (int) $row->unread > 0 || (int) $row->unanswered > 0;

                DB::table('outreach_conversations')->insert([
                    'usersId' => (int) $row->usersId,
                    'leadId' => (int) $row->leadId,
                    'companyId' => null,
                    'mailbox' => 'main',
                    'status' => $open ? 'open' : 'done',
                    'source' => 'reply',
                    'handedAt' => $row->firstAt,
                    'lastMessageAt' => $row->lastAt,
                    'doneAt' => $open ? null : $now,
                    'delete_status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $made++;
            }

            if ($made > 0) {
                Log::info('[OutreachEngine] Inbox: ' . $made . ' conversation(s) made from earlier replies.');
            }
        } catch (\Throwable $e) {
            // The Inbox fills itself from new replies; a failed backfill must not stop the deploy.
            Log::warning('[OutreachEngine] Inbox backfill skipped: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_conversations');

        foreach (['outreach_email_logs' => 'outreach_email_logs_mailbox_idx', 'outreach_inbound_messages' => 'outreach_inbound_mailbox_idx'] as $name => $index) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'mailbox')) {
                Schema::table($name, function (Blueprint $table) use ($index) {
                    $table->dropIndex($index);
                    $table->dropColumn(['mailbox', 'companyId']);
                });
            }
        }

        if (Schema::hasTable('outreach_flow_runs') && Schema::hasColumn('outreach_flow_runs', 'entry')) {
            Schema::table('outreach_flow_runs', function (Blueprint $table) {
                $table->dropColumn(['entry', 'movedFromRunId']);
            });
        }

        if (Schema::hasTable('outreach_flows') && Schema::hasColumn('outreach_flows', 'companyId')) {
            Schema::table('outreach_flows', function (Blueprint $table) {
                $table->dropIndex('outreach_flows_company_idx');
                $table->dropColumn('companyId');
            });
        }

        Schema::dropIfExists('outreach_batch_companies');
        Schema::dropIfExists('outreach_companies');
    }
};
