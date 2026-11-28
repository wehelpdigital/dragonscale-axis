<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn module (2026-11-28): the admin's own LinkedIn marketing.
 *
 * AXIS plans the work; the "DS AXIS LinkedIn Assistant" Chrome extension
 * (resources/linkedin-extension) carries out each step inside the admin's own
 * logged-in LinkedIn tab and reports back through /api/linkedin/v1. Posts are
 * published from the server through LinkedIn's official API (Share on LinkedIn).
 *
 *   linkedin_settings     one row per admin: extension token, limits, active
 *                         hours, official-API connection, AI provider
 *   linkedin_templates    saved messages with merge fields (connect notes,
 *                         messages, comment replies)
 *   linkedin_campaigns    a search to work through + the note and messages
 *   linkedin_prospects    the people found, and where each one is
 *                         (new > invited > connected > messaged > replied)
 *   linkedin_posts        posts written here (and the admin's other posts the
 *                         extension finds, for comment replies and stats)
 *   linkedin_reply_rules  how comments on the admin's posts get answered
 *   linkedin_comments     comments found on those posts, and their replies
 *   linkedin_engagements  comments made on target customers' posts (Engage)
 *   linkedin_activity     one row per thing done or seen (the reports)
 *   linkedin_agent_tasks  each step handed to the extension, and its outcome
 *
 * Only creates tables, each behind hasTable, so it is safe on any host and
 * touches nothing that already exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_settings')) {
            Schema::create('linkedin_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->unique();
                // The extension's key: only its sha256 is kept; the hint is its last characters.
                $table->string('agentTokenHash', 64)->nullable()->index();
                $table->string('agentTokenHint', 12)->nullable();
                $table->dateTime('agentLastSeenAt')->nullable();
                $table->string('agentVersion', 20)->nullable();
                // unknown | ok | logged_out | challenge | error
                $table->string('agentState', 20)->default('unknown');
                $table->string('agentMessage', 255)->nullable();
                // The admin's own LinkedIn profile, as the extension read it.
                $table->string('meProfileId', 64)->nullable();
                $table->string('mePublicId', 120)->nullable();
                $table->string('meFirstName', 100)->nullable();
                $table->string('meLastName', 100)->nullable();
                $table->string('meHeadline', 255)->nullable();
                $table->text('mePictureUrl')->nullable();
                $table->dateTime('meSyncedAt')->nullable();
                // Master switches.
                $table->boolean('outreachEnabled')->default(false);
                $table->boolean('commentsEnabled')->default(false);
                $table->dateTime('commentsEnabledAt')->nullable();
                // Safety limits (Philippine days).
                $table->unsignedSmallInteger('dailyInviteLimit')->default(15);
                $table->unsignedSmallInteger('weeklyInviteLimit')->default(80);
                $table->unsignedSmallInteger('dailyMessageLimit')->default(30);
                $table->unsignedSmallInteger('dailyReplyLimit')->default(30);
                $table->unsignedSmallInteger('dailySearchLimit')->default(8);
                $table->unsignedSmallInteger('dailyWithdrawLimit')->default(10);
                $table->unsignedSmallInteger('minDelaySeconds')->default(120);
                $table->unsignedSmallInteger('maxDelaySeconds')->default(420);
                // Active hours: ISO weekdays (1 = Monday) and HH:MM, Philippine time.
                $table->string('activeDays', 20)->default('1,2,3,4,5');
                $table->string('activeFrom', 5)->default('08:30');
                $table->string('activeTo', 5)->default('18:00');
                // Off by default: withdrawing is the least reliable LinkedIn call the extension makes.
                $table->unsignedSmallInteger('withdrawAfterDays')->default(0);
                $table->unsignedSmallInteger('connectionsCheckMinutes')->default(60);
                $table->unsignedSmallInteger('repliesCheckMinutes')->default(90);
                $table->unsignedSmallInteger('postsCheckMinutes')->default(30);
                $table->unsignedSmallInteger('commentLookbackDays')->default(14);
                // Comments on target customers' posts (Engage).
                $table->boolean('engageEnabled')->default(false);
                $table->unsignedSmallInteger('dailyCommentMin')->default(2);
                $table->unsignedSmallInteger('dailyCommentMax')->default(5);
                $table->unsignedSmallInteger('dailyPostChecks')->default(25);
                $table->unsignedSmallInteger('engageMaxPostAgeDays')->default(7);
                // auto (AI-written comments go out by themselves) | review (each waits for approval)
                $table->string('engageApproval', 10)->default('auto');
                $table->boolean('engageLike')->default(true);
                $table->text('engageInstructions')->nullable();
                // The random daily plan: how much today, at which times; a random day off now and then.
                $table->unsignedTinyInteger('dayOffChance')->default(0);
                $table->json('dailyPlan')->nullable();
                // Pacing and pauses.
                $table->dateTime('nextActionAt')->nullable();
                $table->dateTime('pausedUntil')->nullable();
                $table->string('pauseReason', 255)->nullable();
                $table->dateTime('invitesPausedUntil')->nullable();
                // LinkedIn refused a connect note (free accounts get a few a month): invites go without one until then.
                $table->dateTime('notesBlockedUntil')->nullable();
                $table->dateTime('lastConnectionsCheckAt')->nullable();
                $table->dateTime('lastRepliesCheckAt')->nullable();
                $table->dateTime('lastPostsSyncAt')->nullable();
                // LinkedIn's official API (posting). Secret and token are encrypted.
                $table->string('liClientId', 100)->nullable();
                $table->text('liClientSecret')->nullable();
                $table->text('liAccessToken')->nullable();
                $table->dateTime('liTokenExpiresAt')->nullable();
                $table->string('liMemberId', 64)->nullable();
                $table->string('liMemberName', 150)->nullable();
                $table->dateTime('liConnectedAt')->nullable();
                $table->string('liApiVersion', 6)->default('202608');
                // AI (post writing and comment replies). The key is encrypted.
                $table->string('aiProvider', 10)->nullable();
                $table->text('aiApiKey')->nullable();
                $table->string('aiModel', 80)->nullable();
                $table->text('aiVoice')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('linkedin_templates')) {
            Schema::create('linkedin_templates', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 120);
                // invite_note | message | comment_reply
                $table->string('kind', 20)->default('message');
                $table->text('body');
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('linkedin_campaigns')) {
            Schema::create('linkedin_campaigns', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 150);
                // draft | active | paused | done
                $table->string('status', 10)->default('draft');
                // The LinkedIn people search to work through (built here or pasted from LinkedIn).
                $table->text('searchUrl');
                $table->string('searchKeywords', 255)->nullable();
                $table->string('searchTitle', 255)->nullable();
                $table->string('searchNetwork', 10)->default('S,O');
                $table->text('excludeKeywords')->nullable();
                $table->unsignedInteger('maxProspects')->default(300);
                $table->unsignedSmallInteger('nextSearchPage')->default(1);
                $table->boolean('searchExhausted')->default(false);
                $table->dateTime('lastSearchedAt')->nullable();
                // The connect note and the messages after they accept (template ids).
                $table->unsignedBigInteger('inviteTemplateId')->nullable();
                $table->boolean('sendWithoutNote')->default(true);
                $table->unsignedBigInteger('messageTemplateId')->nullable();
                $table->unsignedSmallInteger('messageDelayHours')->default(4);
                $table->unsignedBigInteger('followupTemplateId')->nullable();
                $table->unsignedSmallInteger('followupDelayDays')->default(5);
                // Comment on these people's posts: off | before (before connecting) | after (once connected) | both
                $table->string('engageMode', 10)->default('off');
                $table->dateTime('lastInviteAt')->nullable();
                $table->text('notes')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('linkedin_prospects')) {
            Schema::create('linkedin_prospects', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('campaignId')->index();
                // LinkedIn's member id ("ACoAA..."), the same in fsd_profile / miniProfile urns.
                $table->string('profileId', 64);
                $table->string('publicId', 120)->nullable();
                $table->string('profileUrl', 500)->nullable();
                $table->string('firstName', 100)->nullable();
                $table->string('lastName', 100)->nullable();
                $table->string('fullName', 200)->nullable();
                $table->string('headline', 500)->nullable();
                $table->string('companyName', 200)->nullable();
                $table->string('location', 200)->nullable();
                $table->text('pictureUrl')->nullable();
                // F (1st) | S (2nd) | O (3rd+)
                $table->string('networkDistance', 4)->nullable();
                // new | invited | connected | messaged | followed_up | replied | skipped | failed | withdrawn
                $table->string('status', 12)->default('new');
                $table->string('statusNote', 255)->nullable();
                $table->text('inviteNote')->nullable();
                $table->string('invitationId', 120)->nullable();
                $table->dateTime('invitedAt')->nullable();
                $table->dateTime('connectedAt')->nullable();
                $table->text('messageText')->nullable();
                $table->dateTime('messagedAt')->nullable();
                $table->dateTime('followedUpAt')->nullable();
                $table->dateTime('repliedAt')->nullable();
                $table->text('replyText')->nullable();
                $table->string('conversationUrn', 255)->nullable();
                // Engage: when their posts were last looked at, and when one was last commented on.
                $table->dateTime('postsCheckedAt')->nullable();
                $table->dateTime('lastEngagedAt')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->dateTime('lockedUntil')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'profileId']);
                $table->index(['usersId', 'status']);
            });
        }

        if (! Schema::hasTable('linkedin_posts')) {
            Schema::create('linkedin_posts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                // axis (written here) | linkedin (found on the profile by the extension)
                $table->string('source', 10)->default('axis');
                $table->text('body');
                // [{path, name, mime, size}] on the public disk
                $table->json('media')->nullable();
                // draft | scheduled | publishing | published | failed
                $table->string('status', 12)->default('draft');
                $table->dateTime('scheduledAt')->nullable()->index();
                $table->dateTime('publishedAt')->nullable();
                // urn:li:share:... / urn:li:ugcPost:... (official API) and urn:li:activity:... (feed)
                $table->string('postUrn', 120)->nullable();
                $table->string('activityUrn', 120)->nullable()->index();
                // urn:li:fsd_socialDetail:(...) as the feed gave it: where the post's comments are read from.
                $table->string('socialDetailUrn', 255)->nullable();
                $table->string('shareUrl', 500)->nullable();
                $table->unsignedInteger('reactionsCount')->default(0);
                $table->unsignedInteger('commentsCount')->default(0);
                $table->unsignedInteger('repostsCount')->default(0);
                $table->unsignedInteger('impressionsCount')->nullable();
                $table->dateTime('statsSyncedAt')->nullable();
                $table->unsignedInteger('commentsSeenCount')->default(0);
                $table->boolean('commentsDirty')->default(false);
                $table->boolean('autoReply')->default(true);
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('linkedin_reply_rules')) {
            Schema::create('linkedin_reply_rules', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 120);
                $table->boolean('isActive')->default(true);
                $table->unsignedSmallInteger('priority')->default(10);
                // any | keywords
                $table->string('matchType', 10)->default('any');
                $table->string('keywords', 500)->nullable();
                // template | ai
                $table->string('replyMode', 10)->default('template');
                $table->text('replyBody')->nullable();
                $table->text('aiInstructions')->nullable();
                // auto (sent as soon as the extension can) | review (held for approval)
                $table->string('approval', 10)->default('review');
                $table->boolean('likeComment')->default(true);
                // Optional direct message, sent only when the commenter is a 1st-degree connection.
                $table->text('dmBody')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('linkedin_comments')) {
            Schema::create('linkedin_comments', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('postId')->index();
                $table->string('commentUrn', 255);
                $table->string('parentUrn', 255)->nullable();
                $table->string('authorProfileId', 64)->nullable();
                $table->string('authorPublicId', 120)->nullable();
                $table->string('authorName', 200)->nullable();
                $table->string('authorHeadline', 500)->nullable();
                $table->string('authorDistance', 4)->nullable();
                $table->text('body');
                $table->dateTime('commentedAt')->nullable();
                // new (no rule) | held (waiting for approval) | queued | replied | skipped | failed
                $table->string('status', 10)->default('new');
                $table->string('statusNote', 255)->nullable();
                $table->unsignedBigInteger('ruleId')->nullable();
                $table->text('replyText')->nullable();
                $table->dateTime('repliedAt')->nullable();
                $table->string('replyUrn', 255)->nullable();
                $table->boolean('likeIt')->default(false);
                $table->text('dmText')->nullable();
                // queued | sent | skipped | failed
                $table->string('dmStatus', 10)->nullable();
                $table->dateTime('dmSentAt')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->dateTime('lockedUntil')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'commentUrn']);
                $table->index(['usersId', 'status']);
            });
        }

        if (! Schema::hasTable('linkedin_engagements')) {
            Schema::create('linkedin_engagements', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('campaignId')->nullable()->index();
                $table->unsignedBigInteger('prospectId')->nullable()->index();
                // The target customer's post.
                $table->string('activityUrn', 120);
                $table->string('postUrl', 500)->nullable();
                $table->text('postText')->nullable();
                $table->dateTime('postedAt')->nullable();
                $table->string('authorName', 200)->nullable();
                $table->string('authorHeadline', 500)->nullable();
                // held (waiting for approval) | queued | commented | skipped | failed
                $table->string('status', 10)->default('queued');
                $table->string('statusNote', 255)->nullable();
                $table->text('commentText')->nullable();
                $table->string('commentUrn', 255)->nullable();
                $table->boolean('likeIt')->default(true);
                $table->boolean('liked')->default(false);
                $table->dateTime('commentedAt')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->dateTime('lockedUntil')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'activityUrn']);
                $table->index(['usersId', 'status']);
            });
        }

        if (! Schema::hasTable('linkedin_activity')) {
            Schema::create('linkedin_activity', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                // search | invite_sent | invite_accepted | invite_withdrawn | message_sent | followup_sent
                // reply_received | comment_found | comment_replied | comment_dm_sent | post_published | post_failed | paused | error
                $table->string('type', 30);
                $table->unsignedBigInteger('campaignId')->nullable();
                $table->unsignedBigInteger('prospectId')->nullable();
                $table->unsignedBigInteger('postId')->nullable();
                $table->unsignedBigInteger('commentId')->nullable();
                $table->string('summary', 255);
                $table->json('meta')->nullable();
                $table->dateTime('occurredAt');
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'type', 'occurredAt']);
                $table->index(['usersId', 'occurredAt']);
            });
        }

        if (! Schema::hasTable('linkedin_agent_tasks')) {
            Schema::create('linkedin_agent_tasks', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId');
                $table->string('type', 30);
                $table->string('subjectType', 20)->nullable();
                $table->unsignedBigInteger('subjectId')->nullable();
                $table->json('payload')->nullable();
                // leased | done | failed | expired
                $table->string('status', 10)->default('leased');
                $table->dateTime('leasedAt');
                $table->dateTime('finishedAt')->nullable();
                $table->json('result')->nullable();
                $table->string('errorCode', 40)->nullable();
                $table->string('error', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status']);
            });
        }
    }

    public function down(): void
    {
        foreach (['linkedin_agent_tasks', 'linkedin_activity', 'linkedin_engagements', 'linkedin_comments', 'linkedin_reply_rules', 'linkedin_posts',
            'linkedin_prospects', 'linkedin_campaigns', 'linkedin_templates', 'linkedin_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
