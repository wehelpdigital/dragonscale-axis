<?php

namespace App\Services\MailFlows;

use App\Models\GameOrder;
use App\Models\GamePlayer;
use App\Models\MailFlow;
use App\Models\MailFlowContact;
use App\Models\MailFlowRun;
use App\Models\MailFlowSend;
use App\Modules\Crm\Services\CrmFlows;
use App\Services\Sales\SalesFlows;
use Illuminate\Support\Carbon;

/**
 * Email flows: what `mailflows:run` does every minute.
 *
 *  1. Switched-on flows whose trigger is not an event (players who stopped playing, new
 *     players, buyers, newsletters, "people from the last N days") look for new people every
 *     15 minutes (MailFlowTriggers).
 *  2. Every run that is due moves on: an email goes out (inside the sending hours unless the
 *     step goes at any hour, at most the daily number of the audience's Settings), a wait
 *     waits, a check looks (and waits for its answer up to its time), a label is put on, End
 *     ends. A switched-off flow's people wait where they are until it is on again.
 */
class MailFlowEngine
{
    /** Emails one run of the command may send. */
    public const SENDS_PER_RUN = 40;

    /** Steps one person may pass at once (a safety net; loops need a wait anyway). */
    public const HOPS = 25;

    private array $graphs = [];

    private array $flows = [];

    private array $settings = [];

    private array $sentToday = [];

    private int $sends = 0;

    public function run(?Carbon $now = null): array
    {
        $now = $now ?? now();
        $out = ['enrolled' => 0, 'moved' => 0, 'sent' => 0, 'failed' => 0];
        if (! MailFlows::installed()) {
            return $out;
        }
        foreach (MailFlows::all() as $audience) {
            $this->settings[$audience] = MailFlows::settings($audience);
        }

        foreach (MailFlow::active()->where('isOn', true)->get() as $flow) {
            if ($this->settings[$flow->audience]['paused'] ?? false) {
                continue;
            }
            $event = in_array($flow->trigger, MailFlows::EVENT_TRIGGERS, true);
            $due = ! $flow->lastEnrollAt || $flow->lastEnrollAt->lte($now->copy()->subMinutes(MailFlowTriggers::every($flow->audience)));
            if ($due && (! $event || $this->backfilling($flow))) {
                try {
                    $out['enrolled'] += MailFlowTriggers::enroll($flow, $now);
                } catch (\Throwable $e) {
                    report($e);
                }
                $flow->lastEnrollAt = $now;
                $flow->save();
            } elseif ($event && ! $flow->lastEnrollAt) {
                $flow->lastEnrollAt = $now;
                $flow->save();
            }
        }

        $runs = MailFlowRun::where('status', 'active')->where('delete_status', 'active')->whereNotNull('nextAt')->where('nextAt', '<=', $now)
            ->orderBy('nextAt')->limit(400)->get();
        foreach ($runs as $run) {
            if ($this->sends >= self::SENDS_PER_RUN) {
                break;
            }
            try {
                $r = $this->advance($run, $now);
                $out['moved']++;
                $out['sent'] += $r['sent'];
                $out['failed'] += $r['failed'];
            } catch (\Throwable $e) {
                report($e);
                $run->tries = min(255, $run->tries + 1);
                $run->nextAt = $now->copy()->addMinutes(30);
                $run->note('Something went wrong here: ' . mb_substr($e->getMessage(), 0, 200), $run->stepId);
                $run->save();
            }
        }

        return $out;
    }

    /** An event flow switched on with "people from the last N days" fills them in during its first hour. */
    private function backfilling(MailFlow $flow): bool
    {
        $d = (array) (MailFlowGraph::from($flow->graph)->start()['data'] ?? []);

        return (int) ($d['backfillDays'] ?? 0) > 0 && $flow->startedAt
            && (! $flow->lastEnrollAt || $flow->lastEnrollAt->lte($flow->startedAt->copy()->addHour()));
    }

    private function flow(int $id): ?MailFlow
    {
        if (! array_key_exists($id, $this->flows)) {
            $this->flows[$id] = MailFlow::find($id);
        }

        return $this->flows[$id];
    }

