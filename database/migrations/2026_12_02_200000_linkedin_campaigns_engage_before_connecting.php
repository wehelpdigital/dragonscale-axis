<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn (2026-12-02): "even if not yet connected, i should be able to auto
 * comment on my prospects." Campaigns set to comment only "Once connected"
 * (engageMode after) now comment before and after connecting (both). Off and
 * "Before connecting" are left as chosen. New campaigns start on both (the
 * campaign form).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('linkedin_campaigns') || ! Schema::hasColumn('linkedin_campaigns', 'engageMode')) {
            return;
        }
        DB::table('linkedin_campaigns')->where('engageMode', 'after')->update(['engageMode' => 'both']);
    }

    public function down(): void
    {
        // Which campaigns were "Once connected" is not kept; nothing to undo.
    }
};
