<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * One of the owner's own folders in the Lead Finder Inbox (2026-12-17). A conversation sits
 * in at most one (outreach_conversations.folderId); deleting a folder leaves its
 * conversations where they were, without a folder.
 */
class OutreachInboxFolder extends BaseModel
{
    protected $table = 'outreach_inbox_folders';

    const MAX_FOLDERS = 50;

    /** The colours the folder picker offers (any #rrggbb is accepted). */
    const COLORS = ['#556ee6', '#34c38f', '#f1b44c', '#f46a6a', '#50a5f1', '#7952b3', '#e83e8c', '#74788d'];

    protected $fillable = ['usersId', 'name', 'color', 'sortOrder', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'sortOrder' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sortOrder')->orderBy('name')->orderBy('id');
    }
}