    private function graph(MailFlow $flow): MailFlowGraph
    {
        return $this->graphs[$flow->id] ??= MailFlowGraph::from($flow->graph);
    }

    /** Moves one due run as far as it can go now. @return array{sent: int, failed: int} */
    public function advance(MailFlowRun $run, Carbon $now): array
    {
        $res = ['sent' => 0, 'failed' => 0];
        $flow = $this->flow((int) $run->flowId);
        if (! $flow || $flow->delete_status !== 'active') {
            $this->finish($run, 'stopped', 'The flow was deleted.', $now);

            return $res;
        }
        if (! $flow->isOn || ($this->settings[$flow->audience]['paused'] ?? false)) {
            $run->nextAt = $now->copy()->addMinutes(30);
            $run->save();

            return $res;
        }
        $contact = MailFlowContact::find($run->contactId);
        if (! $contact || ! $contact->canEmail()) {
            $this->finish($run, 'stopped', $contact && $contact->unsubscribedAt ? 'Unsubscribed' : 'Cannot be emailed', $now);

            return $res;
        }
        $graph = $this->graph($flow);
        $s = $this->settings[$flow->audience] ?? MailFlows::settings($flow->audience);
        if (SalesFlows::is($flow->audience) && ($why = SalesFlows::check($run, (array) ($graph->start()['data'] ?? []), $now)) !== null) {
            // the sale was paid, a receipt came in, it was ignored or removed: no more emails about it
            $this->finish($run, 'done', $why, $now);

            return $res;
        }
        if (CrmFlows::is($flow->audience) && ($why = CrmFlows::check($run, (array) ($graph->start()['data'] ?? []), $now)) !== null) {
            // the CRM may not email them any more (Do not email, bounced, unsubscribed, deleted, no longer of the company)
            $this->finish($run, 'stopped', $why, $now);

            return $res;
        }

        for ($hop = 0; $hop < self::HOPS; $hop++) {
            $node = $graph->node($run->stepId);
            if (! $node) {
                $this->finish($run, 'done', 'The step they were at was taken out of the flow.', $now);

                return $res;
            }
            $d = (array) $node['data'];
            switch ($node['kind']) {
                case 'email':
                    if (empty($d['anyHour']) && ($open = $this->windowOpens($s, $now))) {
                        $run->nextAt = $open;
                        $run->save();

                        return $res;
                    }
                    if ($this->sends >= self::SENDS_PER_RUN || $res['sent'] > 0) {
                        // (one email per person per minute, even when two emails follow each other)
                        $run->nextAt = $now->copy()->addMinute();
                        $run->save();

                        return $res;
                    }
                    if ($this->countToday($flow->audience, $now) >= (int) $s['dailyCap']) {
                        $run->nextAt = $now->copy()->addDay()->startOfDay()->addHours((int) $s['sendFrom']);
                        $ctx = (array) ($run->context ?? []);
                        if (($ctx['capNoted'] ?? '') !== $now->format('Y-m-d')) {
                            $run->note('Today\'s emails (' . $s['dailyCap'] . ', Settings) are used up: it goes tomorrow.', $node['id']);
                            $ctx['capNoted'] = $now->format('Y-m-d');
                            $run->context = $ctx;
                        }
                        $run->save();

                        return $res;
                    }
                    $sent = $this->sendStep($run, $flow, $contact, $node, $s, $now);
                    if ($sent === null) {
                        return $res; // waits (no sender yet, AI busy): nextAt was set
                    }
                    $sent ? $res['sent']++ : $res['failed']++;
                    if (! $sent && $run->tries < 3) {
                        return $res;
                    }
                    $this->move($run, $graph->next($node['id']), $now);
                    break;
                case 'wait':
                    $until = ($run->stepSince ?? $now)->copy()->addMinutes(MailFlowGraph::minutesOf((int) $d['amount'], (string) $d['unit']));
                    if ($until->gt($now)) {
                        $run->nextAt = $until;
                        $run->save();

                        return $res;
                    }
                    $this->move($run, $graph->next($node['id']), $now);
                    break;
                case 'check':
                    $since = $run->enteredAt ?? $now;
                    if ($this->met($run, $contact, (string) $d['condition'], $since)) {
                        $run->note('Check: yes (' . (MailFlows::audience($flow->audience)['conditions'][$d['condition']] ?? $d['condition']) . ')', $node['id']);
                        $this->move($run, $graph->branchFirst($node['id'], 'yes'), $now);
                        break;
                    }
                    $deadline = ($run->stepSince ?? $now)->copy()->addMinutes(MailFlowGraph::minutesOf((int) $d['within'], (string) $d['unit']));
                    if ((int) $d['within'] > 0 && $deadline->gt($now)) {
                        $run->nextAt = $now->copy()->addMinutes(30)->min($deadline);
                        $run->save();

                        return $res;
                    }
                    $run->note('Check: no', $node['id']);
                    $this->move($run, $graph->branchFirst($node['id'], 'no'), $now);
                    break;
                case 'mark':
                    $contact->label = mb_substr((string) $d['label'], 0, 60);
                    $contact->save();
                    $run->note('Labelled "' . $contact->label . '"', $node['id']);
                    $this->move($run, $graph->next($node['id']), $now);
                    break;
                case 'end':
                    $this->finish($run, 'done', $d['outcome'] !== '' ? $d['outcome'] : 'Finished', $now);

                    return $res;
                case 'goto':
                    $this->move($run, (string) $d['target'], $now);
                    break;
                default:
                    $this->move($run, $graph->next($node['id']), $now);
            }
            if ($run->status !== 'active') {
                return $res;
            }
        }
        $run->nextAt = $now->copy()->addMinutes(5);
        $run->save();

        return $res;
    }

