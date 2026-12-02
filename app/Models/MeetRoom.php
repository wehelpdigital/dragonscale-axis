<?php

namespace App\Models;

use Illuminate\Support\Str;

/**
 * A Meet room: its link (code), title, look and settings, and the live
 * stage ("scene") the host and co-hosts control. A room can be used again
 * and again (a weekly "Friday Tech Talks" keeps one link).
 */
class MeetRoom extends BaseModel
{
    protected $table = 'meet_rooms';

    public const MODES = ['meeting' => 'Meeting', 'talk' => 'Talk / podcast'];

    public const DEFAULT_SETTINGS = [
        'lobby' => true,          // guests wait until a host lets them in
        'guestsScreen' => true,   // guests may share their screen
        'guestsSfx' => false,     // guests may play sound effects for everyone
        'guestsChat' => true,
        'maxPeople' => 12,
        'captions' => true,       // live captions (each browser captions its own speaker)
        'captionLang' => 'en-US',
        'autoClips' => true,      // transcribe and find reel clips after each recording
        'publicSeries' => false,  // the room's public episode list (/talk-series)
    ];

    protected $fillable = [
        'usersId', 'code', 'title', 'description', 'mode', 'brandId', 'themeId', 'settings', 'scene',
        'sceneVersion', 'epochMs', 'status', 'lockedAt', 'scheduledAt', 'seriesToken', 'lastActiveAt', 'delete_status',
    ];

    protected $casts = [
        'brandId' => 'integer',
        'themeId' => 'integer',
        'settings' => 'array',
        'sceneVersion' => 'integer',
        'epochMs' => 'integer',
        'lockedAt' => 'datetime',
        'scheduledAt' => 'datetime',
        'lastActiveAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function participants()
    {
        return $this->hasMany(MeetParticipant::class, 'roomId');
    }

    public function recordings()
    {
        return $this->hasMany(MeetRecording::class, 'roomId');
    }

    public function brand()
    {
        return $this->belongsTo(StudioBrand::class, 'brandId');
    }

    /** The settings with every default filled in. */
    public function settingsArray(): array
    {
        return array_merge(self::DEFAULT_SETTINGS, array_intersect_key((array) $this->settings, self::DEFAULT_SETTINGS));
    }

    public function sceneArray(): ?array
    {
        $s = $this->scene ? json_decode($this->scene, true) : null;

        return is_array($s) ? $s : null;
    }

    /** A new unguessable join code: 10 letters/digits without look-alikes. */
    public static function newCode(): string
    {
        $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $abc[random_int(0, strlen($abc) - 1)];
            }
        } while (self::where('code', $code)->exists());

        return $code;
    }

    public static function newToken(): string
    {
        return Str::random(32);
    }

    public function joinUrl(): string
    {
        return route('meet.join', ['c' => $this->code]);
    }
}
