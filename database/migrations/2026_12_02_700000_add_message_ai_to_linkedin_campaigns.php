<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn campaigns (2026-12-02): "yes add the ai welcome message".
 * messageAi: the AI writes the first message to each person who accepted
 * (LinkedinAi::welcomeMessage, written ahead by linkedin:run into the
 * prospect's welcomeDraft). Campaigns with no saved message now get the AI's;
 * one with a saved message keeps it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('linkedin_campaigns') && ! Schema::hasColumn('linkedin_campaigns', 'messageAi')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->boolean('messageAi')->default(false)->after('messageTemplateId');
            });
            DB::table('linkedin_campaigns')->whereNull('messageTemplateId')->update(['messageAi' => true]);
        }
        if (Schema::hasTable('linkedin_prospects') && ! Schema::hasColumn('linkedin_prospects', 'welcomeDraft')) {
            Schema::table('linkedin_prospects', function (Blueprint $table) {
                $table->text('welcomeDraft')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_campaigns') && Schema::hasColumn('linkedin_campaigns', 'messageAi')) {
            Schema::table('linkedin_campaigns', function (Blueprint $table) {
                $table->dropColumn('messageAi');
            });
        }
        if (Schema::hasTable('linkedin_prospects') && Schema::hasColumn('linkedin_prospects', 'welcomeDraft')) {
            Schema::table('linkedin_prospects', function (Blueprint $table) {
                $table->dropColumn('welcomeDraft');
            });
        }
    }
};
