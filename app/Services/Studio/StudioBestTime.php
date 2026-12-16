<?php

namespace App\Services\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPostTarget;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * "Let the AI pick the best time" (2026-12-14).
 *
 * CONTRACT (the Scheduler composer and studio:run call these; keep the signatures):
 *
 *   pick(StudioAccount $account, ?Carbon $after = null, ?Carbon $before = null): array
 *       => ['at' => Carbon (Asia/Manila), 'reason' => string (plain words, for the composer and the post page)]
 *       The best upcoming time for this account between $after (default: now + 20 min)
 *       and $before (default: $after + 3 days), learned from the account's own past
 *       results, with a starting guess per platform until there are enough results.
 *
 *   pickMany(array $accounts, ?Carbon $after = null, ?Carbon $before = null): array
 *       => [accountId => ['at' => Carbon, 'reason' => string]]
 *
 *   pickDay(StudioAccount $account, ?Carbon $after = null): array   (2026-12-16, "Best day & time")
 *       => ['at' => Carbon, 'reason' => string]
 *       The best day of the coming week and its best hour: every hour from $after (default:
 *       now + 20 min) to WEEK_DAYS later is scored with no cost for later days, so a day
 *       that does better wins even when it is days away. While no day does better (an
 *       account with no results yet scores every day alike), it is the soonest good time,
 *       and the reason says so. It never tries a new time ($explore): the admin asked
 *       for the best day, so it is the best one known (Best time does the trying).
 *
 *   pickManyDays(array $accounts, ?Carbon $after = null): array
 *       => [accountId => ['at' => Carbon, 'reason' => string]]
 *
 *   soonest(StudioAccount $account, Carbon $after, array $ignore = [], array $extra = []): array   (2026-12-17, "Priority")
 *       => ['at' => Carbon, 'reason' => string]
 *       The soonest good time from $after (Best time's pick, never a try), leaving the post
 *       targets in $ignore out of the spacing check and keeping away from the $extra times
 *       (timestamps) as if they were posts. StudioPriority plans with it.
 *
 * How it learns:
 *   - Every published post of the last LOOKBACK_DAYS that is at least a day old
 *     and has numbers (StudioInsights) is one result, at its hour of the week
 *     (Philippine time). Its value is its reactions (likes + comments + shares +
 *     saves; views when an account has no reactions at all), compared with the
 *     account's usual: log2(value + 1) minus its average, kept within +-2 (4x).
 *   - A time slot (day of the week x hour) is scored from the results near it:
 *     the same hour counts most, the hour beside it half, two hours away a fifth;
 *     the same day counts most, the same kind of day (weekday / weekend) half.
 *   - Three levels, each pulled toward the one below by K posts' worth, so a few
 *     posts never swing it: the starting guesses (START_HOURS, and nights low),
 *     then the admin's other accounts on the same platform, then the account's
 *     own results (each level only once it has MIN_RESULTS results).
 *   - Within the window, whole hours are scored; a later day has to win by
 *     DAY_COST per day, so the soonest good time is taken unless a later one is
 *     clearly better. Hours within SPACING_HOURS of the account's other posts are
 *     skipped (unless nothing else is left).
 *   - Now and then ($explore) a promising time the account has never tried is
 *     picked instead, and the reason says so.
 *
 * Once a day studio:run calls repickDue(): Best-time posts still waiting, more
 * than two hours away and not started, move to a clearly better time nearby
 * (never into the past), with the reason updated.
 */
class StudioBestTime
{
    /** Starting guesses (Philippine time, hour of day) until an account has results of its own. */
    protected const START_HOURS = [
        'facebook' => [12, 19, 20],
        'fbprofile' => [12, 19, 20],
        'instagram' => [11, 19, 21],
        'tiktok' => [12, 19, 21],
        'youtube' => [17, 19, 20],
        'linkedin' => [8, 12, 17],
        'linkedin_page' => [8, 12, 17],
        'pinterest' => [20, 21, 14],
        'reddit' => [8, 9, 20],
        'x' => [9, 12, 18],
    ];

    /** How often (0..1) a promising time not tried yet is picked instead of the best known one. Tests set 0 or 1. */
    public static float $explore = 0.15;

    /** Results an account (or a platform) needs before its own numbers count. */
    public const MIN_RESULTS = 5;

    /** Results older than this are not used. */
    public const LOOKBACK_DAYS = 120;

    /** A post's numbers count once it is this old. */
    public const SETTLE_HOURS = 24;

    /** Two posts on one account stay at least this far apart. */
    public const SPACING_HOURS = 3;

    /** The daily re-pick moves a post only when the new time scores this much better (log2: 0.15 = about 11%). */
    public const MOVE_GAIN = 0.15;

    /** A post the daily re-pick may move is at least this far away. */
    public const KEEP_HOURS = 2;

    /** "Best day & time" looks this many days ahead. */
    public const WEEK_DAYS = 7;

    /** How many posts' worth the level below counts for. */
    protected const K = 5.0;

    /** How much better (log2) a slot one day later has to be. */
    protected const DAY_COST = 0.1;

    /** A single result counts as at most 4x or at least a quarter of the usual. */
    protected const CLAMP = 2.0;

    protected const TZ = 'Asia/Manila';

    /** "platform:userId" => [accountId => ['rows' => [[day, hour, lift]], 'measure' => string]] */
    protected array $pooled = [];

    /** accountId => what learn() worked out */
    protected array $learned = [];

    public function pick(StudioAccount $account, ?Carbon $after = null, ?Carbon $before = null): array
    {
        $c = $this->choose($account, $after, $before);

        return ['at' => $c['at'], 'reason' => $c['reason']];
    }

    public function pickMany(array $accounts, ?Carbon $after = null, ?Carbon $before = null): array
    {
        $out = [];
        foreach ($accounts as $account) {
            $out[$account->id] = $this->pick($account, $after, $before);
        }

        return $out;
    }

    public function pickDay(StudioAccount $account, ?Carbon $after = null): array
    {
        $after = $after ? $after->copy()->timezone(self::TZ) : self::now()->addMinutes(20);
        $before = $after->copy()->addDays(self::WEEK_DAYS);
        // the best known, never an experiment: a "Trying a new time" pick could land
        // on today and contradict the "best day" the admin asked for
        $c = $this->choose($account, $after, $before, false, [], 0.0);

        // what "Best time" would take: the soonest good time
        $soon = $this->choose($account, $after, $before, false);
        $learned = $this->learn($account);
        if (! empty($c['spaced'])) {
            // its best hour already has a post on this account: say so first
            $lead = $c['score'] >= $c['topScore'] - 1e-6
                ? $c['at']->format('l') . ' is one of its best days this week (another already has a post on this account). '
                : 'Its best times this week already have a post on this account, so ' . $c['at']->format('l') . ' at the best hour left. ';

            return ['at' => $c['at'], 'reason' => self::cut($lead . str_replace(self::spacedText(), '', $c['reason']))];
        }
        if ($c['at']->toDateString() !== $soon['at']->toDateString() && $c['score'] > $soon['score'] + 1e-6) {
            $lead = $c['at']->format('l') . ' is its best day this week. ';
        } elseif ($learned['ownCount'] >= self::MIN_RESULTS || $learned['poolCount'] >= self::MIN_RESULTS) {
            $lead = 'No later day this week does better, so the soonest best time. ';
        } else {
            return ['at' => $c['at'], 'reason' => self::cut($c['reason'] . ' Until its posts have results no day stands out, so it is the soonest good time.')];
        }

        return ['at' => $c['at'], 'reason' => self::cut($lead . $c['reason'])];
    }

    public function soonest(StudioAccount $account, Carbon $after, array $ignore = [], array $extra = []): array
    {
        $c = $this->choose($account, $after, null, false, $ignore, self::DAY_COST, $extra);

        return ['at' => $c['at'], 'reason' => $c['reason']];
    }

    public function pickManyDays(array $accounts, ?Carbon $after = null): array
    {
        $out = [];
        foreach ($accounts as $account) {
            $out[$account->id] = $this->pickDay($account, $after);
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Choosing                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * The best whole hour in [after, before]: ['at', 'reason', 'score', ...].
     *
     * @param  bool  $explore  may try a promising untested time
     * @param  int[]  $ignore  post targets left out of the spacing check (the one being moved)
     * @param  float  $dayCost  how much better a later day has to be (0: the best score wins anywhere in the window)
     * @param  int[]  $extra  more times (timestamps) to keep away from, as if posts were there (a plan not saved yet)
     */
    protected function choose(StudioAccount $account, ?Carbon $after = null, ?Carbon $before = null,
        bool $explore = true, array $ignore = [], float $dayCost = self::DAY_COST, array $extra = []): array
    {
        $after = $after ? $after->copy()->timezone(self::TZ) : self::now()->addMinutes(20);
        $before = $before ? $before->copy()->timezone(self::TZ) : $after->copy()->addDays(3);
        $learned = $this->learn($account);
        $label = $this->label((string) $account->platform);

        $busy = array_merge($this->busy($account, $after, $before, $ignore), array_map('intval', $extra));
        $cands = [];
        $at = $after->copy()->setTime($after->hour, 0);
        if ($at->lt($after)) {
            $at->addHour();
        }
        for (; $at->lte($before) && count($cands) < 24 * 31; $at = $at->copy()->addHour()) {
            $c = $this->score($learned, $at->dayOfWeekIso - 1, $at->hour);
            $c['at'] = $at;
            $c['adj'] = $c['score'] - $dayCost * (($at->getTimestamp() - $after->getTimestamp()) / 86400);
            $c['free'] = ! $this->clashes($at, $busy);
            $cands[] = $c;
        }
        if ($cands === []) {
            return ['at' => $after, 'reason' => 'The soonest time allowed.', 'score' => 0.0];
        }

        $free = array_values(array_filter($cands, fn ($c) => $c['free']));
        $top = $this->best($cands);
        $best = $this->best($free !== [] ? $free : $cands);
        $spaced = $free !== [] && ! $top['free'];

        // now and then, a promising time this account has never tried
        if ($explore && $learned['ownCount'] >= self::MIN_RESULTS && $this->roll()) {
            $tryable = array_filter($free !== [] ? $free : $cands, fn ($c) => $c['ownWeight'] < 0.5
                && $c['at']->hour >= 6 && $c['score'] >= $best['score'] - 0.3);
            if ($tryable) {
                $try = null;
                foreach ($tryable as $c) {
                    $c['ucb'] = $c['adj'] + 0.5 / sqrt($c['ownWeight'] + 1);
                    if (! $try || $c['ucb'] > $try['ucb']) {
                        $try = $c;
                    }
                }

                return $try + ['reason' => self::cut(sprintf(
                    'Trying a new time: your %s posts have not gone out around %s on %s yet, and it looks promising. Each try teaches the scheduler your best times.',
                    $label, self::hourText($try['at']->hour), self::daysText($try['at'])
                ))];
            }
        }

        $reason = $this->reason($best, $learned, $label);
        if ($spaced) {
            $reason .= self::spacedText();
        }

        return $best + ['reason' => self::cut($reason), 'spaced' => $spaced, 'topScore' => $top['score']];
    }

    /** The candidate with the highest adjusted score (the earliest on a tie). */
    protected function best(array $cands): array
    {
        $best = null;
        foreach ($cands as $c) {
            if (! $best || $c['adj'] > $best['adj'] + 1e-9) {
                $best = $c;
            }
        }

        return $best;
    }

    /**
     * A slot's score (log2 of "times your usual"), through the three levels.
     * ['score', 'ownWeight', 'ownMean', 'near', 'poolMean', 'poolNear', 'start']
     */
    protected function score(array $learned, int $day, int $hour): array
    {
        $start = self::startScore($learned['platform'], $hour);

        $level = $start;
        $poolMean = 0.0;
        $poolNear = 0;
        if ($learned['poolCount'] >= self::MIN_RESULTS) {
            [$w, $poolMean, $poolNear] = self::around($learned['pool'], $day, $hour);
            $level = ($w * $poolMean + self::K * $start) / ($w + self::K);
        }

        $ownWeight = 0.0;
        $ownMean = 0.0;
        $near = 0;
        if ($learned['ownCount'] >= self::MIN_RESULTS) {
            [$ownWeight, $ownMean, $near] = self::around($learned['own'], $day, $hour);
            $level = ($ownWeight * $ownMean + self::K * $level) / ($ownWeight + self::K);
        }

        return [
            'score' => $level, 'start' => $start,
            'ownWeight' => $ownWeight, 'ownMean' => $ownMean, 'near' => $near,
            'poolMean' => $poolMean, 'poolNear' => $poolNear,
        ];
    }

    /** [weight, weighted mean, results within an hour on the same kind of day] of the results near a slot. */
    protected static function around(array $rows, int $day, int $hour): array
    {
        $sw = 0.0;
        $swy = 0.0;
        $near = 0;
        foreach ($rows as [$d, $h, $y]) {
            $dh = abs($h - $hour);
            $dh = min($dh, 24 - $dh);
            $wh = [1.0, 0.5, 0.2][$dh] ?? 0.0;
            if ($wh <= 0) {
                continue;
            }
            $sameKind = self::weekend($d) === self::weekend($day);
            $w = $wh * ($d === $day ? 1.0 : ($sameKind ? 0.5 : 0.15));
            $sw += $w;
            $swy += $w * $y;
            if ($dh <= 1 && $sameKind) {
                $near++;
            }
        }

        return [$sw, $sw > 0 ? $swy / $sw : 0.0, $near];
    }

    /** The starting guess: the platform's usual hours a little up, the hours beside them less, nights down. */
    protected static function startScore(string $platform, int $hour): float
    {
        $hours = self::START_HOURS[$platform] ?? [12, 19];
        if (in_array($hour, $hours, true)) {
            return 0.15;
        }
        if (in_array(($hour + 1) % 24, $hours, true) || in_array(($hour + 23) % 24, $hours, true)) {
            return 0.05;
        }

        return $hour < 6 ? -0.3 : 0.0;
    }

    /* ------------------------------------------------------------------ */
    /* Reasons                                                             */
    /* ------------------------------------------------------------------ */

    protected function reason(array $c, array $learned, string $label): string
    {
        $hour = self::hourText($c['at']->hour);
        $days = self::daysText($c['at']);
        $own = $learned['ownCount'];

        if ($own >= self::MIN_RESULTS) {
            $what = $learned['measure'] ?: 'reactions';
            if ($c['near'] >= 2) {
                return sprintf('Your %s posts around %s on %s %s (%s).', $label, $hour, $days,
                    self::liftText($c['ownMean'], $what), self::posts($c['near']));
            }

            return sprintf('Picked from your %s %s posts with results: around %s on %s looks best in this window (few of your posts went out at that time yet).',
                $own, $label, $hour, $days);
        }

        if ($learned['poolCount'] >= self::MIN_RESULTS && $c['poolNear'] >= 2) {
            return sprintf('Your other %s accounts\' posts around %s on %s %s (%s). This account has %s of its own so far.',
                $label, $hour, $days, self::liftText($c['poolMean'], $learned['poolMeasure'] ?: 'reactions'),
                self::posts($c['poolNear']), $own === 0 ? 'no results' : self::results($own));
        }

        $usual = $c['start'] >= 0.15 ? 'A usual good time for ' . $label . ' in the Philippines'
            : 'The best time in this window for ' . $label . ' in the Philippines, by usual habits';

        return $usual . ($own === 0
            ? ' (no results of your own yet).'
            : ' (' . self::results($own) . ' of your own so far; they count from ' . self::MIN_RESULTS . ').');
    }

    /** "get about 2x your usual reactions" / "get about 30% more reactions than usual" / "do about as well as usual" */
    protected static function liftText(float $log2, string $what): string
    {
        $times = 2 ** $log2;
        if ($times >= 1.45) {
            return 'get about ' . rtrim(rtrim(number_format($times, 1), '0'), '.') . "\u{00D7} your usual " . $what;
        }
        if ($times >= 1.1) {
            return 'get about ' . (int) round(($times - 1) * 100) . '% more ' . $what . ' than usual';
        }

        return 'do about as well as usual, and no other time in this window does better';
    }

    protected static function hourText(int $hour): string
    {
        return Carbon::createFromTime($hour, 0, 0, self::TZ)->format('g A');
    }

    protected static function daysText(Carbon $at): string
    {
        return self::weekend($at->dayOfWeekIso - 1) ? 'weekends' : 'weekdays';
    }

    protected static function spacedText(): string
    {
        return ' Kept ' . self::SPACING_HOURS . ' hours away from your other post on this account.';
    }

    protected static function posts(int $n): string
    {
        return $n . ' post' . ($n === 1 ? '' : 's');
    }

    protected static function results(int $n): string
    {
        return $n . ' result' . ($n === 1 ? '' : 's');
    }

    protected static function cut(string $text): string
    {
        return mb_strlen($text) > 255 ? rtrim(mb_substr($text, 0, 254)) . "\u{2026}" : $text;
    }

    /* ------------------------------------------------------------------ */
    /* Learning                                                            */
    /* ------------------------------------------------------------------ */

    /** This account's results and its platform's (the admin's other accounts on it). */
    protected function learn(StudioAccount $account): array
    {
        if (isset($this->learned[$account->id])) {
            return $this->learned[$account->id];
        }
        $platform = (string) $account->platform;
        $pool = $this->pool($platform, (int) $account->usersId);
        $own = $pool[$account->id] ?? ['rows' => [], 'measure' => null];

        $others = [];
        $measures = [];
        foreach ($pool as $id => $one) {
            if ((int) $id !== (int) $account->id) {
                array_push($others, ...$one['rows']);
                $measures[] = $one['measure'];
            }
        }
        $poolMeasure = $measures && count(array_unique($measures)) === 1 ? $measures[0] : 'reactions';

        return $this->learned[$account->id] = [
            'platform' => $platform,
            'own' => $own['rows'], 'ownCount' => count($own['rows']), 'measure' => $own['measure'],
            'pool' => $others, 'poolCount' => count($others), 'poolMeasure' => $poolMeasure,
        ];
    }

    /** [accountId => ['rows' => [[day, hour, lift]], 'measure']] for the admin's accounts on a platform. */
    protected function pool(string $platform, int $userId): array
    {
        $key = $platform . ':' . $userId;
        if (isset($this->pooled[$key])) {
            return $this->pooled[$key];
        }
        if (! StudioInsights::installed()) {
            return $this->pooled[$key] = [];
        }
        $ids = StudioAccount::where('usersId', $userId)->where('platform', $platform)->pluck('id');
        if ($ids->isEmpty()) {
            return $this->pooled[$key] = [];
        }
        $now = self::now();
        $targets = StudioPostTarget::active()
            ->where('status', 'published')
            ->whereIn('accountId', $ids)
            ->whereNotNull('publishedAt')
            ->whereNotNull('metrics')
            ->where('publishedAt', '>=', $now->copy()->subDays(self::LOOKBACK_DAYS))
            ->where('publishedAt', '<=', $now->copy()->subHours(self::SETTLE_HOURS))
            ->orderByDesc('publishedAt')
            ->limit(3000)
            ->get(['id', 'accountId', 'publishedAt', 'metrics']);

        return $this->pooled[$key] = self::lifts($targets);
    }

    /** Each account's results as [day 0-6 (Mon-Sun), hour, log2 of times its usual]. */
    protected static function lifts(iterable $targets): array
    {
        $byAccount = [];
        foreach ($targets as $t) {
            $m = is_array($t->metrics) ? $t->metrics : [];
            if ($m === [] || ! $t->publishedAt) {
                continue;
            }
            $at = Carbon::instance($t->publishedAt)->timezone(self::TZ);
            $byAccount[(int) $t->accountId][] = [
                'd' => $at->dayOfWeekIso - 1,
                'h' => (int) $at->hour,
                'e' => StudioInsights::engagements($m),
                'v' => (int) ($m['views'] ?? $m['reach'] ?? 0),
            ];
        }

        $out = [];
        foreach ($byAccount as $id => $list) {
            $key = array_sum(array_column($list, 'e')) > 0 ? 'e' : (array_sum(array_column($list, 'v')) > 0 ? 'v' : null);
            if (! $key) {
                continue; // nothing was ever counted: no signal
            }
            // centred on the account's usual (the average of log2(value + 1)), so a
            // slot that does better than its other times scores above 0
            $logs = array_map(fn ($r) => log($r[$key] + 1, 2), $list);
            $usual = array_sum($logs) / count($logs);
            $rows = [];
            foreach ($list as $i => $r) {
                $rows[] = [$r['d'], $r['h'], max(-self::CLAMP, min(self::CLAMP, $logs[$i] - $usual))];
            }
            $out[$id] = ['rows' => $rows, 'measure' => $key === 'e' ? 'reactions' : 'views'];
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /* Spacing                                                             */
    /* ------------------------------------------------------------------ */

    /** The times of this account's other posts near the window (waiting, going out, or out lately). */
    protected function busy(StudioAccount $account, Carbon $after, Carbon $before, array $ignore): array
    {
        $from = $after->copy()->subHours(self::SPACING_HOURS);
        $to = $before->copy()->addHours(self::SPACING_HOURS);
        $times = [];
        $rows = StudioPostTarget::active()
            ->where('accountId', $account->id)
            ->when($ignore, fn ($q) => $q->whereNotIn('id', $ignore))
            ->whereIn('status', ['scheduled', 'publishing', 'processing', 'published'])
            ->whereHas('post', fn ($q) => $q->where('delete_status', 'active')->whereNotIn('status', ['draft', 'canceled']))
            ->where(fn ($q) => $q->whereBetween('scheduledAt', [$from, $to])->orWhereBetween('publishedAt', [$from, $to]))
            ->get(['id', 'status', 'scheduledAt', 'publishedAt']);
        foreach ($rows as $r) {
            $when = $r->status === 'published' ? ($r->publishedAt ?: $r->scheduledAt) : ($r->scheduledAt ?: $r->publishedAt);
            if ($when) {
                $times[] = Carbon::instance($when)->getTimestamp();
            }
        }

        return $times;
    }

    protected function clashes(Carbon $at, array $busy): bool
    {
        $t = $at->getTimestamp();
        foreach ($busy as $b) {
            if (abs($t - $b) < self::SPACING_HOURS * 3600) {
                return true;
            }
        }

        return false;
    }

    /* ------------------------------------------------------------------ */
    /* The daily re-pick (studio:run)                                      */
    /* ------------------------------------------------------------------ */

    /** Once a day: Best-time posts still waiting move to a clearly better time. Returns how many moved. */
    public static function repickDue(): int
    {
        if (! Schema::hasColumn('studio_post_targets', 'autoTime')) {
            return 0;
        }
        if (! Cache::add('studio-besttime-repick-' . self::now()->toDateString(), 1, 60 * 60 * 26)) {
            return 0;
        }

        return app(self::class)->repick();
    }

    /**
     * Best-time posts still waiting, more than KEEP_HOURS away and never
     * started, move within a day either side of their time when the new one
     * scores MOVE_GAIN better; never into the past or inside KEEP_HOURS.
     */
    public function repick(int $limit = 300): int
    {
        $now = self::now();
        $soonest = $now->copy()->addHours(self::KEEP_HOURS);
        $targets = StudioPostTarget::active()
            ->where('autoTime', true)
            // a priority time stays (2026-12-17): it was given the nearest time on purpose
            ->when(Schema::hasColumn('studio_post_targets', 'priority'), fn ($q) => $q->where('priority', false))
            ->where('status', 'scheduled')
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '>', $soonest)
            ->where(fn ($q) => $q->whereNull('attempts')->orWhere('attempts', 0))
            ->whereHas('post', fn ($q) => $q->where('delete_status', 'active')->whereNotIn('status', ['draft', 'canceled']))
            ->with(['account', 'post'])
            ->orderBy('scheduledAt')
            ->limit($limit)
            ->get();

        $moved = 0;
        foreach ($targets as $t) {
            $account = $t->account;
            if (! $account || $account->delete_status !== 'active') {
                continue;
            }
            $at = Carbon::instance($t->scheduledAt)->timezone(self::TZ);
            $after = $at->copy()->subDay();
            if ($after->lt($soonest)) {
                $after = $soonest->copy()->addMinute();
            }
            $current = $this->score($this->learn($account), $at->dayOfWeekIso - 1, $at->hour)['score'];
            $pick = $this->choose($account, $after, $at->copy()->addDay(), false, [$t->id], 0.0);

            if ($pick['at']->lte($soonest)
                || abs($pick['at']->getTimestamp() - $at->getTimestamp()) < 3600
                || $pick['score'] < $current + self::MOVE_GAIN) {
                continue;
            }

            $done = StudioPostTarget::whereKey($t->id)
                ->where('status', 'scheduled')
                ->where(fn ($q) => $q->whereNull('attempts')->orWhere('attempts', 0))
                ->update([
                    'scheduledAt' => $pick['at']->format('Y-m-d H:i:s'),
                    'timeReason' => self::cut('Moved to a better time. ' . $pick['reason']),
                    'updated_at' => $now->format('Y-m-d H:i:s'),
                ]);
            if ($done !== 1) {
                continue;
            }
            $moved++;

            // the post's own time follows its first waiting platform
            $post = $t->post;
            if ($post && $post->status === 'scheduled') {
                $first = StudioPostTarget::active()->where('postId', $post->id)->where('status', 'scheduled')->min('scheduledAt');
                if ($first) {
                    $post->forceFill(['scheduledAt' => $first])->save();
                }
            }
        }

        return $moved;
    }

    /* ------------------------------------------------------------------ */
    /* The "Best times" card (/studio-analytics)                           */
    /* ------------------------------------------------------------------ */

    /**
     * What the engine knows about an account, for the screens:
     * ['results' => n, 'learning' => bool, 'from' => 'own'|'platform'|'guess',
     *  'slots' => [['when' => 'Sat around 7 PM', 'lift' => 'about 2x your usual reactions', 'posts' => n]], 'next' => pick()].
     */
    public function summary(StudioAccount $account, int $top = 3): array
    {
        $learned = $this->learn($account);
        $own = $learned['ownCount'];
        $from = $own >= self::MIN_RESULTS ? 'own' : ($learned['poolCount'] >= self::MIN_RESULTS ? 'platform' : 'guess');

        $slots = [];
        if ($from !== 'guess') {
            $all = [];
            for ($d = 0; $d < 7; $d++) {
                for ($h = 6; $h < 24; $h++) {
                    $c = $this->score($learned, $d, $h);
                    $n = $from === 'own' ? $c['near'] : $c['poolNear'];
                    if ($n >= 2) {
                        $all[] = ['d' => $d, 'h' => $h, 's' => $c['score'], 'n' => $n,
                            'mean' => $from === 'own' ? $c['ownMean'] : $c['poolMean']];
                    }
                }
            }
            usort($all, fn ($a, $b) => $b['s'] <=> $a['s']);
            $taken = [];
            foreach ($all as $s) {
                // one per day and two-hour stretch, so the list is not three neighbours
                $key = $s['d'] . ':' . intdiv($s['h'], 2);
                if (isset($taken[$key])) {
                    continue;
                }
                $taken[$key] = true;
                $what = $from === 'own' ? ($learned['measure'] ?: 'reactions') : ($learned['poolMeasure'] ?: 'reactions');
                $slots[] = [
                    'when' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$s['d']] . ' around ' . self::hourText($s['h']),
                    'lift' => preg_replace('/^(get|do) /', '', self::liftText($s['mean'], $what)),
                    'posts' => $s['n'],
                ];
                if (count($slots) >= $top) {
                    break;
                }
            }
        }

        $old = self::$explore;
        self::$explore = 0.0; // the card shows the best known time, never a try
        try {
            $next = $this->pick($account);
        } finally {
            self::$explore = $old;
        }

        return ['results' => $own, 'learning' => $own >= self::MIN_RESULTS, 'from' => $from, 'slots' => $slots, 'next' => $next];
    }

    /* ------------------------------------------------------------------ */

    protected function roll(): bool
    {
        if (self::$explore >= 1) {
            return true;
        }

        return self::$explore > 0 && mt_rand() / mt_getrandmax() < self::$explore;
    }

    protected static function weekend(int $day): bool
    {
        return $day >= 5;
    }

    protected static function now(): Carbon
    {
        return Carbon::now(self::TZ);
    }

    protected function label(string $platform): string
    {
        return (string) (config('studio.platforms.' . $platform . '.label') ?: ucfirst($platform));
    }
}
