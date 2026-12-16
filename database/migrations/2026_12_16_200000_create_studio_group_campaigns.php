<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-16: group campaigns (StudioGroupCampaigns). The user: "a new
 * feature where we only target sharing a post to groups (with selection to
 * which group it is or auto select based on the data of the previous posts
 * history) ... when this feature is turned on, the feature to share in groups
 * in the regular studio should be turned off to avoid conflict with FB
 * security ... launch a campaign focusing only on active groups to make them
 * see the posts more often in these groups".
 *
 *  studio_group_campaigns  one company's campaign: which groups (picked, or the
 *                          best N by their results), which Page posts (picked,
 *                          or the newest), how often (shares a day, days before
 *                          the same group again), an optional end day and a
 *                          note for the AI's words; draft | running | paused | ended
 *  studio_group_shares     + campaignId: the campaign that planned the share
 *                          (null: the regular group sharing)
 *
 * hasTable / hasColumn guarded, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_group_campaigns')) {
            Schema::create('studio_group_campaigns', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('usersId');
                $table->unsignedBigInteger('brandId');
                $table->string('name', 120);
                $table->string('status', 10)->default('draft');           // draft | running | paused | ended
                $table->string('groupMode', 8)->default('auto');          // auto (the best N by results) | pick
                $table->json('groupIds')->nullable();                     // pick: studio_fb_groups ids
                $table->unsignedTinyInteger('autoCount')->default(5);     // auto: how many groups
                $table->string('postMode', 8)->default('newest');         // newest (the company's recent Page posts) | pick
                $table->json('targetIds')->nullable();                    // pick: studio_post_targets ids (Facebook Page posts), in order
                $table->unsignedSmallInteger('postDays')->default(14);    // newest: Page posts from this many days back
                $table->unsignedTinyInteger('dailyMax')->default(3);      // campaign shares a day
                $table->unsignedTinyInteger('gapDays')->default(2);       // the same group again after this many days
                $table->text('brief')->nullable();                        // what the AI's words should lead to
                $table->dateTime('endsAt')->nullable();                   // ends by itself then (the end of the day picked)
                $table->dateTime('startedAt')->nullable();
                $table->dateTime('pausedAt')->nullable();
                $table->dateTime('endedAt')->nullable();
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
                $table->index(['usersId', 'status']);
                $table->index('brandId');
            });
        }

        if (Schema::hasTable('studio_group_shares') && ! Schema::hasColumn('studio_group_shares', 'campaignId')) {
            Schema::table('studio_group_shares', function (Blueprint $table) {
                $table->unsignedBigInteger('campaignId')->nullable()->index(); // null: regular group sharing
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_group_shares') && Schema::hasColumn('studio_group_shares', 'campaignId')) {
            Schema::table('studio_group_shares', function (Blueprint $table) {
                $table->dropIndex(['campaignId']);
                $table->dropColumn('campaignId');
            });
        }
        Schema::dropIfExists('studio_group_campaigns');
    }
};
