<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A person a campaign found, and where they are in the outreach:
 * new > invited > connected > messaged > followed_up, ending in replied,
 * or skipped / failed / withdrawn. One row per LinkedIn member per admin, so
 * nobody is invited twice whichever campaign finds them again.
 */
class LinkedinProspect extends BaseModel
{
    protected $table = 'linkedin_prospects';

    public const STATUSES = [
        'new' => 'Waiting to invite',
        'invited' => 'Invited',
        'connected' => 'Connected',
        'messaged' => 'Messaged',
        'followed_up' => 'Followed up',
        'replied' => 'Replied',
        'skipped' => 'Skipped',
        'failed' => 'Failed',
        'withdrawn' => 'Invite withdrawn',
    ];

    public const STATUS_BADGES = [
        'new' => 'bg-light text-dark',
        'invited' => 'bg-info text-white',
        'connected' => 'bg-primary',
        'messaged' => 'bg-primary',
        'followed_up' => 'bg-primary',
        'replied' => 'bg-success',
        'skipped' => 'bg-secondary',
        'failed' => 'bg-danger',
        'withdrawn' => 'bg-warning text-dark',
    ];

    public const DISTANCES = ['F' => '1st', 'S' => '2nd', 'O' => '3rd+'];

    protected $fillable = [
        'usersId', 'campaignId', 'profileId', 'publicId', 'profileUrl', 'firstName', 'lastName', 'fullName', 'headline',
        'companyName', 'location', 'pictureUrl', 'networkDistance', 'status', 'statusNote', 'inviteNote', 'invitationId',
        'invitedAt', 'connectedAt', 'welcomeDraft', 'messageText', 'messagedAt', 'followedUpAt', 'repliedAt', 'replyText', 'conversationUrn',
        'postsCheckedAt', 'lastEngagedAt', 'attempts', 'lastError', 'lockedUntil', 'flowRunId', 'delete_status',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'invitedAt' => 'datetime',
        'connectedAt' => 'datetime',
        'messagedAt' => 'datetime',
        'followedUpAt' => 'datetime',
        'repliedAt' => 'datetime',
        'postsCheckedAt' => 'datetime',
        'lastEngagedAt' => 'datetime',
        'lockedUntil' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** Not held by a step the extension is still doing. */
    public function scopeUnlocked($query)
    {
        return $query->where(fn ($q) => $q->whereNull('lockedUntil')->orWhere('lockedUntil', '<', LinkedinSetting::now()));
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(LinkedinCampaign::class, 'campaignId');
    }

    public function displayName(): string
    {
        $name = trim(trim((string) $this->firstName) . ' ' . trim((string) $this->lastName));

        return $name !== '' ? $name : ((string) $this->fullName ?: 'LinkedIn member');
    }

    public function linkedinUrl(): ?string
    {
        if ($this->profileUrl) {
            return $this->profileUrl;
        }
        if ($this->publicId) {
            return 'https://www.linkedin.com/in/' . rawurlencode($this->publicId) . '/';
        }

        return $this->profileId ? 'https://www.linkedin.com/in/' . rawurlencode($this->profileId) . '/' : null;
    }
}
