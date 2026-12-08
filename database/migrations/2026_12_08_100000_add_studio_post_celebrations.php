<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-08: the Post library's "PH celebrations" pillar, one
 * ready-made post per Philippine holiday, festival and season for each
 * company, and the celebration a post is for (studio_library_posts.occasion,
 * a key of config studio.library.occasions), so the page can show when it
 * next falls. Guarded, so it is safe on any host.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_post_pillars') && ! DB::table('studio_post_pillars')->where('pillarKey', 'ph_celebrations')->exists()) {
            $now = now('Asia/Manila');
            DB::table('studio_post_pillars')->insert([
                'pillarKey' => 'ph_celebrations',
                'name' => 'PH celebrations',
                'description' => 'A post for each Philippine holiday, festival and season.',
                'icon' => 'bx-party',
                'color' => '#fd7e14',
                'sortOrder' => (int) DB::table('studio_post_pillars')->max('sortOrder') + 1,
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (Schema::hasTable('studio_library_posts') && ! Schema::hasColumn('studio_library_posts', 'occasion')) {
            Schema::table('studio_library_posts', function (Blueprint $table) {
                $table->string('occasion', 30)->nullable()->after('seedKey'); // a key of config studio.library.occasions
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_library_posts') && Schema::hasColumn('studio_library_posts', 'occasion')) {
            Schema::table('studio_library_posts', function (Blueprint $table) {
                $table->dropColumn('occasion');
            });
        }
        if (Schema::hasTable('studio_post_pillars')) {
            DB::table('studio_post_pillars')->where('pillarKey', 'ph_celebrations')->whereNull('usersId')->delete();
        }
    }
};
