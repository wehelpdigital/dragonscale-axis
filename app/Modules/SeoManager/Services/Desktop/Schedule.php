<?php

namespace App\Modules\SeoManager\Services\Desktop;

use Carbon\Carbon;

/**
 * Days of the week and a time ("Tuesday and Friday at 10:00", Philippine time): when the desktop
 * app fixes and when DS AXIS analyzes by itself. due() is true when a planned moment passed since the
 * last run: a day the computer was off runs as soon as it is on again, once.
 */
final class Schedule
{
    const TZ = 'Asia/Manila';

    const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /** "2,5" -> [2, 5] (1 = Monday). Nothing usable -> $default. */
    public static function days($v, array $default): array
    {
        $list = is_array($v) ? $v : preg_split('/[^0-9]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY);
        $out = array_values(array_unique(array_filter(array_map('intval', $list), fn ($d) => $d >= 1 && $d <= 7)));
        sort($out);

        return $out ?: $default;
    }

    /** "9:5" -> "09:05"; nothing usable -> $default. */
    public static function time($v, string $default): string
    {
        return preg_match('/^\s*([01]?\d|2[0-3]):([0-5]\d)\s*$/', (string) $v, $m) ? sprintf('%02d:%02d', $m[1], $m[2]) : $default;
    }

    /** The latest planned moment at or before $now, or null when there are no days. */
    public static function last(array $days, string $time, ?Carbon $now = null): ?Carbon
    {
        $now = ($now ?: Carbon::now())->copy()->timezone(self::TZ);
        for ($back = 0; $back <= 7; $back++) {
            $d = $now->copy()->subDays($back)->setTimeFromTimeString($time);
            if (in_array($d->dayOfWeekIso, $days, true) && $d->lte($now)) {
                return $d;
            }
        }

        return null;
    }

    /** The next planned moment after $now. */
    public static function next(array $days, string $time, ?Carbon $now = null): ?Carbon
    {
        $now = ($now ?: Carbon::now())->copy()->timezone(self::TZ);
        for ($ahead = 0; $ahead <= 7; $ahead++) {
            $d = $now->copy()->addDays($ahead)->setTimeFromTimeString($time);
            if (in_array($d->dayOfWeekIso, $days, true) && $d->gt($now)) {
                return $d;
            }
        }

        return null;
    }

    /** A planned moment came since $since (the last run, or when it began to count). */
    public static function due(array $days, string $time, ?Carbon $since, ?Carbon $now = null): bool
    {
        $last = self::last($days, $time, $now);

        return $last !== null && (!$since || $since->lt($last));
    }

    /** "Tuesday and Friday at 10:00" */
    public static function label(array $days, string $time): string
    {
        $names = array_map(fn ($d) => self::DAYS[$d], $days);
        if (count($names) === 7) {
            return 'Every day at ' . $time;
        }
        $last = array_pop($names);

        return ($names ? implode(', ', $names) . ' and ' : '') . $last . ' at ' . $time;
    }

    /** "Tue 21 Dec, 10:00" */
    public static function when(?Carbon $d): ?string
    {
        return $d ? $d->copy()->timezone(self::TZ)->format('D j M, H:i') : null;
    }
}
