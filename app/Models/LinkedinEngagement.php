<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on a target customer's post (LinkedIn > Engage): the post the
 * extension found on a campaign prospect's profile (prospectId) or, when they
 * had nothing, on one of the admin's connections' (contactId), and the comment
 * made on it. held (waiting for approval) | queued | commented | skipped | failed.
 * One row per post per admin, so no post is ever commented on twice.
 */
class LinkedinEngagement extends BaseModel
{
    protected $table = 'linkedin_engagements';

    public const STATUSES = [
        'held' => 'Waiting for approval',
        'queued' => 'Queued',
        'commented' => 'Commented',
        'skipped' => 'Skipped',
        'failed' => 'Failed',
    ];

    public const STATUS_BADGES = [
        'held' => 'bg-warning text-dark',
        'queued' => 'bg-info text-white',
        'commented' => 'bg-success',
        'skipped' => 'bg-secondary',
        'failed' => 'bg-danger',
    ];

    protected $fillable = [
        'usersId', 'campaignId', 'prospectId', 'contactId', 'activityUrn', 'postUrl', 'postText', 'postedAt', 'authorName', 'authorHeadline',
        'status', 'statusNote', 'commentText', 'commentUrn', 'likeIt', 'liked', 'commentedAt', 'attempts', 'lastError', 'lockedUntil', 'delete_status',
    ];

    protected $casts = [
        'postedAt' => 'datetime',
        'commentedAt' => 'datetime',
        'lockedUntil' => 'datetime',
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

    public function prospect(): BelongsTo
    {
        return $this->belongsTo(LinkedinProspect::class, 'prospectId');
    }

    public function excerpt(int $length = 140): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $this->postText));

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
    }
}
