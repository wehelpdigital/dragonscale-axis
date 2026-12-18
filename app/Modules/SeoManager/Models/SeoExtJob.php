<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** A look-up DS AXIS asks the extension to open on Ubersuggest ("keyword ideas for X", "competitors of Y"). */
class SeoExtJob extends BaseModel
{
    protected $table = 'seo_ext_jobs';

    const QUEUED = 'queued';
    const SENT = 'sent';
    const DONE = 'done';
    const FAILED = 'failed';

    protected $fillable = ['usersId', 'siteId', 'researchId', 'kind', 'query', 'url', 'status', 'sentAt', 'doneAt', 'captured', 'error'];

    protected $casts = [
        'sentAt' => 'datetime',
        'doneAt' => 'datetime',
        'captured' => 'integer',
        'researchId' => 'integer',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
