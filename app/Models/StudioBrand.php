<?php

namespace App\Models;

/**
 * A company the Studio posts for (anee.io, John Tugare, Dragon Scale Games):
 * its default theme and its connected social accounts. Shared by every admin.
 */
class StudioBrand extends BaseModel
{
    protected $table = 'studio_brands';

    protected $fillable = ['usersId', 'brandKey', 'name', 'website', 'themeId', 'logoPath', 'description', 'defaultHashtags', 'platforms', 'sortOrder', 'delete_status'];

    protected $casts = ['themeId' => 'integer', 'sortOrder' => 'integer', 'platforms' => 'array'];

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

    /**
     * The platforms this company posts to (2026-12-09), in the order of
     * config('studio.platforms'): its own choice (Studio > Settings), else the
     * personal or company defaults (config('studio.brand_platforms')). Platforms
     * that are turned off (X) are never in it.
     *
     * @return list<string>
     */
    public function platformKeys(): array
    {
        $chosen = is_array($this->platforms) ? $this->platforms : self::defaultPlatforms((string) $this->brandKey);
        $offered = \App\Services\Studio\Platforms\StudioPlatforms::offered();

        return array_values(array_filter(array_keys($offered), fn ($p) => in_array($p, $chosen, true)));
    }

    public function usesPlatform(string $platform): bool
    {
        return in_array($platform, $this->platformKeys(), true);
    }

    /** True for a personal brand (posts on the admin's own profiles): John Tugare. */
    public function isPersonal(): bool
    {
        return in_array((string) $this->brandKey, (array) config('studio.brand_platforms.personal_keys', []), true);
    }

    /** @return list<string> */
    public static function defaultPlatforms(string $brandKey): array
    {
        $cfg = (array) config('studio.brand_platforms', []);
        $personal = in_array($brandKey, (array) ($cfg['personal_keys'] ?? []), true);

        return array_values((array) ($cfg[$personal ? 'personal' : 'company'] ?? []));
    }

    /** "JT" for John Tugare; one letter for a one-word name ("anee.io" is "A", not "AI"). */
    public function initials(): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim((string) $this->name)) ?: []));
        $letters = array_map(fn ($w) => mb_strtoupper(mb_substr(preg_replace('/^[^\p{L}\p{N}]+/u', '', $w) ?: $w, 0, 1)), array_slice($words, 0, 2));

        return implode('', $letters) ?: 'B';
    }

    /** The logo uploaded in Studio > Settings (the Post designer's logo layers draw this one). */
    public function logoUrl(): ?string
    {
        return \App\Services\Studio\StudioStorage::assetUrl($this->logoPath);
    }

    /**
     * The picture that stands for the company on the Studio's pages: its own
     * logo, else its theme's mark (anee.io's leaves, the games' dragon, John
     * Tugare's plane); null when neither is there (its initials are shown).
     */
    public function iconUrl(): ?string
    {
        return $this->logoUrl() ?: optional($this->theme)->logoUrl();
    }

    /** The tile behind the initials: the theme's main colour, and a text colour that can be read on it. */
    public function tileColors(): array
    {
        $bg = (string) (optional($this->theme)->colors['primary'] ?? '#556ee6');
        if (! preg_match('/^#[0-9a-f]{6}$/i', $bg)) {
            $bg = '#556ee6';
        }
        [$r, $g, $b] = array_map(fn ($h) => hexdec($h) / 255, str_split(substr($bg, 1), 2));
        $lin = fn ($c) => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $light = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);

        return ['bg' => strtolower($bg), 'ink' => $light > 0.4 ? '#141629' : '#ffffff'];
    }
}
