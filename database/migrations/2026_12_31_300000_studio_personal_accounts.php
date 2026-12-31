<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio > Settings' "Personal account" (2026-12-31, the owner: "if someone logs in like a different
 * admin user ... she should be able to connect her own account in linkedin and facebook instead of
 * John Tugare (so maybe instead of John Tugare in the settings, let's rename that to personal account)").
 *
 *  - studio_brands.ownerId: the admin whose own profiles a personal brand posts on (null: a company,
 *    shared by every admin). Each admin sees the companies and their own personal account only.
 *  - The John Tugare brand becomes the personal account of the admin who has it now: the one signed in
 *    as admin@themesbrand.com (the app's first admin), else the one who connected its Facebook profile,
 *    else the first admin.
 *  - Studio > My writing's learned notes were one set for everyone: they become that admin's, and every
 *    other admin with writing of their own has theirs learned on the next AI run.
 */
return new class extends Migration
{
    private const VOICE = ['notes', 'notesAt', 'notesFrom', 'stale', 'commentNotes', 'commentNotesAt', 'commentNotesFrom', 'commentStale'];

    public function up(): void
    {
        if (! Schema::hasTable('studio_brands')) {
            return;
        }
        if (! Schema::hasColumn('studio_brands', 'ownerId')) {
            Schema::table('studio_brands', function (Blueprint $t) {
                $t->unsignedBigInteger('ownerId')->nullable()->index();
            });
        }
        $owner = $this->mainAdmin();
        if (! $owner) {
            return;
        }
        $keys = (array) config('studio.brand_platforms.personal_keys', ['johntugare']);
        DB::table('studio_brands')->whereIn('brandKey', $keys)->whereNull('ownerId')->update(['ownerId' => $owner]);

        if (! Schema::hasTable('studio_settings')) {
            return;
        }
        $now = now('Asia/Manila')->format('Y-m-d H:i:s');
        foreach (self::VOICE as $name) {
            $value = DB::table('studio_settings')->where('settingKey', 'voice.' . $name)->value('settingValue');
            $mine = 'voice.' . $name . '.u' . $owner;
            if ($value === null || $value === '' || DB::table('studio_settings')->where('settingKey', $mine)->exists()) {
                continue;
            }
            DB::table('studio_settings')->insert(['settingKey' => $mine, 'settingValue' => $value, 'isSecret' => false, 'created_at' => $now, 'updated_at' => $now]);
        }
        if (! Schema::hasTable('studio_voice_samples')) {
            return;
        }
        // the other admins' own writing: learned on the next AI run, as theirs
        $others = DB::table('studio_voice_samples')->where('delete_status', 'active')->where('usersId', '!=', $owner)
            ->select('usersId', DB::raw("max(case when source = 'comment' then 1 else 0 end) as replies"), DB::raw("max(case when source = 'comment' then 0 else 1 end) as posts"))
            ->groupBy('usersId')->get();
        foreach ($others as $o) {
            foreach (array_filter(['stale' => (int) $o->posts, 'commentStale' => (int) $o->replies]) as $name => $_) {
                $key = 'voice.' . $name . '.u' . (int) $o->usersId;
                if (! DB::table('studio_settings')->where('settingKey', $key)->exists()) {
                    DB::table('studio_settings')->insert(['settingKey' => $key, 'settingValue' => '1', 'isSecret' => false, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('studio_brands') && Schema::hasColumn('studio_brands', 'ownerId')) {
            Schema::table('studio_brands', function (Blueprint $t) {
                $t->dropIndex(['ownerId']);
                $t->dropColumn('ownerId');
            });
        }
    }

    private function mainAdmin(): ?int
    {
        if (! Schema::hasTable('users')) {
            return null;
        }
        $id = DB::table('users')->where('email', 'admin@themesbrand.com')->value('id');
        if (! $id && Schema::hasTable('studio_accounts')) {
            $keys = (array) config('studio.brand_platforms.personal_keys', ['johntugare']);
            $id = DB::table('studio_accounts as a')->join('studio_brands as b', 'b.id', '=', 'a.brandId')
                ->whereIn('b.brandKey', $keys)->where('a.platform', 'fbprofile')->where('a.delete_status', 'active')
                ->whereNotNull('a.usersId')->orderBy('a.id')->value('a.usersId');
        }

        return $id ? (int) $id : (($min = DB::table('users')->min('id')) ? (int) $min : null);
    }
};
