<?php

namespace App\Models;

/**
 * A shortened link in a post (or in group/profile share words): /go?c={code}
 * counts the click and sends the person on to targetUrl (the original link
 * with UTM codes, so the company website's GA4 sees where they came from).
 */
class StudioShortLink extends BaseModel
{
    protected $table = 'studio_short_links';

    protected $fillable = [
        'code', 'usersId', 'brandId', 'postId', 'targetId', 'groupShareId', 'profileShareId', 'channel', 'originalUrl',
        'targetUrl', 'utm', 'clicks', 'uniqueClicks', 'lastClickAt', 'delete_status',
    ];

    protected $casts = [
        'brandId' => 'integer',
        'postId' => 'integer',
        'targetId' => 'integer',
        'groupShareId' => 'integer',
        'profileShareId' => 'integer',
        'utm' => 'array',
        'clicks' => 'integer',
        'uniqueClicks' => 'integer',
        'lastClickAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function clicksLog()
    {
        return $this->hasMany(StudioLinkClick::class, 'linkId');
    }
}
