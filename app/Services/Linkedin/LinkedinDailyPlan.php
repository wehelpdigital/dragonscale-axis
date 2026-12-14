<?php

namespace App\Services\Linkedin;

use App\Models\LinkedinActivity;
use App\Models\LinkedinSetting;
use Carbon\Carbon;

/**
 * Today's random plan, so the outreach never runs like clockwork.
 *
 * Made at the first look of each Philippine day (and again the same day if
 * the limits or hours change):
 *   - a random day off now and then (dayOffChance % of active days);
 *   - the window: the active hours with a random later start (up to 45 min)
 *     and earlier stop (up to 30 min);
 *   - how many connect requests today: a random number between 80% and 100% (60% before 2026-11-29)
 *     of what the daily and weekly limits allow;
 *   - how many comments on target customers' posts: between the admin's
 *     minimum and maximum;
 *   (connect requests and comments are also planned for LinkedIn flows that
 *   send them, with Outreach or Engage off: LinkedinFlows::planNeeds)
 *   - a random time for each, spread over the window.
 *
 * A connect request or comment goes out only once its time has come
 * (LinkedinPlanner asks dueCount()); replies and messages to new connections
 * are not planned, they follow events. Stored in linkedin_settings.dailyPlan:
 * {date, basis, rest, start, end, invites: ["09:41", ...], comments: [...]}.
 */
final class LinkedinDailyPlan
{
    /**
     * A planned time this late was missed (the computer or Chrome was off),
     * not just held up by the pause between steps: it is dropped instead of
     * caught up, so a late start does fewer, not all of the day's, at once.
     */
    public const MISSED_AFTER_MINUTES = 30;

    /** Today's plan with the times missed while the extension was away taken out. */
    public static function current(LinkedinSetting $s, ?Carbon $now = null): array
    {
        $now = ($now ?? LinkedinSetting::now())->copy()->timezone(LinkedinSetting::TZ);
        $plan = self::today($s, $now);
        $today = $now->copy()->startOfDay();
        $done = [
            'invites' => LinkedinActivity::countSince($s->usersId, ['invite_sent'], $today),
            'comments' => LinkedinActivity::countSince($s->usersId, ['post_commented'], $today),
        ];
        $changed = false;
        foreach ($done as $key => $count) {
            [$kept, $dropped] = self::withoutMissed($plan[$key] ?? [], $count, $now, $plan['date']);
            if ($dropped > 0) {
                $plan[$key] = $kept;
                $plan['missed'][$key] = (int) ($plan['missed'][$key] ?? 0) + $dropped;
                $changed = true;
            }
        }
        if ($changed) {
            $s->forceFill(['dailyPlan' => $plan])->save();
        }

        return $plan;
    }

    /**
     * The planned times minus those missed: the first $done times that have
     * come stand for what was already sent; any other time more than
     * MISSED_AFTER_MINUTES past is dropped.
     *
     * @return array{0: string[], 1: int} the times kept and how many were dropped
     */
    public static function withoutMissed(array $times, int $done, Carbon $now, string $date): array
    {
        $cut = $now->copy()->subMinutes(self::MISSED_AFTER_MINUTES);
        $kept = [];
        $used = 0;
        $dropped = 0;
        foreach ($times as $time) {
            $at = Carbon::parse($date . ' ' . $time, LinkedinSetting::TZ);
            if ($at->lte($now) && $used < $done) {
                $kept[] = $time;
                $used++;
            } elseif ($at->lt($cut)) {
                $dropped++;
            } else {
                $kept[] = $time;
            }
        }

        return [$kept, $dropped];
    }

    /** The plan for today, made (and saved) when there is none yet. */
    public static function today(LinkedinSetting $s, ?Carbon $now = null): array
    {
        $now = ($now ?? LinkedinSetting::now())->copy()->timezone(LinkedinSetting::TZ);
        $date = $now->toDateString();
        $basis = self::basis($s);
        $old = is_array($s->dailyPlan) ? $s->dailyPlan : null;
        if ($old && ($old['date'] ?? null) === $date && ($old['basis'] ?? null) === $basis) {
            return $old;
        }
        $sameDay = $old && ($old['date'] ?? null) === $date;
        $plan = self::make($s, $now, $sameDay ? (bool) ($old['rest'] ?? false) : null, $sameDay);
        $s->forceFill(['dailyPlan' => $plan])->save();

        return $plan;
    }

