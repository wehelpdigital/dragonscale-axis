<?php

namespace App\Models;

/**
 * A company Page post shared into one Facebook Group by the extension, and
 * what happened after: approved by the group's admins (pending → published),
 * its permalink, and its numbers read 1, 3 and 7 days later.
 */
class StudioGroupShare extends BaseModel
{
    protected $table = 'studio_group_shares';

    public const STATUSES = [
        'writing' => 'Writing the words', 'review' => 'Waiting for your OK', 'ready' => 'Planned', 'sharing' => 'Sharing now',
        'pending' => 'Waiting for the group admins', 'published' => 'In the group', 'declined' => 'Declined by the group',
        'failed' => 'Failed', 'unsure' => 'Not sure it went out', 'skipped' => 'Skipped',
    ];

    protected $fillable = [
        'usersId', 'brandId', 'groupId', 'postId', 'targetId', 'postUrl', 'text', 'linkId', 'status', 'dueAt', 'startedAt',
        'sharedAt', 'publishedAt', 'permalink', 'attempts', 'aiAttempts', 'lastError', 'nextCheckAt', 'checks', 'metrics',
        'metricsAt', 'nextMetricsAt', 'metricsReads', 'delete_status',
        // 2026-12-15 (StudioGroupRank): why it failed, and when a post that went up was found gone
        'errorCode', 'removedAt',
        // 2026-12-16: the group campaign that planned it (null: the regular group sharing; StudioGroupCampaigns)
        'campaignId',
    ];

    protected $casts = [
        'brandId' => 'integer',
        'groupId' => 'integer',
        'postId' => 'integer',
        'targetId' => 'integer',
        'linkId' => 'integer',
        'dueAt' => 'datetime',
        'startedAt' => 'datetime',
        'sharedAt' => 'datetime',
        'publishedAt' => 'datetime',
        'nextCheckAt' => 'datetime',
        'metrics' => 'array',
        'metricsAt' => 'datetime',
        'nextMetricsAt' => 'datetime',
        'attempts' => 'integer',
        'aiAttempts' => 'integer',
        'checks' => 'integer',
        'metricsReads' => 'integer',
        'removedAt' => 'datetime',
        'campaignId' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function group()
    {
        return $this->belongsTo(StudioFbGroup::class, 'groupId');
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    public function post()
    {
        return $this->belongsTo(StudioPost::class, 'postId');
    }

    public function link()
    {
        return $this->belongsTo(StudioShortLink::class, 'linkId');
    }

    public function campaign()
    {
        return $this->belongsTo(StudioGroupCampaign::class, 'campaignId');
    }
}
