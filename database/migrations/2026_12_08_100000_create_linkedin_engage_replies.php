<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn > Engage (2026-12-08): "if someone replies to your comment, read the
 * comment, reply and react to it." The extension (1.7.0+) looks again at each
 * post the admin commented on, for a week, and finds the replies under that
 * comment; each is liked and answered (the AI reads it first).
 *
 * linkedin_engage_replies: one row per reply to one of the admin's Engage
 * comments: who wrote it and what, and the answer (held | queued | replied |
 * skipped | failed; likeOnly = just a like, e.g. a reply that is only an emoji).
 * linkedin_engagements: when to look for replies next (repliesCheckAt, null =
 * no longer watched), how many looks (repliesChecks), looks in a row that did not
 * find the comment (repliesMissed), when last looked (repliesCheckedAt) and the
 * replies found (replyCount). linkedin_settings.engageReplies: the switch (on).
 * Comments made in the last 7 days are looked at from now on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_engage_replies')) {
            Schema::create('linkedin_engage_replies', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('engagementId')->index();
                // Their reply, under the admin's comment (threadUrn) on someone's post.
                $table->string('commentUrn', 255)->nullable();
                $table->string('threadUrn', 255)->nullable();
                $table->string('authorProfileId', 80)->nullable();
                $table->string('authorPublicId', 120)->nullable();
                $table->string('authorName', 200)->nullable();
                $table->string('authorHeadline', 500)->nullable();
                $table->text('body');
                $table->dateTime('repliedAt')->nullable();
                // held (waiting for approval) | queued | replied | skipped | failed
                $table->string('status', 10)->default('held');
                $table->string('statusNote', 255)->nullable();
                // The admin's answer, and whether their reply is liked.
                $table->text('replyText')->nullable();
                $table->boolean('likeOnly')->default(false);
                $table->boolean('likeIt')->default(true);
                $table->boolean('liked')->default(false);
                // Not answered before this (a person does not answer within seconds).
                $table->dateTime('dueAt')->nullable();
                $table->dateTime('answeredAt')->nullable();
                $table->string('answerUrn', 255)->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->dateTime('lockedUntil')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status']);
            });
        }
        if (Schema::hasTable('linkedin_engagements')) {
            Schema::table('linkedin_engagements', function (Blueprint $table) {
                if (! Schema::hasColumn('linkedin_engagements', 'repliesCheckAt')) {
                    $table->dateTime('repliesCheckAt')->nullable()->after('commentedAt');
                    $table->dateTime('repliesCheckedAt')->nullable()->after('repliesCheckAt');
                    $table->unsignedSmallInteger('repliesChecks')->default(0)->after('repliesCheckedAt');
                    $table->unsignedTinyInteger('repliesMissed')->default(0)->after('repliesChecks');
                    $table->unsignedSmallInteger('replyCount')->default(0)->after('repliesMissed');
                    $table->index(['usersId', 'repliesCheckAt']);
                }
            });
            // The comments of the last week are looked at too, starting now.
            $now = now('Asia/Manila');
            DB::table('linkedin_engagements')->where('status', 'commented')->whereNull('repliesCheckAt')
                ->where('commentedAt', '>=', $now->copy()->subDays(7)->format('Y-m-d H:i:s'))
                ->update(['repliesCheckAt' => $now->format('Y-m-d H:i:s')]);
        }
        if (Schema::hasTable('linkedin_settings') && ! Schema::hasColumn('linkedin_settings', 'engageReplies')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->boolean('engageReplies')->default(true)->after('engageContacts');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_settings') && Schema::hasColumn('linkedin_settings', 'engageReplies')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->dropColumn('engageReplies');
            });
        }
        if (Schema::hasTable('linkedin_engagements') && Schema::hasColumn('linkedin_engagements', 'repliesCheckAt')) {
            Schema::table('linkedin_engagements', function (Blueprint $table) {
                $table->dropIndex(['usersId', 'repliesCheckAt']);
                $table->dropColumn(['repliesCheckAt', 'repliesCheckedAt', 'repliesChecks', 'repliesMissed', 'replyCount']);
            });
        }
        Schema::dropIfExists('linkedin_engage_replies');
    }
};
