<?php

namespace App\Models;

/**
 * One person's visit to a room (a guest by link, or a signed-in admin).
 * The browser proves who it is with a secret it got at join time; only
 * its sha256 is stored.
 */
class MeetParticipant extends BaseModel
{
    protected $table = 'meet_participants';

    /** Seconds without a poll after which someone counts as gone. */
    public const GONE_AFTER = 25;

    protected $fillable = [
        'roomId', 'peerId', 'secretHash', 'usersId', 'name', 'headline', 'role', 'status', 'meta', 'ip',
        'userAgent', 'joinedAt', 'lastSeenAt', 'leftAt',
    ];

    protected $hidden = ['secretHash'];

    protected $casts = [
        'roomId' => 'integer',
        'usersId' => 'integer',
        'meta' => 'array',
        'joinedAt' => 'datetime',
        'lastSeenAt' => 'datetime',
        'leftAt' => 'datetime',
    ];

    public function room()
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function scopeInRoom($query, $roomId)
    {
        return $query->where('roomId', $roomId);
    }

    /** In the room and seen lately. */
    public function scopePresent($query)
    {
        return $query->where('status', 'in')->where('lastSeenAt', '>=', now('Asia/Manila')->subSeconds(self::GONE_AFTER));
    }

    public function isHost(): bool
    {
        return in_array($this->role, ['host', 'cohost'], true);
    }

    public function checkSecret(string $secret): bool
    {
        return $secret !== '' && hash_equals($this->secretHash, hash('sha256', $secret));
    }
}
