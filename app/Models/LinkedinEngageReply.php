<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reply someone wrote under one of the admin's Engage comments (a comment on
 * someone else's post, LinkedinEngagement), found when the extension looked at
 * that post again, and the admin's answer to it: held (waiting for approval) |
 * queued | replied | skipped | failed. Every answer also likes their reply;
 * likeOnly rows (a reply that is only an emoji) get the like alone.
 */
class LinkedinEngageReply extends BaseModel
{
    protected $table = 'linkedin_engage_replies';

    public const STATUSES = [
        'held' => 'Waiting for approval',
        'queued' => 'Queued',
        'replied' => 'Answered',
        'skipped' => 'Skipped',
        'failed' => 'Failed',
    ];

    public const STATUS_BADGES = [
        'held' => 'bg-warning text-dark',
        'queued' => 'bg-info text-white',
        'replied' => 'bg-success',
        'skipped' => 'bg-secondary',
        'failed' => 'bg-danger',
    ];

    protected $fillable = [
        'usersId', 'engagementId', 'commentUrn', 'threadUrn', 'authorProfileId', 'authorPublicId', 'authorName', 'authorHeadline',
        'body', 'repliedAt', 'status', 'statusNote', 'replyText', 'likeOnly', 'likeIt', 'liked', 'dueAt', 'answeredAt', 'answerUrn',
        'attempts', 'lastError', 'lockedUntil', 'delete_status',
    ];

    protected $casts = [
        'repliedAt' => 'datetime',
        'dueAt' => 'datetime',
        'answeredAt' => 'datetime',
        'lockedUntil' => 'datetime',
        'likeOnly' => 'boolean',
        'likeIt' => 'boolean',
        'liked' => 'boolean',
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

    public function engagement(): BelongsTo
    {
        return $this->belongsTo(LinkedinEngagement::class, 'engagementId');
    }

    public function firstName(): string
    {
        return trim((string) strtok(trim((string) $this->authorName), ' '));
    }
}
