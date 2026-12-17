<?php

namespace App\Models;

/**
 * Facebook > Friend finder: one target industry, worked on one at a time. It is a
 * company (Studio brand) whose Facebook groups the admin joined: who to befriend
 * (words for the AI) and which of its groups to read (null: all of them).
 */
class FbfIndustry extends BaseModel
{
    protected $table = 'fbf_industries';

    protected $fillable = ['usersId', 'brandId', 'name', 'lookFor', 'groupIds', 'status', 'sortOrder', 'poolDoneAt', 'lastUsedAt', 'delete_status'];

    protected $casts = [
        'brandId' => 'integer',
        'groupIds' => 'array',
        'sortOrder' => 'integer',
        'poolDoneAt' => 'datetime',
        'lastUsedAt' => 'datetime',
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
}
