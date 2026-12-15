<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinActivity;
use App\Models\LinkedinEngageReply;
use App\Models\LinkedinFlow;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowEvent;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinMyStat;
use App\Models\LinkedinSetting;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * LinkedIn > Flows > Reports (2026-12-15, the user: "for the flows have another tab to have better
 * reporting with graphics to make it easier for the results so far to see"): the numbers behind
 * the tab's charts, for one admin, a range (7 / 30 / 90 days / all, Philippine days) and all
 * flows, one people flow or the comment flow.
 *
 * Where each number comes from (one source per number, so a tile is the sum of its chart):
 *  - connect requests, accepted, replies: the people flows' runs (invitedAt, connectedAt when
 *    there was a request, replyAt = people who replied). The move from campaigns carried these
 *    dates over, so the history before flows is in them;
 *  - messages: the flows' sent message steps (linkedin_flow_actions), plus, before the move,
 *    the campaign messages of the people the move put in a flow (prospects' messagedAt /
 *    followedUpAt before flowsConvertedAt; the flows keep those dates too, hence the cut);
 *  - comments on people's posts: linkedin_activity post_commented (every comment, the comment
 *    flow's and a people flow's comment steps alike); replies under my comments:
 *    linkedin_engage_replies; followers: linkedin_my_stats (one reading a day);
 *  - rates are cohorts and say so: of the requests sent in the range, how many were accepted
 *    (so far); of the people messaged in the range, how many replied;
 *  - steps: the people who went into the flow in the range and the steps they reached (its
 *    enter / step events; someone placed part-way down, as the move did, has passed the steps
 *    above that one), and the AI decisions' choices.
 * Deleted flows and rows are left out; "all" is capped at MAX_DAYS; past WEEKLY_AFTER days the
 * days are summed by week (Monday first).
 */
final class LinkedinFlowReports
{
    public const RANGES = ['7' => 7, '30' => 30, '90' => 90, 'all' => null];

    public const DEFAULT_RANGE = '30';

    public const MAX_DAYS = 730;

    public const WEEKLY_AFTER = 90;

    private Carbon $start;

    private Carbon $end;

    private string $unit = 'day';

    /** bucket key (Y-m-d) => label, in order */
    private array $buckets = [];

    /** the people flows in scope (ids) */
    private array $peopleIds = [];

    private string $scope = 'all';

    private ?LinkedinFlow $flow = null;

    private LinkedinSetting $s;

    public function __construct(private int $userId)
    {
        $this->s = LinkedinSetting::forAdmin($userId);
    }

