<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-08: a group share came out without the Page post's photo, and
 * the user asked to "turn off the custom link and directly share the post from
 * the page". Switches "Add a tracked link" off for the group shares of every
 * admin (new admins start with it off: StudioShareSetting::for); words already
 * written with the link go out without it (StudioGroupShares::withoutLink when
 * handed to the extension). Extension 1.3.0 shares with Facebook's own Share
 * button on the Page post. The switch can be turned back on on the Groups page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_share_settings') || ! Schema::hasColumn('studio_share_settings', 'groupsLink')) {
            return;
        }
        DB::table('studio_share_settings')->update(['groupsLink' => false]);
    }

    public function down(): void
    {
        // the switch is the admin's own choice on the Groups page from here on
    }
};
