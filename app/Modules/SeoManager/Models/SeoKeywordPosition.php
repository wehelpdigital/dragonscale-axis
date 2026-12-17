<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** A tracked keyword's Search Console position on one day (one row a day, kept). */
class SeoKeywordPosition extends BaseModel
{
    protected $table = 'seo_keyword_positions';

    protected $fillable = ['keywordId', 'siteId', 'day', 'position', 'clicks', 'impressions'];

    protected $casts = [
        'position' => 'float',
    ];
}
