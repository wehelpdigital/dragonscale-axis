<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use Carbon\Carbon;

/**
 * When each lead's next flow email is expected to go out: the "Next email" column of a
 * flow's "Leads in this flow" table (2026-12-18; the user: "if status is in the flow but
 * email is not yet sent, show when it will be sent for each ... so that we know when to
 * expect it to send").
 *
 * It decides nothing. It asks the rules the sender asks, the same code:
 *  - an email already written (a ready draft) waits for its own time (sendAfter: a minute in
 *    the lead's reading time, or now), SendTime::waitUntil (reading time / sending hours), the
 *    flow's weekends, and the 30 minutes between two emails to one lead (FlowSender); then the
 *    mailbox's gate, OutreachDecisionService::decide (sending day, hours, the day's limit with
 *    the slow start, the gap since the last email). The mailbox's whole queue (every switched-on
 *    flow sending from it, replies before follow-ups before first emails, as FlowSender takes
 *    them) is played forward one email at a time, so an email behind others, or past the day's
 *    limit, gets its real place. The gap after an email that has not gone yet is only known
 *    once it goes (it comes from its log id), so the average gap is used: such a time is
 *    "about".
 *  - an email not written yet (the lead is in a Wait or waiting for a reply) gets the minutes
 *    the engine will pick from when the wait ends (SendTime::span in the lead's reading time,
 *    or the next sending-hours minute): a range, "if no reply" when it depends on one. The
 *    day's limit then is not known yet.
 *  - nothing goes while the flow or automatic sending is off, or the mailbox cannot send:
 *    "held", with why.
 */
class NextSend
{
    /** How far ahead the queue is played. */
    const HORIZON_DAYS = 14;

    /** Rounds of the queue at most (each sends one email or moves the clock on). */
    const MAX_ROUNDS = 4000;

    /** Steps walked from a Wait to the next Send at most. */
    const MAX_HOPS = 30;

    /** Ready emails of one mailbox looked at, at most. */
    const MAX_DRAFTS = 300;

    const PURPOSE_RANK = [OutreachFlowDraft::PURPOSE_REPLY => 0, OutreachFlowDraft::PURPOSE_FOLLOWUP => 1, OutreachFlowDraft::PURPOSE_FIRST => 2];

    protected OutreachSetting $settings;

    protected int $userId;

    protected FlowEngine $engine;

    protected SendTime $sendTime;

    protected Carbon $now;

    /** @var array<int, array{at: ?Carbon, own: ?Carbon, ahead: int, capDay: ?string}> draft id => its place in its mailbox's queue */
    protected array $queue = [];

    /** @var array<string, bool> mailbox keys already played */
    protected array $played = [];

    /** @var array<int, bool> template id => switched off */
    protected array $templateOff = [];

    public function __construct(OutreachSetting $settings, ?Carbon $now = null)
    {
        $this->settings = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->userId = (int) $this->settings->usersId;
        $this->engine = new FlowEngine($this->settings);
        $this->sendTime = $this->engine->sendTime();
        $this->now = ($now ? $now->copy() : Carbon::now())->timezone('Asia/Manila');
    }

    /**
     * The next email of each live run of $flow.
     *
     * @param  iterable<OutreachFlowRun>  $runs
     * @param  iterable<OutreachLead>|array<int, OutreachLead>  $leads  keyed by id
     * @return array<int, array|null>  run id => see entry(); null when no email is coming
     */
    public function forRuns(OutreachFlow $flow, iterable $runs, $leads): array
    {
        $runs = collect($runs)->filter(function (OutreachFlowRun $run) {
            return $run->isLive();
        });
        $out = [];

        if ($runs->isEmpty()) {
            return $out;
        }

        $graph = $this->engine->graphFor($flow);
        $mailbox = $this->engine->mailboxes()->forFlow($flow);
        $held = $this->heldBecause($flow, $mailbox);
        $paused = $held === null ? $this->healthPaused($mailbox) : null;
        $drafts = OutreachFlowDraft::query()->active()->forUser($this->userId)->whereIn('runId', $runs->pluck('id')->all())
            ->whereIn('status', OutreachFlowDraft::OPEN_STATUSES)->orderBy('id')->get()->keyBy('runId');

        if ($held === null && $drafts->contains('status', OutreachFlowDraft::STATUS_READY)) {
            $this->play($mailbox);
        }

        foreach ($runs as $run) {
            $lead = $leads[$run->leadId] ?? null;
            $draft = $drafts->get($run->id);
            // only the draft of the step it is at (an older one is cancelled as it moves on)
            $draft = $draft && $draft->nodeId === $run->currentNodeId ? $draft : null;
            $out[(int) $run->id] = $this->forRun($flow, $graph, $mailbox, $run, $lead, $draft, $held, $paused);
        }

        return $out;
    }