    /** true = sent, false = failed (tried again later up to 3 times), null = waits (nextAt set). */
    private function sendStep(MailFlowRun $run, MailFlow $flow, MailFlowContact $contact, array $node, array $s, Carbon $now): ?bool
    {
        $d = (array) $node['data'];
        $values = MailFlowSender::values($flow->audience, $contact, (array) (($run->context ?? [])['values'] ?? []));
        if ($d['mode'] === 'ai') {
            $ctx = (array) ($run->context ?? []);
            $written = $ctx['ai'][$node['id']] ?? null;
            if (! $written) {
                if (! MailFlowAi::available()) {
                    $run->nextAt = $now->copy()->addHours(2);
                    $run->note('Waiting: the AI writes this email, and no AI key is set (Studio > Settings).', $node['id']);
                    $run->save();

                    return null;
                }
                try {
                    $earlier = MailFlowSend::where('runId', $run->id)->where('status', 'sent')->pluck('subject')->all();
                    $written = MailFlowAi::write($flow->audience, $d, $values, $earlier, $s);
                } catch (\Throwable $e) {
                    $run->tries = min(255, $run->tries + 1);
                    $run->note('The AI could not write it: ' . mb_substr($e->getMessage(), 0, 160), $node['id']);
                    if ($run->tries >= 3) {
                        return false; // advance() moves them on past this email
                    }
                    $run->nextAt = $now->copy()->addMinutes(30);
                    $run->save();

                    return null;
                }
                $ctx['ai'][$node['id']] = $written;
                $run->context = $ctx;
            }
            $d['subject'] = $written['subject'];
            $d['body'] = $written['body'];
        }
        $token = MailFlowSender::newToken();
        $mail = MailFlowSender::render($flow->audience, $d, $values, $token, $s);
        $r = MailFlowSender::deliver($flow->audience, $contact->email, (string) $contact->name, $mail, $token, $s);
        if (! $r['ok'] && ! empty($r['setup'])) {
            // nothing can send yet: the person waits at this email instead of losing it
            $run->nextAt = $now->copy()->addHour();
            $run->note('Waiting: ' . $r['error'], $node['id']);
            $run->save();

            return null;
        }
        MailFlowSend::create([
            'runId' => $run->id, 'flowId' => $flow->id, 'contactId' => $contact->id, 'audience' => $flow->audience, 'stepId' => $node['id'],
            'toEmail' => $contact->email, 'subject' => mb_substr($mail['subject'], 0, 300), 'html' => $mail['html'],
            'status' => $r['ok'] ? 'sent' : 'failed', 'error' => $r['ok'] ? null : $r['error'], 'via' => mb_substr($r['via'], 0, 60),
            'messageId' => $r['id'], 'token' => $token, 'sentAt' => $now, 'delete_status' => 'active',
        ]);
        $this->sends++;
        if ($r['ok']) {
            $this->sentToday[$flow->audience] = $this->countToday($flow->audience, $now) + 1;
            $contact->lastEmailAt = $now;
            $contact->save();
            $run->note('Sent "' . mb_substr($mail['subject'], 0, 120) . '"', $node['id']);
            $run->tries = 0;
            $run->save();

            return true;
        }
        $run->tries = min(255, $run->tries + 1);
        $run->note('Not sent (' . $run->tries . ' of 3): ' . mb_substr($r['error'], 0, 160), $node['id']);
        $run->nextAt = $now->copy()->addMinutes(20 * $run->tries);
        $run->save();

        return false;
    }

