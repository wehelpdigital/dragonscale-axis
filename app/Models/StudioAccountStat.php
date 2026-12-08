<?php

namespace App\Models;

/**
 * One day of a connected account's numbers (Studio > Page growth): totals as
 * read on statDate, and the day numbers for insightsDate (the day before).
 */
class StudioAccountStat extends BaseModel
{
    protected $table = 'studio_account_stats';

    /** The numbers a row carries, in the order the page shows them. */
    public const NUMBERS = ['followers', 'pageLikes', 'following', 'posts', 'totalViews', 'dayViews', 'dayReach', 'dayEngagements'];

    protected $fillable = [
        'usersId', 'accountId', 'brandId', 'platform', 'statDate',
        'followers', 'pageLikes', 'following', 'posts', 'totalViews',
        'insightsDate', 'dayViews', 'dayReach', 'dayEngagements',
        'note', 'attempts', 'readAt', 'nextTryAt', 'delete_status',
    ];

    protected $casts = [
        'accountId' => 'integer',
        'brandId' => 'integer',
        'statDate' => 'date',
        'insightsDate' => 'date',
        'followers' => 'integer',
        'pageLikes' => 'integer',
        'following' => 'integer',
        'posts' => 'integer',
        'totalViews' => 'integer',
        'dayViews' => 'integer',
        'dayReach' => 'integer',
        'dayEngagements' => 'integer',
        'attempts' => 'integer',
        'readAt' => 'datetime',
        'nextTryAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function account()
    {
        return $this->belongsTo(StudioAccount::class, 'accountId');
    }

    /** Whether any number was read (a row may hold only why nothing could be). */
    public function hasNumbers(): bool
    {
        foreach (self::NUMBERS as $k) {
            if ($this->{$k} !== null) {
                return true;
            }
        }

        return false;
    }
}
