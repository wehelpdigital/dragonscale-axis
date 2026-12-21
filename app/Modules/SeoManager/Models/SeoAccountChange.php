<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One change DS AXIS made in the admin's accounts for a thing to do (Services\Accounts\AccountWork):
 * a Google Analytics setting, or the tracked keywords in DS AXIS or in Ubersuggest. before / after are
 * JSON, enough to put it back (Undo).
 */
class SeoAccountChange extends BaseModel
{
    protected $table = 'seo_account_changes';

    const SERVICES = ['ga' => 'Google Analytics', 'axis' => 'DS AXIS tracked keywords', 'ubersuggest' => 'Ubersuggest'];

    protected $fillable = [
        'usersId', 'siteId', 'itemId', 'service', 'op', 'target', 'label', 'before', 'after',
        'appliedBy', 'appliedAt', 'undoneAt', 'undoneBy', 'delete_status',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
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
            'service' => $this->service,
            'where' => self::SERVICES[$this->service] ?? $this->service,
            'label' => $this->label,
            'at' => $this->appliedAt ? $this->appliedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'undone' => (bool) $this->undoneAt,
        ];
    }
}
