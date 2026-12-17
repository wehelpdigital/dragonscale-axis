<?php

namespace App\Models;

/** Facebook > Friend finder: the admin's own followers and friends, one row a day. */
class FbfSelfStat extends BaseModel
{
    protected $table = 'fbf_self_stats';

    protected $fillable = ['usersId', 'day', 'followers', 'friendsCount'];

    protected $casts = ['followers' => 'integer', 'friendsCount' => 'integer'];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
