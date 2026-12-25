<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmFlow;
use App\Models\FbmListing;
use App\Models\FbmMessage;
use App\Models\FbmThread;
use App\Services\MailFlows\MailFlowAi;
use Carbon\Carbon;

/**
 * Marketplace manager: the reply flows, moved on by `fb:marketplace` every minute and at once
 * when a chat is read. A chat is in at most one flow at a time (fbm_threads.runStatus):
 *
 *   active   it moves on at nextAt (a reply was written, a wait waits, ...)
 *   waiting  at "Wait for a reply": a new message from the buyer moves it on at once
 *   done     the flow ended (End, Hand over to me, the end of a path)
 *   stopped  the admin answered on Facebook, took it out, or the flow was deleted
 *
 * A buyer who writes after the flow is done starts it again (a new round).
 *
 * 2026-12-24: the flow is the chat's listing's own (FbMarketplace::flowFor); a listing set as not needed stops its
 * chats' flows; "If ..." reads the listing's inventory (holds()); "Show in my inbox", a hand-over, a reply waiting
 * for your approval and you answering on Facebook show the chat in the Inbox (shownAt: inboxAfterFlow).
 */
class FbmEngine
{
    public const HOPS = 20;

    private array $graphs = [];

    // ==================== what the chat reads start ====================

    /** The buyer wrote something new: the flow answers it (starting one if the chat is in none). */
    public static function buyerWrote(FbmThread $t, Carbon $now): void
    {
        if (in_array($t->status, ['ignored', 'needs_you'], true) || $t->archivedAt) {
            return; // ignored and (2026-12-25) archived chats stay quiet; a chat handed over is the admin's
        }
        if ($t->listingId && FbmListing::where('id', $t->listingId)->value('notNeeded')) {
            return; // (2026-12-24) its listing is set as not needed
        }
        // (2026-12-26) a chat you answered is yours: their new message needs you, no flow answers it
        if (self::isYours($t) && $t->status !== 'closed') {
            $t->forceFill(['status' => 'needs_you', 'handoffReason' => 'They wrote again after your answer.', 'shownAt' => $t->shownAt ?? $now]);
            $t->note('They wrote again: it needs you (you answered this chat, so no flow answers it).', $t->stepId);
            $t->save();
            FbMarketplace::forgetCount((int) $t->usersId);
            FbmWaiting::forget((int) $t->usersId);

            return;
        }
        if ($t->status === 'closed') {
            $t->status = 'open';
        }
        // a reply the flow wrote is still waiting to go: it answers older words, so it is written again
        if (in_array($t->runStatus, ['active', 'waiting'], true)) {
            $pending = FbmMessage::active()->where('threadId', $t->id)->where('author', 'flow')->where('status', 'queued')->orderBy('id')->get();
            $flow = $pending->isNotEmpty() && $t->flowId ? FbmFlow::active()->find($t->flowId) : null;
            $step = $pending->isNotEmpty() ? (string) $pending->first()->stepId : '';
            if ($flow && $step !== '' && FbmGraph::from($flow->graph)->has($step)) {
                FbmMessage::whereIn('id', $pending->pluck('id'))->update(['status' => 'cancelled', 'error' => 'Not sent: the buyer wrote again first, so it was written again.']);
                self::rewind($t, $step, $now);
                (new self())->advance($t, $now);

                return;
            }
        }
        if ($t->runStatus === 'waiting') {
            $t->runStatus = 'active';
            $t->nextAt = $now;
            // (the step it waits at counts it even when the read came in the same second it started waiting)
            $t->context = array_merge((array) ($t->context ?? []), ['answered' => (string) $t->stepId]);
            $t->note('The buyer answered.', $t->stepId);
            $t->save();
            (new self())->advance($t, $now);

            return;
        }
        if ($t->runStatus === 'active') {
            $t->note('The buyer wrote again.', $t->stepId);
            $t->save();

            return;
        }
        self::start($t, $now);
    }

    /** Someone answered on Facebook itself (not through DS AXIS): the flow leaves the chat to them. */
    public static function adminWrote(FbmThread $t, Carbon $now): void
    {
        if (! $t->shownAt) {
            $t->shownAt = $now;   // (2026-12-24) yours now: in the Inbox
            $t->save();
        }
        if (in_array($t->runStatus, ['active', 'waiting'], true)) {
            $t->runStatus = 'stopped';
            $t->nextAt = null;
            $t->outcome = 'You answered on Facebook';
            $t->note('You answered on Facebook: the flow leaves this chat to you.', $t->stepId);
            $t->save();
            FbmMessage::active()->where('threadId', $t->id)->whereIn('status', ['queued', 'review'])->where('author', 'flow')
                ->update(['status' => 'cancelled', 'error' => 'Not sent: you answered on Facebook.']);
        }
        self::youAnswered($t, $now, 'You answered on Facebook');
    }

