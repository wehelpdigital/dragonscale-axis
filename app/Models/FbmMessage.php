<?php

namespace App\Models;

/** Facebook > Marketplace manager: one message of a Marketplace chat (the buyer's, read; or ours, sent by the extension). */
class FbmMessage extends BaseModel
{
    protected $table = 'fbm_messages';

    protected $fillable = ['usersId', 'threadId', 'direction', 'body', 'fingerprint', 'status', 'author', 'stepId', 'dueAt', 'stepAt',
        'sentAt', 'tries', 'error', 'delete_status', 'imported',
        // 2026-12-24: when it was sent, as Facebook's line for it says (FbmChatLines)
        'facebookAt'];

    protected $casts = [
        'usersId' => 'integer',
        'threadId' => 'integer',
        'tries' => 'integer',
        'dueAt' => 'datetime',
        'stepAt' => 'datetime',
        'sentAt' => 'datetime',
        'facebookAt' => 'datetime',
        'imported' => 'boolean',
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