    // ==================== ONE LEAD ====================

    protected function forRun(OutreachFlow $flow, FlowGraph $graph, Mailbox $mailbox, OutreachFlowRun $run, ?OutreachLead $lead,
        ?OutreachFlowDraft $draft, ?string $held, ?string $paused = null): ?array
    {
        $node = $graph->node($run->currentNodeId);
        $kind = $node['kind'] ?? '';
        $sentAny = (int) $run->sentCount > 0;

        if ($run->status === OutreachFlowRun::STATUS_NEEDS_YOU) {
            return $this->entry($this->what($kind === 'ai_reply' ? OutreachFlowDraft::PURPOSE_REPLY : ($sentAny ? OutreachFlowDraft::PURPOSE_FOLLOWUP : OutreachFlowDraft::PURPOSE_FIRST)),
                ['held' => true, 'why' => 'Waiting for you: nothing goes out until you deal with it (its note says what).']);
        }

        if ($run->replyId) {
            return $this->entry('Next step', ['why' => 'They replied: the flow acts on it within a minute.']);
        }

        // an email already written: approval, going out now, or waiting its turn
        if ($draft) {
            $what = $this->what((string) $draft->purpose);

            if ($draft->status === OutreachFlowDraft::STATUS_APPROVAL) {
                $reading = $flow->usesReadingTimes() && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY;

                return $this->entry($what, ['held' => true, 'why' => 'Waiting for your OK in Review; then it goes '
                    . ($reading ? 'in the lead\'s reading time.' : 'at the next free sending minute.')]);
            }

            if ($draft->status === OutreachFlowDraft::STATUS_SENDING) {
                return $this->entry($what, ['at' => $this->now, 'text' => 'Sending now', 'in' => '']);
            }

            if ($held !== null) {
                return $this->entry($what, ['held' => true, 'why' => $held]);
            }

            if ($paused !== null && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY) {
                return $this->entry($what, ['held' => true, 'why' => $paused]);
            }

            return $this->queued($flow, $mailbox, $draft, $lead, $what);
        }

        // not written yet: walk to the next Send from where the lead is
        $due = $this->ceilMinute(max($this->now->getTimestamp(), $run->nextAt ? $run->nextAt->getTimestamp() : 0));
        $if = null;

        switch ($kind) {
            case 'wait':
            case 'wait_reply':
                $due = $run->waitUntil ? Carbon::parse($run->waitUntil, 'Asia/Manila')
                    : $this->engine->waitEnd((array) $node['data'], $this->entered($run));
                if ($kind === 'wait_reply') {
                    $if = 'If no reply by ' . $this->clock($due) . '.';
                    $next = $graph->branchFirst($node['id'], 'no_reply');
                } else {
                    $next = $graph->next($node['id']);
                }
                break;

            case 'decision':
                return $this->entry('Next step', ['why' => 'The AI is picking the path for their reply.']);

            case 'ai_reply':
                return $this->entry($this->what(OutreachFlowDraft::PURPOSE_REPLY), ['held' => $held !== null,
                    'why' => $held ?? 'The AI is writing the reply; it goes in your sending hours.']);

            case 'send':
                $next = $node['id'];
                break;

            case 'start':
            case 'mark':
            case 'goto':
                $next = $node['id'];
                break;

            default:
                return null;    // Hand over, End: no more emails
        }

        $found = $this->walk($graph, $next, $due, $if, $sentAny);

        if (isset($found['stop'])) {
            return $found['stop'] === '' ? null : $this->entry('Next step', ['why' => $found['stop']]);
        }

        $purpose = $found['followUp'] ? OutreachFlowDraft::PURPOSE_FOLLOWUP : OutreachFlowDraft::PURPOSE_FIRST;
        $what = $this->what($purpose);

        if ($held !== null || $paused !== null) {
            return $this->entry($what, ['held' => true, 'why' => $held ?? $paused, 'if' => $found['if']]);
        }

        return $this->later($flow, $lead, $found['due'], $what, $found['if']);
    }

