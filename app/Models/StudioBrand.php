<?php

namespace App\Models;

/**
 * A company the Studio posts for (anee.io, John Tugare, Dragon Scale Games):
 * its default theme and its connected social accounts. Shared by every admin.
 */
class StudioBrand extends BaseModel
{
    protected $table = 'studio_brands';

    protected $fillable = ['usersId', 'brandKey', 'name', 'website', 'themeId', 'logoPath', 'description', 'defaultHashtags', 'sortOrder', 'delete_status'];

    protected $casts = ['themeId' => 'integer', 'sortOrder' => 'integer'];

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

    public function theme()
    {
        return $this->belongsTo(StudioTheme::class, 'themeId');
    }

    public function accounts()
    {
        return $this->hasMany(StudioAccount::class, 'brandId')->where('delete_status', 'active');
    }

    public function initials(): string
    {
        $words = array_values(array_filter(preg_split('/[\s.]+/', trim((string) $this->name)) ?: []));
        $letters = array_map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice($words, 0, 2));

        return implode('', $letters) ?: 'B';
    }

    public function logoUrl(): ?string
    {
        return $this->logoPath ? route('studio-asset', ['p' => $this->logoPath]) : null;
    }
}
