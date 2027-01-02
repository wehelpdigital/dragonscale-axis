<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * A reply that waits for a person's approval (the AI's or a person's). Nothing is sent until someone
 * presses Approve: status draft -> sending (set before the SMTP call) -> sent, or failed (the server
 * said no: try again), or unknown (no clear answer: check the mailbox's Sent folder before sending again).
 * research: what the AI looked at before writing it ([{tool, args, ok, summary, error}]).
 */
class VdSupportDraft extends BaseModel
{
    protected $table = 'vd_support_drafts';

    protected $fillable = ['ticketId', 'source', 'status', 'subject', 'body', 'cc', 'statusAfter', 'note', 'summary', 'research', 'forMessage',
        'attempts', 'error', 'sentMessageId', 'createdBy', 'approvedBy', 'approvedAt', 'sendingAt', 'sentAt', 'delete_status'];

    protected $casts = [
        'cc' => 'array',
        'research' => 'array',
        'attempts' => 'integer',
        'approvedAt' => 'datetime',
        'sendingAt' => 'datetime',
        'sentAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    /** The states in which the draft is still the ticket's reply in the making. */
    public const OPEN = ['draft', 'failed', 'unknown', 'sending'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('createdBy', $userId);
    }

    public function actions()
    {
        return $this->hasMany(VdSupportAction::class, 'draftId')->where('delete_status', 'active')->orderBy('id');
    }
}
