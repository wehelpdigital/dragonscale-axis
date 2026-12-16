<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * One lead going through one flow: the step it is on and what it is waiting for.
 *
 * activeLeadId = leadId while the run is live (active, approval, needs_you) and NULL once it
 * ended. The column is UNIQUE, so the database itself refuses a second live run for a lead.
 */
class OutreachFlowRun extends BaseModel
{
    protected $table = 'outreach_flow_runs';

    const STATUS_ACTIVE = 'active';
    const STATUS_APPROVAL = 'approval';
    const STATUS_NEEDS_YOU = 'needs_you';
    const STATUS_DONE = 'done';
    const STATUS_STOPPED = 'stopped';

    const ENTRY_NEW = 'new';
    const ENTRY_MOVED = 'moved';

    const LIVE_STATUSES = [self::STATUS_ACTIVE, self::STATUS_APPROVAL, self::STATUS_NEEDS_YOU];

    protected $fillable = [
        'usersId',
        'flowId',
        'leadId',
        'activeLeadId',
        'status',
        'currentNodeId',
        'currentKind',
        'nodeEnteredAt',
        'waitUntil',
        'nextAt',
        'replyId',
        'lastReplyId',
        'sentCount',
        'lastSentAt',
        'steps',
        'attempts',
        'note',
        'endReason',
        'startedAt',
        'finishedAt',
        // new | moved (moved here from the Inbox; it may have had emails from another flow)
        'entry',
        'movedFromRunId',
        'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'flowId' => 'integer',
        'leadId' => 'integer',
        'activeLeadId' => 'integer',
        'replyId' => 'integer',
        'lastReplyId' => 'integer',
        'movedFromRunId' => 'integer',
        'sentCount' => 'integer',
        'steps' => 'integer',
        'attempts' => 'integer',
        'nodeEnteredAt' => 'datetime:Y-m-d H:i:s',
        'waitUntil' => 'datetime:Y-m-d H:i:s',
        'nextAt' => 'datetime:Y-m-d H:i:s',
        'lastSentAt' => 'datetime:Y-m-d H:i:s',
        'startedAt' => 'datetime:Y-m-d H:i:s',
        'finishedAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeLive($query)
    {
        return $query->whereIn('status', self::LIVE_STATUSES);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE_STATUSES, true);
    }

    public function flow()
    {
        return $this->belongsTo(OutreachFlow::class, 'flowId');
    }

    public function lead()
    {
        return $this->belongsTo(OutreachLead::class, 'leadId');
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_ACTIVE => 'In the flow',
            self::STATUS_APPROVAL => 'Waiting for your OK',
            self::STATUS_NEEDS_YOU => 'Needs you',
            self::STATUS_DONE => 'Finished',
            self::STATUS_STOPPED => 'Stopped',
        ];
    }
}
