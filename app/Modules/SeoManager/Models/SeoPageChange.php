<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One page text the desktop app wrote (Services\Desktop\Content): what it was, what it is, which things
 * to do it was for, and Undo. before is null for a page it made.
 */
class SeoPageChange extends BaseModel
{
    protected $table = 'seo_page_changes';

    protected $fillable = [
        'usersId', 'siteId', 'runId', 'itemIds', 'store', 'pageId', 'url', 'title', 'isNew', 'before', 'after', 'sources',
        'appliedBy', 'appliedAt', 'undoneAt', 'undoneBy', 'delete_status',
    ];

    protected $casts = [
        'itemIds' => 'array',
        'sources' => 'array',
        'isNew' => 'boolean',
        'appliedAt' => 'datetime',
        'undoneAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function toBrief(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url,
            'title' => $this->title,
            'isNew' => (bool) $this->isNew,
            'at' => $this->appliedAt ? $this->appliedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'undone' => (bool) $this->undoneAt,
            'sources' => array_values((array) ($this->sources ?: [])),
        ];
    }
}
