<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** Every change DS AXIS made to a site's content: where, before and after, and whether it was undone. */
class SeoFixLog extends BaseModel
{
    protected $table = 'seo_fix_log';

    protected $fillable = ['usersId', 'siteId', 'issueId', 'fixer', 'target', 'before', 'after', 'appliedBy', 'appliedAt', 'undoneAt'];

    protected $casts = [
        'target' => 'array',
        'appliedAt' => 'datetime',
        'undoneAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
