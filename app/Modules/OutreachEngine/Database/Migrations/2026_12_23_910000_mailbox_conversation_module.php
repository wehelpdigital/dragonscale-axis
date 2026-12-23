<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Mailbox is its own module (2026-12-23): every module can hand a conversation over to the
 * one Inbox (Services/Inbox/MailboxInbox::handOver), so a conversation says which one did.
 *
 * outreach_conversations:
 *  - module: the key of the module that handed it over ('lead_finder', or a later module's own,
 *    such as 'touristguide'); 'mailbox' for the ones the Mailbox opened itself (a new email
 *    written in the Inbox, mail from a new sender taken in). Null on the rows from before:
 *    those with a flowId read as Lead Finder's, the rest as the Mailbox's
 *    (OutreachConversation::moduleKey()). Nothing is copied or moved.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_conversations') || Schema::hasColumn('outreach_conversations', 'module')) {
            return;
        }

        Schema::table('outreach_conversations', function (Blueprint $table) {
            $table->string('module', 40)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_conversations') && Schema::hasColumn('outreach_conversations', 'module')) {
            Schema::table('outreach_conversations', function (Blueprint $table) {
                $table->dropColumn('module');
            });
        }
    }
};