    /** Null while the audience's sending hours are open, else when they open next. */
    private function windowOpens(array $s, Carbon $now): ?Carbon
    {
        $local = $now->copy()->setTimezone('Asia/Manila');
        $from = (int) $s['sendFrom'];
        $until = (int) $s['sendUntil'];
        if ($local->hour >= $from && $local->hour < $until) {
            return null;
        }
        $open = $local->copy()->startOfDay()->addHours($from);
        if ($local->hour >= $until) {
            $open->addDay();
        }

        return $open->setTimezone($now->getTimezone());
    }

    private function countToday(string $audience, Carbon $now): int
    {
        if (! isset($this->sentToday[$audience])) {
            $this->sentToday[$audience] = MailFlowSend::where('audience', $audience)->where('status', 'sent')
                ->where('sentAt', '>=', $now->copy()->setTimezone('Asia/Manila')->startOfDay()->setTimezone($now->getTimezone()))->count();
        }

        return $this->sentToday[$audience];
    }

    /** Is a check's condition true for this run now? */
    public function met(MailFlowRun $run, MailFlowContact $contact, string $condition, Carbon $since): bool
    {
        if (SalesFlows::is($run->audience) && ($answer = SalesFlows::met($run, $contact, $condition, $since)) !== null) {
            return $answer;
        }
        if (CrmFlows::is($run->audience) && ($answer = CrmFlows::met($run, $contact, $condition, $since)) !== null) {
            return $answer;
        }
        $data = (array) ($contact->data ?? []);
        switch ($condition) {
            case 'opened':
                return MailFlowSend::where('runId', $run->id)->whereNotNull('openedAt')->exists();
            case 'clicked':
                return MailFlowSend::where('runId', $run->id)->whereNotNull('clickedAt')->exists();
            case 'business_account':
                return ! empty($data['business_enabled']);
            case 'business_live':
                return ! empty($data['business_live']);
            case 'inquired':
                return ! empty($data['inquired']);
            case 'played_again':
                return $contact->sourceType === 'game_player' && GamePlayer::where('gameKey', 'salpakan')
                    ->where('remotePlayerId', (int) $contact->sourceId)->where('lastActiveAt', '>', $since)->exists();
            case 'bought':
                return $contact->sourceType === 'game_player' && GameOrder::where('gameKey', 'salpakan')->where('remotePlayerId', (int) $contact->sourceId)
                    ->where('orderStatus', 'completed')->where('isTestPurchase', false)->where('completedAt', '>', $since)->exists();
        }

        return false;
    }

    private function move(MailFlowRun $run, ?string $stepId, Carbon $now): void
    {
        if ($stepId === null || $stepId === '') {
            $this->finish($run, 'done', 'Reached the end of the flow', $now);

            return;
        }
        $run->stepId = $stepId;
        $run->stepSince = $now;
        $run->nextAt = $now;
        $run->tries = 0;
        $run->save();
    }

    private function finish(MailFlowRun $run, string $status, string $outcome, Carbon $now): void
    {
        $run->status = $status;
        $run->outcome = mb_substr($outcome, 0, 200);
        $run->endedAt = $now;
        $run->nextAt = null;
        $run->note($outcome, $run->stepId);
        $run->save();
    }
}
