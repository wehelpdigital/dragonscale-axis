<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn: what the Chrome extension (1.4.1+) last saw when the admin posted a
 * comment by hand on LinkedIn: the address it went to, LinkedIn's answer, the
 * body's shape (no words in it) and whether the extension could copy it to
 * send its own comments the same way. Shown on LinkedIn > Engage.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('linkedin_settings') && ! Schema::hasColumn('linkedin_settings', 'agentCommentSeen')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->json('agentCommentSeen')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_settings') && Schema::hasColumn('linkedin_settings', 'agentCommentSeen')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->dropColumn('agentCommentSeen');
            });
        }
    }
};
