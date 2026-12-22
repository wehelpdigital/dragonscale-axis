<?php

namespace App\Models;

/**
 * Who is behind a group or profile share's numbers (2026-12-23): a comment under it
 * (who, the words, when, its link), or a person in Facebook's "who reacted" / "who
 * shared" list. Read by the Sharer extension with the numbers (StudioShareEngagements).
 */
class StudioShareEngagement extends BaseModel
{
    protected $table = 'studio_share_engagements';

    public const KINDS = ['comment', 'reaction', 'share'];

    protected $fillable = [
        'usersId', 'shareType', 'shareId', 'kind', 'itemKey', 'personKey', 'name', 'profileUrl', 'reaction', 'text',
        'isReply', 'hasMedia', 'likes', 'whenText', 'url', 'firstSeenAt', 'lastSeenAt', 'delete_status',
    ];

    protected $casts = [
        'shareId' => 'integer',
        'isReply' => 'boolean',
        'hasMedia' => 'boolean',
        'likes' => 'integer',
        'firstSeenAt' => 'datetime',
        'lastSeenAt' => 'datetime',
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
