<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lead Finder > Flows > Reports: every number behind the tiles and charts, for one
 * account, one period (the last 7 / 30 / 90 days, or All = since the first lead or email,
 * at most two years back) and all flows or one flow. Aggregate SQL, scoped to the
 * account, deleted rows left out; the few per-lead rows it reads (the businesses that
 * replied or unsubscribed) are read in one query each.
 *
 * The same meaning in every tile, chart and table:
 *  - emails sent: emails that went out in the period (also the ones that bounced later);
 *  - businesses emailed: the leads those emails went to;
 *  - bounces: those emails that bounced, by the day the email went;
 *  - replies / unsubscribes: of the businesses emailed, the ones marked replied /
 *    unsubscribed (at any time since), by the day of their first reply / the unsubscribe;
 *    reply and unsubscribe rates are out of the businesses emailed, the bounce rate out
 *    of the emails sent;
 *  - opens (the open tracker): of the emails delivered that carried its picture, the ones
 *    whose picture was loaded; a rough sign (Apple Mail loads every picture itself, some
 *    inboxes block pictures), never a count of people who read it;
 *  - the stages: the businesses found in the period (one flow: the leads that went into
 *    it in the period) and how far they got;
 *  - the email check: the addresses Reoon checked in the period;
 *  - days are Asia/Manila; past 90 days the charts count by week (weeks start Monday).
 */
class FlowReport
{
    const RANGES = ['7', '30', '90', 'all'];

    /** "All" goes back at most this far. */
    const MAX_DAYS = 730;

    /** Longer than this, the charts count by week. */
    const WEEKLY_AFTER_DAYS = 90;

    /** Kinds of business / places: the ones emailed most. */
    const TOP_GROUPS = 10;

    const MAX_SEED_TESTS = 12;

    const SENT = ['sent', 'bounced'];

    /**
     * The open tracker's numbers (two 'sent' bindings): delivered emails that carried its
     * picture (tracked), and those of them whose picture was loaded (opened).
     */
    const OPENS_SQL = 'SUM(CASE WHEN g.status = ? AND g.openTracked = 1 THEN 1 ELSE 0 END) as tracked, '
        . 'SUM(CASE WHEN g.status = ? AND g.openTracked = 1 AND g.openedAt IS NOT NULL THEN 1 ELSE 0 END) as opened';

    /** Reoon's verdicts in the groups the owner reads, in this order. */
    const CHECK_GROUPS = [
        'safe' => ['label' => 'Safe', 'results' => ['safe', 'valid']],
        'catch_all' => ['label' => 'Catch-all', 'results' => ['catch_all']],
        'role' => ['label' => 'Role address', 'results' => ['role_account']],
        'unknown' => ['label' => 'Unknown', 'results' => ['unknown']],
        'invalid' => ['label' => 'Invalid', 'results' => ['invalid', 'disabled']],
        'risky' => ['label' => 'Other risky', 'results' => ['disposable', 'spamtrap', 'inbox_full']],
    ];

    protected int $userId;
    protected string $range;
    protected ?OutreachFlow $flow;
    protected ?OutreachSetting $settings;
    protected Carbon $now;
    protected Carbon $from;
    protected Carbon $to;
    protected string $unit = 'day';
    protected bool $flowTables;

    /** @var array<int, array{name:string, graph:FlowGraph, deleted:bool}>|null */
    protected ?array $flowsById = null;

    /** @var array<int, string>|null */
    protected ?array $templateNames = null;

    public function __construct(int $userId, string $range, ?OutreachFlow $flow = null, ?OutreachSetting $settings = null, ?Carbon $now = null)
    {
        $this->userId = $userId;
        $this->range = in_array($range, self::RANGES, true) ? $range : '30';
        $this->flow = $flow;
        $this->settings = $settings;
        $this->now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');
        $this->flowTables = OutreachFlow::tablesExist();
        $this->resolvePeriod();
    }

