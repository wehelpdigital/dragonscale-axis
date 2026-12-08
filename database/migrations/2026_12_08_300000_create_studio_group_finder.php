<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-08: find and join Facebook groups with the admin's personal
 * Facebook, through the "DS AXIS Facebook Sharer" extension (StudioGroupFinder).
 *
 *  studio_group_searches   the search words per company ("organic farming")
 *  studio_fb_groups        + where a group came from and how joining it went
 *  studio_share_settings   + the joining settings (limits, requirements, AI answers)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_group_searches')) {
            Schema::create('studio_group_searches', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('brandId')->index();
                $table->string('term', 120);
                $table->string('status', 10)->default('active');       // active | paused
                $table->dateTime('lastSearchedAt')->nullable();
                $table->unsignedInteger('searches')->default(0);
                $table->unsignedInteger('found')->default(0);           // groups added from it, all time
                $table->unsignedSmallInteger('lastFound')->default(0);  // groups added by the last search
                $table->unsignedSmallInteger('lastSeen')->default(0);   // groups Facebook showed in the last search
                $table->string('lastError', 500)->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        Schema::table('studio_fb_groups', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_fb_groups', 'source')) {
                $table->string('source', 10)->default('manual');             // manual | finder
                $table->unsignedBigInteger('searchId')->nullable();          // studio_group_searches
                $table->unsignedInteger('postsWeek')->nullable();            // posts a week, as Facebook shows it
                $table->string('joinStatus', 12)->nullable()->index();       // queued | joining | unsure | requested | joined | skipped | failed | unjoinable
                $table->dateTime('joinStartedAt')->nullable();
                $table->dateTime('joinRequestedAt')->nullable();
                $table->unsignedTinyInteger('joinAttempts')->default(0);
                $table->string('joinError', 500)->nullable();
                $table->json('joinAnswers')->nullable();                     // [{q, a}] the questions the group asked and the answers
                $table->dateTime('unjoinableAt')->nullable();
            }
        });

        Schema::table('studio_share_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_share_settings', 'joinEnabled')) {
                $table->boolean('joinEnabled')->default(true);
                $table->unsignedTinyInteger('joinDailyMax')->default(3);
                $table->unsignedTinyInteger('joinSearchesPerDay')->default(2);
                $table->unsignedSmallInteger('joinGapMin')->default(45);
                $table->unsignedSmallInteger('joinGapMax')->default(150);
                $table->unsignedInteger('joinMinMembers')->default(1000);
                $table->unsignedInteger('joinMaxMembers')->nullable();
                $table->string('joinPrivacy', 10)->default('any');          // any | public | private
                $table->unsignedSmallInteger('joinMinPostsWeek')->default(1);
                $table->string('joinSkipWords', 500)->nullable();
                $table->boolean('joinAnswer')->default(true);
                $table->text('joinAbout')->nullable();
                $table->dateTime('joinNextAt')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_group_searches');
        Schema::table('studio_fb_groups', function (Blueprint $table) {
            foreach (['source', 'searchId', 'postsWeek', 'joinStatus', 'joinStartedAt', 'joinRequestedAt', 'joinAttempts', 'joinError', 'joinAnswers', 'unjoinableAt'] as $c) {
                if (Schema::hasColumn('studio_fb_groups', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::table('studio_share_settings', function (Blueprint $table) {
            foreach (['joinEnabled', 'joinDailyMax', 'joinSearchesPerDay', 'joinGapMin', 'joinGapMax', 'joinMinMembers', 'joinMaxMembers', 'joinPrivacy',
                'joinMinPostsWeek', 'joinSkipWords', 'joinAnswer', 'joinAbout', 'joinNextAt'] as $c) {
                if (Schema::hasColumn('studio_share_settings', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
