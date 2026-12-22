<?php

namespace App\Models;

/** Facebook > Marketplace manager: one admin's settings (values: see FbMarketplace::DEFAULTS). */
class FbmSetting extends BaseModel
{
    protected $table = 'fbm_settings';

    protected $fillable = ['usersId', 'values', 'inboxReadAt', 'pausedUntil', 'pauseReason'];

    protected $casts = [
        'usersId' => 'integer',
        'values' => 'array',
        'inboxReadAt' => 'datetime',
        'pausedUntil' => 'datetime',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
