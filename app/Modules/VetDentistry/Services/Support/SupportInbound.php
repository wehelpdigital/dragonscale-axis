<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportSeen;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An email read from the support mailbox becomes a ticket, or joins its ticket:
 *
 *   1. "[VD-000123]" in the subject (the number rides in every subject we send);
 *   2. its In-Reply-To / References against the Message-IDs of the emails we keep;
 *   3. carefully: the same sender, the same subject (without Re:/Fwd:), a ticket that is not closed
 *      and had an email in the last few days (Settings: tickets.threadDays, default 7);
 *   4. else a new ticket.
 *
 * A customer's email reopens a solved or waiting ticket; an email to a closed ticket opens a
 * follow-up ticket that points to it. Emails from our own address, and the same Message-ID twice,
 * are skipped; a bounce joins its ticket as a note when its ticket can be found.
 */
final class SupportInbound
{
    /**
     * @param  array  $m  as ImapClientService::parseRaw gives it
     * @return array{result: string, ticketId: ?int}
     */
    public static function take(array $m): array
    {
        $uid = (string) ($m['uid'] ?? '');
        $validity = (string) ($m['uidValidity'] ?? '');
        $messageId = self::cleanId($m['messageId'] ?? null);
        $from = strtolower(trim((string) ($m['from'] ?? '')));
        $subject = trim((string) ($m['subject'] ?? ''));
        $out = ['result' => 'skipped', 'ticketId' => null];

        if ($uid !== '' && VdSupportSeen::where('uid', $uid)->where('uidValidity', $validity)->exists()) {
            return ['result' => 'seen', 'ticketId' => null];
        }

        // an email that fails here is not marked as read: it is tried again next minute
        if ($messageId && VdSupportMessage::active()->where('messageId', $messageId)->exists()) {
            $out = ['result' => 'duplicate', 'ticketId' => null];
        } elseif ($from === '' || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $out = ['result' => 'no_sender', 'ticketId' => null];
        } elseif (! empty($m['isBounce'])) {
            $out = self::bounce($m, $messageId);
        } elseif ($from === SupportSettings::address()) {
            $out = ['result' => 'ours', 'ticketId' => null];
        } else {
            $out = DB::transaction(fn () => self::file($m, $messageId, $from, $subject));
        }
        if ($uid !== '') {
            VdSupportSeen::query()->insertOrIgnore(['uid' => $uid, 'uidValidity' => $validity, 'messageId' => $messageId ? mb_substr($messageId, 0, 255) : null,
                'result' => $out['result'], 'seenAt' => Carbon::now('Asia/Manila')]);
        }

        return $out;
    }

    private static function file(array $m, ?string $messageId, string $from, string $subject): array
    {
        $now = Carbon::now('Asia/Manila');
        $at = self::date($m['date'] ?? null) ?? $now;
        $refs = self::refs($m);
        [$ticket, $how] = self::match($from, $subject, $refs);

        $result = 'reply';
        if ($ticket && $ticket->status === 'closed') {
            $old = $ticket;
            $ticket = SupportTickets::open(['subject' => $subject, 'customerEmail' => $from, 'customerName' => $m['fromName'] ?? null,
                'followUpOf' => $old->id, 'lastMessageAt' => $at]);
            VdSupportEvent::log($ticket->id, 'created', 'A new email to the closed ticket ' . $old->number . ': this follow-up ticket was opened.', ['followUpOf' => $old->id]);
            $result = 'ticket';
        } elseif (! $ticket) {
            $ticket = SupportTickets::open(['subject' => $subject, 'customerEmail' => $from, 'customerName' => $m['fromName'] ?? null, 'lastMessageAt' => $at]);
            VdSupportEvent::log($ticket->id, 'created', 'A new email from ' . $from . ' opened this ticket.');
            $result = 'ticket';
        }

        $text = SupportHtml::text($m['text'] ?? null, $m['html'] ?? null);
        $msg = VdSupportMessage::create([
            'ticketId' => $ticket->id, 'kind' => 'in', 'messageId' => $messageId ? mb_substr($messageId, 0, 255) : null,
            'inReplyTo' => ($irt = self::cleanId($m['inReplyTo'] ?? null)) ? mb_substr($irt, 0, 255) : null,
            'references' => isset($m['references']) ? mb_substr((string) $m['references'], 0, 60000) : null,
            'fromEmail' => $from, 'fromName' => mb_substr(trim((string) ($m['fromName'] ?? '')), 0, 190) ?: null,
            'toEmail' => SupportSettings::address() ?: null, 'subject' => mb_substr($subject, 0, 255),
            'bodyText' => $text, 'bodyHtml' => isset($m['html']) && trim((string) $m['html']) !== '' ? (string) $m['html'] : null,
            'at' => $at, 'uid' => ($m['uid'] ?? '') !== '' ? (string) $m['uid'] : null, 'uidValidity' => ($m['uidValidity'] ?? '') !== '' ? (string) $m['uidValidity'] : null,
            'delete_status' => 'active',
        ]);

        $changes = ['lastFrom' => 'customer', 'lastCustomerAt' => $at, 'unread' => true, 'messageCount' => (int) $ticket->messageCount + 1];
        if (! $ticket->lastMessageAt || $at->gt($ticket->lastMessageAt)) {
            $changes['lastMessageAt'] = $at;
        }
        if (! $ticket->customerName && ! empty($m['fromName'])) {
            $changes['customerName'] = mb_substr(trim((string) $m['fromName']), 0, 190);
        }
        $ticket->forceFill($changes)->save();
        if ($result === 'reply') {
            VdSupportEvent::log($ticket->id, 'received', 'A reply from ' . $from . ' (matched by ' . $how . ').', ['messageId' => $msg->id]);
            if (in_array($ticket->status, ['solved', 'waiting'], true)) {
                SupportTickets::setStatus($ticket, 'open', null, 'the customer wrote again');
            }
        }
        SupportTickets::forgetCounts();

        return ['result' => $result, 'ticketId' => $ticket->id];
    }

