<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Models\User;
use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\TemplateRenderService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Moves leads through AI flows (outreach:flows, every minute). It never sends an email
 * itself: a step that sends writes a draft (OutreachFlowDraft), and outreach:process-queue
 * sends drafts one at a time inside the account's caps, hours, slow start and
 * do-not-email list, then calls afterSent() to move the lead on.
 *
 * Flows are the only way Lead Finder emails go out: the old Email Flow sequence became
 * each account's "Email Flow" flow (migration 2026_12_14_160020, EmailFlowConversion).
 *
 * Safety rules kept here:
 *  - one live run per lead (unique activeLeadId), and a lead enters a flow only once
 *  - only never-emailed leads enter, and only into flows whose Start lets new leads in
 *  - a reply asking to stop (or calling it spam) suppresses the address, whatever the flow says
 *  - a reply that lands at a step not waiting for one stops the run (or follows the
 *    flow's "when they reply" rule); an email waiting to go out is cancelled
 *  - AI replies wait for the owner's OK unless the step says "send on its own"
 *  - loops are capped (MAX_HOPS a tick, MAX_STEPS_PER_RUN in all)
 *
 * Companies (2026-12-16): a flow emails for its company, from that company's mailbox
 * (Mailboxes). New leads come in at that mailbox's own pace (its daily limit and slow
 * start). "Hand over to me" ends the run and opens the lead's conversation in the Inbox;
 * so does a reply the flow does not handle, and a reply after the flow ended. From the
 * Inbox a lead can be moved into another flow (moveLead), e.g. another company's.
 */
class FlowEngine
{
    /** Leads waiting for their first flow email, across the account, before no more are let in. */
    const PIPELINE = 3;

    const MAX_HOPS = 25;

    const MAX_STEPS_PER_RUN = 300;

    const MAX_AI_ATTEMPTS = 3;

    const AI_CAPPED_RETRY_MINUTES = 30;

    /** While a draft waits to be sent, look at the run again this often (a safety net). */
    const DRAFT_HEARTBEAT_HOURS = 6;

    /** A flow email still "sending" this long after it was claimed was cut off mid-way. */
    const CUT_OFF_MINUTES = 15;

    protected OutreachSetting $settings;

    protected int $userId;

    protected ?FlowAi $ai = null;

    /** @var array<string, FlowGraph> */
    protected array $graphs = [];

    protected ?Mailboxes $mailboxes = null;

    /** @var array<string, int[]>|null mailbox key => ids of the flows that send from it */
    protected ?array $mailboxFlows = null;

    protected ?SendTime $sendTime = null;

    public function __construct(OutreachSetting $settings)
    {
        // A company mailbox's view of the settings: the engine runs on the account's own row.
        $this->settings = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->userId = (int) $this->settings->usersId;
    }

    public function mailboxes(): Mailboxes
    {
        if ($this->mailboxes === null) {
            $this->mailboxes = new Mailboxes($this->settings);
        }

        return $this->mailboxes;
    }

    /** When emails go out: each lead's reading time, or the sending hours. */
    public function sendTime(): SendTime
    {
        return $this->sendTime ??= new SendTime($this->settings);
    }

    /** Ids of every flow (on or off) that sends from this mailbox. */
    protected function flowsOfMailbox(string $key): array
    {
        if ($this->mailboxFlows === null) {
            $this->mailboxFlows = [];

            foreach (OutreachFlow::query()->forUser($this->userId)->get(['id', 'companyId']) as $flow) {
                $this->mailboxFlows[$this->mailboxes()->forFlow($flow)->key][] = (int) $flow->id;
            }
        }

        return $this->mailboxFlows[$key] ?? [];
    }

    // ==================== THE MINUTE'S WORK ====================

    /**
     * Advance every run that is due, then let new leads in.
     *
     * @return array{advanced: int, entered: int}
     */
    public function tick(int $seconds = 50): array
    {
        $stats = ['advanced' => 0, 'entered' => 0];

        if ($this->userId <= 0 || !OutreachFlow::tablesExist()) {
            return $stats;
        }

        $deadline = microtime(true) + max(5, $seconds);
        $this->recoverCutOffSends();
        $at = $this->now();
        // a flow set to pause on weekends rests then: no step runs, nobody goes in (2026-12-17)
        $flows = OutreachFlow::query()->active()->forUser($this->userId)->on()->orderBy('id')->get()
            ->reject(function (OutreachFlow $flow) use ($at) {
                return $flow->pausedAt($at);
            })->keyBy('id');

        if ($flows->isEmpty()) {
            return $stats;
        }

        $now = $this->now()->format('Y-m-d H:i:s');

        $runs = OutreachFlowRun::query()->active()->forUser($this->userId)
            ->whereIn('flowId', $flows->keys()->all())
            ->where(function ($q) use ($now) {
                $q->where(function ($q) use ($now) {
                    $q->where('status', OutreachFlowRun::STATUS_ACTIVE)
                        ->where(function ($q) use ($now) {
                            $q->where('nextAt', '<=', $now)->orWhereNotNull('replyId');
                        });
                })->orWhere(function ($q) {
                    $q->where('status', OutreachFlowRun::STATUS_APPROVAL)->whereNotNull('replyId');
                });
            })
            ->orderBy('nextAt')->orderBy('id')->limit(200)->get();

        foreach ($runs as $run) {
            if (microtime(true) > $deadline) {
                break;
            }

            $this->advance($run, $flows[$run->flowId] ?? null);
            $stats['advanced']++;
        }

        if ($this->settings->outreachEnabled) {
            foreach ($flows as $flow) {
                if (microtime(true) > $deadline) {
                    break;
                }

                $stats['entered'] += $this->enrol($flow, $deadline);
            }
        }

        return $stats;
    }

    /**
     * Let new leads into a flow: never-emailed leads that match its Start step, a few at a
     * time, so at most PIPELINE wait for their first email and no more enter a day than
     * the Start step and the daily cap allow.
     */
    public function enrol(OutreachFlow $flow, ?float $deadline = null): int
    {
        $graph = $this->graphFor($flow);
        $start = $graph->start();

        if (!$start || !$graph->isValid()) {
            return 0;
        }

        $data = (array) $start['data'];

        // "Let new leads in" is off: only the leads already in it carry on.
        if (array_key_exists('newLeads', $data) && !$data['newLeads']) {
            return 0;
        }

        // Email 1's template is switched off in Templates: nobody new until it is back on.
        $firstSend = $graph->mainSends()[0] ?? null;
        if ($firstSend && $this->templateOff((array) ($graph->node($firstSend['id'])['data'] ?? []))) {
            return 0;
        }

        $today = $this->now()->copy()->startOfDay()->format('Y-m-d H:i:s');

        // Each mailbox lets leads in at its own pace: its slow start and daily limit.
        $mailbox = $this->mailboxes()->forFlow($flow);

        if (!$mailbox->isMain() && !$mailbox->smtpReady()) {
            return 0;   // the company's mailbox is not set up: nobody could be emailed
        }

        $sameMailbox = $this->flowsOfMailbox($mailbox->key) ?: [(int) $flow->id];

        $waitingFirst = OutreachFlowRun::query()->active()->forUser($this->userId)->live()->whereIn('flowId', $sameMailbox)
            ->where('sentCount', 0)->where('currentKind', 'send')->count();
        $room = self::PIPELINE - $waitingFirst;

        $cap = $mailbox->cap();
        $enteredToday = OutreachFlowRun::query()->active()->forUser($this->userId)->whereIn('flowId', $sameMailbox)
            ->where('startedAt', '>=', $today)->count();
        $room = min($room, $cap - $enteredToday);

        if ((int) $data['perDay'] > 0) {
            $flowToday = OutreachFlowRun::query()->active()->forUser($this->userId)->where('flowId', $flow->id)
                ->where('startedAt', '>=', $today)->count();
            $room = min($room, (int) $data['perDay'] - $flowToday);
        }

        if ($room <= 0) {
            return 0;
        }

        $query = $this->candidates($flow);

        if (!$query) {
            return 0;
        }

        $entered = 0;
        $addresses = [];   // one lead per address in this round too

        foreach ($query->limit(50)->get() as $lead) {
            if ($entered >= $room || ($deadline && microtime(true) > $deadline)) {
                break;
            }

            $address = strtolower(trim((string) $lead->email));

            if (!$lead->hasValidEmail() || isset($addresses[$address]) || OutreachSuppression::blocks($this->userId, (string) $lead->email)) {
                continue;
            }

            if ($this->startRun($flow, $graph, $lead)) {
                $entered++;
                $addresses[$address] = true;
            }
        }

        return $entered;
    }

