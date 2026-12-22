<?php

namespace App\Models;

/** Email flows: one email that went out (or failed), with its opens and clicks. */
class MailFlowSend extends BaseModel
{
    protected $table = 'mailflow_sends';

    protected $fillable = ['runId', 'flowId', 'contactId', 'audience', 'stepId', 'toEmail', 'subject', 'html', 'status', 'error', 'via',
        'messageId', 'token', 'sentAt', 'openedAt', 'clickedAt', 'opens', 'clicks', 'delete_status'];

    protected $casts = [
        'runId' => 'integer',
        'flowId' => 'integer',
        'contactId' => 'integer',
        'sentAt' => 'datetime',
        'openedAt' => 'datetime',
        'clickedAt' => 'datetime',
        'opens' => 'integer',
        'clicks' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }
}