    /** @param string|int|null $flow 'all' or a flow id of this admin */
    public function build(?string $range, $flow): array
    {
        $range = array_key_exists((string) $range, self::RANGES) ? (string) $range : self::DEFAULT_RANGE;
        $flows = LinkedinFlow::active()->forUser($this->userId)->orderByDesc('status')->orderBy('name')->get();
        $peopleFlows = $flows->reject(fn (LinkedinFlow $f) => $f->isPosts());
        $picked = $flow !== null && $flow !== 'all' ? $flows->firstWhere('id', (int) $flow) : null;
        if ($picked) {
            $this->flow = $picked;
            $this->scope = $picked->isPosts() ? 'posts' : 'people';
        }
        $this->peopleIds = $this->scope === 'people' ? [(int) $picked->id] : ($this->scope === 'posts' ? [] : $peopleFlows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->range($range, $peopleFlows->pluck('id')->all());

        $people = $this->scope !== 'posts';      // the people flows' numbers show (all flows, or one people flow)
        $comments = $this->scope !== 'people';   // the comment numbers show (all flows, or the comment flow)
        $trend = [
            'invites' => $people ? $this->perBucket($this->runs()->whereNotNull('invitedAt'), 'invitedAt') : null,
            'accepted' => $people ? $this->perBucket($this->runs()->whereNotNull('invitedAt')->whereNotNull('connectedAt'), 'connectedAt') : null,
            'messages' => $people ? $this->messages() : null,
            'replies' => $people ? $this->perBucket($this->runs()->whereNotNull('replyAt'), 'replyAt') : null,
            'comments' => $comments ? $this->perBucket(LinkedinActivity::active()->forUser($this->userId)->where('type', 'post_commented'), 'occurredAt') : null,
            'answered' => $comments ? $this->perBucket($this->answeredReplies(), 'answeredAt') : null,
        ];
        $cohorts = $people ? $this->cohorts() : collect();
        $mine = $cohorts->whereIn('flowId', $this->peopleIds);
        $found = $comments ? $this->repliesFound() : null;

        return [
            'range' => [
                'key' => $range, 'unit' => $this->unit,
                'from' => $this->start->format('Y-m-d'), 'to' => $this->end->format('Y-m-d'),
                'label' => $this->start->format('M j, Y') . ' to ' . $this->end->format('M j, Y'),
            ],
            'scope' => ['kind' => $this->scope, 'flow' => $this->flow ? (int) $this->flow->id : 'all', 'name' => $this->flow ? (string) $this->flow->name : 'All flows'],
            'flows' => $flows->map(fn (LinkedinFlow $f) => ['id' => (int) $f->id, 'name' => (string) $f->name, 'kind' => $f->isPosts() ? 'posts' : 'people', 'on' => $f->isOn()])->values()->all(),
            'labels' => array_values($this->buckets),
            'keys' => array_keys($this->buckets),
            'trend' => array_filter($trend, fn ($v) => $v !== null),
            'kpis' => $this->kpis($trend, $mine, $found),
            'followers' => $this->scope === 'all' ? $this->followers() : null,
            'steps' => $this->scope === 'people' ? $this->steps($this->flow) : null,
            'compare' => $people ? $this->compare($cohorts, $flows) : null,
            'hours' => $people ? $this->hours() : null,
            'comments' => $comments ? [
                'plan' => ['min' => (int) $this->s->dailyCommentMin, 'max' => (int) $this->s->dailyCommentMax],
                'replies' => $found,
            ] : null,
            'messagesOn' => $this->s->messagesEnabled !== false,
        ];
    }

    // ==================== range ====================

    private function range(string $key, array $allPeople): void
    {
        $now = LinkedinSetting::now();
        $this->end = $now->copy()->endOfDay();
        $days = self::RANGES[$key];
        if ($days === null) {
            $first = $this->firstDay($allPeople);
            $days = $first ? (int) $first->diffInDays($this->end->copy()->startOfDay()) + 1 : (int) self::DEFAULT_RANGE;
        }
        $days = max(1, min(self::MAX_DAYS, $days));
        $this->start = $this->end->copy()->subDays($days - 1)->startOfDay();
        $this->unit = $days > self::WEEKLY_AFTER ? 'week' : 'day';
        foreach (CarbonPeriod::create($this->start->copy(), '1 day', $this->end->copy()->startOfDay()) as $day) {
            $key = $this->bucket(Carbon::instance($day)->format('Y-m-d'));
            $this->buckets[$key] ??= Carbon::parse($key)->format('M j');   // a week shows as its Monday
        }
    }

    /** The first day anything happened (for "All"). */
    private function firstDay(array $allPeople): ?Carbon
    {
        $dates = array_filter([
            $allPeople ? LinkedinFlowRun::active()->forUser($this->userId)->whereIn('flowId', $allPeople)->min('startedAt') : null,
            LinkedinActivity::active()->forUser($this->userId)->whereIn('type', ['invite_sent', 'post_commented', 'message_sent'])->min('occurredAt'),
            LinkedinMyStat::active()->forUser($this->userId)->min('statDate'),
        ]);
        if (! $dates) {
            return null;
        }
        $first = min(array_map(fn ($d) => Carbon::parse($d, LinkedinSetting::TZ)->startOfDay(), $dates));

        return $first->lt($this->end) ? $first : null;
    }

    private function bucket(string $day): string
    {
        return $this->unit === 'week' ? Carbon::parse($day)->startOfWeek(Carbon::MONDAY)->format('Y-m-d') : $day;
    }

    private function between(): array
    {
        return [$this->start->format('Y-m-d H:i:s'), $this->end->format('Y-m-d H:i:s')];
    }

    // ==================== series ====================

    /** The people flows' runs in scope (not deleted). */
    private function runs()
    {
        return LinkedinFlowRun::active()->forUser($this->userId)->whereIn('flowId', $this->peopleIds ?: [0]);
    }

    /** Counts per day (summed into weeks past 90 days), one per bucket in order. */
    private function perBucket($query, string $column): array
    {
        $out = array_fill_keys(array_keys($this->buckets), 0);
        $rows = $query->whereBetween($column, $this->between())
            ->selectRaw('DATE(' . $column . ') as d, COUNT(*) as n')->groupBy('d')->pluck('n', 'd');
        foreach ($rows as $day => $n) {
            $key = $this->bucket(substr((string) $day, 0, 10));
            if (isset($out[$key])) {
                $out[$key] += (int) $n;
            }
        }
        return array_values($out);
    }

    /** Messages sent: the flows' message steps, plus the campaigns' messages before the move. */
    private function messages(): array
    {
        $sent = $this->perBucket(LinkedinFlowAction::active()->forUser($this->userId)->whereIn('flowId', $this->peopleIds ?: [0])
            ->whereIn('kind', LinkedinFlowGraph::MESSAGES)->whereIn('status', ['done', 'unknown']), 'doneAt');
        $cut = $this->s->flowsConvertedAt ?? null;
        if (! $cut) {
            return $sent;
        }
        foreach (['messagedAt', 'followedUpAt'] as $column) {
            $q = DB::table('linkedin_prospects')->join('linkedin_flow_runs', 'linkedin_flow_runs.id', '=', 'linkedin_prospects.flowRunId')
                ->where('linkedin_prospects.usersId', $this->userId)->where('linkedin_prospects.delete_status', 'active')
                ->where('linkedin_flow_runs.delete_status', 'active')->whereIn('linkedin_flow_runs.flowId', $this->peopleIds ?: [0])
                ->where('linkedin_prospects.' . $column, '<', Carbon::parse($cut, LinkedinSetting::TZ)->format('Y-m-d H:i:s'));
            $before = $this->perBucket($q, 'linkedin_prospects.' . $column);
            foreach ($before as $i => $n) {
                $sent[$i] += $n;
            }
        }

        return $sent;
    }

    /** Replies under my comments that I answered (likes alone are not answers). */
    private function answeredReplies()
    {
        return LinkedinEngageReply::active()->forUser($this->userId)->where('status', 'replied')->where('likeOnly', false)->whereNotNull('answeredAt');
    }

    /** Replies found under my comments in the range, by what became of them. */
    private function repliesFound(): array
    {
        $row = LinkedinEngageReply::active()->forUser($this->userId)->whereBetween('created_at', $this->between())
            ->selectRaw("COUNT(*) as found,
                SUM(CASE WHEN status = 'replied' AND answeredAt IS NOT NULL AND likeOnly = 0 THEN 1 ELSE 0 END) as answered,
                SUM(CASE WHEN status = 'replied' AND likeOnly = 1 THEN 1 ELSE 0 END) as liked,
                SUM(CASE WHEN status = 'replied' AND answeredAt IS NULL AND likeOnly = 0 THEN 1 ELSE 0 END) as byHand,
                SUM(CASE WHEN status = 'held' THEN 1 ELSE 0 END) as held,
                SUM(CASE WHEN status = 'queued' THEN 1 ELSE 0 END) as queued,
                SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) as skipped,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")->toBase()->first();

        return array_map(fn ($v) => (int) $v, (array) $row);
    }

    // ==================== cohorts and tiles ====================

    /** Per people flow: requests sent in the range and how many were accepted; people messaged and how many replied. */
    private function cohorts()
    {
        [$a, $b] = $this->between();
        $all = LinkedinFlow::active()->forUser($this->userId)->people()->pluck('id')->all();

        return LinkedinFlowRun::active()->forUser($this->userId)->whereIn('flowId', $all ?: [0])
            ->selectRaw('flowId,
                SUM(CASE WHEN invitedAt BETWEEN ? AND ? THEN 1 ELSE 0 END) as invited,
                SUM(CASE WHEN invitedAt BETWEEN ? AND ? AND connectedAt IS NOT NULL THEN 1 ELSE 0 END) as accepted,
                SUM(CASE WHEN sentCount > 0 AND lastSentAt BETWEEN ? AND ? THEN 1 ELSE 0 END) as messaged,
                SUM(CASE WHEN sentCount > 0 AND lastSentAt BETWEEN ? AND ? AND replyAt IS NOT NULL THEN 1 ELSE 0 END) as replied', [$a, $b, $a, $b, $a, $b, $a, $b])
            ->groupBy('flowId')->toBase()->get()
            ->map(fn ($r) => ['flowId' => (int) $r->flowId, 'invited' => (int) $r->invited, 'accepted' => (int) $r->accepted, 'messaged' => (int) $r->messaged, 'replied' => (int) $r->replied]);
    }

    private function kpis(array $trend, $mine, ?array $found): array
    {
        $tiles = [];
        $rate = fn (int $n, int $of) => $of > 0 ? round($n / $of * 100, 1) : null;
        if ($this->scope !== 'posts') {
            $live = $this->runs()->whereIn('status', LinkedinFlowRun::LIVE)->whereNotNull('activeKey')
                ->selectRaw("COUNT(*) as n, SUM(CASE WHEN status IN ('approval', 'needs_you') THEN 1 ELSE 0 END) as you")->toBase()->first();
            $invited = (int) $mine->sum('invited');
            $accepted = (int) $mine->sum('accepted');
            $messaged = (int) $mine->sum('messaged');
            $replied = (int) $mine->sum('replied');
            $tiles[] = ['key' => 'people', 'label' => 'People in flows now', 'value' => (int) ($live->n ?? 0), 'rate' => null,
                'note' => (int) ($live->you ?? 0) > 0 ? self::num((int) $live->you) . ' waiting for you on the Review page' : 'Going through their steps right now'];
            $tiles[] = ['key' => 'invites', 'label' => 'Connect requests sent', 'value' => array_sum($trend['invites']), 'rate' => null,
                'note' => $invited > 0 ? self::num($invited - $accepted) . ' of them not accepted yet' : 'None sent in this range'];
            $tiles[] = ['key' => 'accepted', 'label' => 'Accepted', 'value' => array_sum($trend['accepted']), 'rate' => $rate($accepted, $invited),
                'note' => $invited > 0 ? self::num($accepted) . ' of the ' . self::num($invited) . ' sent in this range' : 'No requests sent in this range'];
            $tiles[] = ['key' => 'messages', 'label' => 'Messages sent', 'value' => array_sum($trend['messages']), 'rate' => null,
                'note' => $this->s->messagesEnabled === false ? 'Messages are switched off in Settings' : 'First messages, follow-ups and AI replies',
                'warn' => $this->s->messagesEnabled === false];
            $tiles[] = ['key' => 'replies', 'label' => 'People who replied', 'value' => array_sum($trend['replies']), 'rate' => $rate($replied, $messaged),
                'note' => $messaged > 0 ? self::num($replied) . ' of the ' . self::num($messaged) . ' people messaged in this range' : 'Nobody was messaged in this range'];
        }
        if ($this->scope !== 'people') {
            $tiles[] = ['key' => 'comments', 'label' => 'Comments on people\'s posts', 'value' => array_sum($trend['comments']), 'rate' => null,
                'note' => 'Your plan: ' . (int) $this->s->dailyCommentMin . '-' . (int) $this->s->dailyCommentMax . ' a day on active days'];
            $tiles[] = ['key' => 'answered', 'label' => 'Replies to my comments answered', 'value' => array_sum($trend['answered']), 'rate' => null,
                'note' => ($found['found'] ?? 0) > 0 ? self::num((int) $found['found']) . ' replies found under your comments in this range' : 'No replies found under your comments in this range'];
        }
        if ($this->scope === 'all') {
            $f = $this->followers();
            $tiles[] = ['key' => 'followers', 'label' => 'Followers', 'value' => $f['latest'], 'rate' => null, 'change' => $f['change'], 'note' => $f['note']];
        }

        return $tiles;
    }

    private ?array $followersCache = null;

    private static function num(int $n): string
    {
        return number_format($n);
    }

    /** My follower count, one reading a day (the extension reads it), and the change in the range. */
    private function followers(): array
    {
        if ($this->followersCache !== null) {
            return $this->followersCache;
        }
        $rows = LinkedinMyStat::active()->forUser($this->userId)->whereNotNull('followers')
            ->whereBetween('statDate', $this->between())
            ->orderBy('statDate')->get(['statDate', 'followers']);
        $points = [];
        foreach ($rows as $r) {
            $day = $r->statDate instanceof Carbon ? $r->statDate->format('Y-m-d') : substr((string) $r->statDate, 0, 10);
            if ($this->unit === 'week') {
                $points[$this->bucket($day)] = (int) $r->followers;   // the week's last reading
            } else {
                $points[$day] = (int) $r->followers;
            }
        }
        $latest = $points ? end($points) : null;
        $before = $latest === null ? LinkedinMyStat::active()->forUser($this->userId)->whereNotNull('followers')
            ->where('statDate', '<', $this->start->format('Y-m-d H:i:s'))->orderByDesc('statDate')->value('followers') : null;
        $change = count($points) >= 2 ? $latest - reset($points) : null;
        if ($latest === null && $before !== null) {
            $note = 'No reading in this range; ' . self::num((int) $before) . ' before it';
        } elseif ($latest === null) {
            $note = 'Not read yet: the Chrome extension reads it once a day';
        } elseif ($change === null) {
            $first = array_key_first($points);
            $note = 'First count on ' . Carbon::parse($first)->format('M j') . '; the change shows from the next one';
        } else {
            $note = $change === 0 ? 'No change in this range' : ($change > 0 ? '+' : '') . self::num($change) . ' in this range';
        }

        return $this->followersCache = [
            'latest' => $latest,
            'change' => $change,
            'note' => $note,
            'points' => array_map(fn ($d, $n) => [$d, $n], array_keys($points), array_values($points)),
        ];
    }

    // ==================== one flow ====================

    /**
     * How many of the people who went in during the range reached each step, in step order, and
     * the AI decisions' choices.
     */
    private function steps(LinkedinFlow $flow): array
    {
        $graph = LinkedinFlowGraph::from($flow->graph);
        $cohort = LinkedinFlowRun::active()->forUser($this->userId)->where('flowId', $flow->id)->whereBetween('startedAt', $this->between());
        $people = (clone $cohort)->count();
        $pairs = LinkedinFlowEvent::active()->forUser($this->userId)->where('flowId', $flow->id)->whereIn('type', ['enter', 'step'])
            ->whereIn('runId', (clone $cohort)->select('id'))
            ->groupBy('runId', 'nodeId')->selectRaw('runId, nodeId, MIN(id) as first')->toBase()->get();

        // per person: the steps with an event, and the steps above the one they came in at
        $byRun = [];
        foreach ($pairs as $p) {
            $byRun[(int) $p->runId][(string) $p->nodeId] = (int) $p->first;
        }
        $reached = [];
        foreach ($byRun as $nodes) {
            asort($nodes);
            $entry = (string) array_key_first($nodes);
            $seen = array_fill_keys(array_keys($nodes), true);
            if ($graph->has($entry)) {
                foreach ($graph->path($entry) as [$id]) {
                    $seen[$id] = true;
                }
            }
            foreach (array_keys($seen) as $id) {
                $reached[$id] = ($reached[$id] ?? 0) + 1;
            }
        }

        $list = [];
        $first = null;
        foreach ($graph->nodes() as $id => $node) {
            if ($node['kind'] === 'goto') {
                continue;
            }
            $n = (int) ($reached[$id] ?? 0);
            $first ??= $n;
            $branch = null;
            foreach (array_reverse($graph->path($id)) as [$parent, $key]) {
                if ($key !== null) {
                    $branch = ($graph->branchLabels($parent)[$key] ?? null) ?: (LinkedinFlowGraph::branchDefs($graph->node($parent)['kind'] ?? '', (array) ($graph->node($parent)['data'] ?? []))[$key] ?? null);
                    break;
                }
            }
            $label = LinkedinFlowGraph::KIND_LABELS[$node['kind']] ?? $node['kind'];
            if ($node['kind'] === 'end' && trim((string) ($node['data']['outcome'] ?? '')) !== '') {
                $label .= ': ' . trim((string) $node['data']['outcome']);
            }
            $list[] = ['id' => (string) $id, 'number' => $graph->number($id), 'kind' => $node['kind'], 'label' => mb_substr($label, 0, 80),
                'branch' => $branch !== null ? mb_substr((string) $branch, 0, 60) : null, 'reached' => $n];
        }
        foreach ($list as &$row) {
            $row['pct'] = $first ? round($row['reached'] / $first * 100, 1) : null;
        }
        unset($row);

        // the AI decisions: how often each choice was made
        $choices = LinkedinFlowEvent::active()->forUser($this->userId)->where('flowId', $flow->id)->where('type', 'branch')
            ->where('kind', 'decision')->whereIn('runId', (clone $cohort)->select('id'))
            ->groupBy('nodeId', 'branch')->selectRaw('nodeId, branch, COUNT(*) as n')->toBase()->get();
        $decisions = [];
        foreach ($graph->nodes() as $id => $node) {
            if ($node['kind'] !== 'decision') {
                continue;
            }
            $labels = LinkedinFlowGraph::branchDefs('decision', (array) ($node['data'] ?? []));
            foreach ($graph->branchLabels($id) as $key => $label) {
                if ($label !== '') {
                    $labels[$key] = $label;
                }
            }
            $made = $choices->where('nodeId', $id)->pluck('n', 'branch')->map(fn ($n) => (int) $n);
            $rows = [];
            foreach ($labels as $key => $label) {
                $rows[] = ['key' => (string) $key, 'label' => mb_substr((string) $label, 0, 60), 'n' => (int) ($made[$key] ?? 0)];
            }
            foreach ($made as $key => $n) {   // a choice since removed from the step
                if (! isset($labels[$key])) {
                    $rows[] = ['key' => (string) $key, 'label' => 'A removed choice', 'n' => $n];
                }
            }
            $decisions[] = ['id' => (string) $id, 'number' => $graph->number($id), 'total' => array_sum(array_column($rows, 'n')), 'choices' => $rows];
        }

        return ['flowId' => (int) $flow->id, 'name' => (string) $flow->name, 'people' => $people, 'nodes' => $list, 'decisions' => $decisions];
    }

    /** Acceptance and reply rates per people flow, best first (flows with nothing sent in the range are counted apart). */
    private function compare($cohorts, $flows): array
    {
        $names = $flows->keyBy('id');
        $make = function (string $n, string $of) use ($cohorts, $names) {
            $rows = [];
            $none = 0;
            foreach ($names as $id => $f) {
                if ($f->isPosts()) {
                    continue;
                }
                $c = $cohorts->firstWhere('flowId', (int) $id);
                if (! $c || $c[$of] === 0) {
                    $none++;
                    continue;
                }
                $rows[] = ['id' => (int) $id, 'name' => (string) $f->name, 'on' => $f->isOn(), 'n' => $c[$n], 'of' => $c[$of], 'rate' => round($c[$n] / $c[$of] * 100, 1)];
            }
            usort($rows, fn ($x, $y) => [$y['rate'], $y['of']] <=> [$x['rate'], $x['of']]);

            return ['rows' => $rows, 'none' => $none];
        };

        return ['accept' => $make('accepted', 'invited'), 'reply' => $make('replied', 'messaged')];
    }

    /** When people accept and reply, by hour of the day (Philippine time). */
    private function hours(): array
    {
        $hour = fn (string $col) => DB::connection()->getDriverName() === 'sqlite' ? "CAST(strftime('%H', $col) AS INTEGER)" : "HOUR($col)";
        $count = function ($query, string $col) use ($hour) {
            $out = array_fill(0, 24, 0);
            foreach ($query->whereBetween($col, $this->between())->selectRaw($hour($col) . ' as h, COUNT(*) as n')->groupBy('h')->pluck('n', 'h') as $h => $n) {
                if ((int) $h >= 0 && (int) $h < 24) {
                    $out[(int) $h] += (int) $n;
                }
            }

            return $out;
        };

        return [
            'accepted' => $count($this->runs()->whereNotNull('invitedAt'), 'connectedAt'),
            'replies' => $count($this->runs(), 'replyAt'),
        ];
    }
}
