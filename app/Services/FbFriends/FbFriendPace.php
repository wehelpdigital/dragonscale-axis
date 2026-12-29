<?php

namespace App\Services\FbFriends;

use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSetting;
use Carbon\Carbon;

/**
 * How fast the friend finder goes (2026-12-17): a person's pace, kept small on
 * purpose. Facebook limits friend requests and can still restrict the account;
 * these limits only lower that risk, they do not remove it.
 *
 *  - only inside the admin's hours (Manila), never before 06:00 or after 22:30;
 *  - a random number of requests a day between dailyMin and dailyMax (never more
 *    than HARD_MAX), fewer while warming up: 30% of it in the first fifth of the
 *    warm-up, 50% to its half, 75% to its end;
 *  - a random gapMin–gapMax minutes between two requests, the day's first a random
 *    while into the hours, and a few minutes between any two steps;
 *  - restDays random days off a week (nothing at all then);
 *  - no new requests while pendingMax wait for an answer (old ones are cancelled first);
 *  - after Facebook shows a limit, nothing for 3–5 days and the warm-up starts over.
 *
 * All of it is counted for the account, whichever division's batch asks (influencers in
 * groups, friends of friends): two running batches share the day's number, they never add up.
 *
 * The day's number and its rest day are drawn from the date (crc32), so they stay
 * the same all day however often they are asked for.
 */
class FbFriendPace
{
    /** Friend requests a day never above this, whatever the settings say. */
    public const HARD_MAX = 25;

    /** The hours are kept inside these (a person's waking hours, Manila). */
    public const EARLIEST = '06:00';
    public const LATEST = '22:30';

    /** Minutes between any two friend finder steps (reading, checking): random in between. */
    public const READ_GAP = [2, 7];

    /** The first request of a day comes this many minutes into the hours (random). */
    public const FIRST_OF_DAY = [10, 90];

    /** The settings with the defaults filled in and the limits applied. */
    public static function cfg(FbfSetting $s): array
    {
        $min = max(1, min(self::HARD_MAX, (int) ($s->dailyMin ?? 8)));
        $gapMin = max(3, min(240, (int) ($s->gapMin ?? 7)));
        [$start, $end] = self::hours((string) ($s->dayStart ?? '08:30'), (string) ($s->dayEnd ?? '21:30'));

        return [
            'enabled' => (bool) $s->enabled,
            'dailyMin' => $min,
            'dailyMax' => max($min, min(self::HARD_MAX, (int) ($s->dailyMax ?? 15))),
            'dayStart' => $start,
            'dayEnd' => $end,
            'gapMin' => $gapMin,
            'gapMax' => max($gapMin, min(480, (int) ($s->gapMax ?? 28))),
            'restDays' => max(0, min(3, (int) ($s->restDays ?? 1))),
            'warmupDays' => max(0, min(30, (int) ($s->warmupDays ?? 14))),
            'cancelAfterDays' => max(3, min(60, (int) ($s->cancelAfterDays ?? 15))),
            'pendingMax' => max(10, min(200, (int) ($s->pendingMax ?? 50))),
            'scoreMin' => max(0, min(100, (int) ($s->scoreMin ?? 70))),
            'minFollowers' => max(0, min(10000000, (int) ($s->minFollowers ?? 15000))),
            'needPro' => (bool) ($s->needPro ?? true),
            'minPostsWeek' => max(0.0, min(50.0, round((float) ($s->minPostsWeek ?? 1), 1))),
            'activeWeeks' => max(1, min(12, (int) ($s->activeWeeks ?? 8))),
            'fofMinFollowers' => max(0, min(10000000, (int) ($s->fofMinFollowers ?? 5000))),
            'fofMinFriends' => max(0, min(5000, (int) ($s->fofMinFriends ?? 3000))),
            'fofNeedPro' => (bool) ($s->fofNeedPro ?? false),
            'fofMinPostsWeek' => max(0.0, min(50.0, round((float) ($s->fofMinPostsWeek ?? 0), 1))),
            'fofScoreMin' => max(0, min(100, (int) ($s->fofScoreMin ?? 70))),
            'listsPerDay' => max(1, min(6, (int) ($s->listsPerDay ?? 2))),
            'scansPerDay' => max(1, min(6, (int) ($s->scansPerDay ?? 3))),
            'looksPerDay' => max(5, min(60, (int) ($s->looksPerDay ?? 30))),
            'checksPerDay' => max(5, min(60, (int) ($s->checksPerDay ?? 25))),
        ];
    }

