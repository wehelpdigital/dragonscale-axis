<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-15: Facebook groups ranked by how well sharing to them works
 * (StudioGroupRank). The user: "if the group does not allow your post to be
 * posted, or not much interaction ... automatically rank the groups and
 * prioritize those groups with higher interactions and allows posting. we
 * still need to experiment of course on new groups".
 *
 *  studio_fb_groups       + the score and its parts, the plain-words standing,
 *                           the rank in its company, the rest (until when, why),
 *                           the admin's override (auto | always | never) and
 *                           when the score was last reset
 *  studio_group_shares    + why a share failed (errorCode: cannot_post counts
 *                           against the group) and when a post that went up
 *                           was found gone (removedAt)
 *  studio_share_settings  + groupsExplorePct: the part of each day's group
 *                           shares that goes to groups still being tested
 *
 * Every column is nullable or has a default, so existing rows stay as they
 * are; scores are worked out by studio:run within the hour after deploy.
 * hasColumn guarded, so it is safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_fb_groups') || ! Schema::hasTable('studio_group_shares') || ! Schema::hasTable('studio_share_settings')) {
            return;
        }

        Schema::table('studio_fb_groups', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_fb_groups', 'rankMode')) {
                $table->string('rankMode', 8)->default('auto');               // auto | always | never (the admin's choice)
                $table->decimal('rankScore', 10, 4)->nullable();              // approval × (1 + interactions)
                $table->decimal('rankApproval', 6, 4)->nullable();            // the smoothed chance a share goes up (0-1)
                $table->decimal('rankInteraction', 10, 2)->nullable();        // the smoothed interactions per live share
                $table->unsignedInteger('rankPos')->nullable();               // 1 = best in its company (shareable groups only)
                $table->string('rankStanding', 10)->nullable();               // top | mixed | testing | low | rested
                $table->json('rankStats')->nullable();                        // the counts behind it, for the page
                $table->dateTime('rankAt')->nullable();                       // last worked out
                $table->dateTime('rankResetAt')->nullable();                  // shares before this do not count
                $table->dateTime('restedAt')->nullable();
                $table->dateTime('restedUntil')->nullable();                  // not shared to before this (in the past: back on trial)
                $table->string('restReason', 255)->nullable();
            }
        });

        Schema::table('studio_group_shares', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_group_shares', 'errorCode')) {
                $table->string('errorCode', 40)->nullable();                  // the extension's code when it failed (cannot_post, needs_you, ...)
                $table->dateTime('removedAt')->nullable();                    // went up, later gone from the group
            }
        });

        Schema::table('studio_share_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('studio_share_settings', 'groupsExplorePct')) {
                $table->unsignedTinyInteger('groupsExplorePct')->default(20); // 0-50
            }
        });

        // failures from before this change: "Facebook did not let you post in this group." was a cannot_post
        DB::table('studio_group_shares')->where('status', 'failed')->whereNull('errorCode')
            ->where('lastError', 'like', 'Facebook did not let you post in this group.%')
            ->update(['errorCode' => 'cannot_post']);
    }

    public function down(): void
    {
        $drop = function (string $table, array $columns) {
            if (! Schema::hasTable($table)) {
                return;
            }
            $have = array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c)));
            if ($have) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($have));
            }
        };
        $drop('studio_fb_groups', ['rankMode', 'rankScore', 'rankApproval', 'rankInteraction', 'rankPos', 'rankStanding', 'rankStats', 'rankAt', 'rankResetAt', 'restedAt', 'restedUntil', 'restReason']);
        $drop('studio_group_shares', ['errorCode', 'removedAt']);
        $drop('studio_share_settings', ['groupsExplorePct']);
    }
};
