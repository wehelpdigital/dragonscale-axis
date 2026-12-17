<?php

namespace App\Models;

/** Facebook > Friend finder: what happened that the admin should see (pauses, Facebook limits, a batch run, paused or finished). */
class FbfLog extends BaseModel
{
    protected $table = 'fbf_log';

    protected $fillable = ['usersId', 'batchId', 'kind', 'message', 'personId', 'at'];

    protected $casts = ['batchId' => 'integer', 'personId' => 'integer', 'at' => 'datetime'];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
