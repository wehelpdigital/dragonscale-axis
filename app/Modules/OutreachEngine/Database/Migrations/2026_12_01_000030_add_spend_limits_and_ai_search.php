<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly spending limits, and the AI web search for a lead's contact details.
 *
 * outreach_settings:
 *  - googleMonthlyLimitPhp / aiMonthlyLimitPhp: pesos a calendar month may spend on
 *    Google (Places, Custom Search) and on the AI (tokens and web searches). Null is
 *    no limit. When a month's spend reaches one, that side pauses until the limit is
 *    raised or the month turns over.
 *  - aiWebSearchEnabled: whether "Enrich pending" may send leads to the AI web search.
 *  - aiSearchesPerLead: how many web searches the AI may run for one lead.
 *  - aiSearchModel: the Claude model for that search; null = claude-haiku-5-5, which
 *    found the same details as Sonnet 5.5 and Opus 5.5 in testing at a tenth of the cost.
 *
 * outreach_leads:
 *  - aiSearchStatus: null (never asked), queued, processing, found, not_found, failed.
 *  - aiSearchedAt / aiSearchNote: when it ran and what it found, with its sources.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outreach_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('outreach_settings', 'googleMonthlyLimitPhp')) {
                $table->decimal('googleMonthlyLimitPhp', 12, 2)->nullable();
            }
            if (!Schema::hasColumn('outreach_settings', 'aiMonthlyLimitPhp')) {
                $table->decimal('aiMonthlyLimitPhp', 12, 2)->nullable();
            }
            if (!Schema::hasColumn('outreach_settings', 'aiWebSearchEnabled')) {
                $table->boolean('aiWebSearchEnabled')->default(true);
            }
            if (!Schema::hasColumn('outreach_settings', 'aiSearchesPerLead')) {
                $table->unsignedTinyInteger('aiSearchesPerLead')->default(3);
            }
            if (!Schema::hasColumn('outreach_settings', 'aiSearchModel')) {
                $table->string('aiSearchModel', 120)->nullable();
            }
        });

        Schema::table('outreach_leads', function (Blueprint $table) {
            if (!Schema::hasColumn('outreach_leads', 'aiSearchStatus')) {
                $table->string('aiSearchStatus', 20)->nullable();
                $table->index(['usersId', 'aiSearchStatus'], 'outreach_leads_ai_search_idx');
            }
            if (!Schema::hasColumn('outreach_leads', 'aiSearchedAt')) {
                $table->dateTime('aiSearchedAt')->nullable();
            }
            if (!Schema::hasColumn('outreach_leads', 'aiSearchNote')) {
                $table->text('aiSearchNote')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('outreach_leads', function (Blueprint $table) {
            $table->dropIndex('outreach_leads_ai_search_idx');
            $table->dropColumn(['aiSearchStatus', 'aiSearchedAt', 'aiSearchNote']);
        });

        Schema::table('outreach_settings', function (Blueprint $table) {
            $table->dropColumn(['googleMonthlyLimitPhp', 'aiMonthlyLimitPhp', 'aiWebSearchEnabled', 'aiSearchesPerLead', 'aiSearchModel']);
        });
    }
};
