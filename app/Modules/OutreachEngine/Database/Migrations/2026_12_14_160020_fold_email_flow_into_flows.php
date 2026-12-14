<?php

use App\Modules\OutreachEngine\Services\Flows\EmailFlowConversion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Lead Finder's Email Flow moves into Flows (data only; no table or column is added or
 * dropped). Each account's sequence becomes the flow "Email Flow" (ON when the old Email
 * Flow was sending), and every lead it already emailed carries on in that flow at the
 * matching step: the next email goes when the old Email Flow would have sent it, the
 * emails stay in one thread, and nobody gets an email twice or misses one.
 * Replied / bounced / unsubscribed / failed leads get a finished run.
 *
 * From this release outreach:process-queue sends flow emails only. See
 * App\Modules\OutreachEngine\Services\Flows\EmailFlowConversion for the rules.
 *
 * Safe to run twice (a lead with a flow run is never converted again). down() leaves the
 * data: the old sender is gone from the code, so undoing it would stop those leads.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!EmailFlowConversion::tablesReady()) {
            return;
        }

        foreach ((new EmailFlowConversion())->run() as $account) {
            Log::info('[OutreachEngine] Email Flow moved into Flows', $account);
        }
    }

    public function down(): void
    {
        // Data only, and the old sender no longer exists: nothing to undo.
    }
};
