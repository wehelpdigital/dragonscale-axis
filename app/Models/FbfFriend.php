<?php

namespace App\Models;

/**
 * One of the admin's own Facebook friends (Friend finder, 2026-12-20): read from their
 * friends list by the Sharer extension, or made by the finder itself (personId, score).
 * The Friends of friends division reads their friends lists, one at a time; listState
 * says whether theirs can be seen (open | hidden | missing, null: not tried yet).
 */
class FbfFriend extends BaseModel
{
    protected $table = 'fbf_friends';

    protected $fillable = [
        'usersId', 'fbKey', 'profileUrl', 'name', 'about', 'personId', 'score', 'listState', 'listReadAt', 'listPeople', 'seenAt', 'delete_status',
    ];

    protected $casts = [
        'personId' => 'integer',
        'score' => 'integer',
        'listReadAt' => 'datetime',
        'listPeople' => 'integer',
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

    public function person()
    {
        return $this->belongsTo(FbfPerson::class, 'personId');
    }
}
