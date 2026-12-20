<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * A problem a check found: what the things to do in the action plan are about. fixType auto:
 * DS AXIS can make the change itself (fixer names where), so Approve applies proposedValue;
 * manual: done by hand with the change to copy (instructions / proposedValue), then Mark done.
 */
class SeoIssue extends BaseModel
{
    protected $table = 'seo_issues';

    const OPEN = 'open';
    const APPLIED = 'applied';     // DS AXIS changed it (seo_fix_log has before / after)
    const MANUAL = 'manual';       // open, and certainly to do by hand
    const DONE = 'done';           // done by hand
    const DISMISSED = 'dismissed';
    const GONE = 'gone';           // not found by the next check

    /** The category of ideas to grow (Ubersuggest research, goals): listed with the problems, never counted against the score. */
    const GROWTH = 'growth';

    const SEVERITY_WEIGHT = ['critical' => 15, 'high' => 6, 'medium' => 2, 'low' => 0.5];
    const SEVERITY_ORDER = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    protected $fillable = [
        'usersId', 'siteId', 'runId', 'lastSeenRunId', 'fingerprint', 'code', 'category', 'severity', 'title', 'detail',
        'url', 'subject', 'evidence', 'fixType', 'fixer', 'fixField', 'currentValue', 'proposedValue', 'proposedBy',
        'instructions', 'status', 'appliedAt', 'doneAt', 'plannedAt', 'delete_status',
    ];

    protected $casts = [
        'evidence' => 'array',
        'appliedAt' => 'datetime',
        'doneAt' => 'datetime',
        'plannedAt' => 'datetime',   // the action plan knows it (Services\Plans\PlanIntake)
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

    public function scopeOpen($query)
    {
        return $query->where('status', self::OPEN);
    }

    public function isOpenish(): bool
    {
        return in_array($this->status, [self::OPEN, self::MANUAL], true);
    }

    public function toBrief(?SeoSite $site = null): array
    {
        return [
            'id' => $this->id,
            'siteId' => $this->siteId,
            'site' => $site ? $site->name : null,
            'code' => $this->code,
            'category' => $this->category,
            'severity' => $this->severity,
            'title' => $this->title,
            'detail' => $this->detail,
            'url' => $this->url,
            'subject' => $this->subject,
            'evidence' => $this->evidence ?: [],
            'fixType' => $this->fixType,
            'fixer' => $this->fixer,
            'fixField' => $this->fixField,
            'currentValue' => $this->currentValue,
            'proposedValue' => $this->proposedValue,
            'proposedBy' => $this->proposedBy,
            'instructions' => $this->instructions,
            'status' => $this->status,
            'appliedAt' => $this->appliedAt ? $this->appliedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'doneAt' => $this->doneAt ? $this->doneAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'foundAt' => $this->created_at ? $this->created_at->format('Y-m-d') : null,
        ];
    }
}
