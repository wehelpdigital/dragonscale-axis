<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** An answer from Ubersuggest: a look-up's (apiUrl "ubersuggest:tool"), or one the SEO Helper extension copied (the raw JSON is kept). */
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