    /**
     * From a step, the next Send a lead without a reply reaches, and when: Waits add their time
     * (FlowEngine::waitEnd, as the engine counts them), "Wait for a reply" takes its no-reply
     * path. A decision or an AI reply needs a reply first: that is said instead.
     *
     * @return array{due: Carbon, if: ?string, followUp: bool}|array{stop: string}
     */
    protected function walk(FlowGraph $graph, ?string $id, Carbon $due, ?string $if, bool $sentAny): array
    {
        $skipped = false;

        for ($hop = 0; $hop < self::MAX_HOPS && $id !== null; $hop++) {
            $node = $graph->node($id);

            if (!$node) {
                return ['stop' => ''];
            }

            $data = (array) $node['data'];

            switch ($node['kind']) {
                case 'send':
                    // a follow-up whose template is switched off is skipped (FlowEngine::step)
                    if ($sentAny && $this->templateIsOff($data)) {
                        $skipped = true;
                        $id = $graph->next($id);
                        break;
                    }

                    return ['due' => $due, 'if' => $if, 'followUp' => $sentAny];

                case 'wait':
                    $due = $this->engine->waitEnd($data, $due);
                    $id = $graph->next($id);
                    break;

                case 'wait_reply':
                    $due = $this->engine->waitEnd($data, $due);
                    $if = $if ?? 'If no reply by ' . $this->clock($due) . '.';
                    $id = $graph->branchFirst($id, 'no_reply');
                    break;

                case 'start':
                case 'mark':
                    $id = $graph->next($id);
                    break;

                case 'goto':
                    $target = (string) ($data['target'] ?? '');
                    $id = $graph->has($target) && ($graph->node($target)['kind'] ?? '') !== 'start' ? $target : null;
                    break;

                case 'decision':
                    return ['stop' => 'After the AI picks a path' . ($if ? ' (' . rtrim(lcfirst($if), '.') . ')' : '') . '.'];

                case 'ai_reply':
                    return ['stop' => ''];

                default:
                    return ['stop' => $if !== null && !$skipped ? 'No more emails if they do not reply: the flow ends.' : ''];
            }
        }

        return ['stop' => ''];
    }

    /** An email not written yet: the minutes the engine will pick from when its wait ends. */
    protected function later(OutreachFlow $flow, ?OutreachLead $lead, Carbon $due, string $what, ?string $if): array
    {
        $due = $this->ceilMinute(max($due->getTimestamp(), $this->now->getTimestamp()));

        if ($flow->usesReadingTimes()) {
            $span = $this->sendTime->span($flow, $lead, $due, true);

            if (!$span) {
                return $this->entry($what, ['why' => 'No reading time on a sending day in the next ' . SendTime::DAYS_AHEAD . ' days.', 'if' => $if]);
            }

            [$from, $to] = $span;

            return $this->entry($what, ['at' => $from, 'until' => $to, 'about' => true, 'if' => $if,
                'why' => 'At a minute picked in the lead\'s reading time (' . $this->sendTime->windowFor($lead)['text'] . ').'
                    . $this->weekendNote($flow, $due, $from)]);
        }

        $at = $this->inSendingHours($flow, $due);

        if (!$at) {
            return $this->entry($what, ['why' => 'No sending hours in the next ' . self::HORIZON_DAYS . ' days.', 'if' => $if]);
        }

        return $this->entry($what, ['at' => $at, 'about' => true, 'if' => $if,
            'why' => ($at->greaterThan($due) ? 'At the start of your sending hours.' : '') . $this->weekendNote($flow, $due, $at)]);
    }

