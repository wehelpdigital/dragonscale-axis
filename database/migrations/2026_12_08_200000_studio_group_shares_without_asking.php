<?php

use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupShares;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Studio, 2026-12-08: the user asked that shares into Facebook groups go out
 * without asking ("no need to ask me for approval, just allow it"). Switches
 * "Let me approve the words first" off for the groups of every admin and
 * releases the group shares already waiting for an OK, with the same time
 * slot and group gap rules as pressing Approve. New admins start with it off
 * too (StudioShareSetting::for). Profile shares are not touched. Guarded, so
 * it is safe on any host, and the switch can be turned back on on the Groups
 * page.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('studio_share_settings') || ! Schema::hasColumn('studio_share_settings', 'groupsReviewFirst')) {
            return;
        }
        foreach (StudioShareSetting::where('delete_status', 'active')->get() as $s) {
            $s->update(['groupsReviewFirst' => false]);
            try {
                StudioGroupShares::approveWaiting($s->fresh());
            } catch (\Throwable $e) {
                report($e); // they still wait in Flows: the deploy goes on
            }
        }
    }

    public function down(): void
    {
        // the switch is the admin's own choice on the Groups page from here on
    }
};