    public function build(): array
    {
        $totals = $this->logs()
            ->selectRaw('COUNT(*) as sent, SUM(CASE WHEN g.status = ? THEN 1 ELSE 0 END) as bounced, COUNT(DISTINCT g.leadId) as emailed, '
                . self::OPENS_SQL, ['bounced', 'sent', 'sent'])
            ->first();

        $sent = (int) ($totals->sent ?? 0);
        $bounced = (int) ($totals->bounced ?? 0);
        $emailed = (int) ($totals->emailed ?? 0);
        $tracked = (int) ($totals->tracked ?? 0);
        $opened = (int) ($totals->opened ?? 0);

        $replied = $this->repliedLeads();
        $unsubscribed = $this->unsubscribedLeads();
        $check = $this->checkResults();
        $stages = $this->stages();

        $buckets = $this->buckets();
        $series = $this->series($buckets, $replied, $unsubscribed);

        $live = $this->flowTables
            ? DB::table('outreach_flow_runs')->where('usersId', $this->userId)->where('delete_status', 'active')
                ->whereIn('status', OutreachFlowRun::LIVE_STATUSES)
                ->when($this->flow, function ($q) {
                    $q->where('flowId', $this->flow->id);
                })
                ->selectRaw('COUNT(*) as n, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as needs', [OutreachFlowRun::STATUS_NEEDS_YOU])
                ->first()
            : null;

        return [
            'range' => [
                'key' => $this->range,
                'from' => $this->from->toDateString(),
                'to' => $this->to->toDateString(),
                'unit' => $this->unit,
                'label' => $this->rangeLabel(),
            ],
            'flow' => $this->flow ? ['id' => (int) $this->flow->id, 'name' => (string) $this->flow->name] : null,
            'flows' => $this->pickerFlows(),
            'hasData' => $sent > 0 || $stages['first'] > 0 || $check['total'] > 0,
            'kpis' => [
                'sent' => $sent,
                'delivered' => $sent - $bounced,
                'deliveredRate' => $this->rate($sent - $bounced, $sent),
                'bounced' => $bounced,
                'bounceRate' => $this->rate($bounced, $sent),
                // The open tracker: of the delivered emails that carried its picture
                'tracked' => $tracked,
                'opened' => $opened,
                'openRate' => $this->rate($opened, $tracked),
                'emailed' => $emailed,
                'replied' => count($replied),
                'replyRate' => $this->rate(count($replied), $emailed),
                'unsubscribed' => count($unsubscribed),
                'unsubRate' => $this->rate(count($unsubscribed), $emailed),
                'waiting' => (int) ($live->n ?? 0),
                'needsYou' => (int) ($live->needs ?? 0),
                'checked' => $check['total'],
                'checkedSafe' => $check['safe'],
                'safeRate' => $this->rate($check['safe'], $check['total']),
            ],
            'buckets' => array_values($buckets),
            'series' => $series,
            'stages' => $stages,
            'steps' => $this->steps($replied),
            'compare' => [
                'flows' => $this->flow ? [] : $this->compareFlows(),
                'kinds' => $this->groups("COALESCE(NULLIF(TRIM(l.aiCategory), ''), NULLIF(TRIM(l.category), ''), '')", 'Not sorted yet', true),
                'places' => $this->groups("COALESCE(NULLIF(TRIM(l.city), ''), NULLIF(TRIM(l.province), ''), '')", 'Place not known', false),
            ],
            'check' => $check['groups'],
            'hours' => $this->hours($replied),
            'seeds' => $this->flow ? null : $this->seedTests(),
        ];
    }

    // ==================== the period ====================

    protected function resolvePeriod(): void
    {
        $today = $this->now->copy()->startOfDay();
        $this->to = $today->copy()->endOfDay();

        if ($this->range !== 'all') {
            $this->from = $today->copy()->subDays((int) $this->range - 1);

            return;
        }

        $firstLead = DB::table('outreach_leads')->where('usersId', $this->userId)->where('delete_status', 'active')->min('created_at');
        $firstEmail = DB::table('outreach_email_logs')->where('usersId', $this->userId)->where('delete_status', 'active')
            ->whereIn('status', self::SENT)->min('sentAt');
        $first = collect([$firstLead, $firstEmail])->filter()->map(function ($at) {
            return Carbon::parse($at, 'Asia/Manila')->startOfDay();
        })->sort()->first();

        $earliest = $today->copy()->subDays(self::MAX_DAYS - 1);
        $from = $first ? ($first->lt($earliest) ? $earliest : $first) : $today->copy()->subDays(29);

        // at least a week on the axis, so one or two days of data still read as days
        $this->from = $from->gt($today->copy()->subDays(6)) ? $today->copy()->subDays(6) : $from;

        if ((int) $this->from->diffInDays($today) + 1 > self::WEEKLY_AFTER_DAYS) {
            $this->unit = 'week';
        }
    }

