<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on one of the admin's posts, found by the extension, and what was
 * done with it: new (no rule matched) | drafting (the AI is writing the reply,
 * 2026-12-31: every comment no rule answers, while commentsAiAll is on) | held
 * (reply waiting for approval) | queued (approved, waiting for the extension) |
 * replied | skipped | failed. thread: the other comments on the post when it
 * was read, for the AI.
 */
class LinkedinComment extends BaseModel
{
    protected $table = 'linkedin_comments';

    public const STATUSES = [
        'new' => 'No rule matched',
        'drafting' => 'The AI is writing',
        'held' => 'Waiting for approval',
        'queued' => 'Reply queued',
        'replied' => 'Replied',
        'skipped' => 'Skipped',
        'failed' => 'Failed',
    ];

    public const STATUS_BADGES = [
        'new' => 'bg-light text-dark',
        'drafting' => 'bg-light text-dark',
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
        'thread', 'aiDraft', 'aiNote', 'aiSkip', 'aiWhy', 'draftedAt',
    ];

    protected $casts = [
        'commentedAt' => 'datetime',
        'repliedAt' => 'datetime',
        'dmSentAt' => 'datetime',
        'lockedUntil' => 'datetime',
        'likeIt' => 'boolean',
        'attempts' => 'integer',
        'thread' => 'array',
        'aiSkip' => 'boolean',
        'draftedAt' => 'datetime',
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

    private static ?bool $managerReady = null;

    /** True once the comments manager's columns are there (migration 2026_12_31_200000). */
    public static function managerReady(): bool
    {
        try {
            return self::$managerReady ??= \Illuminate\Support\Facades\Schema::hasColumn('linkedin_comments', 'thread')
                && \Illuminate\Support\Facades\Schema::hasColumn('linkedin_settings', 'commentsAiAll');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** For tests: the columns are looked for again. */
    public static function forgetManagerReady(): void
    {
        self::$managerReady = null;
    }

    public function firstName(): string
    {
        return trim((string) strtok(trim((string) $this->authorName), ' '));
    }
}
