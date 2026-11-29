<?php

namespace App\Models;

/**
 * An edit in the Studio editor: its size preset (TikTok, Reels, Shorts...),
 * resolution, length limit and the timeline itself (JSON written by the
 * editor's JavaScript: tracks of clips, texts and sounds). Per admin.
 */
class StudioProject extends BaseModel
{
    protected $table = 'studio_projects';

    /** A timeline bigger than this is refused (it is clips and numbers, never media). */
    public const MAX_TIMELINE_BYTES = 2 * 1024 * 1024;

    protected $fillable = [
        'usersId', 'brandId', 'themeId', 'name', 'presetKey', 'width', 'height', 'fps', 'maxSeconds',
        'timeline', 'durationMs', 'thumbPath', 'lastExportId', 'lastOpenedAt', 'delete_status',
    ];

    protected $casts = [
        'brandId' => 'integer',
        'themeId' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'fps' => 'integer',
        'maxSeconds' => 'integer',
        'durationMs' => 'integer',
        'lastExportId' => 'integer',
        'lastOpenedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    public function lastExport()
    {
        return $this->belongsTo(StudioMedia::class, 'lastExportId');
    }

    public function preset(): array
    {
        return (array) config('studio.presets.' . $this->presetKey, ['label' => 'Custom', 'icon' => 'bx-crop']);
    }

    public function timelineArray(): array
    {
        $data = json_decode((string) $this->timeline, true);

        return is_array($data) ? $data : [];
    }

    public function thumbUrl(): ?string
    {
        return $this->thumbPath ? route('studio-asset', ['p' => $this->thumbPath]) : null;
    }

    public function durationLabel(): string
    {
        $s = (int) round($this->durationMs / 1000);

        return sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }
}
