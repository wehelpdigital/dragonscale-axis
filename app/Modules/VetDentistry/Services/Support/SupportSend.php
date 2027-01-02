<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportAction;
use App\Modules\VetDentistry\Models\VdSupportDraft;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use App\Modules\VetDentistry\Services\WordPress\WpError;
use Carbon\Carbon;

/**
 * Replies: saved as drafts, sent only when a person presses Approve, and never twice.
 *
 * approve(): the ticked changes run first (a failed one stops the email, so the reply never says
 * something was done that was not); then the draft is marked "sending" by an update only one request
 * can win, BEFORE the SMTP call; {password_link} is made by the course site only now; then sent with
 * the ticket number in the subject and In-Reply-To / References of the thread. A clear refusal is
 * "failed" (try again); no clear answer is "unknown": look in the mailbox's Sent folder, then "It went"
 * or "Send again". The stored copy never keeps the password link itself.
 */
final class SupportSend
{
    public const STALE_SENDING_MINUTES = 10;

    /** A person's words into the ticket's draft (a new draft when there is none to change). */
    public static function saveDraft(VdSupportTicket $t, User $by, array $in): VdSupportDraft
    {
        $d = ! empty($in['draftId'])
            ? VdSupportDraft::active()->where('ticketId', $t->id)->whereIn('status', ['draft', 'failed'])->find((int) $in['draftId'])
            : null;
        $d ??= VdSupportDraft::active()->where('ticketId', $t->id)->whereIn('status', ['draft', 'failed'])->orderByDesc('id')->first();
        $values = ['subject' => mb_substr(trim((string) ($in['subject'] ?? '')), 0, 255) ?: SupportTickets::outSubject($t, null, self::isReply($t)),
            'body' => (string) ($in['body'] ?? ''), 'cc' => self::cc($in['cc'] ?? []) ?: null];
        if ($d) {
            $d->forceFill($values)->save();
        } else {
            $d = VdSupportDraft::create($values + ['ticketId' => $t->id, 'source' => 'agent', 'status' => 'draft', 'createdBy' => $by->id, 'delete_status' => 'active']);
        }

        return $d;
    }

