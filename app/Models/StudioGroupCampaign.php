<?php

namespace App\Models;

/**
 * A group campaign (2026-12-16, StudioGroupCampaigns): one company's Page posts
 * shared more often into a few chosen Facebook groups (picked, or the best by
 * their results). While one is running or paused, the regular group sharing is
 * off; it comes back when the campaign ends.
 */
class StudioGroupCampaign extends BaseModel
{
    protected $table = 'studio_group_campaigns';

    public const STATUSES = ['draft' => 'Draft', 'running' => 'Running', 'paused' => 'Paused', 'ended' => 'Ended'];

    /** Readable badges (CLAUDE.md §12). */
    public const STATUS_CLASS = ['draft' => 'bg-light text-dark', 'running' => 'bg-success', 'paused' => 'bg-warning text-dark', 'ended' => 'bg-secondary'];

    protected $fillable = [
        'usersId', 'brandId', 'name', 'status', 'groupMode', 'groupIds', 'autoCount', 'postMode', 'targetIds', 'postDays',
        'dailyMax', 'gapDays', 'brief', 'endsAt', 'startedAt', 'pausedAt', 'endedAt', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'brandId' => 'integer',
        'groupIds' => 'array',
        'targetIds' => 'array',
        'autoCount' => 'integer',
        'postDays' => 'integer',
        'dailyMax' => 'integer',
        'gapDays' => 'integer',
        'endsAt' => 'datetime',
        'startedAt' => 'datetime',
        'pausedAt' => 'datetime',
        'endedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** Running or paused: the regular group sharing is off. */
    public function scopeOn($query)
    {
        return $query->whereIn('status', ['running', 'paused']);
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    public function shares()
    {
        return $this->hasMany(StudioGroupShare::class, 'campaignId');
    }

    public function isOn(): bool
    {
        return in_array($this->status, ['running', 'paused'], true);
    }

    /** The picked group ids (pick mode). */
    public function groupIdList(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) $this->groupIds))));
    }

    /** The picked Page posts (studio_post_targets ids), in the admin's order. */
    public function targetIdList(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) $this->targetIds))));
    }
}
