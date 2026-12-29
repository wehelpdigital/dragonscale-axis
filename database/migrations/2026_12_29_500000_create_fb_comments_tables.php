<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Comments manager and Invite people (2026-12-29), through the "DS AXIS Facebook
 * Sharer" extension (1.19.0, comments.js): the comments on the admin's posts are read from
 * Facebook's professional dashboard (Comments manager), the AI reads each comment with its
 * post and writes a Taglish reply in the admin's own way of writing, the admin approves (or
 * edits) it and the extension writes it under the comment at a pace the day's plan allows;
 * and the professional dashboard's "Invite people" page is worked through slowly.
 *
 *   fbc_settings  one row per admin: the switches and numbers (values), the day's pace plan, pauses
 *   fbc_comments  one comment on one of the admin's posts, its post, the AI's reply and how it went
 *   fbc_invites   one person invited (or sent a friend request) from the Invite people page
 *   fbc_log       what happened, newest first
 *
 * And studio_voice_samples.context: for a comment reply kept in Studio > My writing, the comment
 * it answered (and its post), so the AI learns how the admin answers people.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbc_settings')) {
            Schema::create('fbc_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->unique();
                $table->json('values')->nullable();
                // the day's pace (FbcPace::plan): how many replies / invites, the gaps and the windows, and why
                $table->json('plan')->nullable();
                $table->date('planDate')->nullable();
                $table->dateTime('pausedUntil')->nullable();
                $table->string('pauseReason', 500)->nullable();
                // reading the Comments manager
                $table->dateTime('nextReadAt')->nullable();
                $table->dateTime('readStepAt')->nullable();
                $table->dateTime('lastReadAt')->nullable();
                $table->string('lastReadNote', 500)->nullable();
                $table->boolean('readAsked')->default(false);
                // the next reply / invite visit may not go before
                $table->dateTime('nextReplyAt')->nullable();
                $table->dateTime('nextInviteAt')->nullable();
                $table->dateTime('inviteStepAt')->nullable();
                $table->dateTime('lastInviteAt')->nullable();
                $table->string('lastInviteNote', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('fbc_comments')) {
            Schema::create('fbc_comments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                // Facebook's comment id, else a hash of who wrote it, the words and the post (one row each)
                $table->string('commentKey', 64);
                $table->string('fbCommentId', 40)->nullable();
                $table->string('commentUrl', 600)->nullable();
                $table->string('postUrl', 600)->nullable();
                $table->string('postKey', 64)->nullable();
                $table->mediumText('postText')->nullable();
                $table->string('postAuthor', 190)->nullable();
                $table->string('authorName', 190)->nullable();
                $table->string('authorKey', 80)->nullable();
                $table->string('authorUrl', 300)->nullable();
                $table->text('text')->nullable();
                $table->boolean('hasMedia')->default(false);
                $table->string('whenText', 60)->nullable();
                $table->dateTime('foundAt')->nullable();
                // the other comments and replies read around it (who, words, mine), and whether you answered already
                $table->json('thread')->nullable();
                $table->dateTime('contextAt')->nullable();
                $table->dateTime('contextStepAt')->nullable();
                $table->unsignedTinyInteger('contextTries')->default(0);
                // new → context (its post is read) → drafting (the AI) → review (to approve) → queued → replying → done
                // skipped (you, or the AI's advice), answered (you had answered on Facebook), unsure, failed
                $table->string('status', 20)->default('new');
                $table->text('draft')->nullable();
                $table->string('aiWhy', 400)->nullable();
                $table->boolean('aiSkip')->default(false);
                $table->string('aiNote', 400)->nullable();
                $table->unsignedTinyInteger('draftTries')->default(0);
                $table->dateTime('draftedAt')->nullable();
                $table->text('reply')->nullable();
                $table->boolean('edited')->default(false);
                $table->dateTime('approvedAt')->nullable();
                $table->dateTime('stepAt')->nullable();
                $table->unsignedTinyInteger('tries')->default(0);
                // where the reply is written: null = under the comment on its post, 'manager' = from the Comments manager itself
                $table->string('replyVia', 10)->nullable();
                $table->dateTime('repliedAt')->nullable();
                $table->string('replyUrl', 600)->nullable();
                $table->dateTime('skippedAt')->nullable();
                $table->string('lastError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'commentKey']);
                $table->index(['usersId', 'status', 'delete_status']);
                $table->index(['usersId', 'postKey']);
            });
        }

        if (! Schema::hasTable('fbc_invites')) {
            Schema::create('fbc_invites', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('personKey', 80)->nullable();
                $table->string('name', 190)->nullable();
                $table->string('url', 300)->nullable();
                // invite (to follow / like) or friend (a friend request)
                $table->string('kind', 10)->default('invite');
                // done, already (it was sent before), failed
                $table->string('state', 10)->default('done');
                $table->dateTime('doneAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'kind', 'doneAt']);
                $table->index(['usersId', 'personKey']);
            });
        }

        if (! Schema::hasTable('fbc_log')) {
            Schema::create('fbc_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('kind', 20);
                $table->string('message', 500);
                $table->unsignedBigInteger('commentId')->nullable();
                $table->timestamps();
                $table->index(['usersId', 'id']);
            });
        }

        if (Schema::hasTable('studio_voice_samples') && ! Schema::hasColumn('studio_voice_samples', 'context')) {
            Schema::table('studio_voice_samples', function (Blueprint $table) {
                $table->text('context')->nullable()->after('text');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_voice_samples') && Schema::hasColumn('studio_voice_samples', 'context')) {
            Schema::table('studio_voice_samples', function (Blueprint $table) {
                $table->dropColumn('context');
            });
        }
        Schema::dropIfExists('fbc_log');
        Schema::dropIfExists('fbc_invites');
        Schema::dropIfExists('fbc_comments');
        Schema::dropIfExists('fbc_settings');
    }
};
