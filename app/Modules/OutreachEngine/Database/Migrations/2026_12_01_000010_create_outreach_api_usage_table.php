<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Lead Finder has spent on paid APIs: one row per user, day, API and model.
 *
 * A daily roll-up rather than a row per call: a province sweep makes thousands of
 * Places requests, and every question the dashboard asks (this month, all time,
 * free allowance left) is answered by day-level counts. Rows are bumped in place
 * with an upsert, so two cron ticks writing at once both land.
 *
 * Only raw units are stored (calls and tokens), never money. ApiPricing turns
 * them into dollars when the page is drawn, so a price correction fixes the
 * whole history and the free allowances (per month for Places, per day for
 * Custom Search) can be applied over the right window.
 *
 * isEstimate marks rows rebuilt from leads and grid cells for the time before
 * this meter existed (see the backfill migration that follows); metered rows
 * keep false. It is part of the unique key so the two never merge.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outreach_api_usage')) {
            return;
        }

        Schema::create('outreach_api_usage', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('usersId');
            $table->date('usageDate');                         // Asia/Manila day
            $table->string('api', 40);                         // places_text_search, custom_search, llm, email_verify
            $table->string('model', 120)->default('');         // the LLM's model id; '' for the others
            $table->boolean('isEstimate')->default(false);
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedBigInteger('inputTokens')->default(0);
            $table->unsignedBigInteger('outputTokens')->default(0);
            $table->enum('delete_status', ['active', 'deleted'])->default('active');
            $table->timestamps();

            $table->unique(['usersId', 'usageDate', 'api', 'model', 'isEstimate'], 'outreach_api_usage_day_unique');
            $table->index(['usersId', 'usageDate'], 'outreach_api_usage_user_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outreach_api_usage');
    }
};
