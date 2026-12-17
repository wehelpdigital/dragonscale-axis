<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Friend finder, 2026-12-17 (App\Services\FbFriends). The user: "target
 * active and high (using ai analysis) followers members mostly influencers to add as
 * a friend based on target industry and groups. then check these and remove request
 * if no response after x days ... use the FB extension so that it mimics real user
 * ... in the FB groups john tugare joined in (separated by company type) so that we
 * do it per target industry one by one".
 *
 *  fbf_settings     one row per admin: on/off, the pace (daily range, hours, gaps,
 *                   rest days, warm-up), days before an unanswered request is
 *                   cancelled, the AI score needed, the pause after a Facebook limit,
 *                   the admin's own Facebook (key, name) once read
 *  fbf_industries   one per company (Studio brand) whose joined groups are used: who
 *                   to look for (words for the AI), which of its groups, on or paused
 *  fbf_scans        one read of a group's recent posts and comments for active people
 *  fbf_people       one person found: where, how active, their profile as read, the
 *                   AI's score and reason, and the friend request's whole life
 *  fbf_self_stats   the admin's own followers and friends, one row a day
 *  fbf_log          what happened that the admin should see (pauses, limits, rotations)
 *
 * hasTable guarded, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fbf_settings')) {
            Schema::create('fbf_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId')->unique();
                $table->boolean('enabled')->default(false);
                $table->unsignedSmallInteger('dailyMin')->default(8);       // friend requests a day: a random number in dailyMin–dailyMax
                $table->unsignedSmallInteger('dailyMax')->default(15);
                $table->string('dayStart', 5)->default('08:30');            // Manila time
                $table->string('dayEnd', 5)->default('21:30');
                $table->unsignedSmallInteger('gapMin')->default(7);         // minutes between two friend requests (random in between)
                $table->unsignedSmallInteger('gapMax')->default(28);
                $table->unsignedTinyInteger('restDays')->default(1);        // random days off a week
                $table->unsignedSmallInteger('warmupDays')->default(14);    // fewer requests a day at first
                $table->unsignedSmallInteger('cancelAfterDays')->default(14);
                $table->unsignedSmallInteger('pendingMax')->default(50);    // requests waiting at most; older ones are cancelled first
                $table->unsignedTinyInteger('scoreMin')->default(70);       // the AI score a person needs to be asked
                $table->unsignedInteger('minFollowers')->default(1000);     // fewer: skipped before the AI
                $table->unsignedTinyInteger('scansPerDay')->default(3);
                $table->unsignedSmallInteger('looksPerDay')->default(30);
                $table->unsignedSmallInteger('checksPerDay')->default(25);  // checks and cancels together
                $table->unsignedBigInteger('currentIndustryId')->nullable();
                $table->dateTime('startedAt')->nullable();                  // the first friend request (the warm-up counts from it)
                $table->dateTime('nextRequestAt')->nullable();
                $table->dateTime('nextReadAt')->nullable();
                $table->dateTime('pausedUntil')->nullable();
                $table->string('pauseReason', 500)->nullable();
                $table->dateTime('lastLimitAt')->nullable();
                $table->string('selfKey', 120)->nullable();                 // the admin's own Facebook (never a candidate)
                $table->string('selfName', 190)->nullable();
                $table->dateTime('selfCheckedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('fbf_industries')) {
            Schema::create('fbf_industries', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('brandId')->nullable();          // the Studio company whose groups are used
                $table->string('name', 120);
                $table->text('lookFor')->nullable();                        // who to befriend, in words, for the AI
                $table->json('groupIds')->nullable();                       // null: every group of the company the admin joined
                $table->string('status', 12)->default('active');            // active | paused
                $table->unsignedInteger('sortOrder')->default(0);
                $table->dateTime('poolDoneAt')->nullable();                 // its groups were all read and no one is left to ask
                $table->dateTime('lastUsedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'delete_status']);
            });
        }

        if (! Schema::hasTable('fbf_scans')) {
            Schema::create('fbf_scans', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('industryId');
                $table->unsignedBigInteger('groupId');                      // studio_fb_groups.id
                $table->string('status', 12)->default('scanning');          // scanning | done | failed
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('finishedAt')->nullable();
                $table->unsignedSmallInteger('peopleSeen')->default(0);
                $table->unsignedSmallInteger('peopleAdded')->default(0);
                $table->string('error', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'groupId']);
            });
        }

        if (! Schema::hasTable('fbf_people')) {
            Schema::create('fbf_people', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('industryId')->nullable();
                $table->unsignedBigInteger('groupId')->nullable();          // the group they were found in
                $table->string('fbKey', 120);                               // profile id or username, lower case
                $table->string('profileUrl', 500);
                $table->string('name', 190)->nullable();
                $table->unsignedSmallInteger('postsSeen')->default(0);
                $table->unsignedSmallInteger('commentsSeen')->default(0);
                $table->string('seenText', 300)->nullable();                // a few words of what they wrote
                $table->dateTime('seenAt')->nullable();
                $table->unsignedInteger('followers')->nullable();
                $table->unsignedInteger('friendsCount')->nullable();
                $table->boolean('creator')->nullable();                     // professional mode / a creator category shows
                $table->string('category', 120)->nullable();                // "Digital creator", "Public figure", ...
                $table->text('bio')->nullable();
                $table->string('work', 300)->nullable();
                $table->string('location', 190)->nullable();
                $table->json('recentPosts')->nullable();                    // [{text, reactions, comments, shares}]
                $table->float('avgEngagement')->nullable();                 // reactions + comments + shares a post
                $table->string('relation', 20)->nullable();                 // none | friends | pending | incoming | follow_only
                $table->string('status', 20)->default('found');             // see FbfPerson::STATUSES
                $table->string('skipReason', 300)->nullable();
                $table->unsignedTinyInteger('score')->nullable();
                $table->unsignedTinyInteger('scoreInfluence')->nullable();
                $table->unsignedTinyInteger('scoreFit')->nullable();
                $table->string('scoreReason', 300)->nullable();
                $table->dateTime('scoredAt')->nullable();
                $table->dateTime('lookedAt')->nullable();
                $table->dateTime('stepAt')->nullable();                     // a step on them was handed to the extension
                $table->dateTime('requestedAt')->nullable();
                $table->dateTime('nextCheckAt')->nullable();
                $table->dateTime('checkedAt')->nullable();
                $table->unsignedSmallInteger('checks')->default(0);
                $table->dateTime('acceptedAt')->nullable();
                $table->dateTime('cancelledAt')->nullable();
                $table->dateTime('endedAt')->nullable();                    // declined or gone
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->unique(['usersId', 'fbKey']);
                $table->index(['usersId', 'status']);
                $table->index(['usersId', 'industryId', 'status']);
            });
        }

        if (! Schema::hasTable('fbf_self_stats')) {
            Schema::create('fbf_self_stats', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->date('day');
                $table->unsignedInteger('followers')->nullable();
                $table->unsignedInteger('friendsCount')->nullable();
                $table->timestamps();
                $table->unique(['usersId', 'day']);
            });
        }

        if (! Schema::hasTable('fbf_log')) {
            Schema::create('fbf_log', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->string('kind', 20);                                 // limit | pause | resume | rotate | info | error
                $table->string('message', 500);
                $table->unsignedBigInteger('personId')->nullable();
                $table->dateTime('at');
                $table->timestamps();
                $table->index(['usersId', 'at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['fbf_log', 'fbf_self_stats', 'fbf_people', 'fbf_scans', 'fbf_industries', 'fbf_settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