    /** An email written and waiting: its place in the mailbox's queue. */
    protected function queued(OutreachFlow $flow, Mailbox $mailbox, OutreachFlowDraft $draft, ?OutreachLead $lead, string $what): array
    {
        $place = $this->queue[(int) $draft->id] ?? null;

        if (!$place || !$place['at']) {
            return $this->entry($what, ['why' => 'Not within the next ' . self::HORIZON_DAYS . ' days: check the sending days and hours, and the daily limit.']);
        }

        $at = $place['at'];
        $own = $place['own'] ?? $at;
        $why = [];
        $mine = $draft->sendAfter ? Carbon::parse($draft->sendAfter, 'Asia/Manila') : $this->now;
        $base = $mine->greaterThan($this->now) ? $mine : $this->now;

        if ($flow->holdsEmailsAt($base) && !$flow->holdsEmailsAt($own)) {
            $why[] = 'Weekend: this flow sends no emails on Saturdays and Sundays, so it goes Monday.';
        }

        if ($place['capDay'] !== null) {
            $cap = (new OutreachDecisionService($mailbox->settings, $mailbox->key))->dailyCap(Carbon::parse($place['capDay'], 'Asia/Manila'));
            $why[] = ($place['capDay'] === $this->now->toDateString() ? 'Today\'s' : Carbon::parse($place['capDay'], 'Asia/Manila')->format('D') . '\'s')
                . ' limit of ' . $cap . ' ' . ($cap === 1 ? 'email' : 'emails') . ' from this mailbox is used: it goes the next sending day.';
        } elseif ($place['ahead'] > 0) {
            $why[] = $place['ahead'] . ' other ' . ($place['ahead'] === 1 ? 'email goes' : 'emails go') . ' first from this mailbox, a few minutes apart.';
        }

        if (!$why) {
            if ($flow->usesReadingTimes() && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY) {
                $why[] = 'In the lead\'s reading time (' . $this->sendTime->windowFor($lead)['text'] . ').';
            } elseif ($at->greaterThan($base->copy()->addMinutes(2))) {
                $why[] = 'At the next minute your sending hours and the gap between emails allow.';
            }
        }

        return $this->entry($what, ['at' => $at, 'about' => $place['ahead'] > 0 || $place['capDay'] !== null, 'why' => implode(' ', $why)]);
    }

    // ==================== THE MAILBOX'S QUEUE ====================

