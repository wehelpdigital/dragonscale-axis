<?php

namespace App\Models;

/**
 * One file of a Post library post: the post made for one platform (its size,
 * its caption), the design made from it once opened in the Post designer, and
 * what was last exported and scheduled from it. Per admin.
 *
 * kind (2026-12-09): "photo" (the design drawn for that platform) or "reel"
 * (the post's 9:16 video for Facebook Reels, Instagram Reels, YouTube Shorts
 * or TikTok: mediaId is the video, sizeKey "reel").
 */
class StudioLibraryFile extends BaseModel
{
    protected $table = 'studio_library_files';

    protected $fillable = [
        'usersId', 'postId', 'platform', 'kind', 'sizeKey', 'caption', 'projectId', 'mediaId', 'lastPostId',
        'lastScheduledAt', 'sortOrder', 'delete_status',
        'mediaIds', // 2026-12-14: more photos after the drawn picture, in order (a carousel)
    ];

    protected $casts = [
        'mediaIds' => 'array',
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

    public function media()
    {
        return $this->belongsTo(StudioMedia::class, 'mediaId');
    }

    public function isReel(): bool
    {
        return $this->kind === 'reel';
    }
}
