<?php

namespace App\Models;

/**
 * A content pillar the Post library sorts posts under (Educational, Critical
 * opinion, Amazing share, Quotes, ...). Shared by every admin, like the
 * companies; usersId is who added it (null = built in).
 */
class StudioPostPillar extends BaseModel
{
    protected $table = 'studio_post_pillars';

    protected $fillable = ['usersId', 'pillarKey', 'name', 'description', 'icon', 'color', 'sortOrder', 'delete_status'];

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
        return $query->orderBy('sortOrder')->orderBy('id');
    }

    public function toClient(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->pillarKey,
            'name' => $this->name,
            'description' => (string) $this->description,
            'icon' => $this->icon ?: 'bx-purchase-tag',
            'color' => $this->color ?: '#556ee6',
        ];
    }
}
