<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** One row read out of an Ubersuggest capture: a keyword idea, a competitor, a backlink, a link-building opportunity, a top page. */
class SeoUbItem extends BaseModel
{
    protected $table = 'seo_ub_items';

    const KINDS = ['keyword', 'competitor', 'backlink', 'opportunity', 'top_page'];

    protected $fillable = ['usersId', 'siteId', 'captureId', 'kind', 'query', 'keyword', 'domain', 'url', 'volume', 'difficulty', 'cpc', 'traffic', 'authority', 'extra'];

    protected $casts = [
        'extra' => 'array',
        'cpc' => 'float',
        'volume' => 'integer',
        'difficulty' => 'integer',
        'traffic' => 'integer',
        'authority' => 'integer',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
