<?php

namespace App\Services\Linkedin\Flows;

use App\Models\LinkedinActivity;
use App\Models\LinkedinAgentTask;
use App\Models\LinkedinFlowAction;
use App\Models\LinkedinFlowRun;
use App\Models\LinkedinProspect;
use App\Models\LinkedinSetting;
use App\Services\Linkedin\LinkedinResults;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * What the extension reports for a flow's step (LinkedinResults hands over every task whose
 * payload carries flowActionId, and the flows' reply checks, flowReplies). Settles the
 * linkedin_flow_actions row, keeps what was learned on the person's run (their post, that a
 * request went out, the conversation), logs the same activity rows the campaigns do (so the
 * daily limits count flow steps too) and wakes the person.
 *
 * Never twice: a write whose answer was lost (write_unknown, no answer, timeout, the extension
 * failed mid-way) is settled as "unknown" (most likely done) and never handed out again. Only
 * LinkedIn's clear refusals are tried again (at most MAX_RETRIES), and pauses (signed out,
 * security check, too many requests) put the step back as it was.
 */
class LinkedinFlowResults
{
    /** Codes after which a write may well have gone through. */
    public const UNCLEAR = ['write_unknown', 'no_answer', 'timeout', 'extension_error', 'not_loaded', 'no_tab'];

    private Carbon $now;

    public function __construct(private LinkedinSetting $s, ?Carbon $now = null)
    {
        $this->now = $now ?? LinkedinSetting::now();
    }

    public static function handles(LinkedinAgentTask $task): bool
    {
        $p = $task->payload ?? [];

        return ! empty($p['flowActionId']) || ! empty($p['flowReplies']);
    }

    // ------------------------------------------------------------------