    /**
     * The start of "this week" for the weekly limit: today and the six days
     * before, by Philippine calendar day. Not the last 7 x 24 hours: with a
     * few active days a week, those would still hold last week's same day
     * (sent later in its day) when today's plan is made, and that day would
     * get nothing.
     */
    public static function weekStart(Carbon $now): Carbon
    {
        return $now->copy()->timezone(LinkedinSetting::TZ)->startOfDay()->subDays(6);
    }

    /** Whether no other active day comes after today in this Monday-to-Sunday week. */
    public static function lastActiveDayOfWeek(LinkedinSetting $s, Carbon $now): bool
    {
        $days = $s->activeDayList();

        return count($days) > 1 && (int) $now->copy()->timezone(LinkedinSetting::TZ)->isoWeekday() === max($days);
    }

    /** How many of these planned times have come. */
    public static function dueCount(array $times, Carbon $now, ?string $date = null): int
    {
        $now = $now->copy()->timezone(LinkedinSetting::TZ);
        $date = $date ?? $now->toDateString();
        $n = 0;
        foreach ($times as $time) {
            if (Carbon::parse($date . ' ' . $time, LinkedinSetting::TZ)->lte($now)) {
                $n++;
            }
        }

        return $n;
    }

    /** The settings a plan depends on: any change makes a new plan. */
    public static function basis(LinkedinSetting $s): string
    {
        $parts = [
            (string) $s->activeDays, (string) $s->activeFrom, (string) $s->activeTo,
            (int) $s->dailyInviteLimit, (int) $s->weeklyInviteLimit, (int) $s->dailyCommentMin, (int) $s->dailyCommentMax,
            (int) $s->dayOffChance, (bool) $s->outreachEnabled, (bool) $s->engageEnabled,
        ];
        // LinkedIn flows that send connect requests or comments (only when one is on, so nothing changes without them).
        $flows = \App\Services\Linkedin\Flows\LinkedinFlows::planNeeds((int) $s->usersId);
        if ($flows['invites'] || $flows['comments']) {
            $parts[] = 'flows:' . (int) $flows['invites'] . (int) $flows['comments'];
        }

        return md5(json_encode($parts));
    }

