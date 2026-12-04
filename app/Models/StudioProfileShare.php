<?php

namespace App\Models;

/**
 * A company's Facebook Page post, to be shared to the admin's own Facebook
 * profile by the Chrome extension, with words the AI wrote in the admin's
 * voice. One per Facebook Page target (studio_post_targets).
 *
 * writing → review (the admin's OK, when "review first" is on) → ready →
 * sharing → shared | failed | unsure (pressed, but no clear answer); skipped
 * when the admin says no.
 */
class StudioProfileShare extends BaseModel
{
    protected $table = 'studio_profile_shares';

    public const STATUSES = [
        'writing' => ['AI is writing', 'bg-info text-white'],
        'review' => ['Waiting for your OK', 'bg-warning text-dark'],
        'ready' => ['Waiting for its time', 'bg-primary'],
        'sharing' => ['Sharing now', 'bg-primary'],
        'shared' => ['Shared to your profile', 'bg-success'],
        'failed' => ['Not shared', 'bg-danger'],
        'unsure' => ['Check your profile', 'bg-warning text-dark'],
        'skipped' => ['Skipped', 'bg-light text-dark'],
    ];

    protected $fillable = [
        'usersId', 'postId', 'targetId', 'brandId', 'postUrl', 'caption', 'status', 'dueAt', 'startedAt', 'sharedAt',
        'attempts', 'aiAttempts', 'lastError', 'delete_status',
        // its post on the profile and its numbers, read by the extension (2026-12-04)
        'permalink', 'linkId', 'metrics', 'metricsAt', 'nextMetricsAt', 'metricsReads',
    ];

    protected $casts = [
        'linkId' => 'integer',
        'metrics' => 'array',
        'metricsAt' => 'datetime',
        'nextMetricsAt' => 'datetime',
        'metricsReads' => 'integer',
        'usersId' => 'integer',
        'postId' => 'integer',
        'targetId' => 'integer',
        'brandId' => 'integer',
        'attempts' => 'integer',
        'aiAttempts' => 'integer',
        'dueAt' => 'datetime',
        'startedAt' => 'datetime',
        'sharedAt' => 'datetime',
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
        return $this->belongsTo(StudioPost::class, 'postId');
    }

    public function target()
    {
        return $this->belongsTo(StudioPostTarget::class, 'targetId');
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status][0] ?? $this->status;
    }

    public function statusClass(): string
    {
        return self::STATUSES[$this->status][1] ?? 'bg-secondary';
    }

    /** For the scheduler's flow and lists. */
    public function toRow(): array
    {
        return [
            'id' => $this->id,
            'postId' => $this->postId,
            'brandId' => $this->brandId,
            'status' => $this->status,
            'statusLabel' => $this->statusLabel(),
            'statusClass' => $this->statusClass(),
            'caption' => (string) $this->caption,
            'postUrl' => $this->postUrl,
            'dueAt' => optional($this->dueAt)->format('M j, g:i A'),
            'sharedAt' => optional($this->sharedAt)->format('M j, g:i A'),
            'lastError' => $this->lastError,
        ];
    }
}
