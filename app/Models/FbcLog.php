<?php

namespace App\Models;

/** Facebook > Comments manager and Invite people: what happened (read, written, replied, invited, paused), newest first. */
class FbcLog extends BaseModel
{
    protected $table = 'fbc_log';

    protected $fillable = ['usersId', 'kind', 'message', 'commentId'];

    protected $casts = [
        'usersId' => 'integer',
        'commentId' => 'integer',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
