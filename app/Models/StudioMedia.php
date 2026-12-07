<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * One file in an admin's Studio library: a recording, an upload, an AI
 * result, a music track from the free library, a voiceover or an exported
 * video/photo. The bytes live on the public disk (the bucket in production)
 * under studio/{usersId}/...; the browser always reads them through
 * /studio-media-file (same origin, so the editor's canvas is never tainted).
 */
class StudioMedia extends BaseModel
{
    protected $table = 'studio_media';

    public const KINDS = ['video', 'image', 'audio'];

    public const SOURCES = [
        'record' => 'Recorded', 'upload' => 'Uploaded', 'ai' => 'AI', 'export' => 'Export',
        'library' => 'Music library', 'voiceover' => 'Voiceover', 'meet' => 'Meeting', 'stock' => 'Free photo',
    ];

    protected $fillable = [
        'usersId', 'projectId', 'kind', 'source', 'name', 'path', 'mime', 'sizeBytes', 'width', 'height',
        'durationMs', 'thumbPath', 'status', 'meta', 'delete_status',
    ];

    protected $casts = [
        'projectId' => 'integer',
        'sizeBytes' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'durationMs' => 'integer',
        'meta' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeReady($query)
    {
        return $query->where('status', 'ready');
    }

    public function fileUrl(): string
    {
        return route('studio-media.file', ['id' => $this->id]);
    }

    public function thumbUrl(): ?string
    {
        if ($this->thumbPath) {
            return route('studio-media.file', ['id' => $this->id, 'thumb' => 1]);
        }

        return $this->kind === 'image' && $this->status === 'ready' ? $this->fileUrl() : null;
    }

    /**
     * A link anyone can fetch for $hours (Instagram and Facebook pull the
     * video from a URL); the file name on the end is only for their logs.
     */
    public function publicUrl(int $hours = 6): string
    {
        return URL::temporarySignedRoute('studio-public-media', now()->addHours($hours), [
            'id' => $this->id,
            'name' => Str::slug(pathinfo($this->name, PATHINFO_FILENAME) ?: 'media') . '.' . $this->extension(),
        ]);
    }

    public function extension(): string
    {
        $ext = strtolower(pathinfo((string) $this->path, PATHINFO_EXTENSION));
        if ($ext !== '') {
            return $ext;
        }

        return match (true) {
            str_contains((string) $this->mime, 'mp4') => 'mp4',
            str_contains((string) $this->mime, 'webm') => 'webm',
            str_contains((string) $this->mime, 'jpeg') => 'jpg',
            str_contains((string) $this->mime, 'png') => 'png',
            str_contains((string) $this->mime, 'mpeg') => 'mp3',
            default => 'bin',
        };
    }

    public function exists(): bool
    {
        return $this->path && Storage::disk('public')->exists($this->path);
    }

    public function durationSeconds(): ?float
    {
        return $this->durationMs ? round($this->durationMs / 1000, 2) : null;
    }

    public function humanSize(): string
    {
        $b = (int) $this->sizeBytes;
        foreach (['B', 'KB', 'MB', 'GB'] as $unit) {
            if ($b < 1024 || $unit === 'GB') {
                return ($unit === 'B' ? $b : number_format($b, $b < 10 ? 1 : 0)) . ' ' . $unit;
            }
            $b /= 1024;
        }

        return '';
    }

    /** What the library and the editor's JavaScript know about a file. */
    public function toLibrary(): array
    {
        $meta = (array) $this->meta;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'source' => $this->source,
            'sourceLabel' => self::SOURCES[$this->source] ?? $this->source,
            'name' => $this->name,
            'mime' => $this->mime,
            'size' => (int) $this->sizeBytes,
            'sizeLabel' => $this->humanSize(),
            'width' => $this->width,
            'height' => $this->height,
            'duration' => $this->durationSeconds(),
            'status' => $this->status,
            'url' => $this->status === 'ready' ? $this->fileUrl() : null,
            'thumb' => $this->thumbUrl(),
            'projectId' => $this->projectId,
            'attribution' => $meta['attribution'] ?? null,
            // An export's music credits (CC BY tracks ask for one in the caption).
            'credits' => array_values(array_filter((array) ($meta['attributions'] ?? []), 'is_string')),
            'license' => $meta['license'] ?? null,
            'prompt' => $meta['prompt'] ?? null,
            'error' => $meta['error'] ?? null,
            'createdAt' => optional($this->created_at)->format('M j, Y g:i A'),
        ];
    }
}
