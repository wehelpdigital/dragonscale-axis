<?php

namespace App\Services\Meetly;

use App\Models\MeetlyEvent;
use App\Models\MeetlySupportMessage;
use App\Models\MeetlySupportTicket;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Support tickets as threads (meetly_support_tickets + meetly_support_messages).
 *
 *   staffReply()     an answer from staff, written here (Meetly > Support) or in
 *                    Meetly's /admin → ticket.message to Meetly, which keeps a
 *                    copy, shows it on the customer's Help & support page and
 *                    e-mails them a link to it
 *   customerReply()  the customer answers from Meetly (POST /support/{number}/messages):
 *                    the ticket opens again
 *   setStatus()      open / answered / closed and the internal notes → ticket.status
 *                    when the status moved (internal notes never leave this app)
 *
 * The views below are what /api/meetly/v1/admin/tickets answers.
 */
class MeetlySupport
{
    public function __construct(private MeetlyCallbacks $callbacks) {}

    /** Whether this host has run the thread migration (2026_12_08). */
    public static function installed(): bool
    {
        try {
            return Schema::hasTable('meetly_support_messages');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Staff answer a ticket. $defer when Meetly made the request (it could be
     * waiting on us while the event goes to it).
     *
     * @return array{message: MeetlySupportMessage, event: ?MeetlyEvent}
     */
    public function staffReply(MeetlySupportTicket $ticket, string $body, string $name, ?string $email, ?int $by, string $via = 'axis', bool $defer = false): array
    {
        $now = MeetlyTime::now();
        $message = MeetlySupportMessage::create([
            'ticketId' => $ticket->id,
            'author' => MeetlySupportMessage::STAFF,
            'authorName' => self::short($name, 150) ?? 'LemonJuice support',
            'authorEmail' => self::short($email, 191),
            'body' => trim($body),
            'via' => $via,
            'createdBy' => $by ?: null,
            'delete_status' => 'active',
        ]);

        $changes = ['status' => MeetlySupportTicket::ANSWERED, 'answeredAt' => $ticket->answeredAt ?? $now, 'closedAt' => null];
        if ($by) {
            $changes['handledBy'] = $by;
        }
        $ticket->update($changes);
        $ticket = $ticket->fresh();
        MeetlyBadges::forget();

        $event = $this->callbacks->emit('ticket.message', [
            'ref' => $ticket->ref,
            'ticketId' => $ticket->id,
            'number' => $ticket->number,
            'subject' => $ticket->subject,
            'name' => $ticket->name,
            'email' => $ticket->email,
            'category' => $ticket->category,
            'status' => $ticket->status,
            'firstMessage' => $ticket->message,
            'message' => [
                'id' => $message->id,
                'author' => MeetlySupportMessage::STAFF,
                'name' => self::firstName($message->authorName),
                'body' => $message->body,
                'createdAt' => MeetlyTime::iso($message->created_at),
            ],
        ], null, $ticket->ref, $defer, $by ?: null);

        if ($event) {
            $message->forceFill(['eventId' => $event->eventId])->save();
        }

        return ['message' => $message->fresh(), 'event' => $event];
    }

    /** The customer answers from Meetly's Help & support page. */
    public function customerReply(MeetlySupportTicket $ticket, string $body, ?string $name, ?string $email): MeetlySupportMessage
    {
        $message = MeetlySupportMessage::create([
            'ticketId' => $ticket->id,
            'author' => MeetlySupportMessage::CUSTOMER,
            'authorName' => self::short($name, 150) ?? $ticket->name,
            'authorEmail' => self::short($email, 191) ?? $ticket->email,
            'body' => trim($body),
            'via' => 'meetly',
            'delete_status' => 'active',
        ]);
        $ticket->update(['status' => MeetlySupportTicket::OPEN, 'closedAt' => null]);
        MeetlyBadges::forget();

        return $message;
    }

    /**
     * Status and internal notes. $notes is only written when $setNotes.
     * Meetly hears about a new status (ticket.status), never about the notes.
     */
    public function setStatus(MeetlySupportTicket $ticket, string $status, ?string $notes, bool $setNotes, ?int $by, bool $defer = false): ?MeetlyEvent
    {
        $before = $ticket->status;
        $now = MeetlyTime::now();
        $changes = [
            'status' => $status,
            'answeredAt' => $status === MeetlySupportTicket::ANSWERED && ! $ticket->answeredAt ? $now : $ticket->answeredAt,
            'closedAt' => $status === MeetlySupportTicket::CLOSED ? ($ticket->closedAt ?? $now) : null,
        ];
        if ($setNotes) {
            $changes['internalNotes'] = trim((string) $notes) ?: null;
        }
        if ($by) {
            $changes['handledBy'] = $by;
        }
        $ticket->update($changes);
        MeetlyBadges::forget();

        if ($before === $status) {
            return null;
        }

        return $this->callbacks->emit('ticket.status', [
            'ref' => $ticket->ref,
            'ticketId' => $ticket->id,
            'number' => $ticket->number,
            'status' => $status,
        ], null, $ticket->ref, $defer, $by ?: null);
    }

    /** The replies on a ticket, oldest first (none before the migration). */
    public static function messages(MeetlySupportTicket $ticket): Collection
    {
        if (! self::installed()) {
            return collect();
        }

        return MeetlySupportMessage::active()->where('ticketId', $ticket->id)->orderBy('id')->get();
    }

    /** A ticket in a list: {id, number, subject, name, email, ref, category, status, replies, lastActivityAt, createdAt}. */
    public static function listItem(MeetlySupportTicket $ticket, int $replies = 0, $lastActivityAt = null): array
    {
        return [
            'id' => $ticket->id,
            'number' => $ticket->number,
            'subject' => $ticket->subject,
            'name' => $ticket->name,
            'email' => $ticket->email,
            'ref' => $ticket->ref,
            'category' => $ticket->category,
            'status' => $ticket->status,
            'replies' => $replies,
            'lastActivityAt' => MeetlyTime::iso($lastActivityAt ?? $ticket->updated_at),
            'createdAt' => MeetlyTime::iso($ticket->created_at),
        ];
    }

    /** One ticket with everything staff see. */
    public static function ticketView(MeetlySupportTicket $ticket): array
    {
        $handler = $ticket->handledBy ? User::find($ticket->handledBy) : null;

        return [
            'id' => $ticket->id,
            'number' => $ticket->number,
            'subject' => $ticket->subject,
            'name' => $ticket->name,
            'email' => $ticket->email,
            'ref' => $ticket->ref,
            'category' => $ticket->category,
            'status' => $ticket->status,
            'message' => $ticket->message,
            'internalNotes' => $ticket->internalNotes,
            'createdAt' => MeetlyTime::iso($ticket->created_at),
            'answeredAt' => MeetlyTime::iso($ticket->answeredAt),
            'closedAt' => MeetlyTime::iso($ticket->closedAt),
            'handledBy' => $handler?->name,
        ];
    }

    /** {id, author, name, body, via, createdAt} */
    public static function messageView(MeetlySupportMessage $message): array
    {
        return [
            'id' => $message->id,
            'author' => $message->author,
            'name' => $message->authorName,
            'body' => $message->body,
            'via' => $message->via,
            'createdAt' => MeetlyTime::iso($message->created_at),
        ];
    }

    /** What the customer sees as the sender of a staff answer ("Ana" from "Ana Reyes"). */
    public static function firstName(?string $name): string
    {
        $first = trim(explode(' ', trim((string) $name))[0] ?? '');

        return $first !== '' ? $first : 'LemonJuice support';
    }

    private static function short($value, int $max): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
