<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One automatic Ubersuggest research of a site (Services\UbResearch): the look-ups it queued for
 * the SEO Helper extension (seo_ext_jobs.researchId), then the AI's analysis of all of it
 * together (report), the to-dos it added (growth ideas) and the keywords it started tracking.
 */
class SeoResearch extends BaseModel
{
    protected $table = 'seo_research';

    const COLLECTING = 'collecting';   // the look-ups are running in the extension
    const ANALYZING = 'analyzing';     // all in: waiting for / in the analysis
    const DONE = 'done';
    const FAILED = 'failed';

    protected $fillable = [
        'usersId', 'siteId', 'trigger', 'status', 'plan', 'collectedAt', 'analyzedAt', 'summary',
        'report', 'stats', 'aiSource', 'error', 'delete_status',
    ];

    protected $casts = [
        'plan' => 'array',
        'report' => 'array',
        'stats' => 'array',
        'collectedAt' => 'datetime',
        'analyzedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /** What the pages show: status, the look-ups' progress, and the report when there is one. */
    public function toBrief(bool $withReport = true): array
    {
        $jobs = SeoExtJob::where('researchId', $this->id)->get(['id', 'kind', 'query', 'status', 'captured', 'error']);
        $fmt = fn ($d) => $d ? $d->timezone('Asia/Manila')->format('Y-m-d H:i') : null;

        return [
            'id' => $this->id,
            'siteId' => (int) $this->siteId,
            'trigger' => $this->trigger,
            'status' => $this->status,
            'startedAt' => $fmt($this->created_at),
            'collectedAt' => $fmt($this->collectedAt),
            'analyzedAt' => $fmt($this->analyzedAt),
            'progress' => [
                'total' => $jobs->count(),
                'done' => $jobs->where('status', SeoExtJob::DONE)->count(),
                'failed' => $jobs->where('status', SeoExtJob::FAILED)->count(),
                'waiting' => $jobs->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->count(),
            ],
            'jobs' => $jobs->map(fn (SeoExtJob $j) => [
                'kind' => $j->kind, 'label' => \App\Modules\SeoManager\Services\Ubersuggest::KINDS[$j->kind] ?? $j->kind,
                'query' => $j->query, 'status' => $j->status, 'rows' => (int) $j->captured, 'error' => $j->error,
            ])->values()->all(),
            'plan' => $this->plan ?: [],
            'summary' => $this->summary,
            'report' => $withReport ? ($this->report ?: null) : null,
            'stats' => $this->stats ?: [],
            'aiSource' => $this->aiSource,
            'error' => $this->error,
        ];
    }
}
