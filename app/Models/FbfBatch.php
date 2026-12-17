<?php

namespace App\Models;

/**
 * Facebook > Friend finder: one batch (2026-12-18). The admin names it, picks the
 * Facebook groups to read (from any company), says who to look for and the goal, and
 * runs it; one batch runs at a time (FbFriends). Its people, group reads and log lines
 * carry its id, so each batch has its own flow and reports.
 *
 *   draft → running ⇄ paused → done (the goal reached, its groups read through, or ended by the admin)
 */
class FbfBatch extends BaseModel
{
    protected $table = 'fbf_batches';

    /** What a batch aims for: the label, the unit shown after the number, the icon. */
    public const GOALS = [
        'friends' => ['label' => 'New friends', 'unit' => 'new friends', 'icon' => 'bx-happy-alt', 'hint' => 'Friend requests go out until this many have accepted.'],
        'requests' => ['label' => 'Friend requests', 'unit' => 'friend requests sent', 'icon' => 'bx-user-plus', 'hint' => 'It stops sending once this many have gone out; their answers are still followed.'],
        'reach' => ['label' => 'Followers reached', 'unit' => 'followers of new friends', 'icon' => 'bx-broadcast', 'hint' => 'The new friends\' followers added up, until they reach this number.'],
        'none' => ['label' => 'No number', 'unit' => '', 'icon' => 'bx-infinite', 'hint' => 'It runs until every group is read through, or you end it.'],
    ];

    public const STATUSES = ['draft' => 'Not run yet', 'running' => 'Running', 'paused' => 'Paused', 'done' => 'Finished'];

    protected $fillable = [
        'usersId', 'name', 'goalKind', 'goalTarget', 'lookFor', 'groupIds', 'scoreMin', 'minFollowers', 'status',
        'startedAt', 'lastRunAt', 'pausedAt', 'finishedAt', 'finishReason', 'delete_status',
    ];

    protected $casts = [
        'goalTarget' => 'integer',
        'groupIds' => 'array',
        'scoreMin' => 'integer',
        'minFollowers' => 'integer',
        'startedAt' => 'datetime',
        'lastRunAt' => 'datetime',
        'pausedAt' => 'datetime',
        'finishedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** @return list<int> */
    public function groupList(): array
    {
        return is_array($this->groupIds) ? array_values(array_unique(array_map('intval', $this->groupIds))) : [];
    }

    public function hasGoal(): bool
    {
        return $this->goalKind !== 'none' && (int) $this->goalTarget > 0;
    }

    public function people()
    {
        return $this->hasMany(FbfPerson::class, 'batchId');
    }
}
