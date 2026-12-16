<?php

namespace App\Models;

use App\Services\Studio\StudioStorage;
use App\Services\Studio\StudioSwipes;
use Illuminate\Support\Str;

/**
 * One post saved to the admin's swipe file (2026-12-16, StudioSwipes): saved
 * with the "DS AXIS Swipe File" extension's Save button on a post (or its
 * right-click menu, or by hand on the Swipe file page), with a screenshot of
 * how it looked, its words, where it came from, a category and a note.
 */
class StudioSwipe extends BaseModel
{
    protected $table = 'studio_swipes';

    protected $fillable = [
        'usersId', 'categoryId', 'platform', 'url', 'urlKey', 'pageUrl', 'authorName', 'authorUrl', 'title', 'text', 'note',
        'mediaType', 'mediaUrl', 'shotPath', 'shotWidth', 'shotHeight', 'postedAt', 'stats', 'savedFrom', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'categoryId' => 'integer',
        'shotWidth' => 'integer',
        'shotHeight' => 'integer',
        'postedAt' => 'datetime',
        'stats' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function category()
    {
        return $this->belongsTo(StudioSwipeCategory::class, 'categoryId');
    }

    /** What the Swipe file page and the extension show of it. */
    public function toCard(): array
    {
        $platform = StudioSwipes::PLATFORMS[$this->platform] ?? StudioSwipes::PLATFORMS['web'];
        $category = $this->relationLoaded('category') ? $this->category : null;

        return [
            'id' => (int) $this->id,
            'platform' => (string) $this->platform,
            'platformLabel' => $platform['label'],
            'platformIcon' => $platform['icon'],
            'platformColor' => $platform['color'],
            'url' => $this->url,
            'pageUrl' => $this->pageUrl,
            'host' => $this->url ? (parse_url($this->url, PHP_URL_HOST) ?: null) : null,
            'authorName' => $this->authorName,
            'authorUrl' => $this->authorUrl,
            'title' => $this->title,
            'text' => (string) $this->text,
            'excerpt' => Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $this->text)), 280),
            'note' => (string) $this->note,
            'mediaType' => $this->mediaType,
            'mediaUrl' => $this->mediaUrl,
            'shot' => StudioStorage::assetUrl($this->shotPath),
            'shotWidth' => $this->shotWidth,
            'shotHeight' => $this->shotHeight,
            'postedAt' => $this->postedAt ? $this->postedAt->format('Y-m-d H:i:s') : null,
            'postedOn' => $this->postedAt ? $this->postedAt->format('M j, Y') : null,
            'stats' => is_array($this->stats) ? $this->stats : [],
            'savedFrom' => $this->savedFrom,
            'categoryId' => $this->categoryId ? (int) $this->categoryId : null,
            'category' => $category && $category->delete_status === 'active' ? $category->toBrief() : null,
            'savedAt' => $this->created_at ? $this->created_at->format('Y-m-d H:i:s') : null,
            'savedOn' => $this->created_at ? $this->created_at->format('M j, Y') : null,
            'savedAgo' => $this->created_at ? $this->created_at->diffForHumans() : null,
        ];
    }
}
