<?php

namespace App\Models;

/** Facebook > Friend finder: one read for people (batchId): a group's recent posts and comments (kind group), a friend's friends list (friend) or the admin's own (mine). */
class FbfScan extends BaseModel
{
    protected $table = 'fbf_scans';

    protected $fillable = ['usersId', 'industryId', 'batchId', 'kind', 'groupId', 'friendId', 'status', 'startedAt', 'finishedAt', 'peopleSeen', 'peopleAdded', 'error', 'delete_status'];

    protected $casts = [
        'industryId' => 'integer',
        'batchId' => 'integer',
        'groupId' => 'integer',
        'friendId' => 'integer',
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
