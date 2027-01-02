<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * One email of a ticket (kind in: the customer's, out: ours) or an internal note (kind note, never
 * sent). messageId / inReplyTo are kept without their <>; references as the email had them.
 */
class VdSupportMessage extends BaseModel
{
    protected $table = 'vd_support_messages';

    protected $fillable = ['ticketId', 'kind', 'messageId', 'inReplyTo', 'references', 'fromEmail', 'fromName', 'toEmail', 'cc', 'subject',
        'bodyText', 'bodyHtml', 'at', 'uid', 'uidValidity', 'draftId', 'usersId', 'approvedBy', 'approvedAt', 'delete_status'];

    protected $casts = [
        'cc' => 'array',
        'at' => 'datetime',
        'approvedAt' => 'datetime',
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

    public function ticket()
    {
        return $this->belongsTo(VdSupportTicket::class, 'ticketId');
    }
}
