<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** What the last check read on one page of a site. */
class SeoPage extends BaseModel
{
    protected $table = 'seo_pages';

    protected $fillable = [
        'siteId', 'runId', 'url', 'urlHash', 'httpStatus', 'title', 'metaDescription', 'h1', 'h1Count', 'canonical',
        'noindex', 'words', 'imagesNoAlt', 'brokenLinks', 'loadMs', 'bytes', 'codes', 'checkedAt',
    ];

    protected $casts = [
        'noindex' => 'boolean',
        'brokenLinks' => 'array',
        'codes' => 'array',
        'checkedAt' => 'datetime',
        'httpStatus' => 'integer',
        'words' => 'integer',
        'h1Count' => 'integer',
        'imagesNoAlt' => 'integer',
        'loadMs' => 'integer',
        'bytes' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];
}
