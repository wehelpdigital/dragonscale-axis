<?php

use App\Models\StudioBrand;
use App\Services\Studio\Platforms\StudioPlatforms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio (2026-12-31, the user: "make company LinkedIn posts go to each admin's own profile"). The LinkedIn
 * profile (config oneForAll) was one profile for every company: the first admin's. Now each admin's own is
 * copied on every company (StudioPlatforms::shareAccount, a row per company and admin), and each admin's
 * composer shows only theirs (StudioAccount::usableBy). Here, once:
 *
 * - a profile on a personal account with an owner is that admin's: it and its copies on the companies get the
 *   owner's usersId (it was the usersId of whoever pressed Connect);
 * - every admin's profile goes on the companies that post to LinkedIn where that admin has none yet (another
 *   admin's profile connected on their personal account since this morning stayed there);
 * - a post not sent yet whose LinkedIn is another admin's copy moves to its maker's own copy of that company,
 *   when they have one (the others are left as they were made).
 *
 * No table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_accounts') || ! Schema::hasTable('studio_brands') || ! Schema::hasColumn('studio_brands', 'ownerId')) {
            return;
        }
        StudioBrand::forgetOwners();
        $platforms = StudioPlatforms::oneForAllPlatforms();
        if (! $platforms) {
            return;
        }

        // 1. the profile on a personal account is its owner's, and so are its copies
        $rows = DB::table('studio_accounts as a')->join('studio_brands as b', 'b.id', '=', 'a.brandId')
            ->where('a.delete_status', 'active')->whereIn('a.platform', $platforms)->whereNotNull('b.ownerId')
            ->where(fn ($q) => $q->whereNull('a.usersId')->orWhereColumn('a.usersId', '!=', 'b.ownerId'))
            ->get(['a.id', 'a.platform', 'a.externalId', 'a.usersId', 'b.ownerId']);
        foreach ($rows as $r) {
            DB::table('studio_accounts')->where('delete_status', 'active')->where('platform', $r->platform)->where('externalId', $r->externalId)
                ->where(fn ($q) => $r->usersId === null ? $q->whereNull('usersId') : $q->where('usersId', $r->usersId))
                ->update(['usersId' => (int) $r->ownerId]);
        }

        // 2. every admin's profile on every company that posts to LinkedIn
        foreach (StudioBrand::active()->get() as $brand) {
            try {
                StudioPlatforms::shareTo($brand);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // 3. posts not sent yet go on their maker's own profile
        if (! Schema::hasTable('studio_post_targets') || ! Schema::hasTable('studio_posts')) {
            return;
        }
        $pending = DB::table('studio_post_targets as t')->join('studio_posts as p', 'p.id', '=', 't.postId')->join('studio_accounts as a', 'a.id', '=', 't.accountId')
            ->where('t.delete_status', 'active')->whereIn('t.status', ['draft', 'scheduled', 'failed'])->whereIn('a.platform', $platforms)
            ->whereColumn('p.usersId', '!=', 'a.usersId')
            ->get(['t.id', 'a.brandId', 'a.platform', 'p.usersId']);
        foreach ($pending as $t) {
            $own = DB::table('studio_accounts')->where('delete_status', 'active')->where('brandId', $t->brandId)->where('platform', $t->platform)
                ->where('usersId', $t->usersId)->orderByRaw("case when status = 'connected' then 0 else 1 end")->orderByDesc('id')->value('id');
            if ($own) {
                DB::table('studio_post_targets')->where('id', $t->id)->update(['accountId' => (int) $own]);
            }
        }
    }

    public function down(): void
    {
        // the copies and the owners stay: StudioAccount::usableBy keeps working either way
    }
};
