<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Page growth (2026-12-09: "see the history of performance of each
 * page, its engagement, likes, followers"): one row a day for each connected
 * account (Facebook Page, Instagram, YouTube, TikTok, X), read from its
 * platform by studio:run. Totals (followers, page likes, posts, all-time views)
 * are as read on statDate; the day numbers (views, reach, engagements) are for
 * insightsDate, the full day before, where the platform gives them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_account_stats')) {
            return;
        }
        Schema::create('studio_account_stats', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usersId')->nullable()->comment('who connected the account');
            $table->unsignedBigInteger('accountId');
            $table->unsignedBigInteger('brandId')->nullable();
            $table->string('platform', 20);
            $table->date('statDate');
            $table->unsignedBigInteger('followers')->nullable()->comment('followers / subscribers');
            $table->unsignedBigInteger('pageLikes')->nullable()->comment('Facebook Page likes; TikTok likes received');
            $table->unsignedBigInteger('following')->nullable();
            $table->unsignedBigInteger('posts')->nullable()->comment('posts / videos on the account, all time');
            $table->unsignedBigInteger('totalViews')->nullable()->comment('YouTube channel views, all time');
            $table->date('insightsDate')->nullable()->comment('the day the three numbers below are for');
            $table->unsignedBigInteger('dayViews')->nullable();
            $table->unsignedBigInteger('dayReach')->nullable();
            $table->unsignedBigInteger('dayEngagements')->nullable();
            $table->string('note', 300)->nullable()->comment('why something could not be read');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('readAt')->nullable();
            $table->dateTime('nextTryAt')->nullable();
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();

            $table->unique(['accountId', 'statDate']);
            $table->index('statDate');
            $table->index('brandId');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_account_stats');
    }
};