    /** "08:30" / "21:30" kept between EARLIEST and LATEST, at least two hours apart. */
    public static function hours(string $start, string $end): array
    {
        $min = fn (string $t) => preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $t, $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
        $lo = $min(self::EARLIEST);
        $hi = $min(self::LATEST);
        $a = $min($start) ?? 510;
        $b = $min($end) ?? 1290;
        $a = max($lo, min($hi - 120, $a));
        $b = max($a + 120, min($hi, $b));
        $fmt = fn (int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);

        return [$fmt($a), $fmt($b)];
    }

    /** Today's hours: [start, end] in Manila time. */
    public static function window(array $c, Carbon $now): array
    {
        $day = $now->copy()->timezone('Asia/Manila');
        [$h1, $m1] = array_map('intval', explode(':', $c['dayStart']));
        [$h2, $m2] = array_map('intval', explode(':', $c['dayEnd']));

        return [$day->copy()->setTime($h1, $m1), $day->copy()->setTime($h2, $m2)];
    }

    public static function inHours(array $c, Carbon $now): bool
    {
        [$start, $end] = self::window($c, $now);

        return $now->gte($start) && $now->lt($end);
    }

    /** The start of the next hours after $now (today's when they are still to come). */
    public static function nextStart(array $c, Carbon $now): Carbon
    {
        [$start] = self::window($c, $now);

        return $now->lt($start) ? $start : self::window($c, $now->copy()->addDay())[0];
    }

    /** A number in [0, $n) drawn from the admin and the date: the same all day. */
    private static function draw(int $uid, Carbon $day, string $what, int $n): int
    {
        return $n <= 1 ? 0 : (int) (crc32('fbf|' . $what . '|' . $uid . '|' . $day->format('Y-m-d')) % $n);
    }

    /** A random day off: restDays of every seven, on average. */
    public static function isRestDay(int $uid, array $c, Carbon $now): bool
    {
        return $c['restDays'] > 0 && self::draw($uid, $now, 'rest', 7) < $c['restDays'];
    }

    /** How much of the day's number the warm-up allows: 0.3, 0.5, 0.75 or 1. */
    public static function warmup(FbfSetting $s, array $c, Carbon $now): float
    {
        $days = $c['warmupDays'];
        if ($days <= 0) {
            return 1.0;
        }
        $since = $s->startedAt ? $s->startedAt->copy()->timezone('Asia/Manila')->startOfDay() : null;
        $day = $since && $since->lte($now) ? (int) $since->diffInDays($now->copy()->startOfDay()) + 1 : 1;
        if ($day <= (int) ceil($days * 0.2)) {
            return 0.3;
        }
        if ($day <= (int) ceil($days * 0.5)) {
            return 0.5;
        }

        return $day <= $days ? 0.75 : 1.0;
    }

    /** Today's friend requests at most: a number in the daily range, times the warm-up (at least 1). */
    public static function todayCap(FbfSetting $s, array $c, Carbon $now): int
    {
        $base = $c['dailyMin'] + self::draw((int) $s->usersId, $now, 'cap', $c['dailyMax'] - $c['dailyMin'] + 1);

        return max(1, min(self::HARD_MAX, (int) round($base * self::warmup($s, $c, $now))));
    }

