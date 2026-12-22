<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One page Google is asked about now and then (Services\IndexWatch, URL Inspection): a page DS AXIS wrote or
 * added, or one of a site's busiest pages. "not_indexed" for long enough becomes a problem in the plan.
 */
class SeoIndexCheck extends BaseModel
{
    const WAITING = 'waiting';
    const INDEXED = 'indexed';
    const NOT_INDEXED = 'not_indexed';
    const ERROR = 'error';

    protected $table = 'seo_index_checks';

    protected $fillable = [
        'usersId', 'siteId', 'url', 'urlHash', 'source', 'refId', 'state', 'verdict', 'coverage', 'link', 'note',
        'firstAt', 'lastCrawlAt', 'inspectedAt', 'nextAt', 'indexedAt', 'tries', 'delete_status',
    ];

    protected $casts = [
        'firstAt' => 'datetime',
        'lastCrawlAt' => 'datetime',
        'inspectedAt' => 'datetime',
        'nextAt' => 'datetime',
        'indexedAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public static function hashOf(string $url): string
    {
        return sha1(rtrim(trim($url), '/'));
    }
}