    /**
     * Play the mailbox's queue forward from the next minute (the sender runs each minute): at
     * each moment the mailbox's gate is asked (decide), then the first ready email in the
     * sender's order that may go then goes; the clock jumps to the next moment something can
     * change. Fills $this->queue for every ready email of the mailbox.
     */
    protected function play(Mailbox $mailbox): void
    {
        if (isset($this->played[$mailbox->key])) {
            return;
        }

        $this->played[$mailbox->key] = true;

        $mailboxes = $this->engine->mailboxes();
        $flows = OutreachFlow::query()->active()->forUser($this->userId)->on()->get(['id', 'companyId', 'weekends', 'sendTimes'])
            ->filter(function (OutreachFlow $flow) use ($mailboxes, $mailbox) {
                return $mailboxes->forFlow($flow)->key === $mailbox->key;
            })->keyBy('id');

        if ($flows->isEmpty()) {
            return;
        }

        // Sender health paused the mailbox: only the replies go (the rest are held, forRun says why)
        $paused = $this->healthPaused($mailbox) !== null;
        $drafts = OutreachFlowDraft::query()->active()->forUser($this->userId)->where('status', OutreachFlowDraft::STATUS_READY)
            ->whereIn('flowId', $flows->keys()->all())
            ->when($paused, fn ($q) => $q->where('purpose', OutreachFlowDraft::PURPOSE_REPLY))
            ->orderByRaw("CASE purpose WHEN 'reply' THEN 0 WHEN 'followup' THEN 1 ELSE 2 END")
            ->orderBy('sendAfter')->orderBy('id')->limit(self::MAX_DRAFTS)->get();

        // the sender skips an email whose lead is not at an active step (approval, waiting for
        // you) or whose reply the flow has not acted on yet; they wait outside the queue
        $runs = OutreachFlowRun::query()->whereIn('id', $drafts->pluck('runId')->unique()->all())->get(['id', 'status', 'replyId'])->keyBy('id');
        $drafts = $drafts->filter(function (OutreachFlowDraft $d) use ($runs) {
            $run = $runs->get($d->runId);

            return $run && $run->status === OutreachFlowRun::STATUS_ACTIVE && !$run->replyId;
        })->values();

        if ($drafts->isEmpty()) {
            return;
        }

        $leads = OutreachLead::query()->forUser($this->userId)->whereIn('id', $drafts->pluck('leadId')->unique()->all())->get()->keyBy('id');
        $lastToLead = OutreachEmailLog::query()->active()->forUser($this->userId)->whereIn('leadId', $leads->keys()->all())
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt')
            ->groupBy('leadId')->selectRaw('leadId, MAX(sentAt) as last')->pluck('last', 'leadId')
            ->map(function ($at) {
                return Carbon::parse($at, 'Asia/Manila');
            })->all();

        $decision = (new OutreachDecisionService($mailbox->settings, $mailbox->key))->ignorePause($paused);
        $settings = $mailbox->settings;
        $gapMin = max(0, (int) $settings->minDelayMinutes);
        $gapMax = max($gapMin, (int) $settings->maxDelayMinutes);
        $gapAvg = (int) round(($gapMin + $gapMax) / 2);

        $t = $this->ceilMinute($this->now->getTimestamp() + 1);
        $horizon = $this->now->copy()->addDays(self::HORIZON_DAYS);
        $sentOn = [$this->now->toDateString() => $decision->sentToday($this->now)];
        $throttle = $decision->throttledUntil();
        $capOf = [];
        $capHit = [];
        $sends = [];    // times of the played emails
        $pending = $drafts->all();
        $own = [];

        $leadOf = function (OutreachFlowDraft $d) use ($leads) {
            return $leads->get($d->leadId);
        };

        foreach ($pending as $d) {
            $own[$d->id] = $this->eligibleFrom($d, $flows[$d->flowId], $leadOf($d), $t, $lastToLead);
        }

        for ($round = 0; $round < self::MAX_ROUNDS && $pending && $t->lessThan($horizon); $round++) {
            $day = $t->toDateString();
            $capOf[$day] = $capOf[$day] ?? $decision->dailyCap($t);
            $gate = $decision->decide($t, (int) ($sentOn[$day] ?? 0), $throttle, $capOf[$day]);

            if (!$gate['allowed']) {
                if ($gate['reason'] === OutreachDecisionService::REASON_CAP_REACHED) {
                    $capHit[$day] = true;
                }

                $next = $gate['nextEligibleAt'];

                if (!$next instanceof Carbon) {
                    break;
                }

                $t = $this->ceilMinute(max($next->getTimestamp(), $t->getTimestamp() + 60));
                continue;
            }

            $pick = null;
            $soonest = null;

            foreach ($pending as $k => $d) {
                $from = $this->eligibleFrom($d, $flows[$d->flowId], $leadOf($d), $t, $lastToLead);

                if ($from === null) {
                    continue;
                }

                if ($from->lessThanOrEqualTo($t)) {
                    $pick = $k;
                    break;
                }

                $soonest = $soonest === null || $from->lessThan($soonest) ? $from : $soonest;
            }

            if ($pick === null) {
                if ($soonest === null) {
                    break;
                }

                $t = $this->ceilMinute(max($soonest->getTimestamp(), $t->getTimestamp() + 60));
                continue;
            }

            $d = $pending[$pick];
            unset($pending[$pick]);
            $mine = $own[$d->id] ?? null;
            $ahead = 0;

            foreach ($sends as $at) {
                if ($mine && $at->greaterThanOrEqualTo($mine)) {
                    $ahead++;
                }
            }

            $capDay = null;
            if ($mine) {
                foreach (array_keys($capHit) as $hit) {
                    if ($hit >= $mine->toDateString() && $hit < $day) {
                        $capDay = $hit;
                        break;
                    }
                }
            }

            $this->queue[(int) $d->id] = ['at' => $t->copy(), 'own' => $mine, 'ahead' => $ahead, 'capDay' => $capDay];
            $sends[] = $t->copy();
            $sentOn[$day] = (int) ($sentOn[$day] ?? 0) + 1;
            $lastToLead[$d->leadId] = $t->copy();
            $throttle = $t->copy()->addMinutes($gapAvg);
            $t = $t->copy()->addMinute();
        }

        foreach ($pending as $d) {
            $this->queue[(int) $d->id] = ['at' => null, 'own' => $own[$d->id] ?? null, 'ahead' => 0, 'capDay' => null];
        }
    }