    /**
     * (2026-12-26, the user: "it still says needs you even if i already sent a message and it
     * worked") You answered the chat: from DS AXIS (your reply, or a reply you approved or sent
     * again in a chat that needed you) or on Facebook itself. It does not need you any more, and
     * it is yours (context.yours): no flow answers it, and the buyer's next message makes it need
     * you again (buyerWrote). "Back to the flow", a flow you put it in, or Done gives it back.
     */
    public static function youAnswered(FbmThread $t, Carbon $now, string $how): void
    {
        $ctx = (array) ($t->context ?? []);
        $ctx['yours'] = $now->format('Y-m-d H:i:s');
        $t->context = $ctx;
        $t->shownAt = $t->shownAt ?? $now;
        if ($t->status === 'needs_you') {
            $t->forceFill(['status' => 'open', 'handoffReason' => null]);
            $t->note($how . ': it does not need you until they write again (no flow answers it; "Back to the flow" gives it back).', $t->stepId);
        }
        $t->save();
        FbMarketplace::forgetCount((int) $t->usersId);
        FbmWaiting::forget((int) $t->usersId);
    }

    /** (2026-12-26) The chat is yours: you answered it, and no flow has it since. */
    public static function isYours(FbmThread $t): bool
    {
        return ! empty(((array) ($t->context ?? []))['yours']);
    }

    /**
     * (2026-12-26) Once, on deploy: the chats you had answered before the rule above. A chat that
     * needs you whose newest message is yours (sent, or on its way) after it was handed to you (the
     * trail's "Handed to you", else a message you wrote or answered on Facebook) does not need you
     * any more; a chat whose flow stopped because you answered is yours. Archived chats are left as
     * they are. The number of chats put right.
     */
    public static function putRightAnswered(int $uid, ?Carbon $now = null): int
    {
        $now = $now ?? FbMarketplace::now();
        $done = 0;
        $threads = FbmThread::active()->forUser($uid)->whereNull('archivedAt')
            ->where(fn ($q) => $q->where('status', 'needs_you')
                ->orWhere(fn ($w) => $w->where('status', 'open')->where('runStatus', 'stopped')->whereIn('outcome', ['You answered', 'You answered on Facebook'])))
            ->orderBy('id')->limit(2000)->get();
        foreach ($threads as $t) {
            if ($t->status === 'open') {
                if (! self::isYours($t)) {
                    self::youAnswered($t, $now, 'You had answered');
                    $done++;
                }
                continue;
            }
            $last = FbmMessage::active()->where('threadId', $t->id)->where('status', '!=', 'cancelled')->orderByDesc('id')->first();
            if (! $last || $last->direction !== 'out' || ! in_array($last->status, ['sent', 'queued', 'sending', 'unsure'], true)) {
                continue; // the buyer wrote last, or ours failed or waits for your OK
            }
            $handed = null;
            foreach (array_reverse((array) ($t->trail ?? [])) as $line) {
                if (str_starts_with((string) ($line['text'] ?? ''), 'Handed to you') && ! empty($line['at'])) {
                    $handed = Carbon::parse((string) $line['at'], 'Asia/Manila');
                    break;
                }
            }
            $yours = in_array($last->author, ['admin', 'facebook'], true);
            $after = $handed && ($last->sentAt ?? $last->created_at) && ($last->sentAt ?? $last->created_at)->gte($handed);
            if (! $yours && ! $after) {
                continue; // a flow's message from before it was handed to you
            }
            self::youAnswered($t, $now, 'You had answered');
            $done++;
        }

        return $done;
    }

    /** (2026-12-26) Given back (Back to the flow, Done, a flow): the flows answer it again. */
    public static function notYours(FbmThread $t): void
    {
        $ctx = (array) ($t->context ?? []);
        if (array_key_exists('yours', $ctx)) {
            unset($ctx['yours']);
            $t->context = $ctx;
        }
    }

