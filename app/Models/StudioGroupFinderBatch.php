<?php

namespace App\Models;

/**
 * Facebook > Group manager > Group finder: one batch (2026-12-27). The admin names it,
 * picks the company it is for, gives it its own search words and settings, and runs it:
 * the "DS AXIS Facebook Sharer" extension searches Facebook for its words and joins the
 * groups that fit, which go on that company's list (StudioGroupFinder). Several batches
 * may run at once; they take turns, each at its own pace, all within the account's
 * daily ceilings.
 *
 *   draft → running ⇄ paused; running → done (searched once and its groups joined,
 *   when its words are not searched again); done → running (Run again)
 */
class StudioGroupFinderBatch extends BaseModel
{
    protected $table = 'studio_group_finder_batches';

    public const STATUSES = ['draft' => 'Not started', 'running' => 'Running', 'paused' => 'Paused', 'done' => 'Finished'];

    public const STATUS_CLASS = ['draft' => 'bg-light text-dark', 'running' => 'bg-success', 'paused' => 'bg-warning text-dark', 'done' => 'bg-secondary'];

    /** How often a word is searched again (days; 0: once, then the batch finishes). */
    public const REPEATS = [7 => 'Every 7 days (keeps going)', 14 => 'Every 14 days (keeps going)', 30 => 'Every 30 days (keeps going)', 0 => 'Once: the batch finishes when its groups are joined'];

    protected $fillable = [
        'usersId', 'brandId', 'name', 'status', 'dailyMax', 'searchesPerDay', 'gapMin', 'gapMax', 'minMembers', 'maxMembers', 'privacy',
        'minPostsWeek', 'skipWords', 'answer', 'about', 'repeatDays', 'nextAt', 'startedAt', 'pausedAt', 'finishedAt', 'lastRunAt', 'finishReason', 'delete_status',
    ];

    protected $casts = [
        'brandId' => 'integer',
        'dailyMax' => 'integer',
        'searchesPerDay' => 'integer',
        'gapMin' => 'integer',
        'gapMax' => 'integer',
        'minMembers' => 'integer',
        'maxMembers' => 'integer',
        'minPostsWeek' => 'integer',
        'answer' => 'boolean',
        'repeatDays' => 'integer',
        'nextAt' => 'datetime',
        'startedAt' => 'datetime',
        'pausedAt' => 'datetime',
        'finishedAt' => 'datetime',
        'lastRunAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    public function searches()
    {
        return $this->hasMany(StudioGroupSearch::class, 'batchId');
    }

    public function groups()
    {
        return $this->hasMany(StudioFbGroup::class, 'finderBatchId');
    }
}
