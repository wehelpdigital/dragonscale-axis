<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Flows (2026-12-14): an AI-powered if/else per person, drawn with the shared
 * flow builder (public/ai-flow). See LinkedinFlowGraph for the flow JSON and
 * LinkedinFlowEngine for how a person moves through it.
 *
 *  - linkedin_flows: one flow (its steps as JSON in `graph`), on or off. Off by default.
 *  - linkedin_flow_runs: one person going through one flow. `activeKey` ("usersId:profileId")
 *    is set while the run is live and NULL once it ended, and is UNIQUE: a person is in one
 *    live flow at a time, enforced by the database.
 *  - linkedin_flow_events: the person's timeline (each step, each AI choice and why, each
 *    message, their replies) and the numbers per step.
 *  - linkedin_flow_actions: every LinkedIn step a flow wants done (view, follow, like,
 *    comment, connect, message, AI reply, reply to a comment), before and after it is done:
 *    waiting for approval, ready, handed to the extension, done. `visitKey` is UNIQUE (one
 *    row per visit of a step), so a step never makes two of them; a write is leased only from
 *    "ready" and never again once handed out.
 *  - linkedin_prospects.flowRunId: the flow run that took this person (kept after it ends):
 *    campaigns' own connect requests, welcome messages, follow-ups and withdrawals leave
 *    such people alone.
 *  - linkedin_engagements.flowRunId: a comment a flow step made (it goes out like Engage's).
 *  - linkedin_settings.flowRepliesCheckAt: when flows last looked for message replies.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_flows')) {
            Schema::create('linkedin_flows', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 190);
                $table->string('status', 10)->default('off');          // off | on
                $table->longText('graph')->nullable();                  // the flow JSON
                $table->text('aboutMe')->nullable();                    // what every AI step may say about the admin's work
                $table->string('replyRule', 10)->default('continue');   // continue | stop | goto: a reply while at a step that does not answer one
                $table->string('replyTarget', 40)->nullable();
                $table->string('source', 30)->nullable();               // starter key or blank
                $table->dateTime('switchedOnAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status'], 'linkedin_flows_user_status_idx');
            });
        }

        if (! Schema::hasTable('linkedin_flow_runs')) {
            Schema::create('linkedin_flow_runs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('flowId')->index();
                $table->string('profileId', 64);
                $table->string('activeKey', 90)->nullable()->unique('linkedin_flow_runs_active_unique');
                $table->string('source', 12)->default('campaign');      // campaign | contact | commenter
                $table->unsignedBigInteger('prospectId')->nullable()->index();
                $table->unsignedBigInteger('contactId')->nullable();
                $table->string('publicId', 120)->nullable();
                $table->string('name', 200)->nullable();
                $table->string('headline', 500)->nullable();
                $table->string('status', 12)->default('active');       // active | approval | needs_you | done | stopped
                $table->string('currentNodeId', 40)->nullable();
                $table->string('currentKind', 20)->nullable();
                $table->dateTime('nodeEnteredAt')->nullable();
                $table->dateTime('waitUntil')->nullable();
                $table->dateTime('nextAt')->nullable();
                $table->unsignedInteger('visits')->default(0);          // moves so far: a step's visit number, and the loop guard
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->dateTime('invitedAt')->nullable();             // the flow's connect request went out
                $table->dateTime('connectedAt')->nullable();           // seen connected (accepted, or already)
                $table->string('conversationUrn', 255)->nullable();
                $table->dateTime('lastSentAt')->nullable();             // our last message to them
                $table->unsignedInteger('sentCount')->default(0);
                $table->text('replyText')->nullable();                  // their newest reply
                $table->dateTime('replyAt')->nullable();
                $table->boolean('replyPending')->default(false);        // came in, not handled by a step yet
                $table->string('postUrn', 120)->nullable();             // their recent post a like / comment step uses
                $table->text('postText')->nullable();
                $table->dateTime('postAt')->nullable();
                $table->unsignedSmallInteger('finds')->default(0);      // looks for a recent post at this step
                $table->unsignedBigInteger('engagementId')->nullable(); // our comment on their post
                $table->unsignedBigInteger('commentId')->nullable();    // their comment on my post
                $table->string('stage', 60)->nullable();
                $table->string('note', 500)->nullable();
                $table->string('endReason', 255)->nullable();
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'profileId'], 'linkedin_flow_runs_person_idx');
                $table->index(['flowId', 'status'], 'linkedin_flow_runs_flow_status_idx');
                $table->index(['usersId', 'status', 'nextAt'], 'linkedin_flow_runs_due_idx');
            });
        }

        if (! Schema::hasTable('linkedin_flow_events')) {
            Schema::create('linkedin_flow_events', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('flowId');
                $table->unsignedBigInteger('runId')->nullable()->index();
                $table->string('nodeId', 40)->nullable();
                $table->string('kind', 20)->nullable();
                $table->string('type', 20);                             // enter | step | wait | done | sent | reply | branch | approval | skipped | notice | error | end
                $table->string('branch', 60)->nullable();
                $table->string('summary', 500)->nullable();
                $table->text('detail')->nullable();                     // JSON
                $table->dateTime('seenAt')->nullable();                 // notices
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['flowId', 'nodeId', 'type'], 'linkedin_flow_events_node_idx');
                $table->index(['usersId', 'type', 'seenAt'], 'linkedin_flow_events_notice_idx');
            });
        }

        if (! Schema::hasTable('linkedin_flow_actions')) {
            Schema::create('linkedin_flow_actions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('flowId');
                $table->unsignedBigInteger('runId')->index();
                $table->string('nodeId', 40);
                $table->string('visitKey', 80)->unique('linkedin_flow_actions_visit_unique');
                $table->string('kind', 20);                             // view_profile | follow | find_post | like_post | comment_post | connect | withdraw | message | ai_reply | reply_comment
                $table->string('status', 12)->default('ready');        // approval | ready | leased | done | unknown | skipped | failed | cancelled
                $table->text('text')->nullable();                       // the message / comment / reply / connect note
                $table->boolean('aiWritten')->default(false);
                $table->string('reason', 500)->nullable();              // why: the AI's choice before it, or why it was skipped
                $table->string('activityUrn', 120)->nullable();
                $table->unsignedBigInteger('engagementId')->nullable();
                $table->unsignedBigInteger('commentId')->nullable();
                $table->unsignedBigInteger('taskId')->nullable();
                $table->dateTime('dueAt')->nullable();
                $table->dateTime('leasedAt')->nullable();
                $table->dateTime('approvedAt')->nullable();
                $table->dateTime('doneAt')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->string('note', 255)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status', 'dueAt'], 'linkedin_flow_actions_due_idx');
            });
        }

        if (Schema::hasTable('linkedin_prospects') && ! Schema::hasColumn('linkedin_prospects', 'flowRunId')) {
            Schema::table('linkedin_prospects', function (Blueprint $table) {
                $table->unsignedBigInteger('flowRunId')->nullable()->index('linkedin_prospects_flow_run_idx');
            });
        }
        if (Schema::hasTable('linkedin_engagements') && ! Schema::hasColumn('linkedin_engagements', 'flowRunId')) {
            Schema::table('linkedin_engagements', function (Blueprint $table) {
                $table->unsignedBigInteger('flowRunId')->nullable()->index('linkedin_engagements_flow_run_idx');
            });
        }
        if (Schema::hasTable('linkedin_settings') && ! Schema::hasColumn('linkedin_settings', 'flowRepliesCheckAt')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->dateTime('flowRepliesCheckAt')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['linkedin_flow_actions', 'linkedin_flow_events', 'linkedin_flow_runs', 'linkedin_flows'] as $name) {
            Schema::dropIfExists($name);
        }
        foreach ([['linkedin_prospects', 'flowRunId'], ['linkedin_engagements', 'flowRunId'], ['linkedin_settings', 'flowRepliesCheckAt']] as [$t, $c]) {
            if (Schema::hasTable($t) && Schema::hasColumn($t, $c)) {
                Schema::table($t, function (Blueprint $table) use ($c) {
                    $table->dropColumn($c);
                });
            }
        }
    }
};
