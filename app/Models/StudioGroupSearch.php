<?php

namespace App\Models;

/**
 * Words a company's groups are searched for on Facebook ("organic farming").
 * The "DS AXIS Facebook Sharer" extension searches them now and then, and the
 * groups that fit the admin's requirements are joined (StudioGroupFinder).
 */
class StudioGroupSearch extends BaseModel
{
    protected $table = 'studio_group_searches';

    protected $fillable = ['usersId', 'brandId', 'term', 'status', 'lastSearchedAt', 'searches', 'found', 'lastFound', 'lastSeen', 'lastError', 'delete_status'];

    protected $casts = [
        'brandId' => 'integer',
        'lastSearchedAt' => 'datetime',
        'searches' => 'integer',
        'found' => 'integer',
        'lastFound' => 'integer',
        'lastSeen' => 'integer',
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
