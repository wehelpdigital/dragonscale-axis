<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on one of the admin's posts, found by the extension, and what was
 * done with it: new (no rule matched) | held (reply waiting for approval) |
 * queued (approved, waiting for the extension) | replied | skipped | failed.
 */
class LinkedinComment extends BaseModel
{
    protected $table = 'linkedin_comments';

    public const STATUSES = [
        'new' => 'No rule matched',
        'held' => 'Waiting for approval',
        'queued' => 'Reply queued',
        'replied' => 'Replied',
        'skipped' => 'Skipped',
        'failed' => 'Failed',
    ];

    public const STATUS_BADGES = [
        'new' => 'bg-light text-dark',
        'held' => 'bg-warning text-dark',
        'queued' => 'bg-info text-white',
        'replied' => 'bg-success',
        'skipped' => 'bg-secondary',
        'failed' => 'bg-danger',
    ];

    protected $fillable = [
        'usersId', 'postId', 'commentUrn', 'parentUrn', 'authorProfileId', 'authorPublicId', 'authorName', 'authorHeadline',
        'authorDistance', 'body', 'commentedAt', 'status', 'statusNote', 'ruleId', 'replyText', 'repliedAt', 'replyUrn', 'likeIt',
        'dmText', 'dmStatus', 'dmSentAt', 'attempts', 'lastError', 'lockedUntil', 'delete_status',
    ];

    protected $casts = [
        'commentedAt' => 'datetime',
        'repliedAt' => 'datetime',
        'dmSentAt' => 'datetime',
        'lockedUntil' => 'datetime',
        'likeIt' => 'boolean',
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

    public function scopeUnlocked($query)
    {
        return $query->where(fn ($q) => $q->whereNull('lockedUntil')->orWhere('lockedUntil', '<', LinkedinSetting::now()));
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(LinkedinPost::class, 'postId');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(LinkedinReplyRule::class, 'ruleId');
    }

    public function firstName(): string
    {
        return trim((string) strtok(trim((string) $this->authorName), ' '));
    }
}
