<?php

namespace App\Models;

/**
 * A look for the editor's texts (trivia cards, titles, lower thirds): colours,
 * fonts, the trivia label and corner radius. Shared by every admin.
 */
class StudioTheme extends BaseModel
{
    protected $table = 'studio_themes';

    public const COLOR_KEYS = [
        'primary' => 'Main colour', 'accent' => 'Accent', 'text' => 'Text on video', 'card' => 'Card',
        'cardText' => 'Text on card', 'label' => 'Label', 'labelText' => 'Label text', 'stroke' => 'Outline / shadow',
    ];

    protected $fillable = ['usersId', 'themeKey', 'name', 'colors', 'headingFont', 'bodyFont', 'triviaLabel', 'radius', 'logoPath', 'style', 'sortOrder', 'delete_status'];

    protected $casts = ['colors' => 'array', 'style' => 'array', 'radius' => 'integer', 'sortOrder' => 'integer'];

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

    /** The theme's mark (the logo its trivia cards can show). */
    public function logoUrl(): ?string
    {
        return \App\Services\Studio\StudioStorage::assetUrl($this->logoPath);
    }

    /** What the editor's JavaScript draws with. */
    public function toEditor(): array
    {
        $colors = array_merge(array_fill_keys(array_keys(self::COLOR_KEYS), '#ffffff'), (array) $this->colors);

        return [
            'id' => $this->id,
            'key' => $this->themeKey,
            'name' => $this->name,
            'colors' => $colors,
            'headingFont' => $this->headingFont,
            'bodyFont' => $this->bodyFont,
            'triviaLabel' => $this->triviaLabel,
            'radius' => (int) $this->radius,
            'style' => (array) $this->style,
            'logoUrl' => \App\Services\Studio\StudioStorage::assetUrl($this->logoPath),
            // the long logo (mark and name as one picture) the Post designer puts in its
            // lockups: white for dark pages and photos, colour for light pages
            'longLogoUrl' => \App\Services\Studio\StudioStorage::assetUrl($this->style['longLogo'] ?? null),
            'longLogoOnLightUrl' => \App\Services\Studio\StudioStorage::assetUrl($this->style['longLogoOnLight'] ?? null),
        ];
    }
}
