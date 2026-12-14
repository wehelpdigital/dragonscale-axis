<?php

namespace App\Models;

/**
 * A LinkedIn flow (LinkedIn > Flows): an AI-powered if/else the admin draws with the shared
 * flow builder, per person. Its steps are the JSON in `graph` (LinkedinFlowGraph). Off until
 * the admin switches it on; then people its Start step picks go in, a few a day.
 */
class LinkedinFlow extends BaseModel
{
    protected $table = 'linkedin_flows';

    protected $fillable = ['usersId', 'name', 'status', 'graph', 'aboutMe', 'replyRule', 'replyTarget', 'source', 'switchedOnAt', 'delete_status'];

    protected $casts = [
        'switchedOnAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeOn($query)
    {
        return $query->where('status', 'on');
    }

    public function isOn(): bool
    {
        return $this->status === 'on';
    }
}
