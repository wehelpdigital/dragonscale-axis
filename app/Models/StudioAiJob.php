<?php

namespace App\Models;

/**
 * An AI image or video being made (App\Services\Studio\StudioAi). Images are
 * made in one call; videos (Sora, Veo) are started, then checked until they
 * are done, by the page that asked and by studio:run.
 */
class StudioAiJob extends BaseModel
{
    protected $table = 'studio_ai_jobs';

    protected $fillable = [
        'usersId', 'mediaId', 'kind', 'provider', 'model', 'prompt', 'params', 'externalId', 'status',
        'progress', 'error', 'attempts', 'startedAt', 'finishedAt', 'nextCheckAt', 'delete_status',
    ];

    protected $casts = [
        'mediaId' => 'integer',
        'params' => 'array',
        'progress' => 'integer',
        'attempts' => 'integer',
        'startedAt' => 'datetime',
        'finishedAt' => 'datetime',
        'nextCheckAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function media()
    {
        return $this->belongsTo(StudioMedia::class, 'mediaId');
    }

    public function finished(): bool
    {
        return in_array($this->status, ['done', 'failed'], true);
    }

    public function toStatus(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'status' => $this->status,
            'progress' => (int) $this->progress,
            'error' => $this->error,
            'media' => $this->media && $this->status === 'done' ? $this->media->toLibrary() : null,
        ];
    }
}