    public function done(LinkedinAgentTask $task, array $r): void
    {
        $p = $task->payload ?? [];
        if (! empty($p['flowReplies'])) {
            $this->replies($r);

            return;
        }
        $a = $this->leased($task);
        if (! $a) {
            return;
        }
        $run = LinkedinFlowRun::find($a->runId);
        $engine = new LinkedinFlowEngine($this->s, $this->now);
        $node = ['id' => $a->nodeId, 'kind' => $run?->currentKind];
        switch ($a->kind) {
            case 'find_post':
                $post = $this->pickPost((array) ($r['items'] ?? []), (int) ($a->note ?: 14));
                if ($run && $post) {
                    $run->fill(['postUrn' => $post['activityUrn'], 'postText' => $post['text'], 'postAt' => $post['at']]);
                    $run->save();
                }
                $this->settle($a, 'done', $post ? 'Found their post from ' . $post['at']->format('M j') : 'No recent post');
                if ($run) {
                    $engine->event($run, $post ? 'done' : 'wait', $post ? 'Found their recent post (' . $post['at']->format('M j') . ')' : 'No recent post of theirs yet', $post ? ['text' => Str::limit($post['text'], 300)] : [], $node);
                }
                break;
            case 'view_profile':
                $this->settle($a, 'done');
                LinkedinActivity::log($this->s->usersId, 'profile_viewed', 'Viewed ' . ($run->name ?? 'a profile') . '\'s profile (LinkedIn flow)', $this->links($run));
                if ($run && ! empty($r['connected']) && ! $run->connectedAt) {
                    $run->connectedAt = $this->now;
                    $run->save();
                }
                $run && $engine->event($run, 'done', 'Viewed their profile', [], $node);
                break;
            case 'follow':
                $already = ($r['skipped'] ?? null) === 'already';
                $this->settle($a, 'done', $already ? 'Already following' : null);
                if (! $already) {
                    LinkedinActivity::log($this->s->usersId, 'profile_followed', 'Followed ' . ($run->name ?? 'someone') . ' (LinkedIn flow)', $this->links($run));
                }
                $run && $engine->event($run, 'done', $already ? 'You were already following them' : 'Followed them', [], $node);
                break;
            case 'like_post':
                $already = ($r['skipped'] ?? null) === 'already';
                $this->settle($a, 'done', $already ? 'Already liked' : null);
                if (! $already) {
                    LinkedinActivity::log($this->s->usersId, 'post_liked', 'Liked ' . ($run->name ?? 'someone') . '\'s post (LinkedIn flow)', $this->links($run));
                }
                $run && $engine->event($run, 'done', $already ? 'You had liked their post already' : 'Liked their post', [], $node);
                break;
            case 'connect':
                $withNote = trim((string) $a->text) !== '' && empty($r['withoutNote']);
                $fromPage = ($r['via'] ?? '') === 'page';
                $this->settle($a, 'done', $withNote ? null : 'Sent without a note');
                // (Extension 1.6.0 may send it from their profile page, where LinkedIn sometimes sends it at once, without the note.)
                $this->invited($run, $withNote ? $a->text : null, LinkedinResults::str($r['invitationId'] ?? null, 120),
                    $withNote ? ($fromPage ? 'Sent from their profile page' : null) : 'Sent without a note' . ($fromPage ? ', from their profile page' : ''));
                LinkedinActivity::log($this->s->usersId, 'invite_sent', 'Connect request sent to ' . ($run->name ?? 'someone') . ' (LinkedIn flow' . ($fromPage ? ', from their profile page)' : ')'),
                    $this->links($run), ['withNote' => $withNote, 'via' => $fromPage ? 'page' : 'request', 'flow' => true]);
                $run && $engine->event($run, 'done', 'Connect request sent' . ($withNote ? ' with a note' : ' (no note)'), $withNote ? ['text' => $a->text] : [], $node);
                break;
            case 'withdraw':
                $this->settle($a, 'done');
                $p = $run && $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
                $p?->update(['status' => 'withdrawn', 'statusNote' => 'Withdrawn by a LinkedIn flow', 'lockedUntil' => null]);
                LinkedinActivity::log($this->s->usersId, 'invite_withdrawn', 'Connect request to ' . ($run->name ?? 'someone') . ' withdrawn (LinkedIn flow)', $this->links($run));
                $run && $engine->event($run, 'done', 'Connect request withdrawn', [], $node);
                break;
            case 'message':
            case 'ai_reply':
                if (($r['skipped'] ?? null) === 'replied') {
                    $this->settle($a, 'cancelled', 'They had replied; not sent');
                    if ($run) {
                        $engine->onReply($run, (string) ($r['replyText'] ?? ''), LinkedinResults::time($r['replyAt'] ?? null), LinkedinResults::str($r['conversationUrn'] ?? null, 255));
                    }
                    break;
                }
                $this->settle($a, 'done');
                $this->sent($run, $a, LinkedinResults::str($r['conversationUrn'] ?? null, 255));
                $run && $engine->event($run, 'sent', ($a->kind === 'ai_reply' ? 'AI reply sent' : 'Message sent'), ['text' => $a->text], $node);
                break;
        }
        $this->wake($run);
    }

