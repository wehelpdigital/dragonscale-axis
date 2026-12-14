<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the old Email Flow (switched-on templates in send order, sent by
 * outreach:process-queue) into Flows, once, for every account with Lead Finder settings
 * (migration 2026_12_14_160020). After it, flows are the only thing that sends.
 *
 * Per account:
 *  - the flow: the sequence becomes the flow "Email Flow" (source email_flow). The OFF
 *    copy that migration 160010 made ("My Email Flow emails") is reused when nobody has
 *    touched it (rebuilt from today's templates, so a template changed since then is
 *    right); an edited copy is left alone and a new flow is made. The flow is ON when the
 *    old Email Flow was sending (sending switch on and at least one template), and lets
 *    new leads in unless another flow is already on (that one keeps taking them).
 *  - the leads: every lead the old Email Flow emailed (sent or bounced emails, no flow
 *    run) gets a run in that flow. Email k of the sequence = the k-th email it got, as the
 *    old sender counted, so the run waits after the last email it really got, from the
 *    time it was sent: the next email goes when the old one would have, never twice and
 *    never skipped. Its emails join the run (same thread, same "Re:" subject).
 *    Replied / unsubscribed / bounced / failed / on the do-not-email list: a finished run.
 *    Every email already sent (k at or past the last email): waits for a reply until
 *    "no reply after" days, then ends, as before.
 *
 * Safe to run again: a lead with any flow run is never touched twice, and the flow is
 * found again by its source. It only reads and adds rows; nothing is dropped.
 */
class EmailFlowConversion
{
    const SOURCE = 'email_flow';

    const NAME = 'Email Flow';

    /** The name migration 160010 gave its OFF copy. */
    const IMPORT_NAME = 'My Email Flow emails';

    const CHUNK = 200;

    protected Carbon $now;

    protected string $stamp;

    public function __construct(?Carbon $now = null)
    {
        $this->now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');
        $this->stamp = $this->now->format('Y-m-d H:i:s');
    }

    public static function tablesReady(): bool
    {
        foreach (['outreach_settings', 'outreach_email_templates', 'outreach_leads', 'outreach_email_logs',
            'outreach_flows', 'outreach_flow_runs', 'outreach_flow_events'] as $table) {
            if (!Schema::hasTable($table)) {
                return false;
            }
        }

        return Schema::hasColumn('outreach_email_logs', 'flowRunId');
    }

    /**
     * Every account.
     *
     * @return array<int, array> one summary per account
     */
    public function run(): array
    {
        if (!self::tablesReady()) {
            return [];
        }

        $done = [];

        foreach (DB::table('outreach_settings')->where('delete_status', 'active')->orderBy('usersId')->get() as $settings) {
            if ((int) $settings->usersId > 0) {
                $done[] = DB::transaction(function () use ($settings) {
                    return $this->forAccount($settings);
                });
            }
        }

        return $done;
    }

    /**
     * One account (its outreach_settings row).
     */
    public function forAccount(object $settings): array
    {
        $userId = (int) $settings->usersId;
        $summary = ['usersId' => $userId, 'flowId' => null, 'flow' => 'none', 'on' => false, 'waiting' => 0, 'finished' => 0];

        $flow = $this->theFlow($settings, $summary);

        if (!$flow) {
            return $summary;
        }

        $summary['flowId'] = (int) $flow->id;
        $summary['on'] = $flow->status === 'on';

        $graph = FlowGraph::from($flow->graph);
        $path = $graph->mainSends();

        if (empty($path)) {
            return $summary;
        }

        $engine = new FlowEngine($this->settingsModel($settings));

        $this->emailedLeads($userId)->chunkById(self::CHUNK, function ($leads) use ($userId, $flow, $graph, $path, $engine, &$summary) {
            foreach ($leads as $lead) {
                $live = $this->convertLead($userId, $flow, $graph, $path, $engine, $lead);

                if ($live === null) {
                    continue;
                }

                $summary[$live ? 'waiting' : 'finished']++;
            }
        }, 'id');

        return $summary;
    }

    // ==================== THE FLOW ====================

