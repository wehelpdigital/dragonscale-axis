<?php

namespace App\Models;

/**
 * Email flows (2026-12-23): one flow of emails for an audience (touristguide | salpakan),
 * drawn in the shared builder; its Start step's trigger says who goes in (App\Services\MailFlows).
 */
class MailFlow extends BaseModel
{
    protected $table = 'mailflow_flows';

    protected $fillable = ['usersId', 'audience', 'name', 'trigger', 'graph', 'isOn', 'startedAt', 'lastEnrollAt', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'isOn' => 'boolean',
        'startedAt' => 'datetime',
        'lastEnrollAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeFor($query, string $audience)
    {
        return $query->where('audience', $audience);
    }

    public function runs()
    {
        return $this->hasMany(MailFlowRun::class, 'flowId');
    }
}
