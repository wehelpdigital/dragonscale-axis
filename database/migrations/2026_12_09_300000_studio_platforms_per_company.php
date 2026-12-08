<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-09, the user: John Tugare is "more of a personal profile ... posting
 * should be in my personal Facebook, IG, and LinkedIn. No need for YouTube and
 * TikTok and X", companies also get Pinterest and Reddit, and "remove X or
 * twitter on all".
 *
 * studio_brands.platforms: the platforms a company posts to (null = the
 * defaults in config('studio.brand_platforms')). John Tugare is set to its
 * personal list; the others keep null (the company list).
 *
 * X is turned off: its scheduled posts are canceled (said why), not deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('studio_brands') && ! Schema::hasColumn('studio_brands', 'platforms')) {
            Schema::table('studio_brands', function (Blueprint $table) {
                $table->json('platforms')->nullable()->after('defaultHashtags');
            });
            DB::table('studio_brands')->where('brandKey', 'johntugare')->whereNull('platforms')
                ->update(['platforms' => json_encode(['fbprofile', 'instagram', 'linkedin'])]);
        }

        if (Schema::hasTable('studio_post_targets')) {
            $now = now('Asia/Manila')->format('Y-m-d H:i:s');
            $posts = DB::table('studio_post_targets')->where('platform', 'x')->whereIn('status', ['scheduled', 'draft'])->pluck('postId')->unique()->all();
            DB::table('studio_post_targets')->where('platform', 'x')->whereIn('status', ['scheduled', 'draft'])
                ->update(['status' => 'canceled', 'lastError' => 'X is turned off in Studio (2026-12-09), so this was not posted.', 'updated_at' => $now]);
            // a post that was only going to X is canceled too
            if ($posts && Schema::hasTable('studio_posts')) {
                DB::table('studio_posts')->whereIn('id', $posts)->whereIn('status', ['scheduled', 'draft'])
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('studio_post_targets')->whereColumn('studio_post_targets.postId', 'studio_posts.id')
                        ->where('studio_post_targets.delete_status', 'active')->where('studio_post_targets.status', '!=', 'canceled'))
                    ->update(['status' => 'canceled', 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_brands') && Schema::hasColumn('studio_brands', 'platforms')) {
            Schema::table('studio_brands', function (Blueprint $table) {
                $table->dropColumn('platforms');
            });
        }
    }
};
