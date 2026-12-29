<?php

namespace App\Models;

/** Facebook > Invite people: one person invited (kind invite) or sent a friend request (kind friend) from the professional dashboard. */
class FbcInvite extends BaseModel
{
    protected $table = 'fbc_invites';

    protected $fillable = ['usersId', 'personKey', 'name', 'url', 'kind', 'state', 'doneAt', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'doneAt' => 'datetime',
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
