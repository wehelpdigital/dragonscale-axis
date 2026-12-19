<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * A look-up DS AXIS asks Ubersuggest for ("keyword ideas for X", "competitors of Y"):
 * Services\UbLookups runs the queued ones. tries = times asked, nextAt = not before.
 */
class SeoExtJob extends BaseModel
{
    protected $table = 'seo_ext_jobs';

    const QUEUED = 'queued';
    const SENT = 'sent';
    const DONE = 'done';
    const FAILED = 'failed';

    protected $fillable = ['usersId', 'siteId', 'researchId', 'kind', 'query', 'url', 'status', 'sentAt', 'doneAt', 'captured', 'error', 'tries', 'nextAt'];

    protected $casts = [
        'sentAt' => 'datetime',
        'doneAt' => 'datetime',
        'captured' => 'integer',
        'researchId' => 'integer',
        'tries' => 'integer',
        'nextAt' => 'datetime',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
