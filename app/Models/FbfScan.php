<?php

namespace App\Models;

/** Facebook > Friend finder: one read of a group's recent posts and comments for active people (for a batch: batchId). */
class FbfScan extends BaseModel
{
    protected $table = 'fbf_scans';

    protected $fillable = ['usersId', 'industryId', 'batchId', 'groupId', 'status', 'startedAt', 'finishedAt', 'peopleSeen', 'peopleAdded', 'error', 'delete_status'];

    protected $casts = [
        'industryId' => 'integer',
        'batchId' => 'integer',
        'groupId' => 'integer',
        'startedAt' => 'datetime',
        'finishedAt' => 'datetime',
        'peopleSeen' => 'integer',
        'peopleAdded' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function group()
    {
        return $this->belongsTo(StudioFbGroup::class, 'groupId');
    }
}
