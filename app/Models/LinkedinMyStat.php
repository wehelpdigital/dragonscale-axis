<?php

namespace App\Models;

/**
 * One day of the admin's own LinkedIn numbers (followers, connections), read by the
 * LinkedIn extension (read_my_stats, 1.8.0+) once a day. Studio > Page growth shows them
 * for the LinkedIn profile (LinkedinMyStats::forStudio).
 */
class LinkedinMyStat extends BaseModel
{
    protected $table = 'linkedin_my_stats';

    protected $fillable = ['usersId', 'statDate', 'followers', 'connections', 'via', 'readAt', 'delete_status'];

    protected $casts = [
        'statDate' => 'date',
        'followers' => 'integer',
        'connections' => 'integer',
        'readAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
