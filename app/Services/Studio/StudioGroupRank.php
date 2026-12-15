<?php

namespace App\Services\Studio;

use App\Models\StudioFbGroup;
use App\Models\StudioGroupShare;
use App\Models\StudioShortLink;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook groups ranked by how well sharing to them works (2026-12-15, the
 * user: "if the group does not allow your post to be posted, or not much
 * interaction, i want you to automatically rank the groups and prioritize
 * those groups with higher interactions and allows posting. we still need to
 * experiment of course on new groups").
 *
 * In one sentence (the FB Groups page says it): a group's score is what one
 * share there is worth, the chance a share goes up times (1 + the reactions,
 * comments, shares and link clicks a share that went up gets), with recent
 * shares counting more and every group starting from a fair guess, so one
 * result never makes or breaks it.
 *
 *   a share's result   live    = it went up in the group (published)
 *                      blocked = declined by the group's admins, gone after it
 *                                went up (removedAt), still waiting for the
 *                                admins after PENDING_DAYS, or Facebook did not
 *                                let you post (errorCode cannot_post)
 *                      anything else (planned, going, not sure, waiting less
 *                      than a week, failed for reasons of ours) does not count
 *   weight             w = 0.5 ^ (age in days / HALF_LIFE_DAYS)
 *   approval  p        (Σw live + PRIOR_LIVE) / (Σw live + Σw blocked + PRIOR_LIVE + PRIOR_BLOCKED)
 *   interactions I     (Σw·e + PRIOR_SHARES·μ) / (Σw + PRIOR_SHARES), over live shares
 *                      whose numbers are known; e = reactions + comments + shares
 *                      + link clicks; μ = your OTHER groups' weighted average
 *                      (the same company's when they have MU_POOL such shares,
 *                      else every company's), as (Σw·e + MU_WEIGHT·MU_START) /
 *                      (Σw + MU_WEIGHT): 1 when nothing is known yet
 *   score              p × (1 + I)
 *
 * Shares are pooled per Facebook group and company (StudioGroupShares::fbKey),
 * so a group removed and added again keeps its history. A reset (the admin's
 * button) starts from the fair guess again.
 *
 * Standing (plain words on the page):
 *   testing  "Being tested"     fewer than TEST_TRIES results (since a reset, or since it came back from a rest)
 *   rested   "Rested: …"        REST_IN_A_ROW blocked results in a row, or under REST_BELOW gone up
 *                               after REST_MIN_TRIES results: not shared to for REST_DAYS, then tried again
 *   low      "Low interaction"  LOW_MIN_MEASURED+ live shares with numbers, averaging under LOW_AVG
 *   top      "Top group"        tested, approval ≥ TOP_APPROVAL
 *   mixed    "Mixed results"    tested, approval under TOP_APPROVAL
 * The admin's override (rankMode): always (first in line, never rested), never
 * (never planned), auto.
 *
 * Choosing (order(), used by StudioGroupShares::planFor): "always" groups,
 * then tested groups by score, with explore slots (groupsExplorePct of the
 * round, a fraction rounded at random) kept for groups being tested, picked
 * by Thompson sampling (a draw from each group's Beta / Gamma posterior);
 * then the other groups being tested, then low-interaction groups. Rested and
 * "never" groups are left out. The randomness can be fixed (useRandom /
 * seeded) for tests.
 */
class StudioGroupRank
{
    public const HALF_LIFE_DAYS = 30;

    /** Every group starts as if 2 shares went up and 1 did not (67 %). */
    public const PRIOR_LIVE = 2;

    public const PRIOR_BLOCKED = 1;

    /** Interactions start as if 2 live shares got the average of your other groups (μ). */
    public const PRIOR_SHARES = 2;

    /**
     * μ, that average, itself starts as if MU_WEIGHT shares got MU_START interactions each; it is the same
     * company's other groups' when they have MU_POOL live shares with numbers, else every company's.
     */
    public const MU_START = 1.0;

    public const MU_WEIGHT = 3;

    public const MU_POOL = 3;

    /** Fewer results than this: still being tested. */
    public const TEST_TRIES = 3;

    public const REST_IN_A_ROW = 3;

    public const REST_MIN_TRIES = 6;

    public const REST_BELOW = 0.25;

    public const REST_DAYS = 30;

    public const LOW_MIN_MEASURED = 3;

    public const LOW_AVG = 1.0;

    public const TOP_APPROVAL = 0.5;

    /** A share still waiting for the group's admins this long counts as held back (StudioGroupShares stops checking then). */
    public const PENDING_DAYS = StudioGroupShares::PENDING_DAYS;

    public const EXPLORE_DEFAULT = 20;

    public const EXPLORE_MAX = 50;

    /** Scores are worked out again when older than this (studio:run does it hourly, and after every result). */
    public const FRESH_MINUTES = 60;

    public const STANDINGS = [
        'top' => ['Top group', 'bg-success', 'bx-trophy'],
        'mixed' => ['Mixed results', 'bg-warning text-dark', 'bx-adjust'],
        'testing' => ['Being tested', 'bg-info text-white', 'bx-test-tube'],
        'low' => ['Low interaction', 'bg-light text-dark', 'bx-trending-down'],
        'rested' => ['Rested', 'bg-danger', 'bx-bed'],
    ];

    /** @var callable|null fn(): float in [0, 1) */
    private static $rng = null;

    private static bool $installed = false;

    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = StudioGroupShares::installed() && Schema::hasColumn('studio_fb_groups', 'rankScore')
                && Schema::hasColumn('studio_group_shares', 'errorCode') && Schema::hasColumn('studio_share_settings', 'groupsExplorePct');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The part (0-50 %) of each round that goes to groups being tested. */
    public static function explorePct($setting): int
    {
        $v = is_object($setting) ? ($setting->groupsExplorePct ?? null) : $setting;

        return $v === null || $v === '' ? self::EXPLORE_DEFAULT : max(0, min(self::EXPLORE_MAX, (int) $v));
    }

    // ------------------------------------------------------------------
    // Randomness (fixed in tests)
    // ------------------------------------------------------------------

    /** Use $rng (fn(): float in [0, 1)) for every draw; null goes back to PHP's. */
    public static function useRandom(?callable $rng): void
    {
        self::$rng = $rng;
    }

    /** A repeatable source of draws from $seed. */
    public static function seeded(int $seed): callable
    {
        $r = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));

        return fn () => $r->getInt(0, 2147483646) / 2147483647.0;
    }

    public static function random(): float
    {
        $u = self::$rng ? (float) (self::$rng)() : mt_rand() / (mt_getrandmax() + 1.0);

        return max(0.0, min($u, 0.999999999999));
    }

    /** In (0, 1): never 0, for logs. */
    private static function open(): float
    {
        return max(1e-12, self::random());
    }

    private static function normal(): float
    {
        return sqrt(-2 * log(self::open())) * cos(2 * M_PI * self::random());
    }

    /** A draw from Gamma(shape, 1) (Marsaglia and Tsang); 0 for a shape of 0. */
    public static function gamma(float $shape): float
    {
        if ($shape <= 0) {
            return 0.0;
        }
        if ($shape < 1) {
            return self::gamma($shape + 1) * pow(self::open(), 1 / $shape);
        }
        $d = $shape - 1 / 3;
        $c = 1 / sqrt(9 * $d);
        for ($i = 0; $i < 200; $i++) {
            $x = self::normal();
            $v = 1 + $c * $x;
            if ($v <= 0) {
                continue;
            }
            $v = $v * $v * $v;
            $u = self::open();
            if ($u < 1 - 0.0331 * $x ** 4 || log($u) < 0.5 * $x * $x + $d * (1 - $v + log($v))) {
                return $d * $v;
            }
        }

        return $shape;
    }

    public static function beta(float $a, float $b): float
    {
        $x = self::gamma($a);
        $y = self::gamma($b);

        return $x + $y > 0 ? $x / ($x + $y) : 0.5;
    }

    /** One Thompson draw of a group's score from its stats (rankStats). */
    public static function draw(array $st): float
    {
        $p = self::beta((float) ($st['a'] ?? 0) + self::PRIOR_LIVE, (float) ($st['b'] ?? 0) + self::PRIOR_BLOCKED);
        $shape = (float) ($st['e'] ?? 0) + self::PRIOR_SHARES * (float) ($st['mu'] ?? 0);
        $i = $shape > 0 ? self::gamma($shape) / ((float) ($st['w'] ?? 0) + self::PRIOR_SHARES) : 0.0;

        return $p * (1 + $i);
    }

    /** Explore slots in a round of $room shares: $room × pct, the fraction rounded up at random (3 × 20 % = 0.6: one slot on 6 days in 10). */
    public static function exploreSlots(int $room, int $pct): int
    {
        $x = max(0, $room) * max(0, min(self::EXPLORE_MAX, $pct)) / 100;
        $n = (int) floor($x + 1e-9);
        $frac = $x - $n;
        if ($frac > 1e-9 && self::random() < $frac) {
            $n++;
        }

        return min($n, max(0, $room));
    }

    // ------------------------------------------------------------------
    // The score
    // ------------------------------------------------------------------

    /** How one share counts: live | declined | removed | stale | cannot_post (blocked kinds) | waiting | null (does not count). */
    public static function outcome(StudioGroupShare $s, Carbon $now): ?string
    {
        if ($s->removedAt) {
            return 'removed';
        }
        switch ($s->status) {
            case 'published':
                return 'live';
            case 'declined':
                return 'declined';
            case 'pending':
                $at = $s->sharedAt ?: $s->startedAt ?: $s->dueAt;

                return $at && $at->copy()->addDays(self::PENDING_DAYS)->lt($now) ? 'stale' : 'waiting';
            case 'failed':
                return $s->errorCode === 'cannot_post' ? 'cannot_post' : null;
        }

        return null;
    }

    public static function weight(Carbon $at, Carbon $now): float
    {
        $days = max(0, $at->diffInSeconds($now, false)) / 86400;

        return pow(0.5, $days / self::HALF_LIFE_DAYS);
    }

    /** The share's own time: when it went out, else when it started or was due. */
    private static function timeOf(StudioGroupShare $s): ?Carbon
    {
        $t = $s->sharedAt ?: $s->startedAt ?: $s->dueAt ?: $s->created_at;

        return $t ? $t->copy()->timezone('Asia/Manila') : null;
    }

    /** The key shares are pooled under: one Facebook group in one company. */
    public static function bucket(StudioFbGroup $g): string
    {
        return (int) $g->brandId . '|' . StudioGroupShares::fbKey($g);
    }

    /** Work the admin's scores out again when any is missing or older than FRESH_MINUTES. */
    public static function ensureFresh(int $uid, ?Carbon $now = null): void
    {
        if (! self::installed()) {
            return;
        }
        $now = $now ?: self::now();
        $stale = StudioFbGroup::active()->forUser($uid)
            ->where(fn ($q) => $q->whereNull('rankAt')->orWhere('rankAt', '<', $now->copy()->subMinutes(self::FRESH_MINUTES)))->exists();
        if ($stale) {
            self::recompute($uid, $now);
        }
    }

    /** After a share's result changed (StudioGroupShares' reports and buttons). Never in the way of the report. */
    public static function afterResult(int $uid): void
    {
        if (! self::installed()) {
            return;
        }
        try {
            self::recompute($uid);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Hourly, from studio:run: every admin's scores (the weights fade, rests end, a week-old pending share now counts). */
    public static function recomputeDue(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = self::now();
        try {
            if (! Cache::add('studio-group-rank-' . $now->format('Y-m-d-H'), 1, 7200)) {
                return 0;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        $n = 0;
        foreach (StudioFbGroup::active()->distinct()->pluck('usersId') as $uid) {
            try {
                self::recompute((int) $uid, $now);
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /**
     * Every group of the admin gets its score, standing and rank in its company
     * (saved on studio_fb_groups). A group that now clearly blocks posts is
     * rested, and its planned shares are skipped. Returns [group id => stats].
     */
    public static function recompute(int $uid, ?Carbon $now = null): array
    {
        if (! self::installed()) {
            return [];
        }
        $now = $now ?: self::now();
        $rows = StudioFbGroup::forUser($uid)->get(); // removed rows too: their history counts for the group added again
        if ($rows->isEmpty()) {
            return [];
        }
        $bucketOf = [];
        $brandOf = [];
        foreach ($rows as $g) {
            $bucketOf[$g->id] = self::bucket($g);
            $brandOf[$g->id] = (int) $g->brandId;
        }
        $shares = StudioGroupShare::active()->forUser($uid)->whereIn('groupId', $rows->pluck('id'))
            ->whereIn('status', ['published', 'declined', 'pending', 'failed'])
            ->get(['id', 'groupId', 'brandId', 'status', 'errorCode', 'removedAt', 'dueAt', 'startedAt', 'sharedAt', 'publishedAt', 'metrics', 'metricsReads', 'linkId', 'created_at']);
        $clicks = [];
        $linked = [];
        if ($shares->isNotEmpty()) {
            foreach ($shares->pluck('id')->chunk(500) as $ids) {
                foreach (StudioShortLink::whereIn('groupShareId', $ids->all())->get(['groupShareId', 'clicks']) as $l) {
                    $clicks[$l->groupShareId] = ($clicks[$l->groupShareId] ?? 0) + (int) $l->clicks;
                    $linked[$l->groupShareId] = true;
                }
            }
        }

        // each share's result, weight and (for live ones whose numbers are known) interactions
        $items = [];
        foreach ($shares as $s) {
            $kind = self::outcome($s, $now);
            $at = self::timeOf($s);
            if ($kind === null || ! $at) {
                continue;
            }
            $e = null;
            if ($kind === 'live') {
                $m = is_array($s->metrics) ? $s->metrics : [];
                $read = array_filter([$m['reactions'] ?? null, $m['comments'] ?? null, $m['shares'] ?? null], fn ($v) => $v !== null && is_numeric($v));
                $hasLink = isset($linked[$s->id]) || $s->linkId;
                if ($read || ($hasLink && $at->copy()->addDay()->lte($now))) {
                    $e = array_sum(array_map(fn ($v) => max(0, (int) $v), $read)) + (int) ($clicks[$s->id] ?? 0);
                }
            }
            $items[$bucketOf[$s->groupId] ?? ('x' . $s->groupId)][] = [
                'kind' => $kind, 'at' => $at, 'w' => self::weight($at, $now), 'e' => $e, 'clicks' => (int) ($clicks[$s->id] ?? 0),
                'brandId' => (int) ($s->brandId ?: ($brandOf[$s->groupId] ?? 0)),
            ];
        }

        // the starting guess for interactions: the admin's OTHER groups' average per live share with numbers
        // (weighted; the same company's when it has MU_POOL of them, else every company's), itself starting
        // from MU_START as if MU_WEIGHT shares got that, so a few lucky shares anywhere do not set it
        $zero = ['w' => 0.0, 'e' => 0.0, 'n' => 0];
        $byBrand = $byBucket = [];
        $all = $zero;
        foreach ($items as $bucket => $list) {
            foreach ($list as $it) {
                if ($it['e'] === null) {
                    continue;
                }
                $all['w'] += $it['w'];
                $all['e'] += $it['w'] * $it['e'];
                $all['n']++;
                $byBrand[$it['brandId']] = $byBrand[$it['brandId']] ?? $zero;
                $byBrand[$it['brandId']]['w'] += $it['w'];
                $byBrand[$it['brandId']]['e'] += $it['w'] * $it['e'];
                $byBrand[$it['brandId']]['n']++;
                $byBucket[$bucket] = $byBucket[$bucket] ?? $zero;
                $byBucket[$bucket]['w'] += $it['w'];
                $byBucket[$bucket]['e'] += $it['w'] * $it['e'];
                $byBucket[$bucket]['n']++;
            }
        }
        $prior = function (StudioFbGroup $g) use ($byBrand, $byBucket, $all, $zero, $bucketOf): float {
            $own = $byBucket[$bucketOf[$g->id]] ?? $zero;
            $company = $byBrand[(int) $g->brandId] ?? $zero;
            $pool = $company['n'] - $own['n'] >= self::MU_POOL ? $company : $all;
            $w = max(0.0, $pool['w'] - $own['w']);
            $e = max(0.0, $pool['e'] - $own['e']);

            return ($e + self::MU_START * self::MU_WEIGHT) / ($w + self::MU_WEIGHT);
        };

        $out = [];
        $active = $rows->where('delete_status', 'active');
        foreach ($active as $g) {
            $out[$g->id] = self::score($g, $items[$bucketOf[$g->id]] ?? [], $prior($g), $now);
        }

        // the rank in each company: groups that can take a share now, best score first
        $shareable = fn (StudioFbGroup $g) => $g->status === 'active' && $g->membership === 'member' && $g->joinStatus !== 'unjoinable'
            && ($g->rankMode ?: 'auto') !== 'never' && $out[$g->id]['standing'] !== 'rested';
        $pos = [];
        foreach ($active->filter($shareable)->groupBy('brandId') as $list) {
            $n = 0;
            foreach ($list->sortBy([fn ($a, $b) => $out[$b->id]['score'] <=> $out[$a->id]['score'], fn ($a, $b) => $out[$b->id]['results'] <=> $out[$a->id]['results'], fn ($a, $b) => $a->id <=> $b->id]) as $g) {
                $pos[$g->id] = ++$n;
            }
        }

        foreach ($active as $g) {
            $st = $out[$g->id];
            $fill = [
                'rankScore' => round($st['score'], 4),
                'rankApproval' => round($st['approval'], 4),
                'rankInteraction' => round($st['interaction'], 2),
                'rankPos' => $pos[$g->id] ?? null,
                'rankStanding' => $st['standing'],
                'rankStats' => $st['stats'],
                'rankAt' => $now,
            ];
            $newRest = $st['rest'] ?? null;
            if ($newRest) {
                $fill += ['restedAt' => $now, 'restedUntil' => $now->copy()->addDays(self::REST_DAYS), 'restReason' => mb_substr($newRest, 0, 255)];
            }
            $g->forceFill($fill)->save();
            if ($newRest) {
                StudioGroupShares::skipPlanned($g, 'The group was rested for ' . self::REST_DAYS . ' days: ' . $newRest . '.');
            }
            $out[$g->id]['rank'] = $pos[$g->id] ?? null;
        }

        return $out;
    }

    /** One group's numbers from its pooled results ($items, newest last or not). */
    private static function score(StudioFbGroup $g, array $items, float $mu, Carbon $now): array
    {
        $reset = $g->rankResetAt ? $g->rankResetAt->copy()->timezone('Asia/Manila') : null;
        $items = array_values(array_filter($items, fn ($it) => ! $reset || $it['at']->gte($reset)));
        usort($items, fn ($a, $b) => $a['at'] <=> $b['at']);
        $mode = $g->rankMode ?: 'auto';
        $restedUntil = $g->restedUntil ? $g->restedUntil->copy()->timezone('Asia/Manila') : null;
        // an "always" group is never rested; a "never" group keeps the rest it had
        $resting = $mode !== 'always' && $restedUntil && $restedUntil->gt($now);
        // the results that count for "being tested" and for resting: since the last rest ended (a group back from a rest is tried again)
        $since = $restedUntil && ! $resting ? $restedUntil : null;
        $trial = array_values(array_filter($items, fn ($it) => $it['kind'] !== 'waiting' && (! $since || $it['at']->gte($since))));

        $a = $b = $w = $e = 0.0;
        $c = ['live' => 0, 'declined' => 0, 'removed' => 0, 'stale' => 0, 'cannot_post' => 0, 'waiting' => 0];
        $measured = 0;
        $sumE = 0;
        $clicks = 0;
        foreach ($items as $it) {
            $c[$it['kind']]++;
            if ($it['kind'] === 'waiting') {
                continue;
            }
            if ($it['kind'] === 'live') {
                $a += $it['w'];
                $clicks += $it['clicks'];
                if ($it['e'] !== null) {
                    $w += $it['w'];
                    $e += $it['w'] * $it['e'];
                    $measured++;
                    $sumE += $it['e'];
                }
            } else {
                $b += $it['w'];
            }
        }
        $blocked = $c['declined'] + $c['removed'] + $c['stale'] + $c['cannot_post'];
        $results = $c['live'] + $blocked;
        $p = ($a + self::PRIOR_LIVE) / ($a + $b + self::PRIOR_LIVE + self::PRIOR_BLOCKED);
        $i = ($e + self::PRIOR_SHARES * $mu) / ($w + self::PRIOR_SHARES);
        $avg = $w > 0 ? $e / $w : null;

        // resting: clearly blocks posts (only "auto" groups; an active rest stays until its day)
        $rest = null;
        if (! $resting && $mode === 'auto') {
            $rest = self::restReason($trial);
        }
        if ($resting || $rest) {
            $standing = 'rested';
        } elseif (count($trial) < self::TEST_TRIES) {
            $standing = 'testing';
        } elseif ($measured >= self::LOW_MIN_MEASURED && $avg !== null && $avg < self::LOW_AVG) {
            $standing = 'low';
        } else {
            $standing = $p >= self::TOP_APPROVAL ? 'top' : 'mixed';
        }
        $trialLive = count(array_filter($trial, fn ($it) => $it['kind'] === 'live'));

        return [
            'score' => $p * (1 + $i),
            'approval' => $p,
            'interaction' => $i,
            'standing' => $standing,
            'results' => $results,
            'rest' => $rest,
            'stats' => [
                'results' => $results, 'live' => $c['live'], 'blocked' => $blocked, 'declined' => $c['declined'], 'removed' => $c['removed'],
                'stale' => $c['stale'], 'cannotPost' => $c['cannot_post'], 'waiting' => $c['waiting'],
                'approvalRaw' => $results > 0 ? round($c['live'] / $results, 4) : null,
                'measured' => $measured, 'interactions' => $sumE, 'avg' => $avg === null ? null : round($avg, 2), 'clicks' => $clicks,
                'trial' => count($trial), 'trialLive' => $trialLive,
                // for Thompson sampling: weighted live / blocked, weight and weighted interactions of the measured, the starting guess
                'a' => round($a, 4), 'b' => round($b, 4), 'w' => round($w, 4), 'e' => round($e, 4), 'mu' => round($mu, 4),
            ],
        ];
    }

    /** Why a group should rest now (its results since it was last tried again, oldest first), or null. */
    public static function restReason(array $trial): ?string
    {
        $n = count($trial);
        if ($n >= self::REST_IN_A_ROW) {
            $last = array_slice($trial, -self::REST_IN_A_ROW);
            if (! array_filter($last, fn ($it) => $it['kind'] === 'live')) {
                return self::REST_IN_A_ROW . ' in a row ' . self::blockedWords(array_column($last, 'kind'));
            }
        }
        if ($n >= self::REST_MIN_TRIES) {
            $live = count(array_filter($trial, fn ($it) => $it['kind'] === 'live'));
            if ($live / $n < self::REST_BELOW) {
                return 'few posts go up (' . $live . ' of ' . $n . ')';
            }
        }

        return null;
    }

    /** "declined by the admins" etc., for the kind that happened most. */
    private static function blockedWords(array $kinds): string
    {
        $words = [
            'declined' => 'declined by the group\'s admins',
            'removed' => 'removed after they went up',
            'stale' => 'never approved by the group\'s admins',
            'cannot_post' => 'refused by Facebook (no posting there)',
        ];
        $count = array_count_values(array_filter($kinds, fn ($k) => isset($words[$k])));
        arsort($count);
        $top = array_key_first($count) ?: 'declined';

        return $words[$top];
    }

    /** "declines posts" style words for the page's badge. */
    public static function restShort(?string $reason): string
    {
        $r = (string) $reason;

        return match (true) {
            str_contains($r, 'declined') => 'declines posts',
            str_contains($r, 'removed') => 'removes posts',
            str_contains($r, 'never approved') => 'never approves posts',
            str_contains($r, 'refused by Facebook') => 'no posting there',
            str_contains($r, 'few posts go up') => 'few posts go up',
            default => 'blocks posts',
        };
    }

    // ------------------------------------------------------------------
    // Choosing
    // ------------------------------------------------------------------

    /**
     * The order StudioGroupShares::planFor tries $groups in, for a round of
     * $room shares: "always" groups first; then tested groups by rank, with
     * the round's explore slots kept for groups being tested (Thompson
     * sampling); then the other groups being tested; then low-interaction
     * groups. "Never" groups and rested ones are left out; a rested group
     * stays in when $keep says so (a post named it in the composer).
     */
    public static function order(Collection $groups, int $room, int $pct, ?callable $keep = null, ?Carbon $now = null): Collection
    {
        $now = $now ?: self::now();
        $keep = $keep ?: fn () => false;
        $always = $proven = $testing = $low = [];
        foreach ($groups as $g) {
            $mode = $g->rankMode ?: 'auto';
            if ($mode === 'never') {
                continue;
            }
            $rested = $mode === 'auto' && $g->restedUntil && $g->restedUntil->gt($now);
            if ($rested && ! $keep($g)) {
                continue;
            }
            if ($mode === 'always') {
                $always[] = $g;
            } elseif ($g->rankStanding === 'testing' || $g->rankStanding === null || $rested) {
                $testing[] = $g;
            } elseif ($g->rankStanding === 'low') {
                $low[] = $g;
            } else {
                $proven[] = $g;
            }
        }
        $byRank = function (array $list): array {
            usort($list, fn ($a, $b) => [(float) $b->rankScore, (int) optional($a->lastSharedAt)->getTimestamp(), $a->id]
                <=> [(float) $a->rankScore, (int) optional($b->lastSharedAt)->getTimestamp(), $b->id]);

            return $list;
        };
        $always = $byRank($always);
        $proven = $byRank($proven);
        $low = $byRank($low);
        // a fresh draw for each group being tested, best first
        $draws = [];
        foreach ($testing as $g) {
            $draws[$g->id] = self::draw(is_array($g->rankStats) ? $g->rankStats : []);
        }
        usort($testing, fn ($a, $b) => [$draws[$b->id], $a->id] <=> [$draws[$a->id], $b->id]);

        $explore = $testing ? self::exploreSlots($room, $pct) : 0;
        $take = max(0, $room - $explore - count($always));

        return collect(array_merge(
            $always,
            array_slice($proven, 0, $take),
            array_slice($testing, 0, $explore),
            array_slice($proven, $take),
            array_slice($testing, $explore),
            $low,
        ))->values();
    }

    // ------------------------------------------------------------------
    // The admin's say, and the page
    // ------------------------------------------------------------------

    /** always | never | auto | reset on one group; returns the words for the toast. */
    public static function override(StudioFbGroup $g, string $what): string
    {
        $now = self::now();
        switch ($what) {
            case 'always':
                // a rest ends now; results from here on count for the next one
                $g->forceFill(['rankMode' => 'always'] + ($g->restedUntil && $g->restedUntil->gt($now) ? ['restedUntil' => $now] : []))->save();
                self::afterResult((int) $g->usersId);

                return 'Always included: it comes first whenever it can take a share (the daily limit, the days between shares and your hours still hold), and it is never rested.';
            case 'never':
                $g->forceFill(['rankMode' => 'never'])->save();
                $n = StudioGroupShares::skipPlanned($g, 'You chose never to share to this group.');
                self::afterResult((int) $g->usersId);

                return 'It will never be shared to' . ($n ? '; its ' . $n . ' planned share' . ($n === 1 ? ' was' : 's were') . ' skipped' : '') . '. It stays on the list.';
            case 'auto':
                $g->forceFill(['rankMode' => 'auto'])->save();
                self::afterResult((int) $g->usersId);

                return 'Studio decides again, by its score.';
            case 'reset':
                $g->forceFill(['rankResetAt' => $now, 'restedAt' => null, 'restedUntil' => null, 'restReason' => null])->save();
                self::afterResult((int) $g->usersId);

                return 'Score reset: earlier shares no longer count, and the group is tested again from a fair start.';
        }

        throw new \RuntimeException('Unknown ranking choice.');
    }

    /** What the FB Groups page shows for a group's ranking. */
    public static function view(StudioFbGroup $g, ?Carbon $now = null): array
    {
        $now = $now ?: self::now();
        $st = is_array($g->rankStats) ? $g->rankStats : [];
        $mode = $g->rankMode ?: 'auto';
        $standing = $g->rankStanding ?: 'testing';
        $resting = $mode === 'auto' && $g->restedUntil && $g->restedUntil->gt($now);
        if ($resting) {
            $standing = 'rested';
        } elseif ($standing === 'rested') {
            $standing = 'testing'; // the rest is over (or "always"): tried again
        }
        [$label, $class, $icon] = self::STANDINGS[$standing] ?? self::STANDINGS['testing'];
        if ($standing === 'rested') {
            $label = 'Rested: ' . self::restShort($g->restReason) . ' (until ' . $g->restedUntil->copy()->timezone('Asia/Manila')->format('M j') . ')';
        } elseif ($standing === 'testing' && $g->restedUntil && $g->restedUntil->lte($now) && $g->restedAt) {
            $label = 'Being tested (back from a rest)';
        }
        $tip = match ($standing) {
            'top' => 'Tested, and most shares go up here.',
            'mixed' => 'Tested, but under half of the shares go up here.',
            'testing' => 'Fewer than ' . self::TEST_TRIES . ' results so far: it gets some of each day\'s shares to find out.',
            'low' => 'Shares go up here, but they get under ' . rtrim(rtrim(number_format(self::LOW_AVG, 1), '0'), '.') . ' reaction, comment, share or click each on average: it comes after the groups being tested.',
            'rested' => 'Not shared to until ' . $g->restedUntil->copy()->timezone('Asia/Manila')->format('M j, Y') . ' because its posts were ' . ($g->restReason ?: 'held back') . '. Then it is tried again.',
            default => '',
        };

        return [
            'rank' => $g->rankPos,
            'score' => $g->rankScore === null ? null : round((float) $g->rankScore, 2),
            'approval' => $g->rankApproval === null ? null : (int) round((float) $g->rankApproval * 100),
            'approvalRaw' => isset($st['approvalRaw']) && $st['approvalRaw'] !== null ? (int) round((float) $st['approvalRaw'] * 100) : null,
            'interaction' => $g->rankInteraction === null ? null : round((float) $g->rankInteraction, 1),
            'avg' => $st['avg'] ?? null,
            'results' => (int) ($st['results'] ?? 0),
            'live' => (int) ($st['live'] ?? 0),
            'blocked' => (int) ($st['blocked'] ?? 0),
            'declinedN' => (int) ($st['declined'] ?? 0),
            'removedN' => (int) ($st['removed'] ?? 0),
            'staleN' => (int) ($st['stale'] ?? 0),
            'cannotPostN' => (int) ($st['cannotPost'] ?? 0),
            'waiting' => (int) ($st['waiting'] ?? 0),
            'measuredN' => (int) ($st['measured'] ?? 0),
            'standing' => $standing,
            'standingLabel' => $label,
            'standingClass' => $class,
            'standingIcon' => $icon,
            'standingTip' => $tip,
            'rankMode' => $mode,
            'rankModeLabel' => StudioFbGroup::RANK_MODES[$mode] ?? $mode,
            'restReason' => $resting ? $g->restReason : null,
            'restedUntil' => $resting ? $g->restedUntil->copy()->timezone('Asia/Manila')->format('M j, Y') : null,
            'rankAt' => optional($g->rankAt)->diffForHumans(),
            'resetAt' => optional($g->rankResetAt)->format('M j, Y'),
        ];
    }
}
