<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Schema;

/**
 * One conversation in the Lead Finder Inbox: a lead the owner now answers by hand, in one
 * mailbox ('main' or 'c{companyId}'). A flow's "Hand over to me" step opens it, and so does
 * a reply the flow does not handle (the flow stopped) or a reply after the flow ended.
 *
 * status: open (to answer), done (put away; a new reply opens it again), moved (the lead
 * went into another flow from here: movedToFlowId / movedRunId).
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

    protected $fillable = [
        'usersId', 'leadId', 'companyId', 'mailbox', 'status', 'source', 'flowId', 'runId', 'note',
        'handedAt', 'lastMessageAt', 'movedToFlowId', 'movedRunId', 'movedAt', 'doneAt', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'leadId' => 'integer',
        'companyId' => 'integer',
        'flowId' => 'integer',
        'runId' => 'integer',
        'movedToFlowId' => 'integer',
        'movedRunId' => 'integer',
        'handedAt' => 'datetime:Y-m-d H:i:s',
        'lastMessageAt' => 'datetime:Y-m-d H:i:s',
        'movedAt' => 'datetime:Y-m-d H:i:s',
        'doneAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected static ?bool $tableExists = null;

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
        ];
    }
}
