<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn campaigns (2026-12-02): "i think its better to create a good
 * introduction that is personalized like i like your this or that using ai for
 * each user to connect." inviteAi: the AI writes each connect note for the
 * person (LinkedinAi::inviteNote, written ahead by linkedin:run). Campaigns
 * that had no saved note now get the AI's; one with a saved note keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_campaigns')) {
            return;
        }
        if (! Schema::hasColumn('linkedin_campaigns', 'inviteAi')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->boolean('inviteAi')->default(false)->after('inviteTemplateId');
            });
            DB::table('linkedin_campaigns')->whereNull('inviteTemplateId')->update(['inviteAi' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_campaigns') && Schema::hasColumn('linkedin_campaigns', 'inviteAi')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->dropColumn('inviteAi');
            });
        }
    }
};
