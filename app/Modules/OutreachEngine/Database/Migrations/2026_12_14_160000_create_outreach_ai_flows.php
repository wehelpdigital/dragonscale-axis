<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder > AI Flows: an if/else email flow the owner builds step by step.
 *
 *  - outreach_flows: one flow (its steps as JSON in `graph`, see FlowGraph), on or off.
 *  - outreach_flow_runs: one lead going through one flow: where it is, what it waits for.
 *    `activeLeadId` holds the lead id while the run is live and NULL once it ended, and is
 *    UNIQUE: a lead is in one flow run at a time, enforced by the database itself.
 *  - outreach_flow_events: the per-lead timeline (each step, each AI choice and why) and the
 *    numbers per step. type = enter | step | sent | wait | reply | branch | draft | approved
 *    | skipped | mark | notify | blocked | error | end.
 *  - outreach_flow_drafts: every email a flow wants to send, before it goes: written from a
 *    template or by the AI, waiting for approval or for its send time. The send loop
 *    (outreach:process-queue) sends them, inside the same caps and checks as any email.
 *  - outreach_email_logs.flowId / flowRunId / flowNodeId / flowDraftId: which flow step sent it.
 *  - outreach_leads.flowStage: a short label a "Mark the lead" step can set (e.g. "Call booked").
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_flows')) {
            Schema::create('outreach_flows', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 190);
                $table->string('status', 10)->default('off');          // off | on
                $table->longText('graph')->nullable();                  // the flow JSON
                $table->text('aboutOffer')->nullable();                 // facts every AI step may use
                $table->string('replyRule', 10)->default('stop');       // stop | goto
                $table->string('replyTarget', 40)->nullable();          // step id for replyRule=goto
                $table->string('source', 20)->nullable();               // starter key, sequence, blank
                $table->dateTime('switchedOnAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status'], 'outreach_flows_user_status_idx');
            });
        }

        if (!Schema::hasTable('outreach_flow_runs')) {
            Schema::create('outreach_flow_runs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('flowId');
                $table->unsignedBigInteger('leadId')->index();
                $table->unsignedBigInteger('activeLeadId')->nullable()->unique('outreach_flow_runs_active_lead_unique');
                $table->string('status', 12)->default('active');       // active | approval | needs_you | done | stopped
                $table->string('currentNodeId', 40)->nullable();
                $table->string('currentKind', 20)->nullable();
                $table->dateTime('nodeEnteredAt')->nullable();
                $table->dateTime('waitUntil')->nullable();
                $table->dateTime('nextAt')->nullable();
                $table->unsignedBigInteger('replyId')->nullable();      // a reply that came in and is not handled yet
                $table->unsignedBigInteger('lastReplyId')->nullable();  // the reply the flow is answering
                $table->unsignedInteger('sentCount')->default(0);
                $table->dateTime('lastSentAt')->nullable();
                $table->unsignedInteger('steps')->default(0);           // loop guard
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('note', 500)->nullable();                // why it waits / what it needs
                $table->string('endReason', 255)->nullable();
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['flowId', 'status'], 'outreach_flow_runs_flow_status_idx');
                $table->index(['usersId', 'status', 'nextAt'], 'outreach_flow_runs_due_idx');
            });
        }

        if (!Schema::hasTable('outreach_flow_events')) {
            Schema::create('outreach_flow_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('flowId');
                $table->unsignedBigInteger('runId')->nullable()->index();
                $table->unsignedBigInteger('leadId')->nullable();
                $table->string('nodeId', 40)->nullable();
                $table->string('kind', 20)->nullable();
                $table->string('type', 20);
                $table->string('branch', 60)->nullable();
                $table->string('summary', 500)->nullable();
                $table->text('detail')->nullable();                     // JSON
                $table->unsignedBigInteger('emailLogId')->nullable();
                $table->unsignedBigInteger('inboundId')->nullable();
                $table->unsignedBigInteger('draftId')->nullable();
                $table->dateTime('seenAt')->nullable();                 // for "notify me"
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['flowId', 'nodeId', 'type'], 'outreach_flow_events_node_idx');
                $table->index(['usersId', 'type', 'seenAt'], 'outreach_flow_events_notice_idx');
            });
        }

        if (!Schema::hasTable('outreach_flow_drafts')) {
            Schema::create('outreach_flow_drafts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('flowId');
                $table->unsignedBigInteger('runId')->index();
                $table->unsignedBigInteger('leadId');
                $table->string('nodeId', 40);
                $table->string('kind', 20);                             // send | ai_reply
                $table->string('purpose', 10);                          // first | followup | reply
                $table->unsignedBigInteger('templateId')->nullable();
                $table->unsignedBigInteger('replyToId')->nullable();    // the inbound message it answers
                $table->string('threadMode', 10)->default('reply');     // reply | new
                $table->string('subject', 500)->nullable();
                $table->longText('body')->nullable();                   // HTML
                $table->longText('bodyText')->nullable();               // plain text, when it was written as text
                $table->boolean('aiWritten')->default(false);
                $table->string('branch', 60)->nullable();
                $table->string('branchLabel', 120)->nullable();
                $table->string('branchReason', 500)->nullable();
                $table->string('status', 12)->default('ready');         // approval | ready | sending | sent | skipped | cancelled | failed
                $table->dateTime('sendAfter')->nullable();
                $table->dateTime('approvedAt')->nullable();
                $table->dateTime('sentAt')->nullable();
                $table->unsignedBigInteger('emailLogId')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('error', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status', 'sendAfter'], 'outreach_flow_drafts_due_idx');
            });
        }

        if (Schema::hasTable('outreach_email_logs')) {
            Schema::table('outreach_email_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('outreach_email_logs', 'flowId')) {
                    $table->unsignedBigInteger('flowId')->nullable();
                }
                if (!Schema::hasColumn('outreach_email_logs', 'flowRunId')) {
                    $table->unsignedBigInteger('flowRunId')->nullable()->index('outreach_email_logs_flow_run_idx');
                }
                if (!Schema::hasColumn('outreach_email_logs', 'flowNodeId')) {
                    $table->string('flowNodeId', 40)->nullable();
                }
                if (!Schema::hasColumn('outreach_email_logs', 'flowDraftId')) {
                    $table->unsignedBigInteger('flowDraftId')->nullable();
                }
            });
        }

        if (Schema::hasTable('outreach_leads') && !Schema::hasColumn('outreach_leads', 'flowStage')) {
            Schema::table('outreach_leads', function (Blueprint $table) {
                $table->string('flowStage', 60)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_leads') && Schema::hasColumn('outreach_leads', 'flowStage')) {
            Schema::table('outreach_leads', function (Blueprint $table) {
                $table->dropColumn('flowStage');
            });
        }

        if (Schema::hasTable('outreach_email_logs') && Schema::hasColumn('outreach_email_logs', 'flowRunId')) {
            Schema::table('outreach_email_logs', function (Blueprint $table) {
                $table->dropIndex('outreach_email_logs_flow_run_idx');
                $table->dropColumn(['flowId', 'flowRunId', 'flowNodeId', 'flowDraftId']);
            });
        }

        Schema::dropIfExists('outreach_flow_drafts');
        Schema::dropIfExists('outreach_flow_events');
        Schema::dropIfExists('outreach_flow_runs');
        Schema::dropIfExists('outreach_flows');
    }
};