    public function failed(LinkedinAgentTask $task, string $code, string $message): void
    {
        $p = $task->payload ?? [];
        if (! empty($p['flowReplies'])) {
            return;
        }
        $a = $this->leased($task);
        if (! $a) {
            return;
        }
        $run = LinkedinFlowRun::find($a->runId);
        $engine = new LinkedinFlowEngine($this->s, $this->now);
        $node = ['id' => $a->nodeId, 'kind' => $run?->currentKind];
        $say = fn (string $type, string $text) => $run ? $engine->event($run, $type, $text, ['code' => $code], $node) : null;

        if (in_array($code, self::UNCLEAR, true) && $a->isWrite()) {
            // May have gone out: never again.
            $this->settle($a, 'unknown', 'LinkedIn\'s answer was lost; it most likely went through. Check on LinkedIn.', $message);
            if ($a->kind === 'connect') {
                $this->invited($run, null, null);
            } elseif (in_array($a->kind, ['message', 'ai_reply'], true)) {
                $this->sent($run, $a, null);
            }
            $say('done', LinkedinFlowAction::KINDS[$a->kind] . ': LinkedIn\'s answer was lost, so it most likely went out. It will not be sent again; check on LinkedIn.');
            $this->s->agentState = 'ok';
            $this->s->agentMessage = null;
            $this->wake($run);

            return;
        }
        switch ($a->kind . ':' . $code) {
            case 'connect:already_connected':
            case 'withdraw:already_connected':
                $this->settle($a, $a->kind === 'connect' ? 'skipped' : 'done', 'Already a connection');
                if ($run && ! $run->connectedAt) {
                    $run->connectedAt = $this->now;
                    $run->save();
                }
                // A request being taken back that they had accepted: the acceptance is marked (as the campaigns did).
                $p = $a->kind === 'withdraw' && $run && $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
                if ($p && in_array($p->status, ['invited', 'withdrawn'], true)) {
                    $p->update(['status' => 'connected', 'connectedAt' => $this->now, 'statusNote' => null, 'lockedUntil' => null]);
                    LinkedinActivity::log($this->s->usersId, 'invite_accepted', $p->displayName() . ' accepted your connect request', $this->links($run));
                }
                $say('done', 'They are a connection already');
                break;
            case 'connect:already_invited':
                $this->settle($a, 'done', 'A request was already pending');
                $this->invited($run, null, null);
                $say('done', 'A connect request to them was already pending');
                break;
            case 'connect:note_not_allowed':
                // LinkedIn takes no note now: without one (as the campaigns do), and no notes for a week.
                $this->s->notesBlockedUntil = $this->now->copy()->addDays(7);
                $a->update(['status' => 'ready', 'text' => null, 'taskId' => null, 'leasedAt' => null, 'note' => 'LinkedIn did not accept a note; sending without one', 'lastError' => Str::limit($message, 480, '')]);
                $say('notice', 'LinkedIn did not accept the note, so the request goes without one.');
                break;
            case 'connect:invite_limit':
                $this->s->invitesPausedUntil = $this->now->copy()->addDays(3);
                $a->update(['status' => 'ready', 'taskId' => null, 'leasedAt' => null, 'lastError' => Str::limit($message, 480, '')]);
                LinkedinActivity::log($this->s->usersId, 'paused', 'LinkedIn\'s weekly connect-request limit was reached; requests resume in three days.', [], ['code' => $code]);
                break;
            case 'connect:not_found':
            case 'connect:cannot_invite':
            case 'message:not_connected':
            case 'ai_reply:not_connected':
            case 'message:not_found':
            case 'ai_reply:not_found':
            case 'follow:not_found':
            case 'follow:cannot_follow':
            case 'like_post:not_found':
            case 'like_post:cannot_like':
            case 'view_profile:not_found':
            case 'find_post:not_found':
            case 'withdraw:not_found':
                $this->settle($a, $a->kind === 'withdraw' ? 'done' : 'skipped', Str::limit($message, 250, ''), $message);
                $say('skipped', LinkedinFlowAction::KINDS[$a->kind] . ': ' . Str::limit($message, 200));
                break;
            default:
                $attempts = (int) $a->attempts + 1;
                if ($a->kind === 'find_post' || $attempts < LinkedinFlows::MAX_RETRIES) {
                    // Tried again later (a read: next time it is due; reading posts is never given up for a person).
                    $a->update(['status' => $a->kind === 'find_post' && $attempts >= LinkedinFlows::MAX_RETRIES ? 'done' : 'ready', 'attempts' => $attempts, 'taskId' => null, 'leasedAt' => null,
                        'dueAt' => $this->now->copy()->addMinutes(20 * $attempts), 'lastError' => Str::limit($message, 480, ''), 'doneAt' => $attempts >= LinkedinFlows::MAX_RETRIES ? $this->now : null]);
                } else {
                    $this->settle($a, 'failed', null, $message);
                    $say('error', LinkedinFlowAction::KINDS[$a->kind] . ' failed ' . LinkedinFlows::MAX_RETRIES . ' times: ' . Str::limit($message, 200));
                }
        }
        $this->wake($run);
    }

    /** Signed out, a security check, too many requests: the step goes back as it was (not counted as a try). */
    public function paused(LinkedinAgentTask $task): void
    {
        $a = $this->leased($task);
        $a?->update(['status' => 'ready', 'taskId' => null, 'leasedAt' => null]);
    }

