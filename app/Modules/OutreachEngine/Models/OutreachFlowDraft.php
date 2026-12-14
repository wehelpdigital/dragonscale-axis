<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * An email an AI flow wants to send, before it goes: written from the step's text or
 * template, or by the AI. `approval` waits for the owner (Lead Finder > AI Flows > Review);
 * `ready` waits for sendAfter and a free sending minute in outreach:process-queue, which
 * sends it inside the same caps, hours, slow start and do-not-email checks as every email.
 */
class OutreachFlowDraft extends BaseModel
{
    protected $table = 'outreach_flow_drafts';

    const STATUS_APPROVAL = 'approval';
    const STATUS_READY = 'ready';
    const STATUS_SENDING = 'sending';
    const STATUS_SENT = 'sent';
    const STATUS_SKIPPED = 'skipped';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_FAILED = 'failed';

    /** Not sent yet and still wanted. */
    const OPEN_STATUSES = [self::STATUS_APPROVAL, self::STATUS_READY, self::STATUS_SENDING];

    const PURPOSE_FIRST = 'first';
    const PURPOSE_FOLLOWUP = 'followup';
    const PURPOSE_REPLY = 'reply';

    protected $fillable = [
        'usersId',
        'flowId',
        'runId',
        'leadId',
        'nodeId',
        'kind',
        'purpose',
        'templateId',
        'replyToId',
        'threadMode',
        'subject',
        'body',
        'bodyText',
        'aiWritten',
        'branch',
        'branchLabel',
        'branchReason',
        'status',
        'sendAfter',
        'approvedAt',
        'sentAt',
        'emailLogId',
        'attempts',
        'error',
        'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'flowId' => 'integer',
        'runId' => 'integer',
        'leadId' => 'integer',
        'templateId' => 'integer',
        'replyToId' => 'integer',
        'emailLogId' => 'integer',
        'attempts' => 'integer',
        'aiWritten' => 'boolean',
        'sendAfter' => 'datetime:Y-m-d H:i:s',
        'approvedAt' => 'datetime:Y-m-d H:i:s',
        'sentAt' => 'datetime:Y-m-d H:i:s',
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

    public function scopeOpen($query)
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
