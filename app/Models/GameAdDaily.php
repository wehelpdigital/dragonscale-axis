<?php

namespace App\Models;

/**
 * Ads a game's app showed (and could not show) per day, placement and
 * platform (games_ad_daily). Tupad Run's app reports each one
 * (/api/tupad/v1/ad); the day is Philippine time.
 */
class GameAdDaily extends BaseModel
{
    protected $table = 'games_ad_daily';

    /** Where in the game an ad was shown. */
    public const PLACEMENTS = [
        'app_open' => 'App opened',
        'run_start' => 'Run start',
        'death' => 'Caught / knocked out',
        'next_level' => 'Next level',
    ];

    protected $fillable = ['gameKey', 'statDate', 'placement', 'platform', 'shown', 'failed'];

    protected $casts = [
        'statDate' => 'date:Y-m-d',
        'shown' => 'integer',
        'failed' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeForGame($query, string $gameKey)
    {
        return $query->where('gameKey', $gameKey);
    }
}
