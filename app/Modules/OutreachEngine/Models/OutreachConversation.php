<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Schema;

/**
 * One conversation in the Mailbox's Inbox (Lead Finder's Inbox until 2026-12-23): a lead the owner now answers by hand, in one
 * mailbox ('main' or 'c{companyId}'). A flow's "Hand over to me" step opens it, and so does
 * a reply the flow does not handle (the flow stopped) or a reply after the flow ended.
 *
 * status: open (to answer), done (put away; a new reply opens it again), moved (the lead
 * went into another flow from here: movedToFlowId / movedRunId).
 *
 * As in a mailbox (2026-12-17): folderId (one of the owner's folders), starred, trashedAt
 * (in the Trash: hidden from every other view until restored; a new reply brings it back).
 *
 * module (2026-12-23): the module that put it in the Inbox (Services/Inbox/MailboxInbox):
 * 'lead_finder', 'mailbox' (opened by the Mailbox itself), or a later module's key. Null on
 * rows from before; moduleKey() reads those.
 */
class OutreachConversation extends BaseModel
{
    protected $table = 'outreach_conversations';

    const STATUS_OPEN = 'open';
    const STATUS_DONE = 'done';
    const STATUS_MOVED = 'moved';

    const SOURCE_HANDOFF = 'handoff';
    const SOURCE_REPLY = 'reply';
    const SOURCE_SKIP = 'skip';
    const SOURCE_MANUAL = 'manual';
    const SOURCE_COMPOSED = 'composed';  // the owner wrote them a new email from the Inbox

    protected $fillable = [
        'usersId', 'leadId', 'companyId', 'mailbox', 'status', 'folderId', 'starred', 'source', 'module', 'flowId', 'runId', 'note',
        'handedAt', 'lastMessageAt', 'movedToFlowId', 'movedRunId', 'movedAt', 'doneAt', 'trashedAt', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'leadId' => 'integer',
        'companyId' => 'integer',
        'flowId' => 'integer',
        'runId' => 'integer',
        'movedToFlowId' => 'integer',
        'movedRunId' => 'integer',
        'folderId' => 'integer',
        'starred' => 'boolean',
        'trashedAt' => 'datetime:Y-m-d H:i:s',
        'handedAt' => 'datetime:Y-m-d H:i:s',
        'lastMessageAt' => 'datetime:Y-m-d H:i:s',
        'movedAt' => 'datetime:Y-m-d H:i:s',
        'doneAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected static ?bool $tableExists = null;
    protected static ?bool $hasModuleColumn = null;

    /** Whether outreach_conversations.module is there yet (migration 2026_12_23_910000). */
    public static function hasModuleColumn(): bool
    {
        if (self::$hasModuleColumn === null) {
            try {
                self::$hasModuleColumn = self::tableExists() && Schema::hasColumn('outreach_conversations', 'module');
            } catch (\Throwable $e) {
                self::$hasModuleColumn = false;
            }
        }

        return self::$hasModuleColumn;
    }

    /** The module that put it in: its own column, else (rows from before) Lead Finder for a flow's, the Mailbox for the rest. */
    public function moduleKey(): string
    {
        $module = (string) ($this->attributes['module'] ?? '');

        if ($module !== '') {
            return $module;
        }

        return $this->flowId ? \App\Modules\OutreachEngine\Services\Inbox\MailboxInbox::MODULE_LEAD_FINDER
            : \App\Modules\OutreachEngine\Services\Inbox\MailboxInbox::MODULE_MAILBOX;
    }

    public static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('outreach_conversations');
            } catch (\Throwable $e) {
                self::$tableExists = false;
            }
        }

        return self::$tableExists;
    }

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public static function sourceLabels(): array
    {
        return [
            self::SOURCE_HANDOFF => 'Handed to you',
            self::SOURCE_REPLY => 'Replied',
            self::SOURCE_SKIP => 'You took it over',
            self::SOURCE_MANUAL => 'Opened by you',
            self::SOURCE_COMPOSED => 'Written by you',
        ];
    }
}