    protected function rangeLabel(): string
    {
        if ($this->range !== 'all') {
            return 'the last ' . $this->range . ' days';
        }

        return 'since ' . $this->from->format('M j, Y');
    }

    /** @return array<string, array{key:string, label:string, title:string}> */
    protected function buckets(): array
    {
        $out = [];
        $cursor = $this->unit === 'week' ? $this->from->copy()->startOfWeek(Carbon::MONDAY) : $this->from->copy();
        $last = $this->to->copy()->startOfDay();

        while ($cursor->lte($last)) {
            $key = $cursor->toDateString();
            $out[$key] = [
                'key' => $key,
                'label' => $cursor->format('M j'),
                'title' => $this->unit === 'week' ? 'Week of ' . $cursor->format('M j, Y') : $cursor->format('D, M j, Y'),
            ];
            $cursor->addDays($this->unit === 'week' ? 7 : 1);
        }

        return $out;
    }

    /** The bucket a date falls in, or null when it is outside the period. */
    protected function bucketOf($at): ?string
    {
        if (empty($at)) {
            return null;
        }

        $day = Carbon::parse(substr((string) $at, 0, 10), 'Asia/Manila')->startOfDay();

        if ($day->lt($this->from) || $day->gt($this->to)) {
            return null;
        }

        return $this->unit === 'week' ? $day->startOfWeek(Carbon::MONDAY)->toDateString() : $day->toDateString();
    }

    protected function inPeriod($at): bool
    {
        return $this->bucketOf($at) !== null;
    }

    protected function fromString(): string
    {
        return $this->from->format('Y-m-d H:i:s');
    }

    protected function toString(): string
    {
        return $this->to->format('Y-m-d H:i:s');
    }

    // ==================== the base queries ====================

