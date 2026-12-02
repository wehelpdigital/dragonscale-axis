<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio: company Facebook Page posts shared to the admin's own Facebook
 * profile, with words written by the AI, by the "DS AXIS Facebook Sharer"
 * Chrome extension (Facebook's API cannot post to a personal profile).
 *
 *   studio_share_settings   one row per admin: on/off, review first, which
 *                           companies, the wait after the Page post, the hours,
 *                           a daily cap, how the admin writes, the extension key
 *   studio_profile_shares   one row per Page post to share: its words, when it
 *                           is due, and how it went
 *
 * Only creates tables, each behind hasTable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_share_settings')) {
            Schema::create('studio_share_settings', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->unique();
                $table->boolean('enabled')->default(true);
                // the AI's words wait for the admin's OK before the extension shares
                $table->boolean('reviewFirst')->default(true);
                // the companies whose Page posts are shared; null = every company
                $table->json('brandIds')->nullable();
                // minutes after the Page post: a random wait in this range
                $table->unsignedSmallInteger('delayMin')->default(20);
                $table->unsignedSmallInteger('delayMax')->default(90);
                // shares happen only between these times (Asia/Manila), at most dailyMax a day
                $table->string('dayStart', 5)->default('08:00');
                $table->string('dayEnd', 5)->default('21:00');
                $table->unsignedTinyInteger('dailyMax')->default(3);
                // how the admin writes / what the AI should know about them
                $table->text('voice')->nullable();
                // Page posts published before this are never shared (no back catalogue)
                $table->dateTime('activeSince')->nullable();
                // the extension's key: only its sha256 is kept
                $table->string('agentTokenHash', 64)->nullable()->index();
                $table->string('agentTokenHint', 12)->nullable();
                $table->dateTime('agentSeenAt')->nullable();
                $table->string('agentVersion', 20)->nullable();
                // unknown | ok | logged_out | challenge
                $table->string('agentState', 20)->default('unknown');
                $table->string('agentMessage', 255)->nullable();
                // "Try it without posting": the post the extension opens, fills in and does NOT share
                $table->string('testUrl', 500)->nullable();
                $table->dateTime('testRequestedAt')->nullable();
                $table->dateTime('testStartedAt')->nullable();
                $table->json('testResult')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_profile_shares')) {
            Schema::create('studio_profile_shares', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('postId')->index();
                // the Facebook Page target of the post: one share per target
                $table->unsignedBigInteger('targetId')->unique();
                $table->unsignedBigInteger('brandId')->nullable();
                $table->string('postUrl', 500);
                $table->text('caption')->nullable();
                // writing | review | ready | sharing | shared | failed | unsure | skipped
                $table->string('status', 12)->default('writing')->index();
                $table->dateTime('dueAt')->nullable()->index();
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('sharedAt')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->unsignedTinyInteger('aiAttempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_profile_shares');
        Schema::dropIfExists('studio_share_settings');
    }
};
