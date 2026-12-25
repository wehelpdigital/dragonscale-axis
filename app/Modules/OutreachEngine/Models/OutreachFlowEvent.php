<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * One thing that happened to a lead in a flow: the per-lead timeline, the numbers per
 * step (how many passed, branch counts) and the "Notify me" list (type notify, seenAt).
 */
class OutreachFlowEvent extends BaseModel
{
    protected $table = 'outreach_flow_events';

    const TYPE_ENTER = 'enter';
    const TYPE_STEP = 'step';
    const TYPE_SENT = 'sent';
    const TYPE_WAIT = 'wait';
    const TYPE_REPLY = 'reply';
    const TYPE_BRANCH = 'branch';
    const TYPE_DRAFT = 'draft';
    const TYPE_APPROVED = 'approved';
    const TYPE_SKIPPED = 'skipped';
    const TYPE_MARK = 'mark';
    const TYPE_NOTIFY = 'notify';
    const TYPE_BLOCKED = 'blocked';
    const TYPE_ERROR = 'error';
    const TYPE_END = 'end';
    /** The lead's email client loaded the picture in a flow email (the first time only). */
    const TYPE_OPENED = 'opened';
    /** The owner moved the lead to another step of the flow (2026-12-25). */
    const TYPE_MOVED = 'moved';

    protected $fillable = [
        'usersId',
        'flowId',
        'runId',
        'leadId',
        'nodeId',
        'kind',
        'type',
        'branch',
        'summary',
        'detail',
        'emailLogId',
        'inboundId',
        'draftId',
        'seenAt',
        'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'flowId' => 'integer',
        'runId' => 'integer',
        'leadId' => 'integer',
        'emailLogId' => 'integer',
        'inboundId' => 'integer',
        'draftId' => 'integer',
        'seenAt' => 'datetime:Y-m-d H:i:s',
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

    public function detailArray(): array
    {
        $decoded = json_decode((string) $this->detail, true);

        return is_array($decoded) ? $decoded : [];
    }
}
