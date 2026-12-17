<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** A search phrase we track for a site, with Search Console's position for it. */
class SeoKeyword extends BaseModel
{
    protected $table = 'seo_keywords';

    protected $fillable = [
        'usersId', 'siteId', 'keyword', 'targetUrl', 'volume', 'difficulty', 'cpc', 'source',
        'position', 'previousPosition', 'clicks', 'impressions', 'rankingUrl', 'positionAt', 'delete_status',
    ];

    protected $casts = [
        'volume' => 'integer',
        'difficulty' => 'integer',
        'cpc' => 'float',
        'position' => 'float',
        'previousPosition' => 'float',
        'clicks' => 'integer',
        'impressions' => 'integer',
        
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

    /** "  Best Beach  Resorts " -> "best beach resorts" */
    public static function clean(string $keyword): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', mb_strtolower($keyword))), 0, 190);
    }
}
