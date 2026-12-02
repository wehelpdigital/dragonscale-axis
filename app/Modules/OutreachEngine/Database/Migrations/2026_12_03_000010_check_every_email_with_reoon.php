<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-03: "all emails extracted will be processed in Reoon email verifier
 * ... as a step in the email flow. This should be automated." The key is in
 * the environment (REOON_API).
 *
 *   - every Lead Finder account checks emails and sends only to checked ones
 *     (verificationEnabled, requireVerifiedEmail on);
 *   - addresses once marked "skipped" (checking was off) go back in the queue;
 *   - a stored "verdict" that is not one of Reoon's (its error answer,
 *     {"status":"error"}, used to be stored as the verdict "error") is checked again.
 */
return new class extends Migration
{
    private const VERDICTS = ['valid', 'safe', 'invalid', 'disabled', 'disposable', 'inbox_full', 'catch_all', 'role_account', 'spamtrap', 'unknown'];

    public function up(): void
    {
        if (Schema::hasTable('outreach_settings') && Schema::hasColumn('outreach_settings', 'verificationEnabled')) {
            DB::table('outreach_settings')->update(['verificationEnabled' => true, 'requireVerifiedEmail' => true]);
        }

        if (! Schema::hasTable('outreach_leads') || ! Schema::hasColumn('outreach_leads', 'verificationStatus')) {
            return;
        }

        $again = ['verificationStatus' => 'pending', 'verificationAttempts' => 0, 'verificationError' => null, 'verificationResult' => null, 'isEmailValid' => false, 'verifiedAt' => null];

        DB::table('outreach_leads')->where('verificationStatus', 'skipped')
            ->whereNotNull('email')->where('email', '!=', '')
            ->update($again);

        DB::table('outreach_leads')->where('verificationStatus', 'verified')
            ->whereNotNull('verificationResult')->whereNotIn('verificationResult', self::VERDICTS)
            ->update($again);
    }

    public function down(): void
    {
        // Nothing to undo: checking more addresses never loses data.
    }
};
