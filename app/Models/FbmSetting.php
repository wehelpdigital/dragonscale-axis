<?php

namespace App\Models;

/** Facebook > Marketplace manager: one admin's settings (values: see FbMarketplace::DEFAULTS). */
class FbmSetting extends BaseModel
{
    protected $table = 'fbm_settings';

    protected $fillable = ['usersId', 'values', 'inboxReadAt', 'pausedUntil', 'pauseReason',
        // what is on Facebook already, brought in (2026-12-23)
        'importState', 'importStartedAt', 'importDoneAt', 'importStepAt', 'importTries', 'importNote', 'importCounts', 'listingsReadAt'];

    protected $casts = [
        'usersId' => 'integer',
        'values' => 'array',
        'inboxReadAt' => 'datetime',
        'pausedUntil' => 'datetime',
        'importStartedAt' => 'datetime',
        'importDoneAt' => 'datetime',
        'importStepAt' => 'datetime',
        'importTries' => 'integer',
        'importCounts' => 'array',
        'listingsReadAt' => 'datetime',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
