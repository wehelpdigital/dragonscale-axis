<?php

use App\Modules\OutreachEngine\Services\Inbox\DmarcReports;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder Inbox (2026-12-20): DMARC reports go to the Trash and count nowhere. New ones do from
 * now on (InboundProcessor); this moves the ones that came in before. Nothing is deleted: every
 * email stays and can be restored from the Trash.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['outreach_inbound_messages', 'outreach_conversations', 'outreach_leads', 'outreach_email_logs'] as $table) {
            if (!Schema::hasTable($table)) {
                return;
            }
        }
        if (!Schema::hasColumn('outreach_conversations', 'trashedAt')) {
            return;
        }

        try {
            $moved = DmarcReports::sweep();
            if ($moved) {
                Log::info('[OutreachEngine] ' . $moved . ' DMARC report(s) moved to the Inbox\'s Trash.');
            }
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Moving the DMARC reports to the Trash failed: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        // the reports stay in the Trash
    }
};