    /**
     * Puts the chat at the top of its flow. False when no switched-on flow takes it. $advance
     * false: it only goes in, and moves at $now (the minute run), for many chats at once.
     */
    public static function start(FbmThread $t, Carbon $now, ?FbmFlow $flow = null, bool $advance = true): bool
    {
        $flow = $flow ?? FbMarketplace::flowFor($t);
        if (! $flow) {
            if (! $t->runStatus) {
                $t->note('No switched-on reply flow answers this chat.');
                $t->save();
            }

            return false;
        }
        $first = FbmGraph::from($flow->graph)->firstAfterStart();
        if (! $first) {
            return false;
        }
        $ctx = (array) ($t->context ?? []);
        $ctx['round'] = (int) ($ctx['round'] ?? 0) + 1;
        unset($ctx['before'], $ctx['yours']);   // (2026-12-26) in a flow: not yours any more
        $t->forceFill(['flowId' => $flow->id, 'runStatus' => 'active', 'stepId' => $first, 'stepSince' => $now, 'nextAt' => $now, 'tries' => 0,
            'outcome' => null, 'context' => $ctx, 'unanswered' => false]);
        $t->note('Went into the flow "' . $flow->name . '"', $first);
        $t->save();
        FbMarketplace::log((int) $t->usersId, 'flow', ($t->buyerName ?: 'A buyer') . ' went into "' . $flow->name . '".', (int) $t->id, $t->listingId ? (int) $t->listingId : null);
        if ($advance) {
            (new self())->advance($t, $now);
        }

        return true;
    }

    /** A queued reply could not go (the buyer wrote again first): back to the step that wrote it. */
    public static function rewind(FbmThread $t, string $stepId, Carbon $now): void
    {
        $t->forceFill(['runStatus' => 'active', 'stepId' => $stepId, 'stepSince' => $now, 'nextAt' => $now]);
        $t->note('The buyer wrote again before the answer went: it is written again.', $stepId);
        $t->save();
    }

    /** The chat goes to the admin (Inbox > Needs you); the flow stops. */
    public static function handoff(FbmThread $t, string $reason, Carbon $now): void
    {
        $t->forceFill(['status' => 'needs_you', 'handoffReason' => mb_substr($reason, 0, 300), 'runStatus' => $t->runStatus ? 'done' : null,
            'nextAt' => null, 'outcome' => 'Handed to you', 'shownAt' => $t->shownAt ?? $now]);
        $t->note('Handed to you: ' . $reason, $t->stepId);
        $t->save();
        FbMarketplace::forgetCount((int) $t->usersId);
        FbMarketplace::log((int) $t->usersId, 'handoff', 'The chat with ' . ($t->buyerName ?: 'a buyer') . ' needs you: ' . $reason, (int) $t->id, $t->listingId ? (int) $t->listingId : null);
    }

    // ==================== every minute ====================

    public function run(?Carbon $now = null): array
    {
        $now = $now ?? FbMarketplace::now();
        $out = ['moved' => 0];
        if (! FbMarketplace::installed()) {
            return $out;
        }
        $due = FbmThread::active()->whereIn('runStatus', ['active', 'waiting'])->whereNotNull('nextAt')->where('nextAt', '<=', $now)
            ->orderBy('nextAt')->limit(200)->get();
        foreach ($due as $t) {
            try {
                $this->advance($t, $now);
                $out['moved']++;
            } catch (\Throwable $e) {
                report($e);
                $t->tries = min(255, $t->tries + 1);
                $t->nextAt = $now->copy()->addMinutes(15);
                $t->note('Something went wrong here: ' . mb_substr($e->getMessage(), 0, 200), $t->stepId);
                $t->save();
            }
        }

        return $out;
    }

    private function graph(FbmFlow $f): FbmGraph
    {
        return $this->graphs[$f->id] ??= FbmGraph::from($f->graph);
    }

