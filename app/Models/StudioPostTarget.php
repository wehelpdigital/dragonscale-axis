<?php

namespace App\Models;

/**
 * One account a Studio post goes to. `processing` holds what an unfinished
 * publish waits on (an Instagram container, a TikTok publish id, a YouTube
 * upload), checked again at `nextCheckAt` by studio:run.
 */
class StudioPostTarget extends BaseModel
{
    protected $table = 'studio_post_targets';

    public const STATUSES = [
        'draft' => ['Draft', 'bg-secondary'],
        'scheduled' => ['Scheduled', 'bg-info text-white'],
        'publishing' => ['Uploading', 'bg-primary'],
        'processing' => ['Processing', 'bg-primary'],
        'published' => ['Published', 'bg-success'],
        'failed' => ['Failed', 'bg-danger'],
        'canceled' => ['Canceled', 'bg-light text-dark'],
    ];

    protected $fillable = [
        'postId', 'accountId', 'platform', 'status', 'caption', 'options', 'externalId', 'externalUrl',
        'processing', 'attempts', 'lastError', 'scheduledAt', 'nextCheckAt', 'publishedAt',
        'metrics', 'metricsAt', 'metricsNextAt', 'metricsNote', 'delete_status',
        'publishedCaption', // the caption as sent: links shortened, UTM codes added (2026-12-04)
    ];

    protected $casts = [
        'postId' => 'integer',
        'accountId' => 'integer',
        'options' => 'array',
        'processing' => 'array',
        'attempts' => 'integer',
        'scheduledAt' => 'datetime',
        'nextCheckAt' => 'datetime',
        'publishedAt' => 'datetime',
        'metrics' => 'array',
        'metricsAt' => 'datetime',
        'metricsNextAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    /** Targets belong to the post's admin; scope through the post. */
    public function scopeForUser($query, $userId)
    {
        return $query->whereIn('postId', StudioPost::select('id')->where('usersId', $userId));
    }

    public function post()
    {
        return $this->belongsTo(StudioPost::class, 'postId');
    }

    public function account()
    {
        return $this->belongsTo(StudioAccount::class, 'accountId');
    }

    public function option(string $key, $default = null)
    {
        return data_get((array) $this->options, $key, $default);
    }

    /**
     * This platform's caption as it goes out: the one sent (links shortened,
     * UTM codes added: StudioLinks, saved by StudioPublisher) once there is
     * one, else the caption as written.
     */
    public function captionText(): string
    {
        $sent = trim((string) $this->publishedCaption);

        return $sent !== '' ? $sent : $this->writtenCaption();
    }

    /** The caption as written: its own, or the post's (before any link is shortened). */
    public function writtenCaption(): string
    {
        $own = trim((string) $this->caption);

        return $own !== '' ? $own : trim((string) optional($this->post)->caption);
    }
}