    /**
     * @param  array{actionIds?: int[], statusAfter?: string, confirmed?: bool, again?: bool}  $opts
     * @return array{ok: bool, message: string, needsConfirm?: bool, unknown?: string[], notes?: string[]}
     */
    public static function approve(VdSupportTicket $t, VdSupportDraft $d, User $by, array $opts = []): array
    {
        $again = ! empty($opts['again']);
        $startable = $again ? ['draft', 'failed', 'unknown'] : ['draft', 'failed'];
        if (! in_array($d->status, $startable, true)) {
            return ['ok' => false, 'message' => match ($d->status) {
                'sent' => 'This reply was sent already.',
                'sending' => 'This reply is being sent right now.',
                'unknown' => 'It is not clear whether this reply went. Look in the mailbox\'s Sent folder first, then press "It went" or "Send it again".',
                default => 'This draft was thrown away.',
            }];
        }
        if (trim((string) $d->body) === '') {
            return ['ok' => false, 'message' => 'Write the reply first.'];
        }
        if (! SupportMail::canSend()) {
            return ['ok' => false, 'message' => 'Set up the support mailbox\'s sending (SMTP) in Email support > Settings first.'];
        }
        $to = strtolower((string) $t->customerEmail);
        if (! filter_var($to, FILTER_VALIDATE_EMAIL) || $to === SupportSettings::address()) {
            return ['ok' => false, 'message' => 'This ticket has no customer address to send to.'];
        }

        $check = self::merged($t, $d, $by);
        if ($check['unknown'] && empty($opts['confirmed'])) {
            return ['ok' => false, 'needsConfirm' => true, 'unknown' => $check['unknown'], 'notes' => $check['notes'],
                'message' => 'The reply has merge fields DS AXIS does not know: ' . implode(', ', $check['unknown']) . '. They would be sent as written.'];
        }

        // the ticked changes first; the status change after the email
        $ids = array_values(array_filter(array_map('intval', (array) ($opts['actionIds'] ?? []))));
        $later = [];
        if ($ids) {
            $actions = VdSupportAction::active()->where('ticketId', $t->id)->whereIn('id', $ids)->whereIn('status', ['proposed', 'failed'])->orderBy('id')->get();
            foreach ($actions as $a) {
                if ($a->kind === 'set_status') {
                    $later[] = $a;
                    continue;
                }
                $a = SupportActions::run($a, $by);
                if ($a->status !== 'done') {
                    return ['ok' => false, 'message' => 'The reply was not sent, because "' . $a->label . '" did not work: ' . $a->error . ' Try that change again, or untick it and send.'];
                }
            }
        }
        $d->refresh();
        $check = self::merged($t, $d, $by);

        // mark it sending before anything goes out: only one request can win this
        $now = Carbon::now('Asia/Manila');
        $won = VdSupportDraft::whereKey($d->id)->where('delete_status', 'active')->whereIn('status', $startable)->update([
            'status' => 'sending', 'sendingAt' => $now, 'approvedBy' => $by->id, 'approvedAt' => $now, 'error' => null,
            'attempts' => (int) $d->attempts + 1, 'statusAfter' => self::statusAfter($opts['statusAfter'] ?? null), 'updated_at' => $now,
        ]);
        if (! $won) {
            return ['ok' => false, 'message' => 'This reply is being sent already, or was sent.'];
        }
        $d->refresh();
        VdSupportEvent::log($t->id, 'approved', $by->name . ' approved the reply' . ($d->source === 'ai' ? ' the AI wrote' : '') . ($again ? ' (sent again)' : '') . '.', ['draftId' => $d->id], $by->id);

        $body = $check['text'];
        $kept = $body;
        if (str_contains($body, SupportMerge::PASSWORD)) {
            try {
                $link = SupportCourse::passwordLink($to);
            } catch (WpError $e) {
                return self::fail($t, $d, 'failed', 'The password link could not be made by the course site: ' . $e->getMessage() . ' Nothing was sent.', $by);
            }
            $body = str_replace(SupportMerge::PASSWORD, $link['url'], $body);
            $kept = str_replace(SupportMerge::PASSWORD, '[a link to set a new password, made ' . $now->format('Y-m-d H:i') . ', works ' . $link['expires_hours'] . ' hours]', $kept);
        }
        $subject = SupportTickets::outSubject($t, $check['subject'], self::isReply($t));
        $signature = SupportMerge::render((string) SupportSettings::get('mail.signature', ''), $t, $by)['text'];
        $quote = self::quote($t);
        $refs = SupportTickets::threadRefs($t);

        try {
            $r = SupportMail::sender()->send($to, (string) ($t->customerName ?? ''), $subject, SupportHtml::reply($body, $signature, $quote),
                $refs['inReplyTo'], $refs['references'], (array) ($d->cc ?? []));
        } catch (\Throwable $e) {
            return self::fail($t, $d, 'unknown', 'Sending stopped without a clear answer (' . mb_substr($e->getMessage(), 0, 200) . ').', $by);
        }
        if (empty($r['success'])) {
            $why = (string) ($r['error'] ?? 'The mail server said no.');
            $unclear = (bool) preg_match('/timed?\s?out|\bDATA\b|connection (was )?(closed|reset|lost)|broken pipe/i', $why);

            return self::fail($t, $d, $unclear ? 'unknown' : 'failed', 'The mail server: ' . mb_substr($why, 0, 300), $by);
        }

        $sentId = SupportInbound::cleanId($r['messageId'] ?? null);
        $msg = VdSupportMessage::create([
            'ticketId' => $t->id, 'kind' => 'out', 'messageId' => $sentId ? mb_substr($sentId, 0, 255) : null,
            'inReplyTo' => $refs['inReplyTo'] ? mb_substr($refs['inReplyTo'], 0, 255) : null,
            'references' => $refs['references'] ? implode(' ', array_map(fn ($x) => '<' . $x . '>', $refs['references'])) : null,
            'fromEmail' => SupportSettings::address() ?: null, 'fromName' => SupportSettings::fromName(), 'toEmail' => $to,
            'cc' => $d->cc ?: null, 'subject' => $subject, 'bodyText' => $kept . (trim($signature) !== '' ? "\n\n" . $signature : ''),
            'bodyHtml' => SupportHtml::reply($kept, $signature, null), 'at' => Carbon::now('Asia/Manila'), 'draftId' => $d->id,
            'usersId' => $by->id, 'approvedBy' => $by->id, 'approvedAt' => $now, 'delete_status' => 'active',
        ]);
        $d->forceFill(['status' => 'sent', 'sentAt' => Carbon::now('Asia/Manila'), 'sentMessageId' => $msg->id, 'error' => null])->save();
        $t->forceFill(['lastFrom' => 'agent', 'lastAgentAt' => Carbon::now('Asia/Manila'), 'lastMessageAt' => Carbon::now('Asia/Manila'),
            'messageCount' => (int) $t->messageCount + 1, 'unread' => false, 'assigneeId' => $t->assigneeId ?: $by->id])->save();
        VdSupportEvent::log($t->id, 'sent', 'Sent to ' . $to . ' (' . $subject . ').', ['draftId' => $d->id, 'messageId' => $msg->id], $by->id);
        SupportTickets::setStatus($t, $d->statusAfter ?: 'waiting', $by->id, 'after the reply');
        foreach ($later as $a) {
            SupportActions::run($a, $by);
        }
        // the AI's other proposals for this draft that nobody ticked stay proposed; a new email starts a new draft
        SupportTickets::forgetCounts();

        return ['ok' => true, 'message' => 'Sent to ' . $to . '.'];
    }