    /** The emails that went out in the period (for the picked flow). */
    protected function logs(): Builder
    {
        return DB::table('outreach_email_logs as g')
            ->where('g.usersId', $this->userId)
            ->where('g.delete_status', 'active')
            ->whereIn('g.status', self::SENT)
            ->whereNotNull('g.sentAt')
            ->whereBetween('g.sentAt', [$this->fromString(), $this->toString()])
            // a deleted lead takes its emails out of the report
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('outreach_leads as lx')
                    ->whereColumn('lx.id', 'g.leadId')->where('lx.delete_status', 'active');
            })
            ->when($this->flow && $this->flowTables, function ($q) {
                $q->where('g.flowId', $this->flow->id);
            });
    }

    /** The businesses emailed in the period, as a sub-query of lead ids. */
    protected function emailedIds(): Builder
    {
        return $this->logs()->select('g.leadId')->distinct();
    }

    /** The leads the flow picker narrows to (null = every lead). */
    protected function flowLeadIds(): ?Builder
    {
        if (!$this->flow || !$this->flowTables) {
            return null;
        }

        return DB::table('outreach_flow_runs')->select('leadId')
            ->where('usersId', $this->userId)->where('flowId', $this->flow->id)->where('delete_status', 'active');
    }

    // ==================== replies and unsubscribes ====================

    /**
     * The businesses emailed in the period that replied: when they first replied (their
     * first email in the inbox, else when they were marked replied) and whether that time
     * came from the inbox.
     *
     * @return array<int, array{at:string, fromInbox:bool}>
     */
    protected function repliedLeads(): array
    {
        $ids = DB::table('outreach_leads')->select('id')
            ->where('usersId', $this->userId)->where('delete_status', 'active')
            ->where('outreachStatus', 'replied')
            ->whereIn('id', $this->emailedIds());

        $leads = DB::table('outreach_leads')->whereIn('id', $ids)->get(['id', 'repliedAt', 'updated_at']);

        if ($leads->isEmpty()) {
            return [];
        }

        $firstReply = DB::table('outreach_inbound_messages')
            ->where('usersId', $this->userId)->where('delete_status', 'active')
            ->where('direction', 'inbound')->where('isBounce', false)
            ->whereIn('leadId', $ids)
            ->groupBy('leadId')
            ->selectRaw('leadId, MIN(COALESCE(receivedAt, created_at)) as firstAt')
            ->pluck('firstAt', 'leadId');

        $out = [];
        foreach ($leads as $lead) {
            $inbox = $firstReply[$lead->id] ?? null;
            $out[(int) $lead->id] = [
                'at' => (string) ($inbox ?: ($lead->repliedAt ?: $lead->updated_at)),
                'fromInbox' => (bool) $inbox,
            ];
        }

        return $out;
    }

    /**
     * The businesses emailed in the period that unsubscribed, dated by their
     * do-not-email entry (else by the lead's last change).
     *
     * @return array<int, string> leadId => when
     */
    protected function unsubscribedLeads(): array
    {
        $ids = DB::table('outreach_leads')->select('id')
            ->where('usersId', $this->userId)->where('delete_status', 'active')
            ->where('outreachStatus', 'unsubscribed')
            ->whereIn('id', $this->emailedIds());

        $leads = DB::table('outreach_leads')->whereIn('id', $ids)->get(['id', 'email', 'updated_at']);

        if ($leads->isEmpty()) {
            return [];
        }

        $entries = DB::table('outreach_suppressions')
            ->where('usersId', $this->userId)->where('delete_status', 'active')
            ->whereIn('reason', ['unsubscribed', 'spam'])
            ->where(function ($q) use ($ids) {
                $q->whereIn('leadId', $ids)
                    ->orWhereIn('email', DB::table('outreach_leads')->select('email')->whereIn('id', (clone $ids)));
            })
            ->get(['leadId', 'email', 'suppressedAt', 'created_at']);

        $byLead = [];
        $byEmail = [];
        foreach ($entries as $entry) {
            $at = (string) ($entry->suppressedAt ?: $entry->created_at);
            if ($entry->leadId && (!isset($byLead[$entry->leadId]) || $at < $byLead[$entry->leadId])) {
                $byLead[(int) $entry->leadId] = $at;
            }
            $email = strtolower(trim((string) $entry->email));
            if ($email !== '' && (!isset($byEmail[$email]) || $at < $byEmail[$email])) {
                $byEmail[$email] = $at;
            }
        }

        $out = [];
        foreach ($leads as $lead) {
            $out[(int) $lead->id] = $byLead[(int) $lead->id]
                ?? $byEmail[strtolower(trim((string) $lead->email))]
                ?? (string) $lead->updated_at;
        }

        return $out;
    }

    // ==================== over time ====================

    protected function series(array $buckets, array $replied, array $unsubscribed): array
    {
        $zero = array_fill_keys(array_keys($buckets), 0);
        $sent = $zero;
        $bounces = $zero;
        $replies = $zero;
        $unsubs = $zero;

        $days = $this->logs()
            ->selectRaw('DATE(g.sentAt) as d, COUNT(*) as sent, SUM(CASE WHEN g.status = ? THEN 1 ELSE 0 END) as bounced', ['bounced'])
            ->groupBy(DB::raw('DATE(g.sentAt)'))
            ->get();

        foreach ($days as $day) {
            $key = $this->bucketOf($day->d);
            if ($key !== null) {
                $sent[$key] += (int) $day->sent;
                $bounces[$key] += (int) $day->bounced;
            }
        }

        foreach ($replied as $row) {
            $key = $this->bucketOf($row['at']);
            if ($key !== null) {
                $replies[$key]++;
            }
        }

        foreach ($unsubscribed as $at) {
            $key = $this->bucketOf($at);
            if ($key !== null) {
                $unsubs[$key]++;
            }
        }

        return [
            'sent' => array_values($sent),
            'limit' => $this->limits($buckets),
            'replies' => array_values($replies),
            'bounces' => array_values($bounces),
            'unsubscribes' => array_values($unsubs),
        ];
    }

    /**
     * The daily limit for each day (summed per week), with today's settings: the sending
     * days, the daily limit and the slow start. A day that is not a sending day has none
     * (null, so the line breaks there). Null without saved settings.
     *
     * @return array<int, int|null>|null
     */
    protected function limits(array $buckets): ?array
    {
        if (!$this->settings || !$this->settings->exists) {
            return null;
        }

        $days = $this->settings->sendDaysArray();
        $cap = min((int) $this->settings->dailySendCap, OutreachSetting::MAX_DAILY_SEND_CAP);
        $warmStart = $this->settings->warmupStartedOn ? Carbon::parse($this->settings->warmupStartedOn, 'Asia/Manila')->startOfDay() : null;

        $limitOn = function (Carbon $day) use ($days, $cap, $warmStart) {
            if (!in_array((int) $day->isoWeekday(), $days, true)) {
                return null;
            }
            $limit = $cap;
            if ($this->settings->warmupEnabled) {
                $since = $warmStart ? max(0, (int) $warmStart->diffInDays($day, false)) : 0;
                $limit = min($limit, (int) $this->settings->warmupStartCap + (int) $this->settings->warmupIncrementPerDay * $since);
            }

            return max(1, $limit);
        };

        $out = array_fill_keys(array_keys($buckets), null);
        $day = $this->from->copy();
        $last = $this->to->copy()->startOfDay();

        while ($day->lte($last)) {
            $key = $this->bucketOf($day->toDateString());
            $limit = $limitOn($day);
            if ($limit !== null) {
                $out[$key] = (int) $out[$key] + $limit;
            }
            $day->addDay();
        }

        return array_values($out);
    }

    // ==================== stages ====================

    protected function stages(): array
    {
        $flowId = $this->flow && $this->flowTables ? (int) $this->flow->id : 0;
        $case = function (string $sql) {
            return 'SUM(CASE WHEN EXISTS (' . $sql . ') THEN 1 ELSE 0 END)';
        };

        $logExists = "SELECT 1 FROM outreach_email_logs e WHERE e.leadId = l.id AND e.delete_status = 'active' AND e.status IN ('sent','bounced')"
            . ($flowId ? ' AND e.flowId = ' . $flowId : '');
        $followUp = $logExists . ' AND e.isFollowUp = 1'
            . ($this->flowTables ? " AND NOT EXISTS (SELECT 1 FROM outreach_flow_drafts d WHERE d.id = e.flowDraftId AND d.purpose = 'reply')" : '');
        $inFlow = $this->flowTables
            ? "SELECT 1 FROM outreach_flow_runs r WHERE r.leadId = l.id AND r.delete_status = 'active'" . ($flowId ? ' AND r.flowId = ' . $flowId : '')
            : 'SELECT 1 FROM outreach_leads x WHERE 1 = 0';

        $query = DB::table('outreach_leads as l')
            ->where('l.usersId', $this->userId)
            ->where('l.delete_status', 'active');

        if ($flowId) {
            $query->whereIn('l.id', DB::table('outreach_flow_runs')->select('leadId')
                ->where('usersId', $this->userId)->where('flowId', $flowId)->where('delete_status', 'active')
                ->whereBetween('created_at', [$this->fromString(), $this->toString()]));
        } else {
            $query->whereBetween('l.created_at', [$this->fromString(), $this->toString()]);
        }

        $row = $query->selectRaw(implode(', ', [
            'COUNT(*) as found',
            "SUM(CASE WHEN l.email IS NOT NULL AND l.email <> '' THEN 1 ELSE 0 END) as withEmail",
            "SUM(CASE WHEN l.email IS NOT NULL AND l.email <> '' AND l.isEmailValid = 1 THEN 1 ELSE 0 END) as checkedSafe",
            $case($inFlow) . ' as inFlow',
            $case($logExists . ' AND e.isFollowUp = 0') . ' as email1',
            $case($followUp) . ' as followUp',
            "SUM(CASE WHEN l.outreachStatus = 'replied' THEN 1 ELSE 0 END) as replied",
        ]))->first();

        $all = [
            ['key' => 'found', 'label' => 'Found on the map'],
            ['key' => 'withEmail', 'label' => 'Has an email'],
            ['key' => 'checkedSafe', 'label' => 'Email checked safe'],
            ['key' => 'inFlow', 'label' => $flowId ? 'Went into this flow' : 'Went into a flow'],
            ['key' => 'email1', 'label' => 'Email 1 sent'],
            ['key' => 'followUp', 'label' => 'A follow-up sent'],
            ['key' => 'replied', 'label' => 'Replied'],
        ];

        // one flow: finding and checking are the same for every flow, so its stages start
        // where the flow does
        if ($flowId) {
            $all = array_slice($all, 3);
        }

        $list = array_map(function ($stage) use ($row) {
            return ['key' => $stage['key'], 'label' => $stage['label'], 'n' => (int) ($row->{$stage['key']} ?? 0)];
        }, $all);

        return ['first' => $list[0]['n'], 'list' => $list];
    }

    // ==================== per email step ====================

    /**
     * Sent, bounced and replied per email step: for one flow, its own steps; for all
     * flows, by place in the flow (Email 1, Follow-up 1, ...). A reply counts for the
     * last email the business got before it replied.
     */
    protected function steps(array $replied): array
    {
        if (!$this->flowTables) {
            return [];
        }

        $steps = [];
        $add = function (array $def, int $sent, int $bounced, int $replies, int $tracked = 0, int $opened = 0) use (&$steps) {
            $key = $def['key'];
            if (!isset($steps[$key])) {
                $steps[$key] = $def + ['sent' => 0, 'bounced' => 0, 'replied' => 0, 'tracked' => 0, 'opened' => 0];
            }
            $steps[$key]['sent'] += $sent;
            $steps[$key]['bounced'] += $bounced;
            $steps[$key]['replied'] += $replies;
            $steps[$key]['tracked'] += $tracked;
            $steps[$key]['opened'] += $opened;
        };

        $rows = $this->logs()
            ->selectRaw('g.flowId as flowId, g.flowNodeId as nodeId, COUNT(*) as sent, SUM(CASE WHEN g.status = ? THEN 1 ELSE 0 END) as bounced, '
                . self::OPENS_SQL, ['bounced', 'sent', 'sent'])
            ->groupBy('g.flowId', 'g.flowNodeId')
            ->get();

        foreach ($rows as $row) {
            $add($this->stepOf($row->flowId, $row->nodeId), (int) $row->sent, (int) $row->bounced, 0, (int) $row->tracked, (int) $row->opened);
        }

        if (!empty($replied)) {
            $logs = DB::table('outreach_email_logs')
                ->where('usersId', $this->userId)->where('delete_status', 'active')
                ->whereIn('status', self::SENT)->whereNotNull('sentAt')
                ->whereIn('leadId', array_keys($replied))
                ->when($this->flow, function ($q) {
                    $q->where('flowId', $this->flow->id);
                })
                ->where(function ($q) {
                    // the flow's own emails, never the AI's answers to the reply
                    $q->whereNull('flowDraftId')->orWhereNotExists(function ($d) {
                        $d->selectRaw('1')->from('outreach_flow_drafts')
                            ->whereColumn('outreach_flow_drafts.id', 'outreach_email_logs.flowDraftId')
                            ->where('outreach_flow_drafts.purpose', 'reply');
                    });
                })
                ->orderBy('sentAt')->orderBy('id')
                ->get(['leadId', 'flowId', 'flowNodeId', 'sentAt']);

            $last = [];
            foreach ($logs as $log) {
                $leadId = (int) $log->leadId;
                if (!isset($last[$leadId]) || (string) $log->sentAt <= $replied[$leadId]['at']) {
                    $last[$leadId] = $log;
                }
            }

            foreach ($last as $log) {
                $add($this->stepOf($log->flowId, $log->flowNodeId), 0, 0, 1);
            }
        }

        uasort($steps, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });

        return array_values(array_map(function ($step) {
            unset($step['order']);
            $step['replyRate'] = $this->rate($step['replied'], $step['sent']);
            $step['bounceRate'] = $this->rate($step['bounced'], $step['sent']);
            $step['openRate'] = $this->rate($step['opened'], $step['tracked']);

            return $step;
        }, $steps));
    }

    /** @return array{key:string, label:string, order:int} */
    protected function stepOf($flowId, $nodeId): array
    {
        $other = ['key' => '_other', 'label' => 'Other emails', 'order' => 9999];
        $flows = $this->flowsById();
        $flow = $flowId ? ($flows[(int) $flowId] ?? null) : null;

        if (!$flow || !$nodeId) {
            return $other;
        }

        $graph = $flow['graph'];
        $node = $graph->node((string) $nodeId);
        $position = null;
        foreach ($graph->mainSends() as $i => $send) {
            if ($send['id'] === (string) $nodeId) {
                $position = $i;
                break;
            }
        }

        $name = $position === null ? null : ($position === 0 ? 'Email 1' : 'Follow-up ' . $position);

        if (!$this->flow) {
            if ($name !== null) {
                return ['key' => 'pos' . $position, 'label' => $name, 'order' => $position];
            }

            return $node && $node['kind'] === 'ai_reply'
                ? ['key' => '_answers', 'label' => 'AI answers to replies', 'order' => 9000]
                : $other;
        }

        if (!$node) {
            return $other;
        }

        if ($name !== null) {
            $data = (array) ($node['data'] ?? []);
            $title = ($data['mode'] ?? '') === 'template' && !empty($data['templateId'])
                ? ($this->templateNames()[(int) $data['templateId']] ?? '')
                : $graph->title($node);

            return ['key' => (string) $nodeId, 'label' => $title !== '' ? $name . ': ' . $title : $name, 'order' => $position];
        }

        return ['key' => (string) $nodeId, 'label' => $graph->label((string) $nodeId), 'order' => 1000 + $graph->number((string) $nodeId)];
    }

    /** @return array<int, array{name:string, graph:FlowGraph, deleted:bool}> */
    protected function flowsById(): array
    {
        if ($this->flowsById === null) {
            $this->flowsById = [];
            if ($this->flowTables) {
                foreach (DB::table('outreach_flows')->where('usersId', $this->userId)->get(['id', 'name', 'graph', 'delete_status']) as $flow) {
                    $this->flowsById[(int) $flow->id] = [
                        'name' => (string) $flow->name,
                        'graph' => FlowGraph::from($flow->graph),
                        'deleted' => $flow->delete_status !== 'active',
                    ];
                }
            }
        }

        return $this->flowsById;
    }

    /** @return array<int, string> */
    protected function templateNames(): array
    {
        if ($this->templateNames === null) {
            $this->templateNames = DB::table('outreach_email_templates')->where('usersId', $this->userId)
                ->pluck('name', 'id')->map(function ($name) {
                    return (string) $name;
                })->all();
        }

        return $this->templateNames;
    }

    // ==================== comparisons ====================

    protected function compareFlows(): array
    {
        if (!$this->flowTables) {
            return [];
        }

        $rows = $this->logs()
            ->selectRaw('g.flowId as flowId, COUNT(*) as sent, SUM(CASE WHEN g.status = ? THEN 1 ELSE 0 END) as bounced, COUNT(DISTINCT g.leadId) as emailed', ['bounced'])
            ->groupBy('g.flowId')
            ->get();

        $replied = $this->logs()
            ->join('outreach_leads as l', 'l.id', '=', 'g.leadId')
            ->where('l.delete_status', 'active')
            ->where('l.outreachStatus', 'replied')
            ->selectRaw('g.flowId as flowId, COUNT(DISTINCT g.leadId) as n')
            ->groupBy('g.flowId')
            ->pluck('n', 'flowId');

        $flows = $this->flowsById();
        $out = [];

        foreach ($rows as $row) {
            $flow = $row->flowId ? ($flows[(int) $row->flowId] ?? null) : null;
            $name = $row->flowId
                ? ($flow ? $flow['name'] . ($flow['deleted'] ? ' (deleted)' : '') : 'A deleted flow')
                : 'Emails from before Flows';
            $n = (int) ($replied[$row->flowId] ?? 0);

            $out[] = [
                'name' => $name,
                'sent' => (int) $row->sent,
                'emailed' => (int) $row->emailed,
                'replied' => $n,
                'replyRate' => $this->rate($n, (int) $row->emailed),
                'bounced' => (int) $row->bounced,
                'bounceRate' => $this->rate((int) $row->bounced, (int) $row->sent),
            ];
        }

        return $this->ranked($out);
    }

    /**
     * Reply rate by a lead field (kind of business, place), for the businesses emailed in
     * the period: the TOP_GROUPS emailed most, best reply rate first.
     */
    protected function groups(string $expression, string $blank, bool $googleTypes): array
    {
        $rows = DB::table('outreach_leads as l')
            ->where('l.usersId', $this->userId)
            ->where('l.delete_status', 'active')
            ->whereIn('l.id', $this->emailedIds())
            ->selectRaw($expression . " as name, COUNT(*) as emailed, SUM(CASE WHEN l.outreachStatus = 'replied' THEN 1 ELSE 0 END) as replied")
            ->groupBy(DB::raw($expression))
            ->get();

        // Google's raw types arrive snake_cased; the same kind can come in two spellings
        $merged = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->name);
            if ($googleTypes && $name !== '' && preg_match('/^[a-z0-9_]+$/', $name)) {
                $name = ucwords(str_replace('_', ' ', $name));
            }
            $name = $name === '' ? $blank : $name;
            $key = mb_strtolower($name);

            if (!isset($merged[$key])) {
                $merged[$key] = ['name' => $name, 'emailed' => 0, 'replied' => 0];
            }
            $merged[$key]['emailed'] += (int) $row->emailed;
            $merged[$key]['replied'] += (int) $row->replied;
        }

        usort($merged, function ($a, $b) {
            return [$b['emailed'], $a['name']] <=> [$a['emailed'], $b['name']];
        });

        $top = array_map(function ($group) {
            $group['replyRate'] = $this->rate($group['replied'], $group['emailed']);

            return $group;
        }, array_slice($merged, 0, self::TOP_GROUPS));

        return ['rows' => $this->ranked($top), 'more' => max(0, count($merged) - self::TOP_GROUPS)];
    }

    /** Best reply rate first; then the bigger group. */
    protected function ranked(array $rows): array
    {
        usort($rows, function ($a, $b) {
            return [(float) $b['replyRate'], $b['emailed'], $a['name']] <=> [(float) $a['replyRate'], $a['emailed'], $b['name']];
        });

        return array_values($rows);
    }

    // ==================== the email check, hours, spam check ====================

    /** @return array{total:int, safe:int, groups:array} */
    protected function checkResults(): array
    {
        $rows = DB::table('outreach_leads')
            ->where('usersId', $this->userId)->where('delete_status', 'active')
            ->where('verificationStatus', 'verified')
            ->whereNotNull('verifiedAt')
            ->whereBetween('verifiedAt', [$this->fromString(), $this->toString()])
            ->when($this->flowLeadIds(), function ($q, $ids) {
                $q->whereIn('id', $ids);
            })
            ->groupBy('verificationResult')
            ->selectRaw('verificationResult as result, COUNT(*) as n, SUM(CASE WHEN isEmailValid = 1 THEN 1 ELSE 0 END) as ok')
            ->get();

        $groups = [];
        foreach (self::CHECK_GROUPS as $key => $def) {
            $groups[$key] = ['key' => $key, 'label' => $def['label'], 'n' => 0];
        }

        $total = 0;
        $safe = 0;
        foreach ($rows as $row) {
            $result = strtolower(trim((string) $row->result));
            $key = 'unknown';
            foreach (self::CHECK_GROUPS as $groupKey => $def) {
                if (in_array($result, $def['results'], true)) {
                    $key = $groupKey;
                    break;
                }
            }
            $groups[$key]['n'] += (int) $row->n;
            $total += (int) $row->n;
            $safe += (int) $row->ok;
        }

        return ['total' => $total, 'safe' => $safe, 'groups' => array_values($groups)];
    }

    /**
     * When businesses reply, by hour of the day (Manila): first replies in the period
     * whose time came from the inbox (a lead marked replied by hand has no real time).
     *
     * @return array<int, int> 24 counts, midnight first
     */
    protected function hours(array $replied): array
    {
        $hours = array_fill(0, 24, 0);

        foreach ($replied as $row) {
            if ($row['fromInbox'] && $this->inPeriod($row['at'])) {
                $hours[(int) Carbon::parse($row['at'], 'Asia/Manila')->format('G')]++;
            }
        }

        return $hours;
    }

    /** The spam checks run in the period, oldest first: where the copies landed. */
    protected function seedTests(): array
    {
        $tests = OutreachSeedTest::query()->active()->forUser($this->userId)
            ->whereIn('status', [OutreachSeedTest::STATUS_DONE, OutreachSeedTest::STATUS_FAILED])
            ->whereNotNull('sentAt')
            ->whereBetween('sentAt', [$this->fromString(), $this->toString()])
            ->orderByDesc('sentAt')->orderByDesc('id')
            ->limit(self::MAX_SEED_TESTS)
            ->get(['id', 'subject', 'results', 'sentAt']);

        return $tests->reverse()->values()->map(function (OutreachSeedTest $test) {
            $counts = ['inbox' => 0, 'spam' => 0, 'missing' => 0, 'error' => 0];
            foreach ((array) $test->results as $row) {
                $result = (string) ($row['result'] ?? '');
                $key = array_key_exists($result, $counts) ? $result : 'error';
                $counts[$key]++;
            }

            return array_merge([
                'label' => Carbon::parse($test->sentAt, 'Asia/Manila')->format('M j, g:i A'),
                'subject' => mb_substr((string) $test->subject, 0, 120),
            ], $counts);
        })->all();
    }

    // ==================== helpers ====================

    /** @return array<int, array{id:int, name:string, on:bool}> */
    protected function pickerFlows(): array
    {
        if (!$this->flowTables) {
            return [];
        }

        return OutreachFlow::query()->active()->forUser($this->userId)
            ->orderByDesc('status')->orderBy('name')
            ->get(['id', 'name', 'status'])
            ->map(function (OutreachFlow $flow) {
                return ['id' => (int) $flow->id, 'name' => (string) $flow->name, 'on' => $flow->isOn()];
            })->all();
    }

    /** A percentage with one decimal, or null when there is nothing to divide by. */
    protected function rate(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : null;
    }
}
