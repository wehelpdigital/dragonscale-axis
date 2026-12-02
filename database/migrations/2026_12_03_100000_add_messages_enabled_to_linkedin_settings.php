<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LinkedIn: a "Messages" switch (LinkedIn > Settings > What runs). Off, nobody
 * is messaged: no welcome message after someone accepts, no follow-up and no
 * DM to people who comment; connect requests, comment replies and Engage go
 * on. On 2026-12-03 the admin asked to stop the messages until they rewrite
 * them, so every existing row starts switched OFF; new rows default to on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('linkedin_settings') && ! Schema::hasColumn('linkedin_settings', 'messagesEnabled')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->boolean('messagesEnabled')->default(true);
            });
            DB::table('linkedin_settings')->update(['messagesEnabled' => false]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('linkedin_settings') && Schema::hasColumn('linkedin_settings', 'messagesEnabled')) {
            Schema::table('linkedin_settings', function (Blueprint $table) {
                $table->dropColumn('messagesEnabled');
            });
        }
    }
};