    /** No word back from the extension for an hour (see LinkedinFlowEngine::settleLost). */
    public function lost(LinkedinFlowAction $a): void
    {
        if ($a->status !== 'leased') {
            return;
        }
        if (! $a->isWrite()) {
            $a->update(['status' => 'ready', 'taskId' => null, 'leasedAt' => null, 'attempts' => (int) $a->attempts + 1]);

            return;
        }
        $run = LinkedinFlowRun::find($a->runId);
        $this->settle($a, 'unknown', 'The extension never said how it went; it may have gone out. Not sent again: check on LinkedIn.');
        if ($a->kind === 'connect') {
            $this->invited($run, null, null);
        } elseif (in_array($a->kind, ['message', 'ai_reply'], true)) {
            $this->sent($run, $a, null);
        }
        $this->wake($run);
    }

    /**
     * The newest connections (check_connections): flow people among them are marked connected.
     * Returns how many of them had a connect request waiting and are not in Prospects (those
     * are counted there), for "Check who accepted".
     */
    public function connections(array $items): int
    {
        $ids = [];
        $publics = [];
        $at = [];
        foreach ($items as $item) {
            $id = LinkedinResults::profileId($item['profileId'] ?? null);
            $pub = LinkedinResults::str($item['publicId'] ?? null, 120);
            $when = LinkedinResults::time($item['connectedAt'] ?? null);
            if ($id) {
                $ids[] = $id;
                $at[$id] = $when;
            }
            if ($pub) {
                $publics[] = $pub;
                $at['pub:' . $pub] = $when;
            }
        }
        if ($ids === [] && $publics === []) {
            return 0;
        }
        $runs = LinkedinFlowRun::where('usersId', $this->s->usersId)->whereNotNull('activeKey')->whereNull('connectedAt')
            ->where(fn ($q) => $q->whereIn('profileId', $ids ?: ['-'])->orWhereIn('publicId', $publics ?: ['-']))->get();
        $engine = new LinkedinFlowEngine($this->s, $this->now);
        $accepted = 0;
        foreach ($runs as $run) {
            if ($run->invitedAt && ! $run->prospectId) {
                $accepted++;
            }
            $engine->onConnected($run, $at[$run->profileId] ?? $at['pub:' . $run->publicId] ?? null);
        }

        return $accepted;
    }