    public static function discard(VdSupportTicket $t, VdSupportDraft $d, User $by): bool
    {
        $won = VdSupportDraft::whereKey($d->id)->whereIn('status', ['draft', 'failed'])->update(['status' => 'discarded', 'updated_at' => Carbon::now('Asia/Manila')]);
        if ($won) {
            VdSupportAction::where('draftId', $d->id)->where('status', 'proposed')->update(['status' => 'rejected', 'error' => 'The draft was thrown away.']);
            VdSupportEvent::log($t->id, 'discarded', $by->name . ' threw away the ' . ($d->source === 'ai' ? 'AI\'s ' : '') . 'draft.', ['draftId' => $d->id], $by->id);
        }

        return (bool) $won;
    }

    /** "It went": a person found an unknown one in the Sent folder. */
    public static function markSent(VdSupportTicket $t, VdSupportDraft $d, User $by): bool
    {
        $won = VdSupportDraft::whereKey($d->id)->where('status', 'unknown')->update(['status' => 'sent', 'sentAt' => Carbon::now('Asia/Manila'), 'updated_at' => Carbon::now('Asia/Manila')]);
        if ($won) {
            VdSupportMessage::create(['ticketId' => $t->id, 'kind' => 'out', 'fromEmail' => SupportSettings::address() ?: null, 'toEmail' => $t->customerEmail,
                'subject' => SupportTickets::outSubject($t, $d->subject, self::isReply($t)), 'bodyText' => (string) $d->body, 'at' => $d->sendingAt ?? Carbon::now('Asia/Manila'),
                'draftId' => $d->id, 'usersId' => $by->id, 'approvedBy' => $d->approvedBy, 'approvedAt' => $d->approvedAt, 'delete_status' => 'active']);
            $t->forceFill(['lastFrom' => 'agent', 'lastAgentAt' => Carbon::now('Asia/Manila'), 'messageCount' => (int) $t->messageCount + 1])->save();
            VdSupportEvent::log($t->id, 'sent', $by->name . ' checked the Sent folder: the reply went.', ['draftId' => $d->id], $by->id);
            SupportTickets::setStatus($t, $d->statusAfter ?: 'waiting', $by->id, 'after the reply');
        }

        return (bool) $won;
    }

