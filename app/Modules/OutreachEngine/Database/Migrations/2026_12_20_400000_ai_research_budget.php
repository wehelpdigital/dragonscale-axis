<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A budget of its own for the AI research of leads (2026-12-20).
 *
 * The Claude API account gets prepaid credits that renew on a day of the month (the 15th),
 * and the research is what they are for. So it can have its own budget in US dollars, counted
 * from that day to the same day of the next month, apart from the peso limit on the other AI
 * work, which keeps to calendar months.
 *
 * outreach_settings:
 *  - aiResearchBudgetUsd: US dollars the research may use in a cycle. Null = no budget of its
 *    own: the research then counts in the AI limit, as before.
 *  - aiResearchResetDay: the day of the month the cycle starts (1 to 28).
 *
 * outreach_api_usage:
 *  - purpose: '' or 'research'. Part of the day's unique key, so the research and the other AI
 *    work on the same model keep their own rows. Rows metered before this are told apart by
 *    their web searches: only the research runs those.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('outreach_settings', 'aiResearchBudgetUsd')) {
                $table->decimal('aiResearchBudgetUsd', 10, 2)->nullable();
            }
            if (!Schema::hasColumn('outreach_settings', 'aiResearchResetDay')) {
                $table->unsignedTinyInteger('aiResearchResetDay')->default(15);
            }
        });

        if (Schema::hasColumn('outreach_api_usage', 'purpose')) {
            return;
        }

        Schema::table('outreach_api_usage', function (Blueprint $table) {
            $table->string('purpose', 20)->default('');
        });

        // The new key first, so the table is never without one.
        Schema::table('outreach_api_usage', function (Blueprint $table) {
            $table->unique(['usersId', 'usageDate', 'api', 'model', 'purpose', 'isEstimate'], 'outreach_api_usage_purpose_unique');
        });
        Schema::table('outreach_api_usage', function (Blueprint $table) {
            $table->dropUnique('outreach_api_usage_day_unique');
        });

        $searches = DB::table('outreach_api_usage')->where('api', 'ai_web_search')->get(['usersId', 'usageDate', 'model']);

        foreach ($searches as $row) {
            DB::table('outreach_api_usage')
                ->where('api', 'llm')
                ->where('usersId', $row->usersId)
                ->where('usageDate', $row->usageDate)
                ->where('model', $row->model)
                ->where('purpose', '')
                ->update(['purpose' => 'research']);
        }

        DB::table('outreach_api_usage')->where('api', 'ai_web_search')->update(['purpose' => 'research']);
    }

    public function down(): void
    {
        // The two purposes of a day would collide under the old key, so the rows keep the new one.
        Schema::table('outreach_settings', function (Blueprint $table) {
            $table->dropColumn(['aiResearchBudgetUsd', 'aiResearchResetDay']);
        });
    }
};
