<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * A brand's connected account on one platform: a Facebook Page, an Instagram
 * professional account, a YouTube channel, a TikTok, a LinkedIn member or an
 * X account. Tokens are encrypted with APP_KEY and hidden from arrays.
 */
class StudioAccount extends BaseModel
{
    protected $table = 'studio_accounts';

    protected $fillable = [
        'usersId', 'brandId', 'platform', 'externalId', 'name', 'username', 'avatarUrl', 'profileUrl',
        'accessToken', 'refreshToken', 'tokenExpiresAt', 'refreshExpiresAt', 'scopes', 'meta',
        'status', 'lastError', 'lastUsedAt', 'connectedAt', 'delete_status',
    ];

    protected $hidden = ['accessToken', 'refreshToken'];

    protected $casts = [
        'brandId' => 'integer',
        'meta' => 'array',
        'tokenExpiresAt' => 'datetime',
        'refreshExpiresAt' => 'datetime',
        'lastUsedAt' => 'datetime',
        'connectedAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    /**
     * (2026-12-31, the user: "make company LinkedIn posts go to each admin's own profile") The accounts an
     * admin posts with: every company's pages, and of a platform whose one account posts for every company
     * (config oneForAll: the LinkedIn profile) only their own copies, so a company's LinkedIn post goes on
     * the profile of the admin who made it.
     */
    public function scopeUsableBy($query, ?int $userId)
    {
        $own = \App\Services\Studio\Platforms\StudioPlatforms::oneForAllPlatforms();
        if (! $own) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNotIn('platform', $own)->orWhere('usersId', (int) $userId));
    }

    public function usableBy(?int $userId): bool
    {
        return ! \App\Services\Studio\Platforms\StudioPlatforms::oneForAll((string) $this->platform) || (int) $this->usersId === (int) $userId;
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    public function setAccessTokenAttribute($value): void
    {
        $this->attributes['accessToken'] = self::seal($value);
    }

    public function getAccessTokenAttribute($value): ?string
    {
        return self::open($value);
    }

    public function setRefreshTokenAttribute($value): void
    {
        $this->attributes['refreshToken'] = self::seal($value);
    }

    public function getRefreshTokenAttribute($value): ?string
    {
        return self::open($value);
    }

    public function platformInfo(): array
    {
        return (array) config('studio.platforms.' . $this->platform, ['label' => $this->platform, 'icon' => 'bx-globe', 'color' => '#6c757d']);
    }

    /** The access token runs out within $minutes (or already has). */
    public function tokenExpiring(int $minutes = 5): bool
    {
        return $this->tokenExpiresAt !== null && $this->tokenExpiresAt->lte(Carbon::now('Asia/Manila')->addMinutes($minutes));
    }

    /**
     * When the sign-in has to be done again: the refresh token's end when there is one
     * (the access token is renewed until then), else the access token's (LinkedIn's 60
     * days). Null: it does not run out on a known date (Meta Page tokens, Google, X).
     */
    public function signInEndsAt(): ?Carbon
    {
        return $this->refreshToken ? $this->refreshExpiresAt : $this->tokenExpiresAt;
    }

    /** Days until the sign-in has to be done again (null: it does not run out on a known date). */
    public function daysLeft(): ?int
    {
        $end = $this->signInEndsAt();
        if (! $end) {
            return null;
        }

        return (int) floor(Carbon::now('Asia/Manila')->diffInSeconds($end, false) / 86400);
    }

    public function displayName(): string
    {
        return (string) ($this->name ?: ($this->username ? '@' . ltrim($this->username, '@') : $this->externalId));
    }

    public static function seal($value): ?string
    {
        return ($value === null || $value === '') ? null : Crypt::encryptString((string) $value);
    }

    public static function open($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
