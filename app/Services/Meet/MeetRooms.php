<?php

namespace App\Services\Meet;

use App\Models\MeetMessage;
use App\Models\MeetParticipant;
use App\Models\MeetRoom;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;

/**
 * The rules a room lives by, shared by the meeting API, the admin page and
 * meet:run: who counts as present, when the stage clock starts again, the
 * admins' tickets, settings cleaning, ending a meeting and its system lines
 * in the chat ("Ana joined").
 */
final class MeetRooms
{
    public static function installed(): bool
    {
        return Schema::hasTable('meet_rooms') && Schema::hasTable('meet_participants') && Schema::hasTable('meet_recordings');
    }

    public static function nowMs(): int
    {
        return (int) now()->getTimestampMs();
    }

    // ------------------------------------------------------------------
    // Tickets: a signed-in admin's room page carries one; it makes them
    // the host (the room's owner) or a co-host (any other admin).
    // ------------------------------------------------------------------

    public static function ticket(MeetRoom $room, int $userId): string
    {
        return Crypt::encryptString(json_encode([
            'r' => (int) $room->id,
            'u' => $userId,
            'exp' => now()->getTimestamp() + 3600 * (int) config('meet.ticket_hours', 12),
        ]));
    }

    /** The admin a ticket stands for, or null (no ticket, another room's, expired, unreadable). */
    public static function ticketUser($ticket, MeetRoom $room): ?User
    {
        if (! is_string($ticket) || $ticket === '' || strlen($ticket) > 2000) {
            return null;
        }
        try {
            $t = json_decode(Crypt::decryptString($ticket), true);
        } catch (\Throwable $e) {
            return null;
        }
        if (! is_array($t) || (int) ($t['r'] ?? 0) !== (int) $room->id || (int) ($t['exp'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        return User::find((int) ($t['u'] ?? 0));
    }

    // ------------------------------------------------------------------
    // Text and settings
    // ------------------------------------------------------------------

    /** Plain text: no tags, no control characters, single spaces, at most $max characters. */
    public static function clean($value, int $max, bool $multiline = false): string
    {
        if (! is_scalar($value)) {
            return '';
        }
        $s = strip_tags((string) $value);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = $multiline ? preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $s)) : preg_replace('/\s+/u', ' ', $s);

        return trim(mb_substr(trim((string) $s), 0, $max));
    }

    /**
     * $input merged over $current: only the keys of MeetRoom::DEFAULT_SETTINGS,
     * each cast to its default's type (maxPeople 2..16, captionLang a language tag).
     */
    public static function cleanSettings($input, array $current = []): array
    {
        $out = array_merge(MeetRoom::DEFAULT_SETTINGS, array_intersect_key($current, MeetRoom::DEFAULT_SETTINGS));
        if (! is_array($input)) {
            return $out;
        }
        foreach (MeetRoom::DEFAULT_SETTINGS as $key => $default) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $v = $input[$key];
            if (is_bool($default)) {
                $b = filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($b !== null) {
                    $out[$key] = $b;
                }
            } elseif ($key === 'maxPeople') {
                if (is_numeric($v)) {
                    $out[$key] = max(2, min(16, (int) $v));
                }
            } elseif ($key === 'captionLang') {
                if (is_string($v) && preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,4})?$/', $v)) {
                    $out[$key] = $v;
                }
            } elseif (is_int($default)) {
                if (is_numeric($v)) {
                    $out[$key] = (int) $v;
                }
            } elseif (is_string($default)) {
                $out[$key] = self::clean($v, 40);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Presence
    // ------------------------------------------------------------------

    public static function presentCount(int $roomId, ?int $exceptId = null): int
    {
        return MeetParticipant::inRoom($roomId)->present()
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->count();
    }

    public static function isFull(MeetRoom $room, ?int $exceptId = null): bool
    {
        return self::presentCount((int) $room->id, $exceptId) >= (int) $room->settingsArray()['maxPeople'];
    }

    /**
     * $p is now in the room (just joined, let in from the lobby, or back after
     * a reload). Nobody else seen in the last minute: the stage clock starts
     * again and the room is live; a room that was idle or ended also starts
     * its new session unlocked.
     */
    public static function enter(MeetRoom $room, MeetParticipant $p, bool $wasIn = false): void
    {
        $now = now();
        $othersSeen = MeetParticipant::inRoom($room->id)
            ->where('id', '!=', $p->id)
            ->where('status', 'in')
            ->where('lastSeenAt', '>=', $now->copy()->subSeconds((int) config('meet.epoch_after', 60)))
            ->exists();

        $fields = ['lastActiveAt' => $now];
        if (! $othersSeen) {
            $fields['epochMs'] = self::nowMs();
        }
        if ($room->status !== 'live') {
            $fields['status'] = 'live';
            $fields['lockedAt'] = null;
        }
        $room->forceFill($fields)->save();

        $p->forceFill(['status' => 'in', 'joinedAt' => $now, 'lastSeenAt' => $now, 'leftAt' => null])->save();
        if (! $wasIn) {
            self::system($room->id, $p->name . ' joined');
        }
    }

    /** The host ended the meeting: everyone in it or waiting is out; the next join starts a new session. */
    public static function end(MeetRoom $room): int
    {
        $n = MeetParticipant::inRoom($room->id)->whereIn('status', ['in', 'waiting'])
            ->update(['status' => 'left', 'leftAt' => now(), 'updated_at' => now()]);
        $room->forceFill(['status' => 'ended', 'lockedAt' => null, 'lastActiveAt' => now()])->save();
        self::system($room->id, 'The meeting ended');

        return $n;
    }

    /** A short line in the chat from nobody ("Ana joined"). */
    public static function system(int $roomId, string $text): MeetMessage
    {
        return MeetMessage::create([
            'roomId' => $roomId,
            'name' => '',
            'body' => mb_substr($text, 0, 300),
            'kind' => 'system',
            'delete_status' => 'active',
        ]);
    }

    /** What every browser in the room is told about it. */
    public static function state(MeetRoom $room): array
    {
        return [
            'title' => $room->title,
            'settings' => $room->settingsArray(),
            'locked' => $room->lockedAt !== null,
            'status' => $room->status,
        ];
    }
}
