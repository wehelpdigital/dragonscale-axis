<?php

namespace App\Models;

/** Facebook > Friend finder: what happened that the admin should see (pauses, Facebook limits, industry changes). */
class FbfLog extends BaseModel
{
    protected $table = 'fbf_log';

    protected $fillable = ['usersId', 'kind', 'message', 'personId', 'at'];

    protected $casts = ['personId' => 'integer', 'at' => 'datetime'];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