    /** Moves one chat as far as it can go now. */
    public function advance(FbmThread $t, Carbon $now): void
    {
        $flow = $t->flowId ? FbmFlow::active()->find($t->flowId) : null;
        if (! $flow) {
            $this->finish($t, 'stopped', 'The flow was deleted.');

            return;
        }
        if (! $flow->isOn) {
            $t->nextAt = $now->copy()->addMinutes(30);
            $t->save();

            return;
        }
        if (in_array($t->status, ['needs_you', 'ignored'], true)) {
            $this->finish($t, 'stopped', $t->status === 'ignored' ? 'You set the chat to be ignored.' : 'The chat was handed to you.');

            return;
        }
        if ($t->archivedAt) {
            $this->finish($t, 'stopped', 'You archived the chat.');

            return;
        }
        $graph = $this->graph($flow);
        $listing = $t->listingId ? FbmListing::find($t->listingId) : null;
        if ($listing && $listing->notNeeded) {
            $this->finish($t, 'stopped', 'Its listing is set as not needed');

            return;
        }
        $c = FbMarketplace::settings((int) $t->usersId);

        for ($hop = 0; $hop < self::HOPS; $hop++) {
            $node = $graph->node($t->stepId);
            if (! $node) {
                $this->finish($t, 'done', 'The step it was at was taken out of the flow.');

                return;
            }
            $d = (array) $node['data'];
            switch ($node['kind']) {
                case 'reply':
                case 'send':
                    $r = $this->sendStep($t, $node, $listing, $c, $now);
                    if ($r === 'wait' || $r === 'handoff') {
                        return;
                    }
                    $this->move($t, $graph->next($node['id']), $now);
                    break;
                case 'decide':
                    $messages = $this->messages($t);
                    if (! array_filter($messages, fn ($m) => $m['direction'] === 'in')) {
                        $t->note('Decision: nothing from the buyer to read yet ("Anything else").', $node['id']);
                        $this->move($t, $graph->branchFirst($node['id'], 'other'), $now);
                        break;
                    }
                    if (! FbmAi::available()) {
                        $t->nextAt = $now->copy()->addHours(1);
                        $t->note('Waiting: the AI decides here, and no AI key is set (Studio > Settings).', $node['id']);
                        $t->save();

                        return;
                    }
                    try {
                        $pick = FbmAi::decide($t, $listing, $messages, (array) $d['branches'], (string) $d['instruction']);
                    } catch (\Throwable $e) {
                        $t->tries = min(255, $t->tries + 1);
                        if ($t->tries < 3) {
                            $t->nextAt = $now->copy()->addMinutes(10);
                            $t->note('The AI could not decide (' . mb_substr($e->getMessage(), 0, 120) . '); tried again soon.', $node['id']);
                            $t->save();

                            return;
                        }
                        $pick = ['key' => 'other', 'why' => 'the AI could not decide'];
                    }
                    $labels = $graph->branchLabels($node['id']);
                    $t->note('Decision: ' . ($labels[$pick['key']] ?? $pick['key']) . ($pick['why'] !== '' ? ' (' . $pick['why'] . ')' : ''), $node['id']);
                    $this->move($t, $graph->branchFirst($node['id'], $pick['key']), $now);
                    break;
                case 'wait_reply':
                    $since = $t->stepSince ?? $now;
                    $answered = (($t->context['answered'] ?? null) === $node['id'])
                        || FbmMessage::active()->where('threadId', $t->id)->where('direction', 'in')->where('created_at', '>', $since)->exists();
                    if ($answered) {
                        $t->note('They replied.', $node['id']);
                        $this->move($t, $graph->branchFirst($node['id'], 'replied'), $now);
                        break;
                    }
                    $deadline = $since->copy()->addMinutes(FbmGraph::minutesOf((int) $d['amount'], (string) $d['unit']));
                    if ($deadline->gt($now)) {
                        $t->runStatus = 'waiting';
                        $t->nextAt = $deadline;
                        $t->save();

                        return;
                    }
                    $t->runStatus = 'active';
                    $t->note('No reply after ' . FbmGraph::duration((int) $d['amount'], (string) $d['unit']) . '.', $node['id']);
                    $this->move($t, $graph->branchFirst($node['id'], 'no_reply'), $now);
                    break;
                case 'wait':
                    $until = ($t->stepSince ?? $now)->copy()->addMinutes(FbmGraph::minutesOf((int) $d['amount'], (string) $d['unit']));
                    if ($until->gt($now)) {
                        $t->nextAt = $until;
                        $t->save();

                        return;
                    }
                    $this->move($t, $graph->next($node['id']), $now);
                    break;
                case 'mark':
                    $t->label = mb_substr((string) $d['label'], 0, 60);
                    $t->note('Labelled "' . $t->label . '"', $node['id']);
                    $this->move($t, $graph->next($node['id']), $now);
                    break;
                case 'check':
                    // (2026-12-24) "If ...": the listing as it is now (its inventory, sold)
                    $yes = self::holds($d, $listing ? $listing->fresh() : null);
                    $t->note('If ' . mb_strtolower(FbmGraph::conditionText($d)) . ': ' . ($yes ? 'yes' : 'no') . ($listing ? '' : ' (the chat is about no listing)'), $node['id']);
                    $this->move($t, $graph->branchFirst($node['id'], $yes ? 'yes' : 'no'), $now);
                    break;
                case 'inbox':
                    // (2026-12-24) the chat shows in the Inbox from now on (a listing that keeps its chats out until its flow shows them)
                    if (! $t->shownAt) {
                        $t->shownAt = $now;
                        $t->unseen = true;
                        $t->note('Shown in your Inbox' . ($d['note'] !== '' ? ': ' . $d['note'] : '.'), $node['id']);
                        FbMarketplace::log((int) $t->usersId, 'flow', mb_substr('The chat with ' . ($t->buyerName ?: 'a buyer') . ' shows in your Inbox now' . ($d['note'] !== '' ? ': ' . $d['note'] : '.'), 0, 500),
                            (int) $t->id, $t->listingId ? (int) $t->listingId : null);
                        FbMarketplace::forgetCount((int) $t->usersId);
                    }
                    $this->move($t, $graph->next($node['id']), $now);
                    break;
                case 'handoff':
                    self::handoff($t, $d['reason'] !== '' ? $d['reason'] : 'The flow hands this chat to you.', $now);

                    return;
                case 'end':
                    $this->finish($t, 'done', $d['outcome'] !== '' ? $d['outcome'] : 'Finished');

                    return;
                case 'goto':
                    $this->move($t, (string) $d['target'], $now);
                    break;
                default:
                    $this->move($t, $graph->next($node['id']), $now);
            }
            if (! in_array($t->runStatus, ['active', 'waiting'], true)) {
                return;
            }
        }
        $t->nextAt = $now->copy()->addMinutes(5);
        $t->save();
    }

