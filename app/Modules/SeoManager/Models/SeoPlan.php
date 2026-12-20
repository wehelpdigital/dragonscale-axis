<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;
use App\Modules\OutreachEngine\Support\Businesses;

/**
 * One analysis of a company for the action plan (Services\Plans\PlanMaker): everything SEO
 * Manager knows about its websites, read together, then written as things to do in batches.
 */
class SeoPlan extends BaseModel
{
    protected $table = 'seo_plans';

    const COLLECTING = 'collecting';   // fresh checks / Ubersuggest research are on their way
    const ANALYZING = 'analyzing';     // the data is in: waiting for / in the writing
    const DONE = 'done';
    const FAILED = 'failed';

    const SIZES = [5, 10, 15, 20];

    protected $fillable = [
        'usersId', 'businessKey', 'status', 'siteIds', 'batchSize', 'waits', 'work', 'stats', 'summary',
        'aiSource', 'error', 'collectedAt', 'finishedAt', 'delete_status',
    ];

    protected $casts = [
        'siteIds' => 'array',
        'waits' => 'array',
        'work' => 'array',
        'stats' => 'array',
        'batchSize' => 'integer',
        'collectedAt' => 'datetime',
        'finishedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function busy(): bool
    {
        return in_array($this->status, [self::COLLECTING, self::ANALYZING], true);
    }

    public function business(): string
    {
        return Businesses::get($this->businessKey)['name'] ?? (string) $this->businessKey;
    }
}
