<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** One day of a site: Search Console's totals and Google Analytics' totals. */
class SeoDaily extends BaseModel
{
    protected $table = 'seo_daily';

    protected $fillable = [
        'siteId', 'day', 'gscClicks', 'gscImpressions', 'gscCtr', 'gscPosition',
        'gaSessions', 'gaUsers', 'gaEngagedSessions', 'gaEngagementRate', 'gaAvgEngagementSec', 'gaViews', 'gaKeyEvents',
    ];

    protected $casts = [
        'gscCtr' => 'float',
        'gscPosition' => 'float',
        'gaEngagementRate' => 'float',
        'gaAvgEngagementSec' => 'float',
    ];
}
