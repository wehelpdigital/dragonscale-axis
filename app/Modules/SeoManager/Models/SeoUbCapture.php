<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** What the "DS AXIS SEO Helper" extension caught on an Ubersuggest page (the raw JSON is kept). */
class SeoUbCapture extends BaseModel
{
    protected $table = 'seo_ub_captures';

    protected $fillable = ['usersId', 'siteId', 'jobId', 'kind', 'query', 'pageUrl', 'apiUrl', 'payload', 'rows'];

    protected $hidden = ['payload'];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