    /** @return array{0: ?VdSupportTicket, 1: string} the ticket and how it was found */
    public static function match(string $from, string $subject, array $refs): array
    {
        if ($number = SupportTickets::numberInSubject($subject)) {
            $t = VdSupportTicket::active()->where('number', $number)->first();
            if ($t) {
                return [$t, 'the number in the subject'];
            }
        }
        if ($refs) {
            $ticketId = VdSupportMessage::active()->whereIn('messageId', $refs)->orderByDesc('id')->value('ticketId');
            $t = $ticketId ? VdSupportTicket::active()->find($ticketId) : null;
            if ($t) {
                return [$t, 'the email it answers'];
            }
        }
        $plain = SupportTickets::plainSubject($subject);
        if (mb_strlen($plain) >= 4) {
            $days = max(1, min(30, (int) SupportSettings::get('tickets.threadDays', 7)));
            $since = Carbon::now('Asia/Manila')->subDays($days);
            $candidates = VdSupportTicket::active()->where('customerEmail', $from)->where('status', '!=', 'closed')
                ->where('lastMessageAt', '>=', $since)->orderByDesc('lastMessageAt')->limit(10)->get();
            foreach ($candidates as $t) {
                if (SupportTickets::plainSubject((string) $t->subject) === $plain) {
                    return [$t, 'the same sender and subject'];
                }
            }
        }

        return [null, ''];
    }

    private static function bounce(array $m, ?string $messageId): array
    {
        $words = (string) ($m['subject'] ?? '') . "\n" . SupportHtml::text($m['text'] ?? null, $m['html'] ?? null);
        $number = null;
        if (preg_match('/\[\s*(' . preg_quote(strtoupper((string) config('vetdentistry.ticket_prefix', 'VD')), '/') . ')-(\d{1,12})\s*\]/i', $words, $x)) {
            $number = VdSupportTicket::numberFor((int) $x[2]);
        }
        $t = $number ? VdSupportTicket::active()->where('number', $number)->first() : null;
        if (! $t) {
            return ['result' => 'bounce', 'ticketId' => null];
        }
        VdSupportMessage::create(['ticketId' => $t->id, 'kind' => 'note', 'messageId' => $messageId ? mb_substr($messageId, 0, 255) : null,
            'fromEmail' => strtolower((string) ($m['from'] ?? '')), 'subject' => mb_substr((string) ($m['subject'] ?? ''), 0, 255),
            'bodyText' => "Our email could not be delivered (the mail server sent it back):\n\n" . mb_substr(SupportHtml::text($m['text'] ?? null, $m['html'] ?? null), 0, 4000),
            'at' => self::date($m['date'] ?? null) ?? Carbon::now('Asia/Manila'), 'delete_status' => 'active']);
        VdSupportEvent::log($t->id, 'bounce', 'Our last email to ' . $t->customerEmail . ' came back undelivered.');

        return ['result' => 'bounce', 'ticketId' => $t->id];
    }

    /** The Message-IDs it answers (In-Reply-To first, then References), without <>. */
    public static function refs(array $m): array
    {
        $out = [];
        if ($irt = self::cleanId($m['inReplyTo'] ?? null)) {
            $out[] = $irt;
        }
        if (preg_match_all('/<([^<>\s]+)>/', (string) ($m['references'] ?? ''), $x)) {
            foreach (array_reverse($x[1]) as $id) {
                $out[] = $id;
            }
        } elseif (trim((string) ($m['references'] ?? '')) !== '') {
            foreach (preg_split('/\s+/', trim((string) $m['references'])) as $id) {
                if ($id = self::cleanId($id)) {
                    $out[] = $id;
                }
            }
        }

        return array_values(array_unique(array_slice($out, 0, 50)));
    }

    public static function cleanId(?string $id): ?string
    {
        $id = trim((string) $id, " \t\r\n<>");

        return $id !== '' && str_contains($id, '@') ? $id : null;
    }

    private static function date(?string $date): ?Carbon
    {
        if (! $date) {
            return null;
        }
        try {
            $d = Carbon::parse($date, 'Asia/Manila');

            return $d->gt(Carbon::now('Asia/Manila')->addDay()) ? null : $d;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