    private static function make(LinkedinSetting $s, Carbon $now, ?bool $rest, bool $midDay): array
    {
        $date = $now->toDateString();
        $plan = ['date' => $date, 'basis' => self::basis($s), 'rest' => false, 'reason' => null, 'start' => null, 'end' => null,
            'invites' => [], 'comments' => [], 'made' => $now->format('H:i')];

        if (! in_array((int) $now->isoWeekday(), $s->activeDayList(), true)) {
            return array_merge($plan, ['rest' => true, 'reason' => 'Not one of your active days']);
        }
        $rest = $rest ?? ((int) $s->dayOffChance > 0 && random_int(1, 100) <= (int) $s->dayOffChance);
        if ($rest) {
            return array_merge($plan, ['rest' => true, 'reason' => 'A random day off']);
        }

        // The window: the active hours, starting a little late and ending a little early, at random.
        $from = Carbon::parse($date . ' ' . self::hhmm($s->activeFrom, '08:30'), LinkedinSetting::TZ);
        $to = Carbon::parse($date . ' ' . self::hhmm($s->activeTo, '18:00'), LinkedinSetting::TZ);
        if ($to->lte($from)) {
            $to->addDay();
        }
        $span = (int) floor($from->diffInMinutes($to));
        $start = $from->copy()->addMinutes(random_int(0, (int) min(45, intdiv($span, 6))));
        $end = $to->copy()->subMinutes(random_int(0, (int) min(30, intdiv($span, 8))));
        if ($end->lte($start)) {
            $end = $start->copy()->addMinute();
        }

        $id = $s->usersId;
        $today = $now->copy()->startOfDay();
        $invitesToday = LinkedinActivity::countSince($id, ['invite_sent'], $today);
        $commentsToday = LinkedinActivity::countSince($id, ['post_commented'], $today);

        $flows = \App\Services\Linkedin\Flows\LinkedinFlows::planNeeds((int) $s->usersId);
        $invites = 0;
        // Connect requests come only from people flows (2026-12-15: campaigns live in Flows).
        if ($flows['invites']) {
            $weekBefore = LinkedinActivity::countSince($id, ['invite_sent'], self::weekStart($now)) - $invitesToday;
            $allowed = max(0, min((int) $s->dailyInviteLimit, (int) $s->weeklyInviteLimit - $weekBefore));
            // 80% to 100% (was 60%): more of what the limits allow, still a different number each day.
            // The week's last active day takes all that is left, so a few busy days a week fill the weekly limit.
            $invites = $allowed > 0
                ? (self::lastActiveDayOfWeek($s, $now) ? $allowed : random_int(max(1, (int) ceil($allowed * 0.8)), $allowed))
                : 0;
        }
        $comments = 0;
        if ($s->engageEnabled || $flows['comments']) {
            $min = min((int) $s->dailyCommentMin, (int) $s->dailyCommentMax);
            $max = max((int) $s->dailyCommentMin, (int) $s->dailyCommentMax);
            $comments = $max > 0 ? random_int($min, $max) : 0;
        }

        return array_merge($plan, [
            'start' => $start->format('H:i'),
            'end' => $end->format('H:i'),
            'invites' => self::times($start, $end, $invites, $midDay ? $invitesToday : 0, $midDay ? $now : null),
            'comments' => self::times($start, $end, $comments, $midDay ? $commentsToday : 0, $midDay ? $now : null),
        ]);
    }

    /**
     * $count random times between $start and $end ("H:i", sorted). When the
     * day is re-planned ($after = now), the $done already made count as times
     * at 00:00 and the rest are spread over the whole day as usual, keeping
     * only those still ahead, so the rest of the day gets its share, not all.
     */
    private static function times(Carbon $start, Carbon $end, int $count, int $done, ?Carbon $after = null): array
    {
        $done = min($done, $count);
        $seconds = max(60, (int) $start->diffInSeconds($end));
        $times = array_fill(0, $done, '00:00');
        $picked = [];
        for ($i = $done; $i < $count; $i++) {
            $at = $start->copy()->addSeconds(random_int(0, $seconds));
            if ($after === null || $at->gt($after)) {
                $picked[] = $at->format('H:i');
            }
        }
        sort($picked);

        return array_merge($times, $picked);
    }

    private static function hhmm($value, string $fallback): string
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value) ? (string) $value : $fallback;
    }

    /** For the screens: today's plan in words and numbers. */
    public static function summary(LinkedinSetting $s): array
    {
        $now = LinkedinSetting::now();
        $plan = self::current($s, $now);
        $nextOf = function (array $times) use ($now, $plan) {
            foreach ($times as $time) {
                $at = Carbon::parse($plan['date'] . ' ' . $time, LinkedinSetting::TZ);
                if ($at->gt($now)) {
                    return $at->format('g:i A');
                }
            }

            return null;
        };
        $label = fn ($hhmm) => $hhmm ? Carbon::parse($plan['date'] . ' ' . $hhmm, LinkedinSetting::TZ)->format('g:i A') : null;

        return [
            'rest' => (bool) $plan['rest'],
            'reason' => $plan['reason'] ?? null,
            'start' => $label($plan['start'] ?? null),
            'end' => $label($plan['end'] ?? null),
            'invites' => count($plan['invites'] ?? []),
            'comments' => count($plan['comments'] ?? []),
            'nextInvite' => $nextOf($plan['invites'] ?? []),
            'nextComment' => $nextOf($plan['comments'] ?? []),
            'missedInvites' => (int) ($plan['missed']['invites'] ?? 0),
            'missedComments' => (int) ($plan['missed']['comments'] ?? 0),
        ];
    }
}