    /**
     * The first minute at or after $t this email itself may go, as FlowSender::blockReason
     * sees it (the mailbox's gate aside): its sendAfter, the flow's weekends, its sending
     * time (SendTime::waitUntil) and 30 minutes after the lead's last email. Null: never.
     *
     * @param  array<int, Carbon>  $lastToLead
     */
    protected function eligibleFrom(OutreachFlowDraft $draft, OutreachFlow $flow, ?OutreachLead $lead, Carbon $t, array $lastToLead): ?Carbon
    {
        $at = $t->copy();
        $sendAfter = $draft->sendAfter ? Carbon::parse($draft->sendAfter, 'Asia/Manila') : null;

        for ($i = 0; $i < 12; $i++) {
            $moved = false;

            if ($sendAfter && $sendAfter->greaterThan($at)) {
                $at = $this->ceilMinute($sendAfter->getTimestamp());
                $moved = true;
            }

            if ($flow->holdsEmailsAt($at)) {
                $at = $at->copy()->startOfDay();
                while (OutreachFlow::isWeekend($at)) {
                    $at->addDay();
                }
                $moved = true;
            }

            $wait = $this->sendTime->waitUntil($flow, $draft, $lead, $at);

            if ($wait !== null) {
                $at = $this->ceilMinute(max($wait->getTimestamp(), $at->getTimestamp() + 60));
                $moved = true;
            }

            $last = $lastToLead[$draft->leadId] ?? null;

            if ($last && $last->copy()->addMinutes(FlowSender::MIN_GAP_MINUTES)->greaterThan($at)) {
                $at = $this->ceilMinute($last->copy()->addMinutes(FlowSender::MIN_GAP_MINUTES)->getTimestamp());
                $moved = true;
            }

            if (!$moved) {
                return $at;
            }

            if ($at->greaterThan($this->now->copy()->addDays(self::HORIZON_DAYS))) {
                return null;
            }
        }

        return $at;
    }

    // ==================== HELPERS ====================

    /** Why nothing of this flow goes out now, whatever its leads wait for (null: it can). */
    public function heldBecause(OutreachFlow $flow, Mailbox $mailbox): ?string
    {
        if (!$flow->isOn()) {
            return 'The flow is off: nothing goes out until you switch it on.';
        }

        if (!$this->settings->outreachEnabled) {
            return 'Automatic sending is off: nothing goes out until you switch it on (Lead Finder > Flows).';
        }

        if (!$mailbox->smtpReady()) {
            return $mailbox->isMain()
                ? 'The main mailbox cannot send yet: add its SMTP in Mailbox > Settings.'
                : ($mailbox->company ? $mailbox->company->name : 'The company') . '\'s mailbox cannot send yet: add its SMTP in Mailbox > Settings > Company mailboxes.';
        }

        if (empty($this->settings->sendDaysArray())) {
            return 'No sending days are picked in Lead Finder > Settings > Sending.';
        }

        return null;
    }

    /** Why Sender health holds this mailbox's first emails and follow-ups (null: it does not). */
    protected function healthPaused(Mailbox $mailbox): ?string
    {
        $limit = SenderHealth::limitFor($this->userId, $mailbox->key);

        if ($limit['action'] !== 'pause') {
            return null;
        }

        return 'Sender health paused this mailbox' . ($limit['why'] ? ' (' . rtrim((string) $limit['why'], '.') . ')' : '')
            . ': first emails and follow-ups wait, replies still go. See Flows > Sender health.';
    }

    /** The first minute at or after $from in the sending hours, on a day the flow sends emails. */
    protected function inSendingHours(OutreachFlow $flow, Carbon $from): ?Carbon
    {
        $hours = new OutreachDecisionService($this->settings);
        $at = $from->copy();

        for ($i = 0; $i < 12; $i++) {
            if ($flow->holdsEmailsAt($at)) {
                $at = $at->copy()->startOfDay();
                while (OutreachFlow::isWeekend($at)) {
                    $at->addDay();
                }
                continue;
            }

            if ($hours->inSendingHours($at)) {
                return $at;
            }

            $next = $hours->nextSendingHours($at);

            if (!$next) {
                return null;
            }

            $at = $next;
        }

        return null;
    }

    protected function weekendNote(OutreachFlow $flow, Carbon $due, Carbon $at): string
    {
        return $flow->holdsEmailsAt($due) && !$flow->holdsEmailsAt($at)
            ? ' Weekend: this flow sends no emails on Saturdays and Sundays.' : '';
    }

