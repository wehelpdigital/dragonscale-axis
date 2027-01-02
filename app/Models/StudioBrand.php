<?php

namespace App\Models;

use Illuminate\Support\Facades\Schema;

/**
 * A company the Studio posts for (anee.io, Dragon Scale Games...): its default theme and its
 * connected social accounts, shared by every admin; or (2026-12-31) an admin's own "Personal
 * account" (ownerId: their own Facebook profile, Instagram and LinkedIn), which only that admin
 * sees. John Tugare's is the first admin's; every other admin gets one of their own
 * (brandKey personal-{id}) when they open Studio > Settings.
 */
class StudioBrand extends BaseModel
{
    protected $table = 'studio_brands';

    protected $fillable = ['usersId', 'ownerId', 'brandKey', 'name', 'website', 'themeId', 'logoPath', 'description', 'defaultHashtags', 'platforms', 'sortOrder', 'delete_status'];

    protected $casts = ['themeId' => 'integer', 'sortOrder' => 'integer', 'platforms' => 'array', 'ownerId' => 'integer'];

    /** The brandKey of an admin's own personal account: personal-{their id}. */
    public const PERSONAL_PREFIX = 'personal-';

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

    /**
     * (2026-12-31) What one admin sees: every company and their own personal account (never another
     * admin's). A personal brand from before owners were kept (no ownerId) is everyone's.
     */
    public function scopeVisibleTo($query, ?int $userId)
    {
        // (2027-01-02) a sub account with Studio only through Veterinary Dentistry's Group Poster sees that company alone
        $only = \App\Support\ModuleAccess::studioBrandKeys($userId);
        if ($only !== null) {
            return $query->whereIn('brandKey', $only ?: ['-']);
        }
        if (! self::hasOwners()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull('ownerId')->orWhere('ownerId', (int) $userId));
    }

    public function visibleTo(?int $userId): bool
    {
        $only = \App\Support\ModuleAccess::studioBrandKeys($userId);
        if ($only !== null) {
            return in_array((string) $this->brandKey, $only, true);
        }

        return empty($this->ownerId) || (int) $this->ownerId === (int) $userId;
    }

    private static ?bool $owners = null;

    /** True once studio_brands.ownerId is there (migration 2026_12_31_300000). */
    public static function hasOwners(): bool
    {
        try {
            return self::$owners ??= Schema::hasColumn('studio_brands', 'ownerId');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function forgetOwners(): void
    {
        self::$owners = null;
    }

    /**
     * (2026-12-31) The admin's own personal account: theirs, else a personal brand from before owners
     * were kept (shared). With $create, one is made for them when they have none: named after them,
     * posting on their own Facebook profile, Instagram and LinkedIn (one removed before comes back).
     */
    public static function personalFor(?int $userId, bool $create = false): ?self
    {
        // (2027-01-02) an account limited to some companies has no personal account in Studio
        if (! $userId || \App\Support\ModuleAccess::studioBrandKeys($userId) !== null) {
            return null;
        }
        if (self::hasOwners()) {
            $own = self::active()->where('ownerId', $userId)->ordered()->first();
            if ($own) {
                return $own;
            }
        }
        $legacy = self::active()->ordered()->get()->first(fn (self $b) => $b->isPersonal() && empty($b->ownerId));
        if ($legacy || ! $create || ! self::hasOwners()) {
            return $legacy;
        }
        $name = trim((string) User::whereKey($userId)->value('name'));
        $key = self::PERSONAL_PREFIX . $userId;
        $row = self::where('brandKey', $key)->first() ?? new self(['brandKey' => $key]);
        $row->forceFill([
            'usersId' => $userId, 'ownerId' => $userId,
            'name' => $row->exists && trim((string) $row->name) !== '' ? $row->name : (mb_substr($name !== '' ? $name : 'My personal account', 0, 80)),
            'platforms' => $row->exists && is_array($row->platforms) ? $row->platforms : self::defaultPlatforms($key),
            'sortOrder' => $row->exists ? (int) $row->sortOrder : (int) (self::active()->get()->filter(fn (self $b) => $b->isPersonal())->min('sortOrder') ?? 0),
            'delete_status' => 'active',
        ])->save();

        return $row;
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

    /** True for a personal brand (posts on the admin's own profiles): John Tugare's, and since 2026-12-31 each admin's own. */
    public function isPersonal(): bool
    {
        return ! empty($this->ownerId) || self::isPersonalKey((string) $this->brandKey);
    }

    public static function isPersonalKey(string $brandKey): bool
    {
        return in_array($brandKey, (array) config('studio.brand_platforms.personal_keys', []), true) || str_starts_with($brandKey, self::PERSONAL_PREFIX);
    }

    /** @return list<string> */
    public static function defaultPlatforms(string $brandKey): array
    {
        $cfg = (array) config('studio.brand_platforms', []);
        $personal = self::isPersonalKey($brandKey);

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
