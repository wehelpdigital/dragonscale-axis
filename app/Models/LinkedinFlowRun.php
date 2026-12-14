<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person going through one LinkedIn flow: where they are, what they wait for.
 * active (moving or waiting) | approval (a step waits for the admin's OK) |
 * needs_you (the flow could not go on alone) | done | stopped.
 * activeKey ("usersId:profileId") is set only while the run is live and is unique,
 * so a person is never in two live flows.
 */
class LinkedinFlowRun extends BaseModel
{
    protected $table = 'linkedin_flow_runs';

    public const LIVE = ['active', 'approval', 'needs_you'];

    public const STATUSES = [
        'active' => 'In the flow',
        'approval' => 'Waiting for your OK',
        'needs_you' => 'Needs you',
        'done' => 'Finished',
        'stopped' => 'Stopped',
    ];

    protected $fillable = [
        'usersId', 'flowId', 'profileId', 'activeKey', 'source', 'prospectId', 'contactId', 'publicId', 'name', 'headline',
        'status', 'currentNodeId', 'currentKind', 'nodeEnteredAt', 'waitUntil', 'nextAt', 'visits', 'attempts',
        'invitedAt', 'connectedAt', 'conversationUrn', 'lastSentAt', 'sentCount', 'replyText', 'replyAt', 'replyPending', 'postUrn', 'postText', 'postAt', 'finds',
        'engagementId', 'commentId', 'stage', 'note', 'endReason', 'startedAt', 'finishedAt', 'delete_status',
    ];

    protected $casts = [
        'nodeEnteredAt' => 'datetime',
        'waitUntil' => 'datetime',
        'nextAt' => 'datetime',
        'invitedAt' => 'datetime',
        'connectedAt' => 'datetime',
        'lastSentAt' => 'datetime',
        'replyAt' => 'datetime',
        'postAt' => 'datetime',
        'startedAt' => 'datetime',
        'finishedAt' => 'datetime',
        'replyPending' => 'boolean',
        'visits' => 'integer',
        'attempts' => 'integer',
        'sentCount' => 'integer',
        'finds' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeLive($query)
    {
        return $query->whereIn('status', self::LIVE);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(LinkedinFlow::class, 'flowId');
    }

    public static function key(int $userId, string $profileId): string
    {
        return $userId . ':' . $profileId;
    }

    public function firstName(): string
    {
        return trim((string) strtok(trim((string) $this->name), ' '));
    }

    public function linkedinUrl(): string
    {
        return 'https://www.linkedin.com/in/' . rawurlencode((string) ($this->publicId ?: $this->profileId)) . '/';
    }
}
