<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A LinkedIn post: written and scheduled here (source axis, published by the
 * server through the official API), or one of the admin's own posts the
 * extension found on the profile (source linkedin), kept for comment replies
 * and engagement stats.
 */
class LinkedinPost extends BaseModel
{
    protected $table = 'linkedin_posts';

    public const STATUSES = ['draft' => 'Draft', 'scheduled' => 'Scheduled', 'publishing' => 'Publishing', 'published' => 'Published', 'failed' => 'Failed'];

    public const STATUS_BADGES = ['draft' => 'bg-light text-dark', 'scheduled' => 'bg-info text-white', 'publishing' => 'bg-warning text-dark', 'published' => 'bg-success', 'failed' => 'bg-danger'];

    /** LinkedIn's limit for a post's text. */
    public const MAX_LENGTH = 3000;

    public const MAX_IMAGES = 9;

    protected $fillable = [
        'usersId', 'source', 'body', 'media', 'status', 'scheduledAt', 'publishedAt', 'postUrn', 'activityUrn', 'socialDetailUrn', 'shareUrl',
        'reactionsCount', 'commentsCount', 'repostsCount', 'impressionsCount', 'statsSyncedAt', 'commentsSeenCount', 'commentsDirty',
        'autoReply', 'attempts', 'lastError', 'delete_status',
    ];

    protected $casts = [
        'media' => 'array',
        'scheduledAt' => 'datetime',
        'publishedAt' => 'datetime',
        'statsSyncedAt' => 'datetime',
        'reactionsCount' => 'integer',
        'commentsCount' => 'integer',
        'repostsCount' => 'integer',
        'impressionsCount' => 'integer',
        'commentsSeenCount' => 'integer',
        'commentsDirty' => 'boolean',
        'autoReply' => 'boolean',
        'attempts' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(LinkedinComment::class, 'postId')->where('delete_status', 'active');
    }

    /** The first line of the post, shortened, for lists. */
    public function excerpt(int $length = 90): string
    {
        $first = trim((string) strtok(str_replace("\r", '', (string) $this->body), "\n"));

        return mb_strlen($first) > $length ? rtrim(mb_substr($first, 0, $length - 1)) . '…' : $first;
    }

    public function linkedinUrl(): ?string
    {
        if ($this->shareUrl) {
            return $this->shareUrl;
        }
        $urn = $this->activityUrn ?: $this->postUrn;

        return $urn ? 'https://www.linkedin.com/feed/update/' . $urn . '/' : null;
    }
}
