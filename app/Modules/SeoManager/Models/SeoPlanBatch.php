<?php

namespace App\Modules\SeoManager\Models;

use App\Models\BaseModel;
use App\Modules\OutreachEngine\Support\Businesses;

/**
 * A batch of the action plan: everything one analysis of a company found to do, in task groups.
 * Marked done, it keeps the numbers from before it and records what changed after it
 * (Services\Plans\PlanResults).
 */
class SeoPlanBatch extends BaseModel
{
    protected $table = 'seo_plan_batches';

    const OPEN = 'open';
    const DONE = 'done';

    protected $fillable = [
        'usersId', 'businessKey', 'planId', 'number', 'status', 'startedAt', 'doneAt', 'doneBy',
        'baseline', 'records', 'nextRecordAt', 'readyToFix', 'readyAt', 'readyBy', 'madeBy', 'label', 'delete_status',
    ];

    protected $casts = [
        'number' => 'integer',
        'baseline' => 'array',
        'records' => 'array',
        'startedAt' => 'datetime',
        'doneAt' => 'datetime',
        'nextRecordAt' => 'datetime',
        'readyToFix' => 'boolean',
        'readyAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function items()
    {
        return $this->hasMany(SeoPlanItem::class, 'batchId')->where('delete_status', 'active')->orderBy('itemOrder')->orderBy('id');
    }

    public function business(): string
    {
        return Businesses::get($this->businessKey)['name'] ?? (string) $this->businessKey;
    }

    public function name(): string
    {
        return 'Batch ' . $this->number . ($this->label ? ': ' . $this->label : '');
    }

    /** @param iterable|null $items its items, when already read */
    public function toBrief(?iterable $items = null): array
    {
        $items = collect($items ?? $this->items()->get(['id', 'batchId', 'status', 'checkState', 'siteId']));
        $done = $items->where('status', SeoPlanItem::DONE);
        $fmt = fn ($d) => $d ? $d->timezone('Asia/Manila')->format('Y-m-d H:i') : null;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'name' => $this->name(),
            'businessKey' => $this->businessKey,
            'status' => $this->status,
            'madeAt' => $fmt($this->created_at),
            'analysis' => (bool) $this->planId,   // false: what checks found with no batch open (PlanIntake), or the admin's own
            'own' => $this->madeBy !== null && $this->madeBy !== 'DS AXIS content growth',   // made by the admin (PlanOwn)
            'growth' => $this->madeBy === 'DS AXIS content growth',   // the week's articles (Services\Growth)
            'startedAt' => $fmt($this->startedAt),
            'doneAt' => $fmt($this->doneAt),
            'doneBy' => $this->doneBy,
            'total' => $items->count(),
            'todo' => $items->where('status', SeoPlanItem::TODO)->count(),
            'done' => $done->count(),
            'skipped' => $items->where('status', SeoPlanItem::SKIPPED)->count(),
            'confirmed' => $done->where('checkState', SeoPlanItem::OK)->count(),
            'notSeen' => $done->whereIn('checkState', [SeoPlanItem::MISSING, SeoPlanItem::BACK])->count(),
            'waiting' => $done->where('checkState', SeoPlanItem::WAITING)->count(),
            'ready' => (bool) $this->readyToFix,   // the desktop app may fix it (Services\Desktop)
            'readyAt' => $fmt($this->readyAt),
            'readyBy' => $this->readyBy,
        ];
    }
}
