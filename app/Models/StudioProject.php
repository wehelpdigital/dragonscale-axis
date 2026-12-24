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

    /** A design's pages at most (studio-design-ui.js MAX_PAGES): the most photos a post takes (StudioSchedulerController::MAX_FILES). */
    public const MAX_PAGES = 20;

    protected $fillable = [
        'usersId', 'kind', 'brandId', 'themeId', 'name', 'presetKey', 'width', 'height', 'fps', 'maxSeconds',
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

    /**
     * The files of the last export, in page order: the one file of a video or a design of one page, or one a page
     * of a design of several pages (2026-12-24: exported together with the same meta.exportKey, meta.page their
     * place, saved from the last page to the first, so lastExportId is page 1).
     *
     * @return list<int>
     */
    public function lastExportIds(): array
    {
        if (! $this->lastExportId) {
            return [];
        }
        $last = $this->relationLoaded('lastExport') ? $this->lastExport : $this->lastExport()->first();
        $meta = $last ? (array) $last->meta : [];
        $key = (string) ($meta['exportKey'] ?? '');
        if ($key === '' || (int) ($meta['pages'] ?? 0) < 2) {
            return [(int) $this->lastExportId];
        }
        $ids = StudioMedia::active()->where('usersId', $this->usersId)->where('projectId', $this->id)->where('source', 'export')
            ->where('status', 'ready')->where('id', '<=', $this->lastExportId)->orderByDesc('id')->limit(self::MAX_PAGES * 3)->get(['id', 'meta'])
            ->filter(fn ($m) => (((array) $m->meta)['exportKey'] ?? null) === $key)
            ->sortBy(fn ($m) => (int) (((array) $m->meta)['page'] ?? 0))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        return $ids ?: [(int) $this->lastExportId];
    }

    public function isDesign(): bool
    {
        return $this->kind === 'design';
    }

    /** The size preset: a video preset, or a design size for designs. */
    public function preset(): array
    {
        $group = $this->isDesign() ? 'studio.design_sizes.' : 'studio.presets.';

        return (array) config($group . $this->presetKey, ['label' => 'Custom', 'icon' => 'bx-crop']);
    }

    /** Where the project opens: the editor, or the Post designer. */
    public function openUrl(): string
    {
        return $this->isDesign() ? route('studio-design.index', ['id' => $this->id]) : route('studio-editor.index', ['id' => $this->id]);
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
