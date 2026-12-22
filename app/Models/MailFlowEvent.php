<?php

namespace App\Models;

/** Email flows: something that happened elsewhere and may start a flow (TouristGuide.ph sign-ups, inquiries). */
class MailFlowEvent extends BaseModel
{
    protected $table = 'mailflow_events';

    protected $fillable = ['audience', 'type', 'uuid', 'email', 'payload', 'receivedAt', 'handledAt', 'note', 'delete_status'];

    protected $casts = [
        'payload' => 'array',
        'receivedAt' => 'datetime',
        'handledAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }
}
