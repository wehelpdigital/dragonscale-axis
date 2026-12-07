<?php

namespace App\Services\Meetly;

use Illuminate\Support\Carbon;

/**
 * Times between the two apps. Meetly sends ISO 8601 with an offset; this app
 * stores Manila wall-clock (Asia/Manila, like every mother table) and answers
 * in ISO 8601 with +08:00.
 */
final class MeetlyTime
{
    public const ZONE = 'Asia/Manila';

    public static function now(): Carbon
    {
        return Carbon::now(self::ZONE);
    }

    /** An ISO string (any offset) or a stored Manila value, as Manila time; null when blank or unreadable. */
    public static function parse($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if ($value instanceof \DateTimeInterface) {
                return Carbon::instance($value)->setTimezone(self::ZONE);
            }

            return Carbon::parse((string) $value, self::ZONE)->setTimezone(self::ZONE);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** ISO 8601 with +08:00, or null. */
    public static function iso($value): ?string
    {
        $at = self::parse($value);

        return $at ? $at->toIso8601String() : null;
    }

    /** "Nov 8, 2026 3:10 PM", or the fallback. */
    public static function show($value, string $fallback = '—', string $format = 'M j, Y g:i A'): string
    {
        $at = self::parse($value);

        return $at ? $at->format($format) : $fallback;
    }

    /** For an <input type="date">: "2026-12-31", or ''. */
    public static function dateInput($value): string
    {
        $at = self::parse($value);

        return $at ? $at->format('Y-m-d') : '';
    }
}
