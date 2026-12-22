<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;

/**
 * One week's content growth of one website (Services\Growth\Growth): keywords researched in rounds
 * with Ubersuggest, what people ask, article ideas, the articles written, then the action plan.
 */
class SeoGrowthRun extends BaseModel
{
    protected $table = 'seo_growth_runs';

    const QUEUED = 'queued';
    const RUNNING = 'running';
    const DONE = 'done';
    const FAILED = 'failed';

    const STEPS = ['research' => 'Keyword research', 'questions' => 'What people ask', 'plan' => 'Article ideas', 'answers' => 'Answers to what people ask', 'write' => 'Writing', 'place' => 'Into the action plan'];

    protected $fillable = [
        'usersId', 'siteId', 'week', 'trigger', 'status', 'step', 'steps', 'rounds', 'lookups', 'found', 'picked', 'questions', 'ideas', 'written',
        'batchId', 'log', 'error', 'startedAt', 'beatAt', 'finishedAt', 'delete_status',
    ];

    protected $casts = [
        'steps' => 'array',
        'log' => 'array',
        'week' => 'date:Y-m-d',
        'startedAt' => 'datetime',
        'beatAt' => 'datetime',
        'finishedAt' => 'datetime',
        'rounds' => 'integer',
        'lookups' => 'integer',
        'found' => 'integer',
        'picked' => 'integer',
        'questions' => 'integer',
        'ideas' => 'integer',
        'written' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function open(): bool
    {
        return in_array($this->status, [self::QUEUED, self::RUNNING], true);
    }

    /** One step's state: waiting | running | done | skipped | failed, with a note in words. */
    public function mark(string $step, string $state, ?string $note = null): void
    {
        $steps = $this->steps ?: [];
        $steps[$step] = ['label' => self::STEPS[$step] ?? $step, 'state' => $state, 'note' => $note !== null ? mb_substr($note, 0, 600) : ($steps[$step]['note'] ?? null)];
        $this->steps = $steps;
        $this->beatAt = now();
        $this->save();
    }
}