    /**
     * The leads a flow's Start would let in next ("queued" ones first, then the oldest), or
     * null when it lets nobody in. One email per address (2026-12-17): a lead whose address
     * another lead already has in a flow, or got an email at, never goes in (listings of one
     * business often share an address, and their owner would get the same email twice); nor
     * one on the do-not-email list or with an address that cannot be one. Both are left out
     * here, not skipped one by one, so they can never fill the front of the line.
     *
     * @param  bool  $checkedOnly  false: as if no email check were needed (to say why none can go in)
     */
    public function candidates(OutreachFlow $flow, bool $checkedOnly = true)
    {
        $graph = $this->graphFor($flow);
        $start = $graph->start();

        if (!$start || !$graph->isValid()) {
            return null;
        }

        $data = (array) $start['data'];

        if (array_key_exists('newLeads', $data) && !$data['newLeads']) {
            return null;
        }

        // Only leads from searches tagged with this flow's company (and none while it has no company).
        if (!empty($data['companyBatches']) && (int) $flow->companyId <= 0) {
            return null;
        }

        $requireVerified = !empty($data['onlyVerified'])
            || ((bool) ($this->settings->verificationEnabled ?? true) && (bool) ($this->settings->requireVerifiedEmail ?? true));

        $emailed = function ($q, string $lead) {
            $q->selectRaw('1')->from('outreach_email_logs')
                ->whereColumn('outreach_email_logs.leadId', $lead)
                ->whereIn('outreach_email_logs.status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
                ->where('outreach_email_logs.delete_status', 'active');
        };

        $query = OutreachLead::query()->active()->forUser($this->userId)->hasEmail()
            ->where('email', 'like', '%_@_%.%')
            ->whereIn('outreachStatus', [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED])
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.leadId', 'outreach_leads.id');
            })
            ->whereNotExists(function ($q) use ($emailed) {
                $emailed($q, 'outreach_leads.id');
            })
            // another lead with the same address is in a flow, or was emailed
            ->whereNotExists(function ($q) use ($emailed) {
                $q->selectRaw('1')->from('outreach_leads as same')
                    ->whereColumn('same.usersId', 'outreach_leads.usersId')
                    ->whereColumn('same.email', 'outreach_leads.email')
                    ->whereColumn('same.id', '<>', 'outreach_leads.id')
                    ->where(function ($w) use ($emailed) {
                        $w->whereExists(function ($r) {
                            $r->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.leadId', 'same.id');
                        })->orWhereExists(function ($l) use ($emailed) {
                            $emailed($l, 'same.id');
                        });
                    });
            })
            // the do-not-email list (stored in small letters; MySQL compares without case)
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('outreach_suppressions')
                    ->whereColumn('outreach_suppressions.usersId', 'outreach_leads.usersId')
                    ->whereColumn('outreach_suppressions.email', 'outreach_leads.email')
                    ->where('outreach_suppressions.delete_status', 'active')
                    ->where(function ($b) {
                        $b->where('outreach_suppressions.reason', '!=', OutreachSuppression::REASON_BOUNCED)
                            ->orWhere('outreach_suppressions.bounceType', '!=', OutreachSuppression::BOUNCE_SOFT);
                    });
            });

        if ($checkedOnly && $requireVerified) {
            $query->where('isEmailValid', true);
        }

        if (!empty($data['categories'])) {
            $categories = $data['categories'];
            $query->where(function ($q) use ($categories) {
                $q->whereIn('aiCategory', $categories)->orWhere(function ($q) use ($categories) {
                    $q->where(function ($q) {
                        $q->whereNull('aiCategory')->orWhere('aiCategory', '');
                    })->whereIn('category', $categories);
                });
            });
        }

        if (!empty($data['batchIds'])) {
            $query->whereIn('batchId', $data['batchIds']);
        }

        if (!empty($data['companyBatches'])) {
            $companyId = (int) $flow->companyId;
            $query->whereIn('batchId', function ($q) use ($companyId) {
                $q->select('batchId')->from('outreach_batch_companies')
                    ->where('usersId', $this->userId)->where('companyId', $companyId);
            });
        }

        // Leads already marked "queued" first (something decided they are next), then the oldest.
        return $query->orderByRaw('CASE WHEN outreachStatus = ? THEN 0 ELSE 1 END', [OutreachLead::OUTREACH_QUEUED])->orderBy('id');
    }

    /**
     * How many leads a flow's Start would let in now, and why none can (the Flows page;
     * 2026-12-17, the user: "make sure that the flows will work when i turn it on"). count
     * null = its Start lets nobody new in on purpose.
     *
     * @return array{count: ?int, why: ?string}
     */
    public function canEnter(OutreachFlow $flow): array
    {
        $query = $this->candidates($flow);

        if (!$query) {
            return ['count' => null, 'why' => null];
        }

        // addresses, not leads: one email per address
        $count = (clone $query)->reorder()->distinct()->count('email');

        if ($count > 0) {
            return ['count' => $count, 'why' => null];
        }

        $unchecked = (int) optional($this->candidates($flow, false), function ($q) {
            return $q->reorder()->distinct()->count('email');
        });

        return ['count' => 0, 'why' => $unchecked > 0
            ? $unchecked . ' ' . ($unchecked === 1 ? 'lead fits' : 'leads fit') . ' its Start, but none has passed the email check yet. The check needs a Reoon key '
                . '(Lead Finder > Settings > Email verifier) and runs by itself; or untick "Only leads whose email passed the check" in its Start.'
            : 'No new lead fits its Start: every lead with an email that fits it is already in a flow or was emailed (or shares an address with one). '
                . 'Find more leads, or let more in at its Start (kinds of business, searches).'];
    }

    /**
     * Put one lead into a flow. Null when it is already in one (the unique index decides).
     *
     * @param  array{entry?: string, movedFromRunId?: ?int, note?: string}  $options
     */
    public function startRun(OutreachFlow $flow, FlowGraph $graph, OutreachLead $lead, array $options = []): ?OutreachFlowRun
    {
        $start = $graph->start();

        if (!$start) {
            return null;
        }

        $now = $this->now();

        try {
            $run = OutreachFlowRun::create([
                'usersId' => $this->userId,
                'flowId' => $flow->id,
                'leadId' => $lead->id,
                'activeLeadId' => $lead->id,
                'status' => OutreachFlowRun::STATUS_ACTIVE,
                'currentNodeId' => $start['id'],
                'currentKind' => 'start',
                'nodeEnteredAt' => $now,
                'nextAt' => $now,
                'sentCount' => 0,
                'steps' => 0,
                'attempts' => 0,
                'startedAt' => $now,
                'entry' => ($options['entry'] ?? '') === OutreachFlowRun::ENTRY_MOVED ? OutreachFlowRun::ENTRY_MOVED : OutreachFlowRun::ENTRY_NEW,
                'movedFromRunId' => $options['movedFromRunId'] ?? null,
                'delete_status' => 'active',
            ]);
        } catch (QueryException $e) {
            return null;   // already in a live run
        }

        if ($lead->outreachStatus === OutreachLead::OUTREACH_UNCONTACTED) {
            $lead->update(['outreachStatus' => OutreachLead::OUTREACH_QUEUED]);
        }

        $this->event($run, OutreachFlowEvent::TYPE_ENTER, trim((string) ($options['note'] ?? '')) !== '' ? (string) $options['note'] : 'Entered the flow "' . $flow->name . '".', $start['id'], 'start');
        $this->advance($run, $flow);

        return $run;
    }

    // ==================== ONE RUN ====================

    /**
     * Take one run as far as it can go right now.
     */
    public function advance(OutreachFlowRun $run, ?OutreachFlow $flow = null): void
    {
        $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $flow) {
            $run = $run->fresh();

            if (!$run || !$run->isLive() || $run->delete_status !== 'active') {
                return;
            }

            $flow = $flow && (int) $flow->id === (int) $run->flowId ? $flow : OutreachFlow::query()->find($run->flowId);

            if (!$flow || $flow->delete_status !== 'active') {
                $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'The flow was deleted.');

                return;
            }

            if (!$flow->isOn()) {
                return;
            }

            try {
                $this->step($run, $flow);
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] Flow run ' . $run->id . ' failed: ' . $e->getMessage());
                $run->attempts = min(255, (int) $run->attempts + 1);

                if ($run->attempts >= self::MAX_AI_ATTEMPTS) {
                    $this->needsYou($run, 'Something went wrong at this step: ' . FlowText::clip($e->getMessage(), 200));
                } else {
                    $run->nextAt = $this->now()->addMinutes(5 * $run->attempts);
                    $run->save();
                }
            }
        });
    }

    protected function step(OutreachFlowRun $run, OutreachFlow $flow): void
    {
        $graph = $this->graphFor($flow);
        $lead = OutreachLead::query()->forUser($this->userId)->where('id', $run->leadId)->first();

        if (!$lead || $lead->delete_status !== 'active') {
            $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'The lead was deleted.');

            return;
        }

        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
            || OutreachSuppression::blocks($this->userId, (string) $lead->email)) {
            $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'The address is on the do-not-email list (unsubscribed, bounced or blocked).');

            return;
        }

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            if ((int) $run->steps >= self::MAX_STEPS_PER_RUN) {
                $this->needsYou($run, 'This lead went round the flow too many times. Check the "Go to" steps for a loop.');

                return;
            }

            $node = $graph->node($run->currentNodeId);

            if (!$node) {
                $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'Its step was removed from the flow.');

                return;
            }

            $kind = $node['kind'];
            $data = (array) $node['data'];
            $openDraft = in_array($kind, ['send', 'ai_reply'], true) ? $this->openDraft($run) : null;

            if ($run->replyId) {
                $handles = in_array($kind, ['start', 'wait_reply', 'decision', 'mark', 'handoff', 'end', 'goto'], true)
                    || ($kind === 'ai_reply' && !$openDraft);

                if (!$handles) {
                    $this->replyElsewhere($run, $flow, $graph);

                    if (!$run->isLive()) {
                        return;
                    }

                    continue;
                }
            }

            switch ($kind) {
                case 'start':
                    $this->moveTo($run, $graph, $graph->next($node['id']));
                    break;

                case 'send':
                    if ($openDraft) {
                        $this->waitForDraft($run, $openDraft);

                        return;
                    }

                    // A template switched off in Templates: a follow-up is skipped (as the
                    // old Email Flow did); a first email waits for the owner.
                    if ($this->templateOff($data)) {
                        if ((int) $run->sentCount === 0) {
                            $this->needsYou($run, 'The template for this email is switched off in Templates. Switch it on (or pick another one in the flow), then press Try again.');

                            return;
                        }

                        $this->event($run, OutreachFlowEvent::TYPE_SKIPPED, 'Skipped: its template is switched off in Templates.', $node['id'], $kind);
                        $this->moveTo($run, $graph, $graph->next($node['id']));
                        break;
                    }

                    $this->prepareSend($run, $flow, $node, $lead);

                    return;

                case 'ai_reply':
                    if ($run->replyId) {
                        // they wrote again before we answered: answer the newest
                        $run->lastReplyId = $run->replyId;
                        $run->replyId = null;
                    }

                    if ($openDraft) {
                        $this->waitForDraft($run, $openDraft);

                        return;
                    }

                    $this->prepareReply($run, $flow, $node, $lead);

                    return;

                case 'wait':
                    $now = $this->now();

                    if (!$run->waitUntil) {
                        $run->waitUntil = $this->waitEnd($data, $this->waitFrom($run, $now));
                        $run->nextAt = $run->waitUntil;
                        $run->note = 'Waiting until ' . $run->waitUntil->format('D j M, g:i A') . '.';
                        $run->save();
                        $this->event($run, OutreachFlowEvent::TYPE_WAIT, $run->note, $node['id'], $kind);

                        return;
                    }

                    if ($now->lessThan($run->waitUntil)) {
                        $run->nextAt = $run->waitUntil;
                        $run->save();

                        return;
                    }

                    $this->moveTo($run, $graph, $graph->next($node['id']));
                    break;

                case 'wait_reply':
                    if ($run->replyId) {
                        $run->lastReplyId = $run->replyId;
                        $run->replyId = null;
                        $this->branch($run, $graph, $node, 'replied', 'They replied.');
                        break;
                    }

                    $now = $this->now();

                    if (!$run->waitUntil) {
                        $run->waitUntil = $this->waitEnd($data, $this->waitFrom($run, $now));
                        $run->nextAt = $run->waitUntil;
                        $run->note = 'Waiting for a reply until ' . $run->waitUntil->format('D j M, g:i A') . '.';
                        $run->save();
                        $this->event($run, OutreachFlowEvent::TYPE_WAIT, $run->note, $node['id'], $kind);

                        return;
                    }

                    if ($now->lessThan($run->waitUntil)) {
                        $run->nextAt = $run->waitUntil;
                        $run->save();

                        return;
                    }

                    $this->branch($run, $graph, $node, 'no_reply',
                        'No reply in ' . FlowGraph::durationText((int) $data['amount'], (string) $data['unit']) . '.');
                    break;

                case 'decision':
                    if (!$this->decide($run, $flow, $graph, $node, $lead)) {
                        return;
                    }
                    break;

                case 'mark':
                    $this->mark($run, $flow, $node, $lead);
                    $this->moveTo($run, $graph, $graph->next($node['id']));
                    break;

                case 'handoff':
                    if ($run->replyId) {
                        $run->lastReplyId = $run->replyId;
                        $run->replyId = null;
                    }

                    $this->handOver($run, $flow, $node, $lead);

                    return;

                case 'end':
                    $outcome = trim((string) ($data['outcome'] ?? ''));
                    $this->finish($run, OutreachFlowRun::STATUS_DONE, $outcome !== '' ? $outcome : 'Reached the end.', $node['id']);

                    return;

                case 'goto':
                    $target = (string) ($data['target'] ?? '');

                    if (!$graph->has($target) || ($graph->node($target)['kind'] ?? '') === 'start') {
                        $this->needsYou($run, 'The step this "Go to" jumps to was removed. Pick another one in the flow.');

                        return;
                    }

                    $this->moveTo($run, $graph, $target);
                    break;

                default:
                    $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'Unknown step.');

                    return;
            }

            if (!$run->isLive()) {
                return;
            }
        }

        // a lot happened at once: carry on next minute
        $run->nextAt = $this->now()->addMinute();
        $run->save();
    }

    // ==================== STEPS ====================

    protected function prepareSend(OutreachFlowRun $run, OutreachFlow $flow, array $node, OutreachLead $lead): void
    {
        $data = (array) $node['data'];
        $purpose = (int) $run->sentCount === 0 ? OutreachFlowDraft::PURPOSE_FIRST : OutreachFlowDraft::PURPOSE_FOLLOWUP;
        $threadMode = $purpose === OutreachFlowDraft::PURPOSE_FIRST ? 'new' : (($data['thread'] ?? 'reply') === 'new' ? 'new' : 'reply');
        $renderer = new TemplateRenderService($this->settings);
        $templateId = null;
        $bodyText = null;
        $aiWritten = false;

        if ($data['mode'] === 'template') {
            $template = OutreachEmailTemplate::query()->active()->forUser($this->userId)->where('id', (int) $data['templateId'])->first();

            if (!$template) {
                $this->needsYou($run, 'The saved template this step uses was deleted. Pick another one in the flow, then press Try again.');

                return;
            }

            $rendered = $renderer->personalize($template, $lead);
            $subject = (string) $rendered['subject'];
            $body = (string) $rendered['body'];
            $templateId = (int) $template->id;
        } elseif ($data['mode'] === 'ai') {
            $result = $this->ai()->writeEmail($data, $lead, $this->thread($flow, $lead), (string) $flow->aboutOffer, $purpose !== OutreachFlowDraft::PURPOSE_FIRST);

            if (!$result['ok']) {
                $this->aiFailed($run, 'Writing the email', $result);

                return;
            }

            $subject = $result['subject'];
            $bodyText = $result['text'];
            $body = FlowText::toHtml($bodyText);
            $aiWritten = true;
        } else {
            $subject = $renderer->renderSubject((string) $data['subject'], $lead);
            $body = $renderer->render(FlowText::toHtml((string) $data['body']), $lead);
            $bodyText = FlowText::looksLikeHtml((string) $data['body']) ? null : FlowText::toPlain($body);
        }

        if ($threadMode === 'new' && trim($subject) === '') {
            $this->needsYou($run, 'This email has no subject line. Add one in the flow, then press Try again.');

            return;
        }

        $approve = ($data['approval'] ?? 'auto') === 'approve';

        // A flow at reading times: the system picks a minute in the lead's reading time.
        $slot = $flow->usesReadingTimes() ? $this->sendTime()->slot($flow, $lead, $this->now()) : null;

        $draft = OutreachFlowDraft::create([
            'usersId' => $this->userId,
            'flowId' => $flow->id,
            'runId' => $run->id,
            'leadId' => $lead->id,
            'nodeId' => $node['id'],
            'kind' => 'send',
            'purpose' => $purpose,
            'templateId' => $templateId,
            'threadMode' => $threadMode,
            'subject' => mb_substr($subject, 0, 500),
            'body' => $body,
            'bodyText' => $bodyText,
            'aiWritten' => $aiWritten,
            'status' => $approve ? OutreachFlowDraft::STATUS_APPROVAL : OutreachFlowDraft::STATUS_READY,
            'sendAfter' => $slot ?? $this->now(),
            'attempts' => 0,
            'delete_status' => 'active',
        ]);

        if ($slot) {
            $when = $approve
                ? '. Waiting for your OK, then it goes out in the lead\'s reading time (' . $this->sendTime()->describe($lead) . ').'
                : '. Goes out ' . SendTime::when($slot, $this->now()) . ', in the lead\'s reading time (' . $this->sendTime()->describe($lead) . ').';
        } else {
            $when = $approve ? '. Waiting for your OK.' : '. Goes out at the next free sending minute.';
        }

        $this->event($run, OutreachFlowEvent::TYPE_DRAFT, ($aiWritten ? 'The AI wrote the email' : 'Email ready') . $when,
            $node['id'], 'send', null, [], ['draftId' => $draft->id]);

        $this->waitForDraft($run, $draft);
    }

    protected function prepareReply(OutreachFlowRun $run, OutreachFlow $flow, array $node, OutreachLead $lead, string $note = ''): void
    {
        $data = (array) $node['data'];
        $reply = $this->replyFor($run, $lead);
        $result = $this->ai()->writeReply($data, $lead, $reply, $this->thread($flow, $lead), (string) $flow->aboutOffer, $note);

        if (!$result['ok']) {
            $this->aiFailed($run, 'Writing the reply', $result);

            return;
        }

        $approve = ($data['approval'] ?? 'approve') !== 'auto';
        $delay = $this->randomBetween((int) $data['delayMin'], (int) $data['delayMax']);
        $choice = $this->lastChoice($run);

        $draft = OutreachFlowDraft::create([
            'usersId' => $this->userId,
            'flowId' => $flow->id,
            'runId' => $run->id,
            'leadId' => $lead->id,
            'nodeId' => $node['id'],
            'kind' => 'ai_reply',
            'purpose' => OutreachFlowDraft::PURPOSE_REPLY,
            'replyToId' => $reply ? $reply->id : null,
            'threadMode' => 'reply',
            'subject' => $reply ? FlowText::replySubject((string) $reply->subject) : null,
            'body' => FlowText::toHtml($result['text']),
            'bodyText' => $result['text'],
            'aiWritten' => true,
            'branch' => $choice['branch'] ?? null,
            'branchLabel' => $choice['label'] ?? null,
            'branchReason' => $choice['reason'] ?? null,
            'status' => $approve ? OutreachFlowDraft::STATUS_APPROVAL : OutreachFlowDraft::STATUS_READY,
            'sendAfter' => $this->now()->addMinutes($delay),
            'attempts' => 0,
            'delete_status' => 'active',
        ]);

        $this->event($run, OutreachFlowEvent::TYPE_DRAFT,
            'The AI wrote a reply' . ($approve ? '. Waiting for your OK.' : '. Goes out in about ' . $delay . ' min (within sending hours).'),
            $node['id'], 'ai_reply', null, ['text' => FlowText::clip($result['text'], 1500)], ['draftId' => $draft->id, 'inboundId' => $reply ? $reply->id : null]);

        $this->waitForDraft($run, $draft);
    }

    /**
     * @return bool true when the run moved on to a branch
     */
    protected function decide(OutreachFlowRun $run, OutreachFlow $flow, FlowGraph $graph, array $node, OutreachLead $lead): bool
    {
        if ($run->replyId) {
            $run->lastReplyId = $run->replyId;
            $run->replyId = null;
        }

        $reply = $this->replyFor($run, $lead);

        if (!$reply) {
            $this->branch($run, $graph, $node, FlowGraph::OTHER_BRANCH, 'There was no reply to read.');

            return true;
        }

        $text = trim((string) $reply->bodyText) !== '' ? (string) $reply->bodyText : FlowText::toPlain((string) $reply->bodyHtml);

        if (FlowText::looksLikeOptOut($text) || FlowText::looksLikeOptOut((string) $reply->subject)) {
            $this->optOut($run, $lead, $reply, 'They asked to stop getting emails.');

            return false;
        }

        $branches = [];
        foreach ((array) $node['data']['branches'] as $branch) {
            $branches[$branch['key']] = $branch['label'] . ($branch['description'] !== '' ? ' - ' . $branch['description'] : '');
        }
        $branches[FlowGraph::OTHER_BRANCH] = FlowGraph::OTHER_LABEL . ' - none of the other choices fits.';

        $result = $this->ai()->decide((string) $node['data']['instruction'], $branches, $lead, $reply, $this->thread($flow, $lead), (string) $flow->aboutOffer);

        if (!$result['ok']) {
            $this->aiFailed($run, 'The AI decision', $result);

            return false;
        }

        if ($result['optOut']) {
            $this->optOut($run, $lead, $reply, 'The AI read it as a request to stop: ' . $result['reason']);

            return false;
        }

        $label = $graph->branchLabels($node['id'])[$result['branch']] ?? FlowGraph::OTHER_LABEL;
        $this->branch($run, $graph, $node, $result['branch'], 'The AI chose "' . $label . '"' . ($result['reason'] !== '' ? ': ' . $result['reason'] : '.'), [
            'ai' => true,
            'label' => $label,
            'reason' => $result['reason'],
            'inboundId' => $reply->id,
        ]);

        return true;
    }

    protected function mark(OutreachFlowRun $run, OutreachFlow $flow, array $node, OutreachLead $lead): void
    {
        $data = (array) $node['data'];
        $changes = [];
        $said = [];

        if (($data['interest'] ?? '') !== '') {
            $changes['interestStatus'] = $data['interest'];
            if ($data['interest'] === 'interested') {
                $changes['interestedAt'] = $this->now();
            }
            $said[] = 'marked ' . str_replace('_', ' ', $data['interest']);
        }

        if (trim((string) ($data['stage'] ?? '')) !== '') {
            $changes['flowStage'] = mb_substr(trim((string) $data['stage']), 0, 60);
            $said[] = 'stage "' . $changes['flowStage'] . '"';
        }

        if (!empty($changes)) {
            $lead->update($changes);
        }

        $message = trim((string) ($data['message'] ?? ''));
        $name = trim((string) $lead->businessName) ?: (string) $lead->email;

        if (!empty($data['notify'])) {
            $this->event($run, OutreachFlowEvent::TYPE_NOTIFY,
                $name . ': ' . ($message !== '' ? $message : 'reached "' . FlowGraph::KIND_LABELS['mark'] . '" in "' . $flow->name . '".'),
                $node['id'], 'mark');
            $said[] = 'you were notified';
        }

        if (!empty($data['emailMe'])) {
            $said[] = $this->emailOwner($flow, $lead, $message) ? 'emailed you' : 'could not email you';
        }

        $this->event($run, OutreachFlowEvent::TYPE_MARK, ucfirst($said ? implode(', ', $said) : 'nothing to mark') . '.', $node['id'], 'mark');
    }

    /**
     * "Hand over to me": the flow ends for this lead and the conversation goes to the
     * owner's Inbox, to carry on by hand from the company's mailbox.
     */
    protected function handOver(OutreachFlowRun $run, OutreachFlow $flow, array $node, OutreachLead $lead): void
    {
        $data = (array) $node['data'];
        $note = trim((string) ($data['note'] ?? ''));

        if (($data['interest'] ?? '') !== '') {
            $changes = ['interestStatus' => $data['interest']];
            if ($data['interest'] === 'interested') {
                $changes['interestedAt'] = $this->now();
            }
            $lead->update($changes);
        }

        // into the Mailbox's Inbox, through its door for every module
        MailboxInbox::handOver($this->userId, [
            'module' => MailboxInbox::MODULE_LEAD_FINDER, 'leadId' => (int) $lead->id,
            'mailbox' => $this->mailboxes()->forFlow($flow)->key, 'companyId' => $flow->companyId ? (int) $flow->companyId : null,
            'source' => OutreachConversation::SOURCE_HANDOFF, 'flowId' => (int) $flow->id, 'runId' => (int) $run->id, 'note' => $note,
        ]);

        $name = trim((string) $lead->businessName) ?: (string) $lead->email;

        if (!array_key_exists('notify', $data) || !empty($data['notify'])) {
            $this->event($run, OutreachFlowEvent::TYPE_NOTIFY,
                $name . ' was handed over to you' . ($note !== '' ? ': ' . $note : '') . '. Carry on in the Inbox.', $node['id'], 'handoff');
        }

        if (!empty($data['emailMe'])) {
            $this->emailOwner($flow, $lead, 'Handed over to you' . ($note !== '' ? ': ' . $note : '') . '. Carry on in Mailbox > Inbox.');
        }

        $this->finish($run, OutreachFlowRun::STATUS_DONE, 'Handed over to you' . ($note !== '' ? ': ' . $note : '') . '. Carry on in the Inbox.', $node['id']);
    }

    // ==================== MOVING A LEAD TO ANOTHER FLOW ====================

    /**
     * From the Inbox: put a lead into another flow (often another company's, e.g. a resort
     * that said no to John Tugare goes into TouristGuide.ph's flow). Its live run, if any,
     * stops; the new run starts at the flow's Start and its emails go out from that flow's
     * mailbox at that mailbox's own slow pace, like any new lead's.
     *
     * @return array{ok: bool, message: string, run?: OutreachFlowRun}
     */
    public function moveLead(OutreachLead $lead, OutreachFlow $target, ?OutreachConversation $from = null): array
    {
        if ($lead->delete_status !== 'active' || (int) $lead->usersId !== $this->userId) {
            return ['ok' => false, 'message' => 'That lead was not found.'];
        }

        if ($target->delete_status !== 'active' || (int) $target->usersId !== $this->userId) {
            return ['ok' => false, 'message' => 'That flow was not found.'];
        }

        if (!$lead->hasValidEmail()) {
            return ['ok' => false, 'message' => 'This lead has no valid email address.'];
        }

        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
            || OutreachSuppression::blocks($this->userId, (string) $lead->email)) {
            return ['ok' => false, 'message' => 'They are on the do-not-email list (they unsubscribed, asked to stop, or the address bounced), so no flow may email them, from any company.'];
        }

        $graph = $this->graphFor($target);

        if (!$graph->start() || !$graph->isValid()) {
            return ['ok' => false, 'message' => '"' . $target->name . '" has a problem to fix first: ' . ($graph->firstError() ?: 'it has no Start.')];
        }

        $mailbox = $this->mailboxes()->forFlow($target);

        if (!$mailbox->smtpReady()) {
            return ['ok' => false, 'message' => '"' . $target->name . '" sends from ' . $mailbox->label() . ', which is not set up yet. Add its sending details in Mailbox > Settings > Company mailboxes.'];
        }

        if (OutreachFlowRun::query()->forUser($this->userId)->where('flowId', $target->id)->where('leadId', $lead->id)->exists()) {
            return ['ok' => false, 'message' => 'This lead has already been through "' . $target->name . '". Pick another flow.'];
        }

        $live = OutreachFlowRun::query()->active()->forUser($this->userId)->where('activeLeadId', $lead->id)->first();
        $movedFrom = $live ? (int) $live->id : ($from && $from->runId ? (int) $from->runId : null);

        if ($live) {
            $stopped = $this->withLock('outreach-flow-run:' . $live->id, function () use ($live, $target) {
                $live = $live->fresh();
                if ($live && $live->isLive()) {
                    $this->finish($live, OutreachFlowRun::STATUS_STOPPED, 'Moved to the flow "' . $target->name . '" from the Inbox.');
                }

                return true;
            }, 10);

            if (!$stopped) {
                return ['ok' => false, 'message' => 'This lead is busy in its flow right now. Try again in a moment.'];
            }
        }

        $fromName = $from && $from->companyId ? (string) optional($this->mailboxes()->company((int) $from->companyId))->name : '';
        $run = $this->startRun($target, $graph, $lead->fresh() ?? $lead, [
            'entry' => OutreachFlowRun::ENTRY_MOVED,
            'movedFromRunId' => $movedFrom,
            'note' => 'Moved into the flow "' . $target->name . '" from the Inbox' . ($fromName !== '' ? ' (was with ' . $fromName . ')' : '') . '.',
        ]);

        if (!$run) {
            return ['ok' => false, 'message' => 'This lead is in another flow right now. Try again in a minute.'];
        }

        if ($from) {
            $from->update([
                'status' => OutreachConversation::STATUS_MOVED,
                'movedToFlowId' => (int) $target->id,
                'movedRunId' => (int) $run->id,
                'movedAt' => $this->now(),
            ]);
        }

        $name = trim((string) $lead->businessName) ?: (string) $lead->email;
        $notes = [$name . ' is in "' . $target->name . '" now. Its emails go from ' . $mailbox->label() . ', at that mailbox\'s slow pace (today up to ' . $mailbox->cap() . ').'];

        if (!$target->isOn()) {
            $notes[] = 'The flow is off, so the lead waits at its Start until you switch it on.';
        }

        if (!$this->settings->outreachEnabled) {
            $notes[] = 'Automatic sending is off (top of the Flows page), so nothing goes out until you switch it on.';
        }

        return ['ok' => true, 'message' => implode(' ', $notes), 'run' => $run->fresh()];
    }

    // ==================== REPLIES IN ====================

    /**
     * Called by the IMAP reader for every message it matched to a lead.
     *
     * @param  string  $what  reply | bounce | unsubscribe
     */
    public function onInbound(OutreachLead $lead, OutreachInboundMessage $message, string $what): void
    {
        if (!OutreachFlow::tablesExist()) {
            return;
        }

        if ($this->userId <= 0) {
            $this->userId = (int) $lead->usersId;
        }

        try {
            $run = OutreachFlowRun::query()->active()->forUser($this->userId)->where('activeLeadId', $lead->id)->first();
            $messageMailbox = (string) ($message->mailbox ?: 'main');
            $asksToStop = $what === 'reply' && $this->asksToStop($message);

            // A reply into another mailbox than the run's flow sends from (they answered
            // an older email from another company): that is not a reply to this flow. A
            // "please stop" is, though: it stops every company's emails.
            if ($run && $what === 'reply' && $this->mailboxes()->forFlowId((int) $run->flowId)->key !== $messageMailbox) {
                if ($asksToStop) {
                    $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $lead, $message) {
                        $run = $run->fresh();
                        if ($run && $run->isLive()) {
                            $this->optOut($run, $lead->fresh() ?? $lead, $message, 'They asked to stop getting emails (in a reply to another company\'s email).');
                        }
                    }, 10);
                }
                $run = null;
            }

            if (!$run) {
                // No flow is talking to them: the reply is the owner's, in the Inbox.
                if ($what === 'reply') {
                    if ($asksToStop) {
                        // so no flow, and no move from the Inbox, emails them again
                        $this->suppress($lead->fresh() ?? $lead, $message);
                    }
                    MailboxInbox::handOver($this->userId, [
                        'module' => MailboxInbox::MODULE_LEAD_FINDER, 'leadId' => (int) $lead->id,
                        'mailbox' => $messageMailbox, 'companyId' => $message->companyId ? (int) $message->companyId : null,
                        'source' => OutreachConversation::SOURCE_REPLY, 'at' => $message->receivedAt ? Carbon::parse($message->receivedAt) : null,
                    ]);
                }

                return;
            }

            if ($what === 'bounce') {
                $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $message) {
                    $run = $run->fresh();
                    if ($run && $run->isLive()) {
                        $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'The email bounced. The address is on the do-not-email list.', null, ['inboundId' => $message->id]);
                    }
                }, 10);

                return;
            }

            if ($what === 'unsubscribe') {
                $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $message) {
                    $run = $run->fresh();
                    if ($run && $run->isLive()) {
                        $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'They unsubscribed.', null, ['inboundId' => $message->id]);
                    }
                }, 10);

                return;
            }

            $text = $this->plainText($message);

            $this->event($run, OutreachFlowEvent::TYPE_REPLY, 'They replied: "' . FlowText::clip(preg_replace('/\s+/', ' ', FlowText::newPart($text)), 160) . '"',
                $run->currentNodeId, $run->currentKind, null, [], ['inboundId' => $message->id]);

            // "please stop emailing me" stops everything, whatever the flow says
            if ($asksToStop) {
                $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $lead, $message) {
                    $run = $run->fresh();
                    if ($run && $run->isLive()) {
                        $this->optOut($run, $lead->fresh(), $message, 'They asked to stop getting emails.');
                    }
                }, 10);

                return;
            }

            // a single-column update: safe next to a worker holding the run
            OutreachFlowRun::query()->where('id', $run->id)->update([
                'replyId' => $message->id,
                'nextAt' => $this->now()->format('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Flow reply hook failed for lead ' . $lead->id . ': ' . $e->getMessage());
        }
    }

    /**
     * A reply landed while the run was waiting at a step that does not handle replies:
     * whatever was about to be sent is cancelled, and the flow's rule decides what happens.
     */
    protected function replyElsewhere(OutreachFlowRun $run, OutreachFlow $flow, FlowGraph $graph): void
    {
        $where = $graph->label($run->currentNodeId);
        $this->cancelOpenDrafts($run, 'They replied before it went out.');

        $run->lastReplyId = $run->replyId;
        $run->replyId = null;

        $target = (string) $flow->replyTarget;

        if ($flow->replyRule === OutreachFlow::REPLY_GOTO && $graph->has($target) && ($graph->node($target)['kind'] ?? '') !== 'start') {
            $this->event($run, OutreachFlowEvent::TYPE_REPLY, 'They replied while at ' . $where . '. Went to ' . $graph->label($target) . '.', $run->currentNodeId, $run->currentKind);
            $this->moveTo($run, $graph, $target);

            return;
        }

        $lead = OutreachLead::query()->find($run->leadId);
        $name = $lead ? (trim((string) $lead->businessName) ?: (string) $lead->email) : 'A lead';

        $this->event($run, OutreachFlowEvent::TYPE_NOTIFY, $name . ' replied, so the flow stopped. Answer them in the Inbox.', $run->currentNodeId, $run->currentKind);
        $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'They replied at ' . $where . '. The flow stopped so you can answer in the Inbox.');

        if ($lead) {
            MailboxInbox::handOver($this->userId, [
                'module' => MailboxInbox::MODULE_LEAD_FINDER, 'leadId' => (int) $lead->id,
                'mailbox' => $this->mailboxes()->forFlow($flow)->key, 'companyId' => $flow->companyId ? (int) $flow->companyId : null,
                'source' => OutreachConversation::SOURCE_REPLY, 'flowId' => (int) $flow->id, 'runId' => (int) $run->id,
                'note' => 'Replied while the flow was at ' . $where . '.',
            ]);
        }
    }

    protected function plainText(OutreachInboundMessage $message): string
    {
        return trim((string) $message->bodyText) !== '' ? (string) $message->bodyText : FlowText::toPlain((string) $message->bodyHtml);
    }

    /** Does this reply ask us to stop emailing them (checked before any AI)? */
    protected function asksToStop(OutreachInboundMessage $message): bool
    {
        return FlowText::looksLikeOptOut($this->plainText($message)) || FlowText::looksLikeOptOut((string) $message->subject);
    }

    protected function optOut(OutreachFlowRun $run, OutreachLead $lead, ?OutreachInboundMessage $reply, string $why): void
    {
        $this->suppress($lead, $reply);

        $this->event($run, OutreachFlowEvent::TYPE_BLOCKED, $why . ' Added to the do-not-email list.', $run->currentNodeId, $run->currentKind, null, [],
            ['inboundId' => $reply ? $reply->id : null]);
        $this->finish($run, OutreachFlowRun::STATUS_STOPPED, $why . ' Added to the do-not-email list.');
    }

    /** The address goes on the do-not-email list and the lead is marked unsubscribed. */
    protected function suppress(OutreachLead $lead, ?OutreachInboundMessage $reply): void
    {
        if (!empty($lead->email)) {
            OutreachSuppression::record(
                $this->userId,
                (string) $lead->email,
                OutreachSuppression::REASON_UNSUBSCRIBED,
                OutreachSuppression::BOUNCE_UNKNOWN,
                'AI flow: reply asked to stop',
                $reply ? FlowText::clip(FlowText::newPart((string) $reply->bodyText), 900) : null,
                (int) $lead->id
            );
        }

        if ($lead->outreachStatus !== OutreachLead::OUTREACH_UNSUBSCRIBED) {
            $lead->update(['outreachStatus' => OutreachLead::OUTREACH_UNSUBSCRIBED]);
        }
    }

    // ==================== AFTER A SEND (called by FlowSender) ====================

    /**
     * A flow email whose sending was cut off (the server restarted while it was sending, as a
     * deploy does) stays "sending" and would hold its lead, and a place in the line for first
     * emails, for good (2026-12-17). After CUT_OFF_MINUTES: noted as sent when its log says it
     * went; tried again later when the log says it failed; else it is unknown whether it went,
     * so it is never sent again by itself: the lead waits for the owner (Try again or Stop).
     */
    protected function recoverCutOffSends(): void
    {
        $before = $this->now()->subMinutes(self::CUT_OFF_MINUTES)->format('Y-m-d H:i:s');
        $stuck = OutreachFlowDraft::query()->active()->forUser($this->userId)->where('status', OutreachFlowDraft::STATUS_SENDING)
            ->where('updated_at', '<', $before)->orderBy('id')->limit(20)->get();

        foreach ($stuck as $draft) {
            $this->withLock('outreach-flow-run:' . $draft->runId, function () use ($draft) {
                $draft = $draft->fresh();

                if (!$draft || $draft->status !== OutreachFlowDraft::STATUS_SENDING) {
                    return;
                }

                $run = OutreachFlowRun::query()->find($draft->runId);
                $log = OutreachEmailLog::query()->where('flowDraftId', $draft->id)->orderByDesc('id')->first();

                if ($log && $log->status === OutreachEmailLog::STATUS_SENT) {
                    $draft->update(['status' => OutreachFlowDraft::STATUS_SENT, 'sentAt' => $log->sentAt ?: $this->now(), 'emailLogId' => $log->id, 'error' => null]);
                    $lead = OutreachLead::query()->find($draft->leadId);
                    if ($lead && in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED, OutreachLead::OUTREACH_FAILED], true)) {
                        $lead->update(['outreachStatus' => OutreachLead::OUTREACH_CONTACTED, 'lastContactedAt' => $log->sentAt ?: $this->now()]);
                    }
                    if ($run && $run->isLive()) {
                        $this->afterSent($run, $draft->fresh(), $log);
                    }

                    return;
                }

                if ($log) {
                    // it failed and said so: tried again like any failed send
                    $draft->update(['status' => OutreachFlowDraft::STATUS_READY, 'attempts' => (int) $draft->attempts + 1,
                        'error' => mb_substr((string) ($log->errorMessage ?: 'Sending failed.'), 0, 500), 'sendAfter' => $this->now()->addMinutes(10)]);

                    return;
                }

                $draft->update(['status' => OutreachFlowDraft::STATUS_FAILED, 'error' => 'Sending was cut off: it may or may not have gone out.']);

                if ($run && $run->isLive()) {
                    $this->needsYou($run, 'Sending this email was cut off (the server restarted while it was sending), so it may have gone out. '
                        . 'Look in the Sent folder of the mailbox it sends from: press Try again to send it, or Stop if it went.');
                }
            }, 10);
        }
    }

    public function afterSent(OutreachFlowRun $run, OutreachFlowDraft $draft, OutreachEmailLog $log): void
    {
        $run->sentCount = (int) $run->sentCount + 1;
        $run->lastSentAt = $this->now();

        $this->event($run, OutreachFlowEvent::TYPE_SENT, 'Sent: "' . FlowText::clip((string) $log->subjectUsed, 140) . '"',
            $draft->nodeId, $draft->kind, null, [], ['emailLogId' => $log->id, 'draftId' => $draft->id]);

        if ($draft->purpose === OutreachFlowDraft::PURPOSE_REPLY) {
            OutreachInboundMessage::query()->active()->forUser($this->userId)->where('leadId', $run->leadId)->inbound()
                ->update(['isReplied' => true]);
        }

        $flow = OutreachFlow::query()->find($run->flowId);

        if ($flow && $run->currentNodeId === $draft->nodeId) {
            $graph = $this->graphFor($flow);
            $this->moveTo($run, $graph, $graph->has($draft->nodeId) ? $graph->next($draft->nodeId) : null);

            return;
        }

        $run->save();
    }

    // ==================== THE OWNER'S ACTIONS ====================

    /**
     * Send a draft that was waiting for approval (with the owner's edits).
     */
    public function approve(OutreachFlowDraft $draft, ?string $subject, ?string $bodyText): array
    {
        return $this->withLock('outreach-flow-run:' . $draft->runId, function () use ($draft, $subject, $bodyText) {
            $draft = $draft->fresh();

            if (!$draft || $draft->status !== OutreachFlowDraft::STATUS_APPROVAL) {
                return ['ok' => false, 'message' => 'This email is no longer waiting for your OK.'];
            }

            if ($bodyText !== null && trim($bodyText) !== '') {
                $draft->bodyText = $bodyText;
                $draft->body = FlowText::toHtml($bodyText);
            }

            if ($subject !== null && trim($subject) !== '' && $draft->threadMode === 'new') {
                $draft->subject = mb_substr(trim($subject), 0, 500);
            }

            $now = $this->now();
            $flow = OutreachFlow::query()->find($draft->flowId);
            $draft->status = OutreachFlowDraft::STATUS_READY;
            $draft->approvedAt = $now;
            $draft->sendAfter = $draft->sendAfter && $draft->sendAfter->greaterThan($now) ? $draft->sendAfter : $now;

            // A flow at reading times: it goes in the lead's next reading time (2026-12-17).
            $slot = null;
            if ($flow && $flow->usesReadingTimes() && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY) {
                $lead = OutreachLead::query()->forUser($this->userId)->where('id', $draft->leadId)->first();
                // its picked minute when that is still ahead, else the first free one from now
                $slot = $this->sendTime()->slot($flow, $lead, $draft->sendAfter->copy()->subMinute(), false);
                $draft->sendAfter = $slot ?? $draft->sendAfter;
            }
            $draft->save();

            $run = OutreachFlowRun::query()->find($draft->runId);
            // a flow that sends nothing on weekends keeps it until Monday (2026-12-17)
            $monday = !$slot && $flow && $flow->holdsEmailsAt($now);
            $when = $slot ? SendTime::when($slot, $now) : '';

            if ($run && $run->status === OutreachFlowRun::STATUS_APPROVAL) {
                $run->status = OutreachFlowRun::STATUS_ACTIVE;
                $run->note = $slot ? 'Approved. Goes out ' . $when . ', in the lead\'s reading time.'
                    : ($monday ? 'Approved. Goes out on Monday (this flow sends no emails on weekends).' : 'Approved. Goes out at the next free sending minute.');
                $run->save();
            }

            if ($run) {
                $this->event($run, OutreachFlowEvent::TYPE_APPROVED, 'You approved the email.', $draft->nodeId, $draft->kind, null, [], ['draftId' => $draft->id]);
            }

            if ($slot) {
                return ['ok' => true, 'message' => 'Approved. It goes out ' . $when . ', in the lead\'s reading time (within your daily limit).'];
            }

            return ['ok' => true, 'message' => $monday
                ? 'Approved. This flow sends no emails on weekends, so it goes out from Monday (within your sending hours and daily limit).'
                : 'Approved. It goes out at the next free sending minute (within your sending hours and daily limit).'];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];
    }

    /** Do not send it; the flow stops for this lead. */
    public function skip(OutreachFlowDraft $draft): array
    {
        return $this->withLock('outreach-flow-run:' . $draft->runId, function () use ($draft) {
            $draft = $draft->fresh();

            if (!$draft || !$draft->isOpen() || $draft->status === OutreachFlowDraft::STATUS_SENDING) {
                return ['ok' => false, 'message' => 'This email is no longer waiting.'];
            }

            $draft->update(['status' => OutreachFlowDraft::STATUS_SKIPPED]);
            $run = OutreachFlowRun::query()->find($draft->runId);

            if ($run) {
                $this->event($run, OutreachFlowEvent::TYPE_SKIPPED, 'You chose not to send it.', $draft->nodeId, $draft->kind, null, [], ['draftId' => $draft->id]);

                if ($run->isLive()) {
                    $this->finish($run, OutreachFlowRun::STATUS_STOPPED, 'You chose not to send the email. The lead is yours in the Inbox.');

                    $flow = OutreachFlow::query()->find($run->flowId);
                    MailboxInbox::handOver($this->userId, [
                        'module' => MailboxInbox::MODULE_LEAD_FINDER, 'leadId' => (int) $run->leadId,
                        'mailbox' => $this->mailboxes()->forFlow($flow)->key, 'companyId' => $flow && $flow->companyId ? (int) $flow->companyId : null,
                        'source' => OutreachConversation::SOURCE_SKIP, 'flowId' => (int) $run->flowId, 'runId' => (int) $run->id,
                        'note' => 'You chose not to send the flow\'s email.',
                    ]);
                }
            }

            return ['ok' => true, 'message' => 'Not sent. The flow stopped for this lead.'];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];
    }

    /** Ask the AI to write the draft again, with an optional note. */
    public function rewrite(OutreachFlowDraft $draft, string $note): array
    {
        return $this->withLock('outreach-flow-run:' . $draft->runId, function () use ($draft, $note) {
            $draft = $draft->fresh();

            if (!$draft || $draft->status !== OutreachFlowDraft::STATUS_APPROVAL || !$draft->aiWritten) {
                return ['ok' => false, 'message' => 'Only an AI email waiting for your OK can be written again.'];
            }

            $run = OutreachFlowRun::query()->find($draft->runId);
            $flow = OutreachFlow::query()->find($draft->flowId);
            $lead = OutreachLead::query()->find($draft->leadId);

            if (!$run || !$flow || !$lead) {
                return ['ok' => false, 'message' => 'This email is no longer in a flow.'];
            }

            $node = $this->graphFor($flow)->node($draft->nodeId);

            if (!$node) {
                return ['ok' => false, 'message' => 'Its step was removed from the flow.'];
            }

            if ($draft->kind === 'ai_reply') {
                $reply = $draft->replyToId ? OutreachInboundMessage::query()->find($draft->replyToId) : null;
                $result = $this->ai()->writeReply((array) $node['data'], $lead, $reply, $this->thread($flow, $lead), (string) $flow->aboutOffer, $note);
            } else {
                $result = $this->ai()->writeEmail((array) $node['data'], $lead, $this->thread($flow, $lead), (string) $flow->aboutOffer, $draft->purpose !== OutreachFlowDraft::PURPOSE_FIRST, $note);
                if ($result['ok'] && $draft->threadMode === 'new' && $result['subject'] !== '') {
                    $draft->subject = $result['subject'];
                }
            }

            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['capped'] ? 'The AI spending limit for this month is reached.' : 'The AI could not write it: ' . FlowText::clip((string) $result['error'], 200)];
            }

            $draft->bodyText = $result['text'];
            $draft->body = FlowText::toHtml($result['text']);
            $draft->save();

            return ['ok' => true, 'message' => 'Written again.', 'bodyText' => $draft->bodyText, 'subject' => (string) $draft->subject];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];
    }

    /** The owner picks the branch the AI could not. */
    public function pickBranch(OutreachFlowRun $run, string $key): array
    {
        return $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $key) {
            $run = $run->fresh();
            $flow = $run ? OutreachFlow::query()->find($run->flowId) : null;

            if (!$run || !$flow || !$run->isLive()) {
                return ['ok' => false, 'message' => 'This lead is no longer in the flow.'];
            }

            $graph = $this->graphFor($flow);
            $node = $graph->node($run->currentNodeId);

            if (!$node || $node['kind'] !== 'decision' || !array_key_exists($key, $graph->branchLabels($node['id']))) {
                return ['ok' => false, 'message' => 'Pick one of the choices of this step.'];
            }

            if ($run->replyId) {
                $run->lastReplyId = $run->replyId;
                $run->replyId = null;
            }

            $this->branch($run, $graph, $node, $key, 'You chose "' . $graph->branchLabels($node['id'])[$key] . '".', ['label' => $graph->branchLabels($node['id'])[$key]]);

            return ['ok' => true, 'message' => 'Done. The lead goes on from "' . $graph->branchLabels($node['id'])[$key] . '".'];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];
    }

    /** Try the step again after fixing what it needed. */
    public function retry(OutreachFlowRun $run): array
    {
        return $this->withLock('outreach-flow-run:' . $run->id, function () use ($run) {
            $run = $run->fresh();

            if (!$run || $run->status !== OutreachFlowRun::STATUS_NEEDS_YOU) {
                return ['ok' => false, 'message' => 'This lead does not need you right now.'];
            }

            $failed = OutreachFlowDraft::query()->active()->where('runId', $run->id)->where('nodeId', $run->currentNodeId)
                ->where('status', OutreachFlowDraft::STATUS_FAILED)->orderByDesc('id')->first();

            if ($failed) {
                $failed->update(['status' => OutreachFlowDraft::STATUS_READY, 'attempts' => 0, 'error' => null, 'sendAfter' => $this->now()]);
            }

            $run->status = OutreachFlowRun::STATUS_ACTIVE;
            $run->attempts = 0;
            $run->note = null;
            $run->nextAt = $this->now();
            $run->save();

            return ['ok' => true, 'message' => 'Trying again within a minute.'];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];
    }

    public function stop(OutreachFlowRun $run, string $why = 'You stopped it.'): array
    {
        return $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $why) {
            $run = $run->fresh();

            if (!$run || !$run->isLive()) {
                return ['ok' => false, 'message' => 'This lead is no longer in the flow.'];
            }

            $this->finish($run, OutreachFlowRun::STATUS_STOPPED, $why);

            return ['ok' => true, 'message' => 'Stopped. Nothing more goes to this lead from the flow.'];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];
    }

    /**
     * (2026-12-25, the user: "in the lead finder flows add a feature where i can move a contact that has replied to a different card in
     * the flow to go from there. like for example, if AI put it in a different path, i can move it to a different one")
     * The owner puts a lead at another step of the same flow, and it goes on from there: a live run moves (what waited to be sent or
     * approved is cancelled); a run that ended (the AI took it down a path that ends, it was handed over, it stopped when they replied)
     * comes back into the flow. Their newest reply is the one the step works with (an AI reply answers it, an AI decision reads it again).
     *
     * @return array{ok: bool, message: string, live?: bool}
     */
    public function moveToStep(OutreachFlowRun $run, string $nodeId): array
    {
        $result = $this->withLock('outreach-flow-run:' . $run->id, function () use ($run, $nodeId) {
            $run = $run->fresh();
            $flow = $run ? OutreachFlow::query()->forUser($this->userId)->find($run->flowId) : null;

            if (!$run || $run->delete_status !== 'active' || !$flow || $flow->delete_status !== 'active') {
                return ['ok' => false, 'message' => 'That lead or its flow was not found.'];
            }

            $graph = $this->graphFor($flow);
            $node = $graph->node($nodeId);

            if (!$node || $node['kind'] === 'start') {
                return ['ok' => false, 'message' => 'Pick one of the flow\'s steps (not its Start).'];
            }

            if (!$graph->isValid()) {
                return ['ok' => false, 'message' => '"' . $flow->name . '" has a problem to fix first: ' . ($graph->firstError() ?: 'check the flow.')];
            }

            $why = $this->whyNotMove($run, $flow);

            if ($why !== null) {
                return ['ok' => false, 'message' => $why];
            }

            $wasLive = $run->isLive();
            $from = $wasLive ? $graph->label($run->currentNodeId) : '';

            if (!$wasLive) {
                // back into the flow: the run is live again (one live run per lead: the unique activeLeadId)
                try {
                    $run->activeLeadId = $run->leadId;
                    $run->status = OutreachFlowRun::STATUS_ACTIVE;
                    $run->finishedAt = null;
                    $run->endReason = null;
                    $run->save();
                } catch (QueryException $e) {
                    return ['ok' => false, 'message' => 'This lead is in another flow right now. Stop it there first.'];
                }
            }

            // the reply they are on: their newest in this flow's mailbox (one that came after the run ended went to the Inbox)
            if ($run->replyId) {
                $run->lastReplyId = $run->replyId;
                $run->replyId = null;
            }
            $newest = OutreachInboundMessage::query()->active()->forUser($this->userId)->where('leadId', $run->leadId)
                ->where('mailbox', $this->mailboxes()->forFlow($flow)->key)->inbound()->where('isBounce', false)->max('id');
            if ($newest && (int) $newest > (int) $run->lastReplyId) {
                $run->lastReplyId = (int) $newest;
            }

            $this->event($run, OutreachFlowEvent::TYPE_MOVED, ($wasLive ? 'You moved them from ' . $from . ' to ' : 'You put them back into the flow at ') . $graph->label($nodeId) . '.',
                $nodeId, $node['kind'], null, [], ['inboundId' => $run->lastReplyId ?: null]);
            $this->moveTo($run, $graph, $nodeId);

            // a conversation handed to the Inbox is the flow's again ("Moved" in the Inbox)
            OutreachConversation::query()->forUser($this->userId)->where('leadId', $run->leadId)
                ->where('mailbox', $this->mailboxes()->forFlow($flow)->key)->where('status', OutreachConversation::STATUS_OPEN)
                ->update(['status' => OutreachConversation::STATUS_MOVED, 'movedToFlowId' => (int) $flow->id, 'movedRunId' => (int) $run->id, 'movedAt' => $this->now()]);

            $notes = ['Done. The lead goes on from ' . $graph->label($nodeId) . '.'];

            if (!$flow->isOn()) {
                $notes[] = 'The flow is off, so the lead waits there until you switch it on.';
            } elseif (!$this->settings->outreachEnabled && in_array($node['kind'], ['send', 'ai_reply'], true)) {
                $notes[] = 'Automatic sending is off (top of the Flows page), so its email waits until you switch it on.';
            }

            return ['ok' => true, 'message' => implode(' ', $notes), 'live' => true, 'flow' => $flow];
        }, 10) ?? ['ok' => false, 'message' => 'This lead is busy right now. Try again in a moment.'];

        // take it as far as it goes now (an AI reply is written, a decision read again), outside the lock
        if (!empty($result['ok']) && isset($result['flow'])) {
            $this->advance($run, $result['flow']);
        }
        unset($result['flow']);

        return $result;
    }

    /** Why this lead cannot be moved to another step now (null: it can). */
    public function whyNotMove(OutreachFlowRun $run, OutreachFlow $flow): ?string
    {
        $lead = OutreachLead::query()->forUser($this->userId)->where('id', $run->leadId)->first();

        if (!$lead || $lead->delete_status !== 'active') {
            return 'The lead was deleted.';
        }

        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
            || OutreachSuppression::blocks($this->userId, (string) $lead->email)) {
            return 'They are on the do-not-email list (they unsubscribed, asked to stop, or the address bounced), so the flow may not email them again.';
        }

        if (OutreachFlowDraft::query()->active()->where('runId', $run->id)->where('status', OutreachFlowDraft::STATUS_SENDING)->exists()) {
            return 'An email to them is going out right now. Try again in a minute.';
        }

        if (!$run->isLive()) {
            $other = OutreachFlowRun::query()->active()->forUser($this->userId)->where('activeLeadId', $lead->id)->where('id', '!=', $run->id)->first();

            if ($other) {
                $name = (string) OutreachFlow::query()->where('id', $other->flowId)->value('name');

                return 'This lead is in ' . ($name !== '' ? 'the flow "' . $name . '"' : 'another flow') . ' now. Stop it there first.';
            }

            if (!$this->mailboxes()->forFlow($flow)->smtpReady()) {
                return '"' . $flow->name . '" sends from ' . $this->mailboxes()->forFlow($flow)->label() . ', which is not set up yet. Add its sending details in Mailbox > Settings.';
            }
        }

        return null;
    }

    // ==================== MOVING ====================

    public function moveTo(OutreachFlowRun $run, FlowGraph $graph, ?string $nodeId): void
    {
        $this->cancelOpenDrafts($run, 'The lead moved on.');

        if ($nodeId === null) {
            $this->finish($run, OutreachFlowRun::STATUS_DONE, 'Reached the end of the flow.');

            return;
        }

        $node = $graph->node($nodeId);
        $now = $this->now();

        $run->currentNodeId = $nodeId;
        $run->currentKind = $node['kind'] ?? null;
        $run->nodeEnteredAt = $now;
        $run->waitUntil = null;
        $run->attempts = 0;
        $run->note = null;
        $run->steps = (int) $run->steps + 1;
        $run->nextAt = $now;
        $run->status = OutreachFlowRun::STATUS_ACTIVE;
        $run->save();

        $this->event($run, OutreachFlowEvent::TYPE_STEP, $graph->label($nodeId), $nodeId, $node['kind'] ?? null);
    }

    protected function branch(OutreachFlowRun $run, FlowGraph $graph, array $node, string $key, string $summary, array $detail = []): void
    {
        $this->event($run, OutreachFlowEvent::TYPE_BRANCH, $summary, $node['id'], $node['kind'], $key, $detail,
            ['inboundId' => $detail['inboundId'] ?? null]);
        $this->moveTo($run, $graph, $graph->branchFirst($node['id'], $key));
    }

    public function finish(OutreachFlowRun $run, string $status, string $reason, ?string $nodeId = null, array $ids = []): void
    {
        $this->cancelOpenDrafts($run, 'The flow ended for this lead.');

        $run->status = $status;
        $run->activeLeadId = null;
        $run->finishedAt = $this->now();
        $run->nextAt = null;
        $run->endReason = mb_substr($reason, 0, 255);
        $run->note = null;
        $run->save();

        $this->event($run, OutreachFlowEvent::TYPE_END, $reason, $nodeId ?? $run->currentNodeId,
            $nodeId ? ($run->currentKind === 'handoff' ? 'handoff' : 'end') : $run->currentKind, null, [], $ids);
    }

    public function needsYou(OutreachFlowRun $run, string $note): void
    {
        $run->status = OutreachFlowRun::STATUS_NEEDS_YOU;
        $run->note = mb_substr($note, 0, 500);
        $run->nextAt = null;
        $run->save();

        $this->event($run, OutreachFlowEvent::TYPE_ERROR, $note, $run->currentNodeId, $run->currentKind);
    }

    protected function waitForDraft(OutreachFlowRun $run, OutreachFlowDraft $draft): void
    {
        $run->status = $draft->status === OutreachFlowDraft::STATUS_APPROVAL ? OutreachFlowRun::STATUS_APPROVAL : OutreachFlowRun::STATUS_ACTIVE;
        $later = $draft->sendAfter && $draft->sendAfter->greaterThan($this->now());
        $reading = $later && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY
            && optional(OutreachFlow::query()->find($draft->flowId, ['id', 'sendTimes']))->usesReadingTimes();
        $run->note = $draft->status === OutreachFlowDraft::STATUS_APPROVAL
            ? 'Waiting for your OK (Review).'
            : ($reading ? 'Waiting for the lead\'s reading time: ' . SendTime::when($draft->sendAfter, $this->now()) . '.'
                : 'Waiting to be sent' . ($later ? ' ' . SendTime::when($draft->sendAfter, $this->now()) : '') . '.');
        $run->nextAt = $this->now()->addHours(self::DRAFT_HEARTBEAT_HOURS);
        $run->save();
    }

    protected function aiFailed(OutreachFlowRun $run, string $what, array $result): void
    {
        if (!empty($result['capped'])) {
            $note = 'Waiting: the AI spending limit for this month is reached. Raise it in Lead Finder > Settings > Spending.';

            if ($run->note !== $note) {
                $this->event($run, OutreachFlowEvent::TYPE_ERROR, $note, $run->currentNodeId, $run->currentKind);
            }

            $run->note = $note;
            $run->nextAt = $this->now()->addMinutes(self::AI_CAPPED_RETRY_MINUTES);
            $run->save();

            return;
        }

        if (!$this->ai()->configured()) {
            $this->needsYou($run, 'No AI is set up. Add an AI provider and key in Lead Finder > Settings, then press Try again.');

            return;
        }

        $run->attempts = min(255, (int) $run->attempts + 1);
        $error = FlowText::clip((string) ($result['error'] ?? 'no answer'), 220);

        if ($run->attempts >= self::MAX_AI_ATTEMPTS) {
            $this->needsYou($run, $what . ' failed ' . self::MAX_AI_ATTEMPTS . ' times: ' . $error);

            return;
        }

        $run->note = $what . ' failed (' . $error . '). Trying again in ' . (5 * $run->attempts) . ' min.';
        $run->nextAt = $this->now()->addMinutes(5 * $run->attempts);
        $run->save();
    }

    public function cancelOpenDrafts(OutreachFlowRun $run, string $why): void
    {
        OutreachFlowDraft::query()->where('runId', $run->id)
            ->whereIn('status', [OutreachFlowDraft::STATUS_APPROVAL, OutreachFlowDraft::STATUS_READY])
            ->update(['status' => OutreachFlowDraft::STATUS_CANCELLED, 'error' => mb_substr($why, 0, 500)]);
    }

    // ==================== HELPERS ====================

    /**
     * A wait counts from the moment the lead reached the step (right after the email went
     * out), not from when the worker next looked at it, as the old Email Flow counted.
     */
    protected function waitFrom(OutreachFlowRun $run, Carbon $now): Carbon
    {
        $entered = $run->nodeEnteredAt ? Carbon::parse($run->nodeEnteredAt)->timezone('Asia/Manila') : null;

        return $entered && $entered->lessThanOrEqualTo($now) ? $entered : $now;
    }

    /** @var array<int, bool> template id => switched off */
    protected array $templateOffCache = [];

    /**
     * Does this Send step use a saved template that is switched off in Templates
     * ("In rotation" off)? Such a step is skipped, as the old Email Flow skipped it.
     */
    protected function templateOff(array $data): bool
    {
        if (($data['mode'] ?? '') !== 'template' || (int) ($data['templateId'] ?? 0) <= 0) {
            return false;
        }

        $id = (int) $data['templateId'];

        if (!array_key_exists($id, $this->templateOffCache)) {
            $isActive = OutreachEmailTemplate::query()->active()->forUser($this->userId)->where('id', $id)->value('isActive');
            // a deleted template is not "off": prepareSend tells the owner it is gone
            $this->templateOffCache[$id] = $isActive !== null && !(bool) $isActive;
        }

        return $this->templateOffCache[$id];
    }

    public function openDraft(OutreachFlowRun $run): ?OutreachFlowDraft
    {
        return OutreachFlowDraft::query()->active()->where('runId', $run->id)->where('nodeId', $run->currentNodeId)
            ->whereIn('status', [OutreachFlowDraft::STATUS_APPROVAL, OutreachFlowDraft::STATUS_READY, OutreachFlowDraft::STATUS_SENDING, OutreachFlowDraft::STATUS_FAILED])
            ->orderByDesc('id')->first();
    }

    /** The reply the flow is answering: the one it is on, else their newest. */
    protected function replyFor(OutreachFlowRun $run, OutreachLead $lead): ?OutreachInboundMessage
    {
        if ($run->lastReplyId) {
            $reply = OutreachInboundMessage::query()->forUser($this->userId)->where('id', $run->lastReplyId)->first();
            if ($reply) {
                return $reply;
            }
        }

        return OutreachInboundMessage::query()->active()->forUser($this->userId)->where('leadId', $lead->id)
            ->where('mailbox', $this->mailboxes()->forFlowId((int) $run->flowId)->key)
            ->inbound()->where('isBounce', false)->orderByDesc('id')->first();
    }

    /** The conversation with the lead in the mailbox this flow sends from, for the AI. */
    protected function thread(OutreachFlow $flow, OutreachLead $lead): array
    {
        return FlowThread::messages($lead, 30, $this->mailboxes()->forFlow($flow)->key);
    }

    /** The AI decision that led here (for the review list). */
    protected function lastChoice(OutreachFlowRun $run): array
    {
        $event = OutreachFlowEvent::query()->where('runId', $run->id)->where('type', OutreachFlowEvent::TYPE_BRANCH)
            ->where('kind', 'decision')->orderByDesc('id')->first();

        if (!$event) {
            return [];
        }

        $detail = $event->detailArray();

        return [
            'branch' => $event->branch,
            'label' => $detail['label'] ?? $event->branch,
            'reason' => mb_substr((string) ($detail['reason'] ?? $event->summary), 0, 500),
        ];
    }

    /**
     * When a Wait (or a reply time limit) ends, counting only weekdays and moving into
     * the sending hours when the step asks for it.
     */
    public function waitEnd(array $data, Carbon $from): Carbon
    {
        $amount = max(0, (int) ($data['amount'] ?? 0));
        $unit = (string) ($data['unit'] ?? 'days');
        $weekdays = !empty($data['weekdaysOnly']);

        $due = $from->copy();

        if ($unit === 'days' && $weekdays) {
            $left = $amount;
            while ($left > 0) {
                $due->addDay();
                if ($due->isWeekday()) {
                    $left--;
                }
            }
        } else {
            $due->addMinutes($amount * ($unit === 'days' ? 1440 : ($unit === 'hours' ? 60 : 1)));
            while ($weekdays && $due->isWeekend()) {
                $due->addDay()->startOfDay()->addHours(8);
            }
        }

        if (!empty($data['sendingHours'])) {
            $due = $this->intoSendingHours($due);
        }

        return $due;
    }

    /** The first moment at or after $at that is inside the account's sending days and hours. */
    public function intoSendingHours(Carbon $at): Carbon
    {
        $days = $this->settings->sendDaysArray();

        if (empty($days)) {
            return $at;
        }

        $start = $this->seconds($this->settings->sendWindowStart, 8 * 3600 + 30 * 60);
        $end = $this->seconds($this->settings->sendWindowEnd, 17 * 3600);

        for ($offset = 0; $offset <= 8; $offset++) {
            $day = $at->copy()->addDays($offset)->startOfDay();

            if (!in_array((int) $day->isoWeekday(), $days, true)) {
                continue;
            }

            $open = $day->copy()->addSeconds($start);
            $close = $day->copy()->addSeconds($end);

            if ($offset === 0 && $at->betweenIncluded($open, $close)) {
                return $at;
            }

            if ($open->greaterThanOrEqualTo($at)) {
                return $open;
            }
        }

        return $at;
    }

    protected function seconds($raw, int $fallback): int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim((string) $raw), $m)) {
            return min(23, (int) $m[1]) * 3600 + min(59, (int) $m[2]) * 60 + (isset($m[3]) ? min(59, (int) $m[3]) : 0);
        }

        return $fallback;
    }

    protected function emailOwner(OutreachFlow $flow, OutreachLead $lead, string $message): bool
    {
        try {
            $owner = User::query()->find($this->userId);
            $to = $owner ? trim((string) $owner->email) : '';

            // the main mailbox, else the one the flow sends from (2026-12-17: flows may send only from a company's own)
            $mailbox = $this->mailboxes()->forFlow($flow);
            $sendWith = $this->settings->smtpConfigured() ? $this->settings : ($mailbox->smtpReady() ? $mailbox->settings : null);

            if ($to === '' || !$sendWith) {
                return false;
            }

            $name = trim((string) $lead->businessName) ?: (string) $lead->email;
            $body = '<p>' . e($message !== '' ? $message : 'A lead reached a "Notify me" step.') . '</p>'
                . '<p><strong>' . e($name) . '</strong> (' . e((string) $lead->email) . ')<br>Flow: ' . e($flow->name) . '</p>'
                . '<p><a href="' . e(url('/outreach-ai-flow-review')) . '">Open Flows: Review</a></p>';

            $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $sendWith]);
            $result = $mailer->send($to, (string) ($owner->name ?? ''), 'Lead Finder: ' . $name, $body);

            return !empty($result['success']);
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Flow "email me" failed: ' . $e->getMessage());

            return false;
        }
    }

    public function event(?OutreachFlowRun $run, string $type, string $summary, ?string $nodeId = null, ?string $kind = null,
        ?string $branch = null, array $detail = [], array $ids = [], ?int $flowId = null): ?OutreachFlowEvent
    {
        try {
            return OutreachFlowEvent::create([
                'usersId' => $this->userId,
                'flowId' => $run ? $run->flowId : (int) $flowId,
                'runId' => $run ? $run->id : null,
                'leadId' => $run ? $run->leadId : null,
                'nodeId' => $nodeId,
                'kind' => $kind,
                'type' => $type,
                'branch' => $branch,
                'summary' => mb_substr($summary, 0, 500),
                'detail' => empty($detail) ? null : json_encode($detail, JSON_UNESCAPED_UNICODE),
                'emailLogId' => $ids['emailLogId'] ?? null,
                'inboundId' => $ids['inboundId'] ?? null,
                'draftId' => $ids['draftId'] ?? null,
                'delete_status' => 'active',
            ]);
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Could not write a flow event: ' . $e->getMessage());

            return null;
        }
    }

    public function graphFor(OutreachFlow $flow): FlowGraph
    {
        $key = $flow->id . ':' . md5((string) $flow->graph);

        if (!isset($this->graphs[$key])) {
            $this->graphs[$key] = FlowGraph::from($flow->graph)->validate();
        }

        return $this->graphs[$key];
    }

    protected function ai(): FlowAi
    {
        if ($this->ai === null) {
            $this->ai = new FlowAi($this->settings);
        }

        return $this->ai;
    }

    protected function randomBetween(int $min, int $max): int
    {
        $min = max(0, $min);
        $max = max($min, $max);

        try {
            return random_int($min, $max);
        } catch (\Throwable $e) {
            return $min;
        }
    }

    protected function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /**
     * Run $fn holding the run's lock, so the worker, the send loop and the owner's clicks
     * never change one run at the same time. $wait = seconds to wait for it (0 = skip if busy).
     */
    public function withLock(string $key, callable $fn, int $wait = 0)
    {
        try {
            $lock = Cache::lock($key, 120);
        } catch (\Throwable $e) {
            return $fn();   // a cache store without locks: carry on unlocked
        }

        try {
            $got = $wait > 0 ? $lock->block($wait) : $lock->get();
        } catch (\Throwable $e) {
            $got = false;
        }

        if (!$got) {
            return null;
        }

        try {
            return $fn();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
                // expired already
            }
        }
    }
}