    /** The chat's messages for the AI (oldest first), what was sent and read only. */
    private function messages(FbmThread $t): array
    {
        // (2026-12-24) a reply of ours with photos says so ("(+ 2 photos)"), so the AI knows they were sent
        return FbmMessage::active()->where('threadId', $t->id)->whereIn('status', ['read', 'sent'])->orderByDesc('id')->limit(30)->get(['direction', 'body', 'photos'])
            ->reverse()->map(fn ($m) => ['direction' => $m->direction, 'body' => $m->shown()])->values()->all();
    }

    /** A reply or message queued for the extension. 'sent' (queued), 'wait' (nextAt set) or 'handoff'. */
    private function sendStep(FbmThread $t, array $node, ?FbmListing $l, array $c, Carbon $now): string
    {
        $d = (array) $node['data'];
        $review = false;
        $photos = [];
        if ($node['kind'] === 'send') {
            $text = self::fill((string) $d['text'], $t, $l, $c);
            // (2026-12-24) the listing's photos it ticks and the step's own
            $photos = self::stepPhotos($d, $l, (int) $t->usersId);
        } else {
            if (! FbmAi::available()) {
                $t->nextAt = $now->copy()->addHours(1);
                $t->note('Waiting: the AI writes this reply, and no AI key is set (Studio > Settings).', $node['id']);
                $t->save();

                return 'wait';
            }
            // (2026-12-24) the photos it may send when the buyer asks for pictures: every one of the listing's, then the step's own
            $can = ! empty($d['photos']) ? self::stepPhotos($d, $l, (int) $t->usersId, true) : [];
            try {
                $r = FbmAi::reply($t, $l, $this->messages($t), (string) $d['instruction'], $c, count($can));
            } catch (\Throwable $e) {
                $t->tries = min(255, $t->tries + 1);
                if ($t->tries < 3) {
                    $t->nextAt = $now->copy()->addMinutes(10);
                    $t->note('The AI could not write the reply (' . mb_substr($e->getMessage(), 0, 120) . '); tried again soon.', $node['id']);
                    $t->save();

                    return 'wait';
                }
                self::handoff($t, 'The AI could not write a reply.', $now);

                return 'handoff';
            }
            if ($r['unsure'] && ! empty($d['handoffUnsure'])) {
                // the holding answer goes for the admin to approve, and the chat is theirs
                $this->queue($t, $r['text'], $node['id'], 'review', $c, $now);
                self::handoff($t, 'The AI could not answer from what it knows' . ($r['why'] !== '' ? ': ' . $r['why'] : '') . '. A holding reply waits for you to approve.', $now);

                return 'handoff';
            }
            $text = $r['text'];
            $review = ($d['approval'] ?? 'auto') === 'approve';
            $photos = ! empty($r['photos']) ? $can : [];
        }
        if (trim($text) === '' && ! $photos) {
            $t->note('Nothing to send (the message is empty).', $node['id']);

            return 'sent';
        }
        $m = $this->queue($t, $text, $node['id'], $review ? 'review' : 'queued', $c, $now, $photos);
        $t->note(($review ? 'Waiting for your approval: "' : 'Queued: "') . $m->shown(120) . '"', $node['id']);
        if ($review) {
            $t->shownAt = $t->shownAt ?? $now;   // (2026-12-24) it waits for you: in the Inbox
            FbMarketplace::forgetCount((int) $t->usersId);
        }

        return 'sent';
    }

