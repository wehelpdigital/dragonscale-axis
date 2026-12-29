<?php

namespace App\Services\FbComments;

use App\Models\FbcComment;
use App\Models\FbcInvite;
use App\Models\FbcSetting;
use App\Services\Studio\StudioText;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * How fast the Comments manager and Invite people go today (2026-12-29). The user: "ai will
 * smartly decide when to comment it to avoid being flagged for automation ... make sure ai
 * decides when to avoid being flagged".
 *
 * Once a day (fb:comments) the AI is shown what the account did on Facebook the last seven days
 * through the extension (replies, invites, friend requests, group and profile shares, Marketplace
 * answers, the limits Facebook showed) and plans today: how many replies and invites, the gaps
 * between them, the most in an hour, and two or three spells of the day to do them in, like a
 * person who answers comments over coffee, at lunch and at night. Until the AI has planned (or
 * without an AI key) the rules below plan it. Whatever the AI says stays inside the admin's
 * settings and the hard limits here. A slower pace only lowers the risk: Facebook can still
 * restrict the account.
 */
final class FbcPace
{
    /** Never above these, whatever the settings or the AI say. */
    public const HARD = ['replies' => 60, 'perHour' => 10, 'invites' => 50, 'friends' => 10];

    /** Minutes between two replies never below this; between two invite visits never below VISIT_GAP_MIN. */
    public const GAP_FLOOR = 2;

    public const VISIT_GAP_MIN = 30;

    /** The first days the replies go slower: 40% of the day's number on days 1-3, 70% on days 4-7. */
    public const WARMUP = [3 => 0.4, 7 => 0.7];

    /** Today's plan: the saved one when it is today's, else one by the rules (saved). */
    public static function today(FbcSetting $row, array $c, Carbon $now): array
    {
        $day = $now->copy()->timezone('Asia/Manila')->format('Y-m-d');
        $plan = (array) ($row->plan ?? []);
        if (($plan['date'] ?? null) === $day && $row->planDate && $row->planDate->format('Y-m-d') === $day) {
            return self::clamp($plan, $c, $now, (int) $row->usersId);
        }
        $plan = self::rules((int) $row->usersId, $c, $now);
        $row->forceFill(['plan' => $plan, 'planDate' => $day, 'nextReplyAt' => null, 'nextInviteAt' => null])->save();

        return $plan;
    }

    /** How much of the day's replies the first days allow. */
    public static function warmup(int $uid, Carbon $now): float
    {
        $first = FbcComment::active()->forUser($uid)->whereNotNull('repliedAt')->min('repliedAt');
        if (! $first) {
            return self::WARMUP[3];
        }
        $days = (int) Carbon::parse($first, 'Asia/Manila')->startOfDay()->diffInDays($now->copy()->timezone('Asia/Manila')->startOfDay()) + 1;
        foreach (self::WARMUP as $upTo => $share) {
            if ($days <= $upTo) {
                return $share;
            }
        }

        return 1.0;
    }

    /** The rules' plan: the settings' numbers (fewer in the first days), 2 or 3 spells in the hours. */
    public static function rules(int $uid, array $c, Carbon $now): array
    {
        $warm = self::warmup($uid, $now);
        $replies = max(1, (int) round($c['repliesPerDay'] * $warm * (random_int(80, 100) / 100)));

        return self::clamp([
            'date' => $now->copy()->timezone('Asia/Manila')->format('Y-m-d'),
            'replies' => $replies,
            'gapMin' => $c['gapMin'],
            'gapMax' => $c['gapMax'],
            'perHour' => $c['perHour'],
            'windows' => self::spells($c, random_int(2, 3)),
            'invites' => max(1, (int) round($c['invitesPerDay'] * (random_int(70, 100) / 100))),
            'perVisit' => $c['perVisit'],
            'visitGapMin' => 45,
            'visitGapMax' => 150,
            'friends' => $c['addFriends'] ? $c['friendsPerDay'] : 0,
            'why' => $warm < 1 ? 'The first days go slower (' . (int) round($warm * 100) . '% of the day\'s replies), spread over a few spells of the day.' : 'Spread over a few spells of the day, a few minutes apart.',
            'by' => 'rules',
            'at' => $now->format('Y-m-d H:i:s'),
        ], $c, $now, $uid);
    }

