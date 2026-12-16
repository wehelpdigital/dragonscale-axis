<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead Finder Inbox as a mailbox (2026-12-17).
 *
 *  - outreach_inbox_folders: the owner's own folders (name, colour, order) to file
 *    conversations in.
 *  - outreach_conversations: folderId (its folder, null = none), starred, trashedAt (in the
 *    Trash since then; restorable, "delete forever" sets delete_status).
 *  - outreach_inbound_messages, for what is sent from the Inbox: outKind (reply | new |
 *    forward), toEmail (the address a forward went to; null = the lead), ccEmails.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('outreach_inbox_folders')) {
            Schema::create('outreach_inbox_folders', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('usersId')->index();
                $table->string('name', 60);
                $table->string('color', 7)->default('#556ee6');
                $table->unsignedInteger('sortOrder')->default(0);
                $table->enum('delete_status', ['active', 'deleted'])->default('active');
                $table->timestamps();
            });
        }

        if (Schema::hasTable('outreach_conversations')) {
            Schema::table('outreach_conversations', function (Blueprint $table) {
                if (!Schema::hasColumn('outreach_conversations', 'folderId')) {
                    $table->unsignedBigInteger('folderId')->nullable()->after('status');
                    $table->index(['usersId', 'folderId'], 'outreach_conversations_folder_idx');
                }
                if (!Schema::hasColumn('outreach_conversations', 'starred')) {
                    $table->boolean('starred')->default(false)->after('folderId');
                }
                if (!Schema::hasColumn('outreach_conversations', 'trashedAt')) {
                    $table->dateTime('trashedAt')->nullable()->after('doneAt');
                }
            });
        }

        if (Schema::hasTable('outreach_inbound_messages')) {
            Schema::table('outreach_inbound_messages', function (Blueprint $table) {
                if (!Schema::hasColumn('outreach_inbound_messages', 'outKind')) {
                    $table->string('outKind', 10)->nullable()->after('direction');
                }
                if (!Schema::hasColumn('outreach_inbound_messages', 'toEmail')) {
                    $table->string('toEmail', 255)->nullable()->after('senderName');
                }
                if (!Schema::hasColumn('outreach_inbound_messages', 'ccEmails')) {
                    $table->string('ccEmails', 1000)->nullable()->after('toEmail');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_inbound_messages')) {
            Schema::table('outreach_inbound_messages', function (Blueprint $table) {
                foreach (['outKind', 'toEmail', 'ccEmails'] as $column) {
                    if (Schema::hasColumn('outreach_inbound_messages', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('outreach_conversations')) {
            Schema::table('outreach_conversations', function (Blueprint $table) {
                if (Schema::hasColumn('outreach_conversations', 'folderId')) {
                    $table->dropIndex('outreach_conversations_folder_idx');
                    $table->dropColumn('folderId');
                }
                foreach (['starred', 'trashedAt'] as $column) {
                    if (Schema::hasColumn('outreach_conversations', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        Schema::dropIfExists('outreach_inbox_folders');
    }
};