    private function queue(FbmThread $t, string $text, string $stepId, string $status, array $c, Carbon $now, array $photos = []): FbmMessage
    {
        $delay = random_int((int) $c['replyMin'] * 60, max((int) $c['replyMin'] * 60, (int) $c['replyMax'] * 60));

        $body = mb_substr(trim($text), 0, FbmGraph::MAX_MESSAGE);

        return FbmMessage::create([
            'usersId' => $t->usersId, 'threadId' => $t->id, 'direction' => 'out', 'body' => $body,
            'fingerprint' => FbMarketplace::fingerprint('out', $body), 'status' => $status, 'author' => 'flow', 'stepId' => $stepId,
            'dueAt' => $now->copy()->addSeconds($delay), 'delete_status' => 'active', 'photos' => $photos ?: null,
        ]);
    }

    /**
     * (2026-12-24) The photos a step sends: a "Send a message" step's ticked listing photos and its own; an AI reply's
     * (every one of the listing's, $all) and its own. A step copied to another listing sends that listing's photos.
     */
    public static function stepPhotos(array $d, ?FbmListing $l, int $uid, bool $all = false): array
    {
        $picks = $all ? ($l ? array_keys(array_values((array) $l->photos)) : []) : (array) ($d['listingPhotos'] ?? []);

        return FbMarketplace::replyPhotos($l, $picks, (array) ($d['images'] ?? []), $uid);
    }

    /** Does an "If ..." step's condition hold for the listing now? (No listing: no.) */
    public static function holds(array $d, ?FbmListing $l): bool
    {
        if (! $l) {
            return false;
        }
        $left = $l->left();
        $n = (int) ($d['n'] ?? 1);

        return match ($d['cond'] ?? 'none_left') {
            'left_atmost' => $l->status === 'sold' || ($left !== null && $left <= $n),
            'left_atleast' => $l->status !== 'sold' && ($left === null || $left >= $n),
            'sold' => $l->status === 'sold',
            'counted' => $l->stock !== null,
            default => $l->soldOut(),
        };
    }

    /** "{buyer_first_name|there}" and the listing's words in a written message. */
    public static function fill(string $text, FbmThread $t, ?FbmListing $l, array $c): string
    {
        $v = [
            'buyer_name' => (string) $t->buyerName,
            'buyer_first_name' => $t->firstName(),
            'title' => $l ? $l->title : (string) $t->listingTitle,
            'price' => $l ? $l->priceText() : '',
            'location' => $l ? (string) ($l->location ?: $c['location']) : (string) $c['location'],
            'link' => $l ? (string) $l->listingUrl : '',
            // (2026-12-24) the inventory ("" when it is not counted)
            'stock_left' => $l && $l->stock !== null ? (string) $l->left() : '',
            'stock' => $l && $l->stock !== null ? (string) $l->stock : '',
        ];

        return \App\Services\MailFlows\MailFlowSender::fill($text, $v);
    }

    private function move(FbmThread $t, ?string $stepId, Carbon $now): void
    {
        if ($stepId === null || $stepId === '') {
            $this->finish($t, 'done', 'Reached the end of the flow');

            return;
        }
        $ctx = (array) ($t->context ?? []);
        unset($ctx['answered']);
        $t->forceFill(['stepId' => $stepId, 'stepSince' => $now, 'nextAt' => $now, 'tries' => 0, 'runStatus' => 'active', 'context' => $ctx])->save();
    }

    private function finish(FbmThread $t, string $status, string $outcome): void
    {
        $t->forceFill(['runStatus' => $status, 'outcome' => mb_substr($outcome, 0, 200), 'nextAt' => null]);
        $t->note($outcome, $t->stepId);
        $t->save();
    }
}
