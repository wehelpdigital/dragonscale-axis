<?php

namespace App\Models;

/**
 * One line of a person's timeline in a LinkedIn flow (and what the per-step numbers count):
 * enter | step | wait | done | sent | reply | branch | approval | skipped | notice | error | end.
 */
class LinkedinFlowEvent extends BaseModel
{
    protected $table = 'linkedin_flow_events';

    protected $fillable = ['usersId', 'flowId', 'runId', 'nodeId', 'kind', 'type', 'branch', 'summary', 'detail', 'seenAt', 'delete_status'];

    protected $casts = [
        'detail' => 'array',
        'seenAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
