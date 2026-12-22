<?php

namespace App\Models;

/** Facebook > Marketplace manager: a reply flow for the Marketplace chats (the shared flow builder's steps). */
class FbmFlow extends BaseModel
{
    protected $table = 'fbm_flows';

    protected $fillable = ['usersId', 'name', 'graph', 'isOn', 'isDefault', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'isOn' => 'boolean',
        'isDefault' => 'boolean',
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
