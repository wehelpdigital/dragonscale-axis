<?php

namespace App\Models;

/** Facebook > Marketplace manager: what happened (listed, read, replied, handed over), newest first. */
class FbmLog extends BaseModel
{
    protected $table = 'fbm_log';

    protected $fillable = ['usersId', 'kind', 'message', 'threadId', 'listingId'];

    protected $casts = [
        'usersId' => 'integer',
        'threadId' => 'integer',
        'listingId' => 'integer',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
