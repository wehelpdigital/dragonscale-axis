<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/** One check of a site: crawl + Search Console + GA4 + keywords + Ubersuggest -> issues + the AI's findings. */
class SeoRun extends BaseModel
{
    protected $table = 'seo_runs';

    const QUEUED = 'queued';
    const RUNNING = 'running';
    const DONE = 'done';
    const FAILED = 'failed';

    /** The steps, in order, as the page shows them. */
    const STEPS = [
        'crawl' => 'Read the pages',
        'site' => 'Site-wide checks',
        'speed' => 'Speed on phones',
        'gsc' => 'Search Console',
        'ga' => 'Google Analytics',
        'keywords' => 'Tracked keywords',
        'ubersuggest' => 'Ubersuggest',
        'issues' => 'Find the problems',
        'ai' => 'AI findings',
    ];

    protected $fillable = [
        'usersId', 'siteId', 'status', 'trigger', 'startedAt', 'finishedAt', 'steps', 'summary',
        'actions', 'stats', 'score', 'aiSource', 'error',
    ];

    protected $casts = [
        'startedAt' => 'datetime',
        'finishedAt' => 'datetime',
        'steps' => 'array',
        'actions' => 'array',
        'stats' => 'array',
        'score' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function step(string $key, string $state, ?string $note = null): void
    {
        $steps = $this->steps ?: [];
        $steps[$key] = ['label' => self::STEPS[$key] ?? $key, 'state' => $state, 'note' => $note !== null ? mb_substr($note, 0, 300) : null];
        $this->steps = $steps;
        $this->save();
    }

    public function toBrief(): array
    {
        $steps = [];
        foreach (self::STEPS as $key => $label) {
            $s = ($this->steps ?: [])[$key] ?? null;
            $steps[] = ['key' => $key, 'label' => $label, 'state' => $s['state'] ?? 'waiting', 'note' => $s['note'] ?? null];
        }

        return [
            'id' => $this->id,
            'siteId' => $this->siteId,
            'status' => $this->status,
            'trigger' => $this->trigger,
            'startedAt' => $this->startedAt ? $this->startedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'finishedAt' => $this->finishedAt ? $this->finishedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'queuedAt' => $this->created_at ? $this->created_at->format('Y-m-d H:i') : null,
            'steps' => $steps,
            'summary' => $this->summary,
            'actions' => $this->actions ?: [],
            'stats' => $this->stats ?: [],
            'score' => $this->score,
            'aiSource' => $this->aiSource,
            'error' => $this->error,
        ];
    }
}
