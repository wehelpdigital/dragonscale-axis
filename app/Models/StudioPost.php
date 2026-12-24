<?php

namespace App\Models;

use Illuminate\Support\Str;

/**
 * A post scheduled from the Studio: one brand, its files (mediaIds: none, one
 * video or photo, several photos, or since 2026-12-24 photos and videos
 * together), one caption and one time, going to several accounts
 * (studio_post_targets, each with its own status and, where a platform takes
 * only some of the files, its own mediaIds). The post's status sums its targets up.
 */
class StudioPost extends BaseModel
{
    protected $table = 'studio_posts';

    public const STATUSES = [
        'draft' => ['Draft', 'bg-secondary'],
        'scheduled' => ['Scheduled', 'bg-info text-white'],
        'publishing' => ['Publishing', 'bg-primary'],
        'published' => ['Published', 'bg-success'],
        'partial' => ['Partly published', 'bg-warning text-dark'],
        'failed' => ['Failed', 'bg-danger'],
        'canceled' => ['Canceled', 'bg-light text-dark'],
    ];

    protected $fillable = ['usersId', 'brandId', 'mediaId', 'mediaIds', 'groupKey', 'title', 'caption', 'scheduledAt', 'autoTime', 'autoDay', 'priority', 'status', 'publishedAt', 'delete_status',
        'link', // 2026-12-18: a link post's address and preview (StudioLinkPreview); a link post has no files
        'custom', // 2026-12-18: the admin wrote it ("Custom"): the AI writer learns from its captions (StudioVoice)
    ];

    protected $casts = [
        'brandId' => 'integer',
        'mediaId' => 'integer',
        'mediaIds' => 'array', // 2026-12-14: the post's files in order (a carousel); null = only mediaId, or words only
        'autoTime' => 'boolean', // 2026-12-14: the best-time engine picks (and may move) the time
        'autoDay' => 'boolean', // 2026-12-16: ... and the best day of the coming week ("Best day & time"); autoTime is true too
        'priority' => 'boolean', // 2026-12-17: "Priority": the account's nearest AI time, the AI-picked posts after it moved back; autoTime is true too
        'scheduledAt' => 'datetime',
        'publishedAt' => 'datetime',
        'link' => 'array',
        'custom' => 'boolean',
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

    public function media()
    {
        return $this->belongsTo(StudioMedia::class, 'mediaId');
    }

    public function targets()
    {
        return $this->hasMany(StudioPostTarget::class, 'postId')->where('delete_status', 'active');
    }

    /**
     * A link post's link (2026-12-18): {url, title, description, image, site, kind: page|youtube,
     * videoId}, or null. The post has no files; each platform shows the link's preview card.
     */
    public function linkData(): ?array
    {
        $l = is_array($this->link) ? $this->link : null;
        $url = trim((string) ($l['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        return [
            'url' => $url,
            'title' => ($t = trim((string) ($l['title'] ?? ''))) !== '' ? $t : null,
            'description' => ($t = trim((string) ($l['description'] ?? ''))) !== '' ? $t : null,
            'image' => ($t = trim((string) ($l['image'] ?? ''))) !== '' ? $t : null,
            'site' => ($t = trim((string) ($l['site'] ?? ''))) !== '' ? $t : null,
            'kind' => ($l['kind'] ?? '') === 'youtube' ? 'youtube' : 'page',
            'videoId' => ($t = trim((string) ($l['videoId'] ?? ''))) !== '' ? $t : null,
        ];
    }

    /** The post's files in order: mediaIds, else mediaId, else none (a words-only post). */
    public function mediaIdList(): array
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($this->mediaIds ?? [])), fn ($id) => $id > 0));
        if ($ids === [] && $this->mediaId) {
            $ids = [(int) $this->mediaId];
        }

        return $ids;
    }

    public function excerpt(int $length = 80): string
    {
        // 2026-12-18: a link post with no words is named by its link
        $link = $this->title || trim((string) $this->caption) !== '' ? null : $this->linkData();
        $text = trim((string) ($this->title ?: $this->caption ?: ($link ? ($link['title'] ?: $link['url']) : '')));

        return $text === '' ? '(no caption)' : Str::limit(preg_replace('/\s+/u', ' ', $text), $length);
    }

    /** The post's status from its targets' (once any of them has started). */
    public function refreshStatus(): void
    {
        $states = $this->targets()->pluck('status')->all();
        if ($states === [] || in_array($this->status, ['draft', 'canceled'], true)) {
            return;
        }
        $count = array_count_values($states);
        $total = count($states);
        $published = $count['published'] ?? 0;
        $failed = $count['failed'] ?? 0;
        $canceled = $count['canceled'] ?? 0;
        $working = ($count['publishing'] ?? 0) + ($count['processing'] ?? 0);
        $waiting = $count['scheduled'] ?? 0;

        $status = match (true) {
            $working > 0 => 'publishing',
            $waiting > 0 && $published + $failed === 0 => 'scheduled',
            $waiting > 0 => 'publishing',
            $published > 0 && $published + $canceled === $total => 'published',
            $published > 0 => 'partial',
            $failed > 0 => 'failed',
            default => 'canceled',
        };
        $this->forceFill([
            'status' => $status,
            'publishedAt' => in_array($status, ['published', 'partial'], true) ? ($this->publishedAt ?: now('Asia/Manila')) : $this->publishedAt,
        ])->save();
    }
}
