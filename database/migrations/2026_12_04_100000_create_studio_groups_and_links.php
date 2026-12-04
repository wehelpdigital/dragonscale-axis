<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-04: Facebook Groups, tracked links and the flows.
 *
 *   studio_fb_groups      the Facebook Groups each company targets (the admin's
 *                         personal Facebook must be a member of each)
 *   studio_group_shares   a company Page post shared into one group by the
 *                         "DS AXIS Facebook Sharer" extension, one group at a
 *                         time at random times in the day, with its later
 *                         checks (approved by the group's admins?) and numbers
 *   studio_short_links    every link in a post, shortened (and given UTM codes
 *                         for the company website's GA4) so clicks are counted
 *   studio_link_clicks    one click on a short link (bots kept apart)
 *
 * Also: group settings on studio_share_settings, a permalink and numbers on
 * studio_profile_shares, and the caption actually sent on studio_post_targets.
 * hasTable/hasColumn guarded, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_fb_groups')) {
            Schema::create('studio_fb_groups', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('brandId')->index();
                $table->string('name', 190)->nullable();
                $table->string('url', 500);
                $table->string('fbGroupId', 64)->nullable();            // the id or slug from the URL
                $table->text('notes')->nullable();                     // e.g. the group's posting rules
                $table->string('status', 10)->default('active');       // active | paused
                $table->string('membership', 12)->default('unknown');  // unknown | member | not_member | requested
                $table->boolean('needsApproval')->nullable();          // posts wait for the group's admins
                $table->string('privacy', 12)->nullable();             // public | private
                $table->unsignedInteger('memberCount')->nullable();
                $table->dateTime('checkedAt')->nullable();             // last membership check by the extension
                $table->string('checkError', 500)->nullable();
                $table->dateTime('lastSharedAt')->nullable();
                $table->unsignedInteger('sharesCount')->default(0);
                $table->unsignedInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_group_shares')) {
            Schema::create('studio_group_shares', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->unsignedBigInteger('brandId')->nullable()->index();
                $table->unsignedBigInteger('groupId')->index();
                $table->unsignedBigInteger('postId')->nullable()->index();   // studio_posts
                $table->unsignedBigInteger('targetId')->nullable()->index(); // the Facebook Page studio_post_targets row
                $table->string('postUrl', 500);                              // the Page post's permalink
                $table->text('text')->nullable();                            // the words typed in the group
                $table->unsignedBigInteger('linkId')->nullable();            // studio_short_links in the words
                // writing | review | ready | sharing | pending (awaiting the group's admins) | published
                // | declined | failed | unsure | skipped
                $table->string('status', 12)->default('writing')->index();
                $table->dateTime('dueAt')->nullable()->index();
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('sharedAt')->nullable();
                $table->dateTime('publishedAt')->nullable();
                $table->string('permalink', 500)->nullable();                // the post in the group
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->unsignedTinyInteger('aiAttempts')->default(0);
                $table->string('lastError', 500)->nullable();
                $table->dateTime('nextCheckAt')->nullable()->index();        // approval / permalink check
                $table->unsignedTinyInteger('checks')->default(0);
                $table->json('metrics')->nullable();                         // {reactions, comments, shares, views, day: {1:{...}, 3:{...}, 7:{...}}}
                $table->dateTime('metricsAt')->nullable();
                $table->dateTime('nextMetricsAt')->nullable()->index();
                $table->unsignedTinyInteger('metricsReads')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_short_links')) {
            Schema::create('studio_short_links', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('code', 16)->unique();
                $table->unsignedBigInteger('usersId')->nullable()->index();
                $table->unsignedBigInteger('brandId')->nullable()->index();
                $table->unsignedBigInteger('postId')->nullable()->index();
                $table->unsignedBigInteger('targetId')->nullable()->index();
                $table->unsignedBigInteger('groupShareId')->nullable()->index();
                $table->unsignedBigInteger('profileShareId')->nullable()->index();
                $table->string('channel', 20)->nullable();   // facebook | instagram | youtube | tiktok | linkedin | x | group | profile
                $table->text('originalUrl');
                $table->text('targetUrl');                   // with the UTM codes
                $table->json('utm')->nullable();
                $table->unsignedInteger('clicks')->default(0);
                $table->unsignedInteger('uniqueClicks')->default(0);
                $table->dateTime('lastClickAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('studio_link_clicks')) {
            Schema::create('studio_link_clicks', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('linkId');
                $table->dateTime('clickedAt');
                $table->string('ipHash', 64)->nullable();    // sha256 with the app key: no raw IP is kept
                $table->string('country', 2)->nullable();
                $table->string('device', 10)->nullable();    // mobile | tablet | desktop
                $table->string('os', 20)->nullable();
                $table->string('browser', 20)->nullable();
                $table->string('referrerHost', 120)->nullable();
                $table->boolean('isBot')->default(false);
                $table->boolean('isUnique')->default(false);
                $table->index(['linkId', 'clickedAt']);
            });
        }

        if (Schema::hasTable('studio_share_settings')) {
            Schema::table('studio_share_settings', function (Blueprint $table) {
                $add = fn (string $c) => ! Schema::hasColumn('studio_share_settings', $c);
                if ($add('groupsEnabled')) {
                    $table->boolean('groupsEnabled')->default(true);
                }
                if ($add('groupsDailyMax')) {
                    $table->unsignedTinyInteger('groupsDailyMax')->default(3);    // group shares a day, all companies
                }
                if ($add('groupsGapDays')) {
                    $table->unsignedSmallInteger('groupsGapDays')->default(7);    // the same group again after
                }
                if ($add('groupsReviewFirst')) {
                    $table->boolean('groupsReviewFirst')->default(true);
                }
                if ($add('groupsLink')) {
                    $table->boolean('groupsLink')->default(true);                 // a tracked link in the group words
                }
                if ($add('groupsMinGapMinutes')) {
                    $table->unsignedSmallInteger('groupsMinGapMinutes')->default(60); // between any two shares
                }
                if ($add('metricsDays')) {
                    $table->string('metricsDays', 20)->default('1,3,7');        // read a share's numbers after these days
                }
            });
        }

        if (Schema::hasTable('studio_profile_shares')) {
            Schema::table('studio_profile_shares', function (Blueprint $table) {
                $add = fn (string $c) => ! Schema::hasColumn('studio_profile_shares', $c);
                if ($add('permalink')) {
                    $table->string('permalink', 500)->nullable();
                }
                if ($add('linkId')) {
                    $table->unsignedBigInteger('linkId')->nullable();
                }
                if ($add('metrics')) {
                    $table->json('metrics')->nullable();
                }
                if ($add('metricsAt')) {
                    $table->dateTime('metricsAt')->nullable();
                }
                if ($add('nextMetricsAt')) {
                    $table->dateTime('nextMetricsAt')->nullable();
                }
                if ($add('metricsReads')) {
                    $table->unsignedTinyInteger('metricsReads')->default(0);
                }
            });
        }

        if (Schema::hasTable('studio_post_targets') && ! Schema::hasColumn('studio_post_targets', 'publishedCaption')) {
            Schema::table('studio_post_targets', function (Blueprint $table) {
                $table->text('publishedCaption')->nullable(); // the caption as sent: links shortened, UTM codes added
            });
        }
    }

    public function down(): void
    {
        foreach (['studio_link_clicks', 'studio_short_links', 'studio_group_shares', 'studio_fb_groups'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