    /** Sends cut off mid-way (the server stopped): "unknown", never sent again by themselves. */
    public static function staleSending(Carbon $now): int
    {
        $n = 0;
        foreach (VdSupportDraft::where('status', 'sending')->where('sendingAt', '<', $now->copy()->subMinutes(self::STALE_SENDING_MINUTES))->get() as $d) {
            $d->forceFill(['status' => 'unknown', 'error' => 'Sending stopped half way. Look in the mailbox\'s Sent folder before sending again.'])->save();
            VdSupportEvent::log($d->ticketId, 'send_unknown', 'Sending stopped half way: look in the Sent folder before sending again.', ['draftId' => $d->id]);
            $n++;
        }
        foreach (VdSupportAction::where('status', 'running')->where('updated_at', '<', $now->copy()->subMinutes(self::STALE_SENDING_MINUTES))->get() as $a) {
            $a->forceFill(['status' => 'unknown', 'error' => 'It stopped half way: look in Keap or on the course site before trying again.'])->save();
            $n++;
        }

        return $n;
    }

    /** The draft's words and subject with the merge fields filled ({password_link} stays). */
    public static function merged(VdSupportTicket $t, VdSupportDraft $d, ?User $by): array
    {
        $body = SupportMerge::render((string) $d->body, $t, $by);
        $subject = SupportMerge::render((string) ($d->subject ?? ''), $t, $by);

        return ['text' => $body['text'], 'subject' => $subject['text'], 'unknown' => array_values(array_unique(array_merge($body['unknown'], $subject['unknown']))),
            'empty' => array_values(array_unique(array_merge($body['empty'], $subject['empty']))), 'notes' => array_values(array_unique(array_merge($body['notes'], $subject['notes'])))];
    }

    private static function fail(VdSupportTicket $t, VdSupportDraft $d, string $status, string $why, User $by): array
    {
        $d->forceFill(['status' => $status, 'error' => mb_substr($why, 0, 1000)])->save();
        VdSupportEvent::log($t->id, $status === 'unknown' ? 'send_unknown' : 'send_failed',
            ($status === 'unknown' ? 'Not sure the reply went: ' : 'The reply was not sent: ') . $why, ['draftId' => $d->id], $by->id);

        return ['ok' => false, 'message' => $status === 'unknown' ? $why . ' Look in the mailbox\'s Sent folder before sending again.' : $why];
    }

    private static function quote(VdSupportTicket $t): ?array
    {
        $m = VdSupportMessage::active()->where('ticketId', $t->id)->where('kind', 'in')->orderByDesc('id')->first();
        if (! $m) {
            return null;
        }

        return ['intro' => 'On ' . optional($m->at ?? $m->created_at)->format('M j, Y g:i A') . ', ' . ($m->fromName ?: $m->fromEmail) . ' wrote:',
            'text' => SupportHtml::text($m->bodyText, $m->bodyHtml)];
    }

    private static function isReply(VdSupportTicket $t): bool
    {
        return VdSupportMessage::active()->where('ticketId', $t->id)->whereIn('kind', ['in', 'out'])->exists();
    }

    private static function statusAfter($s): string
    {
        $s = (string) $s;

        return in_array($s, ['open', 'waiting', 'solved', 'closed'], true) ? $s : 'waiting';
    }

    /** @return string[] */
    public static function cc($list): array
    {
        $list = is_array($list) ? $list : preg_split('/[\s,;]+/', (string) $list);

        return array_values(array_unique(array_filter(array_map(fn ($e) => strtolower(trim((string) $e)), $list), fn ($e) => (bool) filter_var($e, FILTER_VALIDATE_EMAIL))));
    }
}
