<?php

namespace App\Models;

/**
 * A folder of the admin's swipe file (2026-12-16, StudioSwipes): Hooks,
 * Carousels, Ads to copy... Each saved post sits in one, or in none.
 */
class StudioSwipeCategory extends BaseModel
{
    protected $table = 'studio_swipe_categories';

    /** The colours a new category takes in turn (readable as a dot and as a badge with white words). */
    public const COLORS = ['#0d9488', '#2563eb', '#7c3aed', '#db2777', '#ea580c', '#ca8a04', '#16a34a', '#475569'];

    protected $fillable = ['usersId', 'name', 'color', 'sortOrder', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'sortOrder' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sortOrder')->orderBy('name');
    }

    public function toBrief(?int $count = null): array
    {
        return array_filter([
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'color' => $this->color ?: self::COLORS[0],
            'count' => $count,
        ], fn ($v) => $v !== null);
    }
}