    protected function templateIsOff(array $data): bool
    {
        if (($data['mode'] ?? '') !== 'template' || (int) ($data['templateId'] ?? 0) <= 0) {
            return false;
        }

        $id = (int) $data['templateId'];

        if (!array_key_exists($id, $this->templateOff)) {
            $active = OutreachEmailTemplate::query()->active()->forUser($this->userId)->where('id', $id)->value('isActive');
            $this->templateOff[$id] = $active !== null && !(bool) $active;
        }

        return $this->templateOff[$id];
    }

    /** When the lead reached its step (a wait counts from then, as FlowEngine::waitFrom). */
    protected function entered(OutreachFlowRun $run): Carbon
    {
        $at = $run->nodeEnteredAt ? Carbon::parse($run->nodeEnteredAt, 'Asia/Manila') : null;

        return $at && $at->lessThanOrEqualTo($this->now) ? $at : $this->now->copy();
    }

    protected function what(string $purpose): string
    {
        return [OutreachFlowDraft::PURPOSE_FIRST => 'Email 1', OutreachFlowDraft::PURPOSE_FOLLOWUP => 'Follow-up',
            OutreachFlowDraft::PURPOSE_REPLY => 'AI reply'][$purpose] ?? 'Email';
    }

    /**
     * One row's "next email". at / until: 'Y-m-d H:i' (until only for a range); text: "Dec 19,
     * 8:40 AM" or "Dec 19, 6:00–7:15 AM"; in: "in 3 h"; about: an estimate (the queue or the
     * day's limit may move it); held: nothing goes until something changes (why says what).
     */
    protected function entry(string $what, array $over = []): array
    {
        $at = $over['at'] ?? null;
        $until = $over['until'] ?? null;
        $text = $over['text'] ?? ($at ? ($until ? $this->range($at, $until) : $this->clock($at)) : '');

        return [
            'what' => $what,
            'at' => $at ? $at->format('Y-m-d H:i') : null,
            'until' => $until ? $until->format('Y-m-d H:i') : null,
            'text' => $text,
            'in' => array_key_exists('in', $over) ? (string) $over['in'] : ($at ? self::relative($at, $this->now) : ''),
            'about' => (bool) ($over['about'] ?? false),
            'held' => (bool) ($over['held'] ?? false),
            'if' => (string) ($over['if'] ?? ''),
            'why' => trim((string) ($over['why'] ?? '')),
        ];
    }

    /** "Dec 19, 8:40 AM" */
    protected function clock(Carbon $at): string
    {
        return $at->copy()->timezone('Asia/Manila')->format('M j, g:i A');
    }

    /** "Dec 19, 6:00–7:15 AM"; "Dec 19, 11:30 AM–12:45 PM" */
    protected function range(Carbon $from, Carbon $to): string
    {
        $from = $from->copy()->timezone('Asia/Manila');
        $to = $to->copy()->timezone('Asia/Manila');

        if ($from->toDateString() !== $to->toDateString()) {
            return $this->clock($from) . ' – ' . $this->clock($to);
        }

        return $from->format('M j, g:i') . ($from->format('A') === $to->format('A') ? '' : ' ' . $from->format('A')) . '–' . $to->format('g:i A');
    }

    /** "within a minute", "in 25 min", "in 3 h", "in 2 days" */
    public static function relative(Carbon $at, Carbon $now): string
    {
        $minutes = (int) ceil(($at->getTimestamp() - $now->getTimestamp()) / 60);

        if ($minutes <= 1) {
            return 'within a minute';
        }

        if ($minutes < 60) {
            return 'in ' . $minutes . ' min';
        }

        if ($minutes < 36 * 60) {
            return 'in ' . max(1, (int) round($minutes / 60)) . ' h';
        }

        $days = (int) round($minutes / 1440);

        return 'in ' . $days . ' ' . ($days === 1 ? 'day' : 'days');
    }

    /** The minute at or after this moment (the sender runs on whole minutes). */
    protected function ceilMinute(int $timestamp): Carbon
    {
        $at = Carbon::createFromTimestamp($timestamp, 'Asia/Manila');

        return $at->second > 0 ? $at->copy()->addMinute()->startOfMinute() : $at->copy()->startOfMinute();
    }
}
