<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Migrations\Migration;

/**
 * 2026-12-09, the user: "it should be posted for linkedin in my own profile
 * account regardless of the company. only fb pages, ig pages, youtube,
 * tiktok, and reddit it differs." So every company posts to LinkedIn on the
 * admin's own profile (`linkedin`, oneForAll in config), and the companies'
 * LinkedIn Pages (`linkedin_page`) are turned off (driver kept, like X).
 *
 *   - a company whose own list (studio_brands.platforms) has linkedin_page
 *     gets linkedin instead (null lists follow the new config defaults);
 *   - LinkedIn Page posts still waiting are canceled (said why), not deleted;
 *   - the LinkedIn profile already connected (the newest) is put on every
 *     company that posts to LinkedIn and has no LinkedIn account yet: the same
 *     sign-in, a row per company (the token is copied as it is, encrypted).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_brands') || ! Schema::hasColumn('studio_brands', 'platforms')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');

        foreach (DB::table('studio_brands')->whereNotNull('platforms')->get(['id', 'platforms']) as $b) {
            $list = json_decode((string) $b->platforms, true);
            if (is_array($list) && in_array('linkedin_page', $list, true)) {
                $list = array_values(array_unique(array_map(fn ($p) => $p === 'linkedin_page' ? 'linkedin' : $p, $list)));
                DB::table('studio_brands')->where('id', $b->id)->update(['platforms' => json_encode($list), 'updated_at' => $now]);
            }
        }

        if (Schema::hasTable('studio_post_targets')) {
            $posts = DB::table('studio_post_targets')->where('platform', 'linkedin_page')->whereIn('status', ['scheduled', 'draft'])->pluck('postId')->unique()->all();
            DB::table('studio_post_targets')->where('platform', 'linkedin_page')->whereIn('status', ['scheduled', 'draft'])
                ->update(['status' => 'canceled', 'lastError' => 'LinkedIn Pages are turned off in Studio (2026-12-09): LinkedIn posts go on your own profile, so this was not posted.', 'updated_at' => $now]);
            if ($posts && Schema::hasTable('studio_posts')) {
                DB::table('studio_posts')->whereIn('id', $posts)->whereIn('status', ['scheduled', 'draft'])
                    ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('studio_post_targets')->whereColumn('studio_post_targets.postId', 'studio_posts.id')
                        ->where('studio_post_targets.delete_status', 'active')->where('studio_post_targets.status', '!=', 'canceled'))
                    ->update(['status' => 'canceled', 'updated_at' => $now]);
            }
        }

        if (! Schema::hasTable('studio_accounts')) {
            return;
        }
        $profile = DB::table('studio_accounts')->where('platform', 'linkedin')->where('delete_status', 'active')
            ->orderByRaw("case when status = 'connected' then 0 else 1 end")->orderByDesc('connectedAt')->orderByDesc('id')->first();
        if (! $profile) {
            return;
        }
        $defaults = (array) config('studio.brand_platforms', []);
        foreach (DB::table('studio_brands')->where('delete_status', 'active')->get(['id', 'brandKey', 'platforms']) as $b) {
            $list = $b->platforms !== null ? json_decode((string) $b->platforms, true)
                : (in_array($b->brandKey, (array) ($defaults['personal_keys'] ?? []), true) ? ($defaults['personal'] ?? []) : ($defaults['company'] ?? []));
            if (! is_array($list) || ! in_array('linkedin', $list, true)
                || DB::table('studio_accounts')->where('brandId', $b->id)->where('platform', 'linkedin')->where('delete_status', 'active')->exists()) {
                continue;
            }
            $row = (array) $profile;
            unset($row['id']);
            DB::table('studio_accounts')->insert(array_merge($row, ['brandId' => $b->id, 'lastUsedAt' => null, 'created_at' => $now, 'updated_at' => $now]));
        }
    }

    public function down(): void
    {
        // the companies' lists and the copied sign-ins are kept
    }
};