    /**
     * Friend requests sent (or being sent) today: the friend finder's and (2026-12-29) those sent
     * from the professional dashboard's Invite people page (Facebook > Invite people), one day's
     * number for the account.
     */
    public static function sentToday(int $uid, Carbon $now): int
    {
        $start = $now->copy()->startOfDay();
        $invites = 0;
        if (\App\Services\FbComments\FbComments::installed()) {
            $invites = \App\Models\FbcInvite::active()->forUser($uid)->where('kind', 'friend')->where('state', 'done')->where('doneAt', '>=', $start)->count();
        }

        return $invites + FbfPerson::active()->forUser($uid)->where(fn ($q) => $q->where('requestedAt', '>=', $start)
            ->orWhere(fn ($q) => $q->where('status', 'requesting')->where('stepAt', '>=', $start)))->count();
    }

    public static function pending(int $uid): int
    {
        return FbfPerson::active()->forUser($uid)->where('status', 'requested')->count();
    }

    public static function looksToday(int $uid, Carbon $now): int
    {
        $start = $now->copy()->startOfDay();

        return FbfPerson::active()->forUser($uid)->where(fn ($q) => $q->where('lookedAt', '>=', $start)
            ->orWhere(fn ($q) => $q->where('status', 'looking')->where('stepAt', '>=', $start)))->count();
    }

    /** Checks and cancels today (a person checked twice counts once). */
    public static function checksToday(int $uid, Carbon $now): int
    {
        $start = $now->copy()->startOfDay();

        return FbfPerson::active()->forUser($uid)->where(fn ($q) => $q->where('checkedAt', '>=', $start)->orWhere('cancelledAt', '>=', $start))->count();
    }

    public static function scansToday(int $uid, Carbon $now): int
    {
        return FbfScan::active()->forUser($uid)->where('kind', 'group')->where('startedAt', '>=', $now->copy()->startOfDay())->count();
    }

    /** Today's requests ('sent') or profile reads ('looks') by batch: {batchId: n}. The batch with the fewest goes first. */
    public static function todayByBatch(int $uid, Carbon $now, string $what): array
    {
        $start = $now->copy()->startOfDay();
        [$col, $going] = $what === 'sent' ? ['requestedAt', 'requesting'] : ['lookedAt', 'looking'];

        return FbfPerson::active()->forUser($uid)->whereNotNull('batchId')
            ->where(fn ($q) => $q->where($col, '>=', $start)->orWhere(fn ($q) => $q->where('status', $going)->where('stepAt', '>=', $start)))
            ->selectRaw('batchId, count(*) as n')->groupBy('batchId')->pluck('n', 'batchId')->map(fn ($v) => (int) $v)->all();
    }

    /** When the next request may go; the day's first is set a random while into the hours. */
    public static function nextRequestAt(FbfSetting $s, array $c, Carbon $now): Carbon
    {
        [$start] = self::window($c, $now);
        $next = $s->nextRequestAt ? $s->nextRequestAt->copy()->timezone('Asia/Manila') : null;
        if (! $next || $next->lt($start)) {
            $from = $now->gt($start) ? $now : $start;
            $next = $from->copy()->addMinutes(random_int(self::FIRST_OF_DAY[0], self::FIRST_OF_DAY[1]));
            $s->forceFill(['nextRequestAt' => $next])->save();
        }

        return $next;
    }

    /** After a request: the next one gapMin–gapMax minutes on, anything else a few minutes on. */
    public static function afterRequest(FbfSetting $s, array $c, Carbon $now): void
    {
        $s->forceFill([
            'nextRequestAt' => $now->copy()->addMinutes(random_int($c['gapMin'], $c['gapMax']))->addSeconds(random_int(0, 59)),
            'nextReadAt' => $now->copy()->addMinutes(random_int(self::READ_GAP[0], self::READ_GAP[1])),
        ])->save();
    }

    /** After any other step: the next a few minutes on. */
    public static function afterRead(FbfSetting $s, Carbon $now): void
    {
        $s->forceFill(['nextReadAt' => $now->copy()->addMinutes(random_int(self::READ_GAP[0], self::READ_GAP[1]))->addSeconds(random_int(0, 59))])->save();
    }
}