    /** The flows' reply check: each person's newest reply after our last message. */
    private function replies(array $r): void
    {
        $engine = new LinkedinFlowEngine($this->s, $this->now);
        foreach ((array) ($r['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $run = LinkedinFlowRun::where('usersId', $this->s->usersId)->whereNotNull('activeKey')->find((int) ($item['prospectId'] ?? 0));
            if (! $run) {
                continue;
            }
            $conversation = LinkedinResults::str($item['conversationUrn'] ?? null, 255);
            if ($conversation && ! $run->conversationUrn) {
                $run->conversationUrn = $conversation;
                $run->save();
            }
            if (empty($item['replied'])) {
                continue;
            }
            $at = LinkedinResults::time($item['at'] ?? null) ?? $this->now;
            // Only a reply newer than the last one kept (and than our last message).
            if (($run->replyAt && $at->lte($run->replyAt)) || ($run->lastSentAt && $at->lt($run->lastSentAt->copy()->subMinute()))) {
                continue;
            }
            $texts = array_values(array_filter(array_map(fn ($t) => is_scalar($t) ? trim((string) $t) : '', (array) ($item['texts'] ?? [])), fn ($t) => $t !== ''));
            $text = $texts !== [] ? implode("\n", $texts) : (string) LinkedinResults::str($item['text'] ?? null, 5000);
            $engine->onReply($run, $text, $at, $conversation);
        }
    }

    // ------------------------------------------------------------------

    private function leased(LinkedinAgentTask $task): ?LinkedinFlowAction
    {
        $a = LinkedinFlowAction::where('usersId', $this->s->usersId)->find((int) (($task->payload ?? [])['flowActionId'] ?? 0));
        if (! $a || $a->status !== 'leased' || ((int) $a->taskId !== (int) $task->id)) {
            return null;
        }

        return $a;
    }

    private function settle(LinkedinFlowAction $a, string $status, ?string $note = null, ?string $error = null): void
    {
        $a->update(array_filter([
            'status' => $status,
            'doneAt' => $this->now,
            'note' => $note !== null ? Str::limit($note, 250, '') : null,
            'lastError' => $error !== null ? Str::limit($error, 480, '') : null,
        ], fn ($v) => $v !== null));
    }

    private function wake(?LinkedinFlowRun $run): void
    {
        if ($run && $run->status === 'active') {
            $run->nextAt = $this->now;
            $run->save();
        }
    }

    private function links(?LinkedinFlowRun $run): array
    {
        if (! $run || ! $run->prospectId) {
            return [];
        }
        $p = LinkedinProspect::find($run->prospectId);

        return $p ? ['campaignId' => $p->campaignId, 'prospectId' => $p->id] : [];
    }

    /** A connect request went out (or may have): kept on the run and on their Prospects row (a search flow's people). */
    private function invited(?LinkedinFlowRun $run, ?string $note, ?string $invitationId, ?string $how = null): void
    {
        if (! $run) {
            return;
        }
        $run->invitedAt ??= $this->now;
        $run->save();
        $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
        if ($p && in_array($p->status, ['new', 'skipped', 'failed'], true)) {
            $p->update(['status' => 'invited', 'invitedAt' => $this->now, 'inviteNote' => $note, 'invitationId' => $invitationId, 'lockedUntil' => null]
                + ($how !== null ? ['statusNote' => $how] : []));
        }
    }

    /** A message went out (or may have): the conversation goes on from here. */
    private function sent(?LinkedinFlowRun $run, LinkedinFlowAction $a, ?string $conversationUrn): void
    {
        if (! $run) {
            return;
        }
        $run->fill(['lastSentAt' => $this->now, 'sentCount' => (int) $run->sentCount + 1, 'conversationUrn' => $conversationUrn ?: $run->conversationUrn]);
        $run->save();
        $p = $run->prospectId ? LinkedinProspect::find($run->prospectId) : null;
        // A second message with no reply in between is a follow-up (as the campaigns counted it).
        $followup = $p && $a->kind === 'message' && $p->status === 'messaged' && $p->messagedAt && ! $p->followedUpAt;
        if ($p) {
            $p->update(array_filter([
                'status' => in_array($p->status, ['connected', 'new', 'invited'], true) ? 'messaged' : ($followup ? 'followed_up' : null),
                'messagedAt' => $p->messagedAt ? null : $this->now,
                'followedUpAt' => $followup ? $this->now : null,
                'messageText' => $p->messageText ? null : (string) $a->text,
                'conversationUrn' => $p->conversationUrn ?: $conversationUrn,
                'lockedUntil' => null,
            ], fn ($v) => $v !== null) + ['lockedUntil' => null]);
        }
        LinkedinActivity::log($this->s->usersId, $followup ? 'followup_sent' : 'message_sent', ($followup ? 'Follow-up sent to ' : ($a->kind === 'ai_reply' ? 'AI reply sent to ' : 'Message sent to ')) . ($run->name ?: 'someone') . ' (LinkedIn flow)', $this->links($run), ['flow' => true]);
    }

    /** Their newest original post within the look-back, from fetch_profile_posts items. */
    private function pickPost(array $items, int $lookbackDays): ?array
    {
        $since = $this->now->copy()->subDays(max(1, $lookbackDays));
        $best = null;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $urn = LinkedinResults::str($item['activityUrn'] ?? null, 120);
            $at = LinkedinResults::time($item['postedAt'] ?? null);
            if (! $urn || ! preg_match('/^urn:li:activity:\d+$/', $urn) || ! $at || $at->lt($since)) {
                continue;
            }
            if (! $best || $at->gt($best['at'])) {
                $best = ['activityUrn' => $urn, 'text' => (string) LinkedinResults::str($item['text'] ?? '', 5000), 'at' => $at];
            }
        }

        return $best;
    }
}
