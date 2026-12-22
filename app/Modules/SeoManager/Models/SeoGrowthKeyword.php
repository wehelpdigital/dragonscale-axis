<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * A keyword the content growth judged for a site, with Ubersuggest's numbers: good (worth an article),
 * weak (fits, numbers too small or too hard), off (not for this site), used (an article is about it).
 */
class SeoGrowthKeyword extends BaseModel
{
    protected $table = 'seo_growth_keywords';

    const GOOD = 'good';
    const WEAK = 'weak';
    const OFF = 'off';
    const USED = 'used';

    protected $fillable = [
        'usersId', 'siteId', 'runId', 'keyword', 'volume', 'sd', 'cpc', 'intent', 'seed', 'place', 'round', 'score', 'status', 'why', 'contentId', 'delete_status',
    ];

    protected $casts = [
        'volume' => 'integer',
        'sd' => 'integer',
        'cpc' => 'float',
        'round' => 'integer',
        'score' => 'float',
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
