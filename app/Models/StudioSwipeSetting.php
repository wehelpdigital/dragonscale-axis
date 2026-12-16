<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * The "DS AXIS Swipe File" Chrome extension's key for one admin (2026-12-16):
 * only its sha256 is kept, with its last 4 letters for the screen, when the
 * extension last called and its version.
 */
class StudioSwipeSetting extends BaseModel
{
    protected $table = 'studio_swipe_settings';

    public const PREFIX = 'sws_';

    protected $fillable = ['usersId', 'agentTokenHash', 'agentTokenHint', 'agentSeenAt', 'agentVersion', 'delete_status'];

    protected $hidden = ['agentTokenHash'];

    protected $casts = [
        'usersId' => 'integer',
        'agentSeenAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The admin's row, made the first time. */
    public static function for(int $userId): self
    {
        return static::active()->forUser($userId)->first()
            ?? static::create(['usersId' => $userId, 'delete_status' => 'active']);
    }

    /** A new key; the one before stops working. Shown once. */
    public function issueAgentToken(): string
    {
        $token = self::PREFIX . Str::random(40);
        $this->forceFill([
            'agentTokenHash' => hash('sha256', $token),
            'agentTokenHint' => substr($token, -4),
        ])->save();

        return $token;
    }

    public static function findByAgentToken(string $token): ?self
    {
        $token = trim($token);
        if ($token === '' || ! str_starts_with($token, self::PREFIX)) {
            return null;
        }

        return static::active()->where('agentTokenHash', hash('sha256', $token))->first();
    }

    public function paired(): bool
    {
        return $this->agentTokenHash !== null;
    }

    /** For the page: is a key made, when was the extension last seen, which version. */
    public function toStatus(): array
    {
        return [
            'paired' => $this->paired(),
            'hint' => $this->agentTokenHint,
            'seen' => $this->agentSeenAt ? $this->agentSeenAt->diffForHumans() : null,
            'seenAt' => $this->agentSeenAt ? $this->agentSeenAt->format('Y-m-d H:i:s') : null,
            'version' => $this->agentVersion,
        ];
    }
}
