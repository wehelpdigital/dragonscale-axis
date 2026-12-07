<?php

namespace App\Models;

/**
 * One file of a Post library post: the post made for one platform (its size,
 * its caption), the design made from it once opened in the Post designer, and
 * what was last exported and scheduled from it. Per admin.
 */
class StudioLibraryFile extends BaseModel
{
    protected $table = 'studio_library_files';

    protected $fillable = [
        'usersId', 'postId', 'platform', 'sizeKey', 'caption', 'projectId', 'mediaId', 'lastPostId',
        'lastScheduledAt', 'sortOrder', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'postId' => 'integer',
        'projectId' => 'integer',
        'mediaId' => 'integer',
        'lastPostId' => 'integer',
        'sortOrder' => 'integer',
        'lastScheduledAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function post()
    {
        return $this->belongsTo(StudioLibraryPost::class, 'postId');
    }

    public function project()
    {
        return $this->belongsTo(StudioProject::class, 'projectId');
    }
}
