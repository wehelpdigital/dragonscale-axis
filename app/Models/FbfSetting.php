<?php

namespace App\Models;

/**
 * Facebook > Friend finder: the admin's own settings, one row each (FbFriends).
 * The pace (daily range, hours, gaps, rest days, warm-up), when an unanswered
 * request is cancelled, the AI score needed, the pause after a Facebook limit,
 * and the admin's own Facebook once the extension read it.
 */
class FbfSetting extends BaseModel
{
    protected $table = 'fbf_settings';

    protected $fillable = [
        'usersId', 'enabled', 'dailyMin', 'dailyMax', 'dayStart', 'dayEnd', 'gapMin', 'gapMax', 'restDays', 'warmupDays',
        'cancelAfterDays', 'pendingMax', 'scoreMin', 'minFollowers', 'scansPerDay', 'looksPerDay', 'checksPerDay',
        'needPro', 'minPostsWeek', 'activeWeeks', 'fofMinFollowers', 'fofMinFriends', 'fofNeedPro', 'fofMinPostsWeek', 'fofScoreMin', 'listsPerDay', 'myFriendsReadAt',
        'currentIndustryId', 'startedAt', 'nextRequestAt', 'nextReadAt', 'pausedUntil', 'pauseReason', 'lastLimitAt',
        'selfKey', 'selfName', 'selfCheckedAt', 'delete_status',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'dailyMin' => 'integer',
        'dailyMax' => 'integer',
        'gapMin' => 'integer',
        'gapMax' => 'integer',
        'restDays' => 'integer',
        'warmupDays' => 'integer',
        'cancelAfterDays' => 'integer',
        'pendingMax' => 'integer',
        'scoreMin' => 'integer',
        'minFollowers' => 'integer',
        'scansPerDay' => 'integer',
        'looksPerDay' => 'integer',
        'checksPerDay' => 'integer',
        'needPro' => 'boolean',
        'minPostsWeek' => 'float',
        'activeWeeks' => 'integer',
        'fofMinFollowers' => 'integer',
        'fofMinFriends' => 'integer',
        'fofNeedPro' => 'boolean',
        'fofMinPostsWeek' => 'float',
        'fofScoreMin' => 'integer',
        'listsPerDay' => 'integer',
        'myFriendsReadAt' => 'datetime',
        'currentIndustryId' => 'integer',
        'startedAt' => 'datetime',
        'nextRequestAt' => 'datetime',
        'nextReadAt' => 'datetime',
        'pausedUntil' => 'datetime',
        'lastLimitAt' => 'datetime',
        'selfCheckedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** The admin's row, made with the defaults the first time. */
    public static function for(int $userId): self
    {
        $row = self::firstOrCreate(['usersId' => $userId], ['delete_status' => 'active']);

        return $row->wasRecentlyCreated ? $row->fresh() : $row;
    }
}