    /**
     * The account's "Email Flow" flow: found (already converted), reused (the untouched
     * 160010 copy) or made. Null when there is nothing to make it from (no switched-on
     * template), as the old Email Flow then sent nothing either.
     */
    protected function theFlow(object $settings, array &$summary): ?object
    {
        $userId = (int) $settings->usersId;

        $flow = DB::table('outreach_flows')->where('usersId', $userId)->where('source', self::SOURCE)
            ->where('delete_status', 'active')->orderBy('id')->first();

        if ($flow) {
            $summary['flow'] = 'found';

            return $flow;
        }

        $templates = DB::table('outreach_email_templates')
            ->where('usersId', $userId)->where('delete_status', 'active')->where('isActive', true)
            ->orderBy('sendOrder')->orderBy('id')
            ->get(['id', 'name', 'waitDays'])
            ->map(function ($row) {
                return ['id' => (int) $row->id, 'name' => (string) $row->name, 'waitDays' => max(1, (int) ($row->waitDays ?? 3))];
            })->all();

        if (empty($templates)) {
            return null;
        }

        $import = DB::table('outreach_flows')->where('usersId', $userId)->where('source', 'sequence')
            ->where('name', self::IMPORT_NAME)->where('delete_status', 'active')->orderBy('id')->first();

        $untouched = $import
            && $import->status === 'off'
            && (string) $import->created_at === (string) $import->updated_at
            && !DB::table('outreach_flow_runs')->where('flowId', $import->id)->exists();

        $otherOn = DB::table('outreach_flows')->where('usersId', $userId)->where('delete_status', 'active')->where('status', 'on')
            ->when($untouched, function ($q) use ($import) {
                $q->where('id', '!=', $import->id);
            })->exists();

        // Was the old Email Flow sending? Then its flow is on, so nothing pauses.
        $on = (bool) $settings->outreachEnabled;

        $graph = FlowGraph::from(FlowStarters::fromSequence(
            $templates,
            max(1, (int) ($settings->noReplyAfterDays ?? 14)),
            // onlyVerified off: Settings decide, exactly as they did for the old Email Flow
            ['newLeads' => !$otherOn, 'onlyVerified' => false]
        ))->toJson();

        $row = [
            'name' => self::NAME,
            'status' => $on ? 'on' : 'off',
            'graph' => $graph,
            'source' => self::SOURCE,
            'switchedOnAt' => $on ? $this->stamp : null,
            'updated_at' => $this->stamp,
        ];

        if ($untouched) {
            DB::table('outreach_flows')->where('id', $import->id)->update($row);
            $summary['flow'] = 'reused';
            $id = (int) $import->id;
        } else {
            $id = (int) DB::table('outreach_flows')->insertGetId($row + [
                'usersId' => $userId,
                'aboutOffer' => null,
                'replyRule' => 'stop',
                'replyTarget' => null,
                'delete_status' => 'active',
                'created_at' => $this->stamp,
            ]);
            $summary['flow'] = 'made';
        }

        return DB::table('outreach_flows')->where('id', $id)->first();
    }

    // ==================== THE LEADS ====================

