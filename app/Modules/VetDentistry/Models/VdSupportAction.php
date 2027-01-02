<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * A change in Keap, on the course site or on the ticket that waits for a person's approval
 * (App\Modules\VetDentistry\Services\Support\SupportActions::KINDS). status: proposed -> running
 * (set before the call) -> done | failed (can be tried again) | unknown (no clear answer); or rejected.
 */
class VdSupportAction extends BaseModel
{
    protected $table = 'vd_support_actions';

    protected $fillable = ['ticketId', 'draftId', 'kind', 'params', 'label', 'why', 'status', 'result', 'error', 'proposedBy',
        'createdBy', 'approvedBy', 'approvedAt', 'doneAt', 'delete_status'];

    protected $casts = [
        'params' => 'array',
        'result' => 'array',
        'approvedAt' => 'datetime',
        'doneAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('createdBy', $userId);
    }
}