    /** $n spells (each 1.5–3.5 hours) spread over the hours, morning to night. */
    public static function spells(array $c, int $n): array
    {
        $start = $c['dayStart'] * 60;
        $end = $c['dayEnd'] * 60;
        $part = (int) floor(($end - $start) / max(1, $n));
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $from = $start + $i * $part;
            $len = min($part, random_int(90, 210));
            $at = $from + random_int(0, max(0, $part - $len));
            $out[] = ['from' => self::hm($at), 'to' => self::hm(min($end, $at + $len))];
        }

        return $out;
    }

    private static function hm(int $minutes): string
    {
        $minutes = max(0, min(24 * 60 - 1, $minutes));

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private static function minutesOf(string $t): ?int
    {
        return preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($t), $m) ? (int) $m[1] * 60 + (int) $m[2] : null;
    }

    /** A plan kept inside the settings, the hours and the hard limits. */
    public static function clamp(array $p, array $c, Carbon $now, int $uid): array
    {
        $int = fn ($v, $lo, $hi) => max($lo, min($hi, (int) $v));
        $p['replies'] = $int($p['replies'] ?? $c['repliesPerDay'], 0, min($c['repliesPerDay'], self::HARD['replies']));
        $p['gapMin'] = $int($p['gapMin'] ?? $c['gapMin'], max(self::GAP_FLOOR, $c['gapMin']), 240);
        $p['gapMax'] = $int($p['gapMax'] ?? $c['gapMax'], $p['gapMin'] + 1, 360);
        $p['perHour'] = $int($p['perHour'] ?? $c['perHour'], 1, min($c['perHour'], self::HARD['perHour']));
        $p['invites'] = $int($p['invites'] ?? $c['invitesPerDay'], 0, min($c['invitesPerDay'], self::HARD['invites']));
        $p['perVisit'] = $int($p['perVisit'] ?? $c['perVisit'], 1, $c['perVisit']);
        $p['visitGapMin'] = $int($p['visitGapMin'] ?? 45, self::VISIT_GAP_MIN, 360);
        $p['visitGapMax'] = $int($p['visitGapMax'] ?? 150, $p['visitGapMin'] + 5, 600);
        $p['friends'] = $c['addFriends'] ? $int($p['friends'] ?? $c['friendsPerDay'], 0, min($c['friendsPerDay'], self::HARD['friends'])) : 0;
        $lo = $c['dayStart'] * 60;
        $hi = $c['dayEnd'] * 60;
        $spells = [];
        foreach (array_slice(array_values(array_filter((array) ($p['windows'] ?? []), 'is_array')), 0, 4) as $w) {
            $a = self::minutesOf((string) ($w['from'] ?? ''));
            $b = self::minutesOf((string) ($w['to'] ?? ''));
            if ($a === null || $b === null) {
                continue;
            }
            $a = max($lo, $a);
            $b = min($hi, $b);
            if ($b - $a >= 30) {
                $spells[] = ['from' => self::hm($a), 'to' => self::hm($b)];
            }
        }
        usort($spells, fn ($x, $y) => strcmp($x['from'], $y['from']));
        $p['windows'] = $spells ?: [['from' => self::hm($lo), 'to' => self::hm($hi)]];
        $p['why'] = mb_substr(trim((string) ($p['why'] ?? '')), 0, 400);
        $p['by'] = ($p['by'] ?? 'rules') === 'ai' ? 'ai' : 'rules';
        $p['date'] = (string) ($p['date'] ?? $now->copy()->timezone('Asia/Manila')->format('Y-m-d'));

        return $p;
    }

    /** The spell $now is in, or the next one today: [from, to] as times today; null when today's spells are over. */
    public static function spell(array $plan, Carbon $now): ?array
    {
        $day = $now->copy()->timezone('Asia/Manila')->startOfDay();
        foreach ((array) $plan['windows'] as $w) {
            $from = $day->copy()->addMinutes((int) self::minutesOf($w['from']));
            $to = $day->copy()->addMinutes((int) self::minutesOf($w['to']));
            if ($now->lt($to)) {
                return [$from, $to];
            }
        }

        return null;
    }

    // ==================== replies ====================

    public static function repliesToday(int $uid, Carbon $now): int
    {
        $start = $now->copy()->timezone('Asia/Manila')->startOfDay();

        return FbcComment::active()->forUser($uid)->where(fn ($q) => $q->where('repliedAt', '>=', $start)
            ->orWhere(fn ($q) => $q->where('status', 'replying')->where('stepAt', '>=', $start)))->count();
    }

    /** When the next reply may go (now or later today); null when today's plan is done or its spells are over. */
    public static function replyAt(FbcSetting $row, array $c, array $plan, Carbon $now): ?Carbon
    {
        $uid = (int) $row->usersId;
        if (self::repliesToday($uid, $now) >= (int) $plan['replies']) {
            return null;
        }
        $spell = self::spell($plan, $now);
        if ($spell === null) {
            return null;
        }
        $at = $now->copy()->max($spell[0]);
        if ($row->nextReplyAt && $row->nextReplyAt->gt($at)) {
            $at = $row->nextReplyAt->copy();
        }
        // the most in an hour: the hour's oldest reply plus an hour
        $hour = FbcComment::active()->forUser($uid)->where('repliedAt', '>', $now->copy()->subHour())->orderBy('repliedAt')->pluck('repliedAt');
        if ($hour->count() >= (int) $plan['perHour']) {
            $free = Carbon::parse($hour[$hour->count() - (int) $plan['perHour']], 'Asia/Manila')->addHour()->addMinutes(random_int(1, 6));
            $at = $at->max($free);
        }
        if ($at->gte($spell[1])) {
            // past this spell: the next one today
            $later = self::spell($plan, $spell[1]->copy()->addMinute());

            return $later ? $later[0]->copy()->addMinutes(random_int(0, 10)) : null;
        }

        return $at->copy()->timezone('Asia/Manila');
    }

    /** After a reply: the next one a random gap later (now and then a longer pause, like a person who stops to read). */
    public static function afterReply(FbcSetting $row, array $c, array $plan, Carbon $now): void
    {
        $gap = random_int((int) $plan['gapMin'] * 60, (int) $plan['gapMax'] * 60);
        if (random_int(1, 100) <= 15) {
            $gap += random_int(10, 35) * 60;
        }
        $row->forceFill(['nextReplyAt' => $now->copy()->addSeconds($gap)])->save();
    }

    // ==================== invites ====================

    public static function invitesToday(int $uid, Carbon $now, string $kind = 'invite'): int
    {
        return FbcInvite::active()->forUser($uid)->where('kind', $kind)->where('state', 'done')
            ->where('doneAt', '>=', $now->copy()->timezone('Asia/Manila')->startOfDay())->count();
    }

    /** When the next visit to Invite people may go; null when today's invites and friend requests are done or the spells are over. */
    public static function inviteAt(FbcSetting $row, array $c, array $plan, Carbon $now, bool $friendsLeft): ?Carbon
    {
        $uid = (int) $row->usersId;
        if (self::invitesToday($uid, $now) >= (int) $plan['invites'] && ! $friendsLeft) {
            return null;
        }
        $spell = self::spell($plan, $now);
        if ($spell === null) {
            return null;
        }
        $at = $now->copy()->max($spell[0]);
        if ($row->nextInviteAt && $row->nextInviteAt->gt($at)) {
            $at = $row->nextInviteAt->copy();
        }
        // never right after a reply: a few minutes between the two kinds of work
        $last = FbcComment::active()->forUser($uid)->max('repliedAt');
        if ($last && Carbon::parse($last, 'Asia/Manila')->addMinutes(5)->gt($at)) {
            $at = Carbon::parse($last, 'Asia/Manila')->addMinutes(random_int(5, 12));
        }
        if ($at->gte($spell[1])) {
            $later = self::spell($plan, $spell[1]->copy()->addMinute());

            return $later ? $later[0]->copy()->addMinutes(random_int(5, 30)) : null;
        }

        return $at;
    }

    public static function afterVisit(FbcSetting $row, array $plan, Carbon $now, bool $nobody = false): void
    {
        $minutes = $nobody ? random_int(180, 360) : random_int((int) $plan['visitGapMin'], (int) $plan['visitGapMax']);
        $row->forceFill(['nextInviteAt' => $now->copy()->addMinutes($minutes)->addSeconds(random_int(0, 59))])->save();
    }

    // ==================== the AI's plan ====================

    /**
     * What the account did through the extension the last seven days (Manila days), for the AI:
     * {day: {replies, invites, friends, found, groupShares, profileShares, friendRequests, marketplace}}
     * and the limits Facebook showed.
     */
    public static function history(int $uid, Carbon $now): array
    {
        $since = $now->copy()->timezone('Asia/Manila')->startOfDay()->subDays(6);
        $days = [];
        for ($d = $since->copy(); $d->lte($now); $d->addDay()) {
            $days[$d->format('Y-m-d')] = ['replies' => 0, 'invites' => 0, 'friends' => 0, 'commentsFound' => 0, 'groupShares' => 0, 'profileShares' => 0, 'friendRequests' => 0, 'marketplaceReplies' => 0];
        }
        $count = function (string $table, string $col, string $what, ?callable $where = null) use ($uid, $since, &$days) {
            try {
                if (! Schema::hasTable($table)) {
                    return;
                }
                $q = DB::table($table)->where('usersId', $uid)->where($col, '>=', $since);
                if ($where) {
                    $where($q);
                }
                foreach ($q->selectRaw('DATE(' . $col . ') as d, count(*) as n')->groupBy('d')->get() as $r) {
                    if (isset($days[(string) $r->d])) {
                        $days[(string) $r->d][$what] += (int) $r->n;
                    }
                }
            } catch (\Throwable $e) {
                // a count that cannot be read is left at 0
            }
        };
        $count('fbc_comments', 'repliedAt', 'replies');
        $count('fbc_comments', 'foundAt', 'commentsFound');
        $count('fbc_invites', 'doneAt', 'invites', fn ($q) => $q->where('kind', 'invite')->where('state', 'done'));
        $count('fbc_invites', 'doneAt', 'friends', fn ($q) => $q->where('kind', 'friend')->where('state', 'done'));
        $count('studio_group_shares', 'startedAt', 'groupShares');
        $count('studio_profile_shares', 'sharedAt', 'profileShares');
        $count('fbf_people', 'requestedAt', 'friendRequests');
        $count('fbm_messages', 'sentAt', 'marketplaceReplies', fn ($q) => $q->where('direction', 'out')->where('status', 'sent'));
        $limits = [];
        try {
            foreach (DB::table('fbc_log')->where('usersId', $uid)->where('kind', 'limit')->where('created_at', '>=', $now->copy()->subDays(30))->orderByDesc('id')->limit(5)->get() as $l) {
                $limits[] = substr((string) $l->created_at, 0, 16) . ': ' . $l->message;
            }
            if (Schema::hasTable('fbf_log')) {
                foreach (DB::table('fbf_log')->where('usersId', $uid)->where('kind', 'limit')->where('created_at', '>=', $now->copy()->subDays(30))->orderByDesc('id')->limit(3)->get() as $l) {
                    $limits[] = substr((string) $l->created_at, 0, 16) . ' (friend finder): ' . $l->message;
                }
            }
        } catch (\Throwable $e) {
            // none known
        }

        return ['days' => $days, 'limits' => $limits];
    }

    /**
     * Once a day, when the AI can be reached: today's plan written by the AI (kept inside the
     * settings and HARD). False when it was planned already, there is no key, or it failed (the
     * rules' plan stays).
     */
    public static function planWithAi(FbcSetting $row, array $c, Carbon $now): bool
    {
        if (! $c['aiPace'] || ! StudioText::available()) {
            return false;
        }
        $day = $now->copy()->timezone('Asia/Manila')->format('Y-m-d');
        $plan = self::today($row, $c, $now);
        if ($plan['by'] === 'ai' || ! empty($plan['aiTried'])) {
            return false;
        }
        if (! Cache::add('fbc-plan:' . $row->usersId . ':' . $day, 1, 3600)) {
            return false;
        }
        $uid = (int) $row->usersId;
        $h = self::history($uid, $now);
        $waiting = FbcComment::active()->forUser($uid)->whereIn('status', ['review', 'queued'])->count();
        $done = self::repliesToday($uid, $now);
        $system = 'You plan how fast one Facebook account acts today through a browser helper that the account owner set up themselves: it writes the replies they approved under comments on their own posts, and presses Invite (and a few Add friend) on their professional dashboard\'s Invite people page.'
            . "\nThe plan must look like one busy person using Facebook on their phone and stay well under Facebook's limits: Facebook restricts accounts that comment or invite too fast, too evenly or at odd hours. Vary it from day to day; go lighter the day after a heavy day, after any limit Facebook showed, and when the account is already busy with shares or friend requests today. Never plan more than the ceilings."
            . "\nAnswer with JSON only, no other words: {\"replies\": n, \"gapMin\": minutes, \"gapMax\": minutes, \"perHour\": n, \"windows\": [{\"from\": \"HH:MM\", \"to\": \"HH:MM\"}], \"invites\": n, \"perVisit\": n, \"visitGapMin\": minutes, \"visitGapMax\": minutes, \"friends\": n, \"why\": \"one or two plain sentences for the owner\"}."
            . "\nwindows: 2 to 4 spells of the day (each at least 45 minutes) inside the hours, when a person would sit down with Facebook (morning, lunch, evening).";
        $user = 'Today: ' . $now->copy()->timezone('Asia/Manila')->format('l, F j, Y') . ' (Asia/Manila). The hours: ' . $c['dayStart'] . ':00 to ' . $c['dayEnd'] . ':00.'
            . "\nCeilings (never more): replies " . min($c['repliesPerDay'], self::HARD['replies']) . ' a day, at most ' . min($c['perHour'], self::HARD['perHour']) . ' an hour, gaps between replies at least ' . max(self::GAP_FLOOR, $c['gapMin'])
            . ' minutes; invites ' . min($c['invitesPerDay'], self::HARD['invites']) . ' a day, ' . $c['perVisit'] . ' a visit, visits at least ' . self::VISIT_GAP_MIN . ' minutes apart; friend requests from that page '
            . ($c['addFriends'] ? min($c['friendsPerDay'], self::HARD['friends']) : 0) . ' a day.'
            . "\nThe first days of replies: " . (int) round(self::warmup($uid, $now) * 100) . '% of the ceiling is the most today.'
            . "\nReplies approved and waiting: " . $waiting . '; replies already written today: ' . $done . '.'
            . "\nWhat the account did the last seven days (per day):\n" . json_encode($h['days'], JSON_UNESCAPED_SLASHES)
            . "\nLimits Facebook showed in the last 30 days: " . ($h['limits'] ? implode(' | ', $h['limits']) : 'none');
        try {
            $answer = self::object(StudioText::complete($system, $user, 700, 0.6, [], 60, 'low'));
            if (! $answer || ! isset($answer['replies'])) {
                throw new \RuntimeException('The AI\'s plan could not be read.');
            }
            $warm = self::warmup($uid, $now);
            $answer['replies'] = min((int) $answer['replies'], (int) ceil($c['repliesPerDay'] * $warm));
            $new = self::clamp(array_merge($answer, ['date' => $day, 'by' => 'ai', 'at' => $now->format('Y-m-d H:i:s')]), $c, $now, $uid);
            $row->forceFill(['plan' => $new, 'planDate' => $day])->save();
            FbComments::log($uid, 'plan', 'The AI planned today: ' . $new['replies'] . ' replies, ' . $new['invites'] . ' invites' . ($new['friends'] ? ', ' . $new['friends'] . ' friend requests' : '')
                . ' in ' . implode(', ', array_map(fn ($w) => $w['from'] . '–' . $w['to'], $new['windows'])) . ($new['why'] !== '' ? '. ' . $new['why'] : '.'));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Comments manager: the AI could not plan the day', ['error' => $e->getMessage()]);
            $row->forceFill(['plan' => array_merge($plan, ['aiTried' => true])])->save();

            return false;
        }
    }

    /** The JSON object in an answer that may wrap it in fences or words. */
    public static function object(string $text): ?array
    {
        $text = trim($text);
        if (preg_match('/```(?:json)?\s*(.+?)```/s', $text, $m)) {
            $text = trim($m[1]);
        }
        $a = strpos($text, '{');
        $b = strrpos($text, '}');
        if ($a === false || $b === false || $b <= $a) {
            return null;
        }
        $data = json_decode(substr($text, $a, $b - $a + 1), true);

        return is_array($data) ? $data : null;
    }
}