    /** Leads the old Email Flow emailed that no flow has. */
    protected function emailedLeads(int $userId)
    {
        return DB::table('outreach_leads')
            ->where('usersId', $userId)
            ->where('delete_status', 'active')
            ->whereExists(function ($q) {
                $q->selectRaw('1')->from('outreach_email_logs')
                    ->whereColumn('outreach_email_logs.leadId', 'outreach_leads.id')
                    ->where('outreach_email_logs.delete_status', 'active')
                    ->whereIn('outreach_email_logs.status', ['sent', 'bounced'])
                    ->whereNotNull('outreach_email_logs.sentAt')
                    ->whereNull('outreach_email_logs.flowRunId');
            })
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.leadId', 'outreach_leads.id');
            })
            ->select(['id', 'email', 'outreachStatus', 'lastContactedAt', 'repliedAt']);
    }

    /**
     * Give one lead its run. True = waiting in the flow, false = finished, null = skipped.
     */
    protected function convertLead(int $userId, object $flow, FlowGraph $graph, array $path, FlowEngine $engine, object $lead): ?bool
    {
        $logs = DB::table('outreach_email_logs')
            ->where('usersId', $userId)->where('leadId', $lead->id)->where('delete_status', 'active')
            ->whereIn('status', ['sent', 'bounced'])->whereNotNull('sentAt')->whereNull('flowRunId')
            ->orderBy('sentAt')->orderBy('id')
            ->get(['id', 'subjectUsed', 'sentAt']);

        if ($logs->isEmpty()) {
            return null;
        }

        $k = $logs->count();
        $firstAt = Carbon::parse($logs->first()->sentAt, 'Asia/Manila');
        $lastAt = Carbon::parse($logs->last()->sentAt, 'Asia/Manila');

        // where the old Email Flow had them: after email k (or after the last one)
        $position = $path[min($k, count($path)) - 1];
        $nodeId = $position['after'];
        $node = $graph->node($nodeId);

        $finish = $this->finishedBecause($userId, $lead);

        if ($finish === null && !$node) {
            $finish = ['done', 'Got every email before the move to Flows.'];
        }

        $runId = (int) DB::table('outreach_flow_runs')->insertGetId([
            'usersId' => $userId,
            'flowId' => $flow->id,
            'leadId' => $lead->id,
            'activeLeadId' => $finish ? null : $lead->id,
            'status' => $finish ? $finish[0] : 'active',
            'currentNodeId' => $node ? $nodeId : $position['id'],
            'currentKind' => $node ? $node['kind'] : 'send',
            'nodeEnteredAt' => $lastAt->format('Y-m-d H:i:s'),
            'waitUntil' => null,
            'nextAt' => null,
            'sentCount' => $k,
            'lastSentAt' => $lastAt->format('Y-m-d H:i:s'),
            'steps' => 0,
            'attempts' => 0,
            'note' => null,
            'endReason' => $finish ? $finish[1] : null,
            'startedAt' => $firstAt->format('Y-m-d H:i:s'),
            'finishedAt' => $finish ? $this->stamp : null,
            'delete_status' => 'active',
            'created_at' => $this->stamp,
            'updated_at' => $this->stamp,
        ]);

        // The emails join the run: the k-th email is the k-th Send step's.
        $events = [$this->event($userId, $flow->id, $runId, $lead->id, $graph->start()['id'] ?? null, 'start', 'enter',
            'Came over from the old Email Flow (' . $k . ' email' . ($k === 1 ? '' : 's') . ' sent before).', $firstAt)];
        $steps = 0;

        foreach ($logs->values() as $j => $log) {
            $at = Carbon::parse($log->sentAt, 'Asia/Manila');
            $send = $path[$j] ?? null;

            DB::table('outreach_email_logs')->where('id', $log->id)->update([
                'flowId' => $flow->id,
                'flowRunId' => $runId,
                'flowNodeId' => $send ? $send['id'] : null,
            ]);

            if ($send) {
                $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $send['id'], 'send', 'step', $graph->label($send['id']), $at);
                $steps++;
            }

            $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $send ? $send['id'] : null, 'send', 'sent',
                'Sent: "' . FlowText::clip((string) $log->subjectUsed, 140) . '"', $at, (int) $log->id);

            // the "Wait for a reply" between this email and the next one they got
            $nextLog = $logs->values()->get($j + 1);
            $between = $send && $nextLog && isset($path[$j + 1]) ? $graph->node($send['after']) : null;

            if ($between && $between['kind'] === 'wait_reply') {
                $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $between['id'], 'wait_reply', 'step', $graph->label($between['id']), $at);
                $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $between['id'], 'wait_reply', 'branch',
                    'No reply in ' . FlowGraph::durationText((int) $between['data']['amount'], (string) $between['data']['unit']) . '.',
                    Carbon::parse($nextLog->sentAt, 'Asia/Manila'), null, 'no_reply');
                $steps++;
            }
        }

        $update = ['steps' => $steps];

        if ($node) {
            $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $nodeId, $node['kind'], 'step', $graph->label($nodeId), $lastAt);
            $update['steps'] = $steps + 1;
        }

        if ($finish) {
            if ((string) $lead->outreachStatus === 'replied') {
                // counted in the flow's "Replied" number, like a reply the flow heard itself
                $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $node ? $nodeId : $position['id'], $node ? $node['kind'] : 'send',
                    'reply', 'They replied before the move to Flows.', $lead->repliedAt ? Carbon::parse($lead->repliedAt, 'Asia/Manila') : $lastAt);
            }

            $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $node ? $nodeId : $position['id'], $node ? $node['kind'] : 'send',
                'end', $finish[1], $this->now);
        } else {
            $data = (array) $node['data'];

            if (in_array($node['kind'], ['wait', 'wait_reply'], true)) {
                // the wait counts from the email they really got, as the old Email Flow did
                $until = $engine->waitEnd($data, $lastAt);
                $update['waitUntil'] = $until->format('Y-m-d H:i:s');
                $update['nextAt'] = $until->format('Y-m-d H:i:s');
                $update['note'] = ($node['kind'] === 'wait_reply' ? 'Waiting for a reply until ' : 'Waiting until ') . $until->format('D j M, g:i A') . '.';
                $events[] = $this->event($userId, $flow->id, $runId, $lead->id, $nodeId, $node['kind'], 'wait', $update['note'], $this->now);
            } else {
                $update['nextAt'] = $this->stamp;
            }

            if (in_array((string) $lead->outreachStatus, ['uncontacted', 'queued'], true)) {
                // the email went out but the status never caught up (the old sender stopped in between)
                DB::table('outreach_leads')->where('id', $lead->id)->update([
                    'outreachStatus' => 'contacted',
                    'lastContactedAt' => $lead->lastContactedAt ?: $lastAt->format('Y-m-d H:i:s'),
                ]);
            }
        }

        DB::table('outreach_flow_runs')->where('id', $runId)->update($update);

        foreach (array_chunk($events, 100) as $rows) {
            DB::table('outreach_flow_events')->insert($rows);
        }

        return $finish === null;
    }

    /**
     * Why the lead's emails are over: [run status, reason], or null when it waits for the next one.
     */
    protected function finishedBecause(int $userId, object $lead): ?array
    {
        switch ((string) $lead->outreachStatus) {
            case 'replied':
                return ['done', 'Replied before the move to Flows. Answer them in the Inbox.'];
            case 'unsubscribed':
                return ['stopped', 'Unsubscribed before the move to Flows.'];
            case 'bounced':
                return ['stopped', 'The email bounced before the move to Flows.'];
            case 'failed':
                return ['stopped', 'Sending to this address failed before the move to Flows.'];
        }

        $email = trim((string) $lead->email);

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['stopped', 'No valid email address.'];
        }

        if (OutreachSuppression::blocks($userId, $email)) {
            return ['stopped', 'The address is on the do-not-email list.'];
        }

        return null;
    }

    // ==================== HELPERS ====================

    protected function event(int $userId, int $flowId, int $runId, int $leadId, ?string $nodeId, ?string $kind, string $type,
        string $summary, Carbon $at, ?int $emailLogId = null, ?string $branch = null): array
    {
        $when = $at->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');

        return [
            'usersId' => $userId,
            'flowId' => $flowId,
            'runId' => $runId,
            'leadId' => $leadId,
            'nodeId' => $nodeId,
            'kind' => $kind,
            'type' => $type,
            'branch' => $branch,
            'summary' => mb_substr($summary, 0, 500),
            'detail' => null,
            'emailLogId' => $emailLogId,
            'inboundId' => null,
            'draftId' => null,
            'seenAt' => null,
            'delete_status' => 'active',
            'created_at' => $when,
            'updated_at' => $when,
        ];
    }

    /** Only what waitEnd() reads (sending days and hours); never saved. */
    protected function settingsModel(object $settings): OutreachSetting
    {
        $model = new OutreachSetting();
        $model->forceFill([
            'usersId' => (int) $settings->usersId,
            'sendDays' => $settings->sendDays ?? null,
            'sendWindowStart' => $settings->sendWindowStart ?? null,
            'sendWindowEnd' => $settings->sendWindowEnd ?? null,
        ]);

        return $model;
    }
}
