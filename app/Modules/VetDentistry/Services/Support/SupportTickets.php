<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportDraft;
use App\Modules\VetDentistry\Models\VdSupportEvent;
use App\Modules\VetDentistry\Models\VdSupportMessage;
use App\Modules\VetDentistry\Models\VdSupportTicket;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** Tickets: their numbers, statuses, the list's filters and counts, and the sidebar's waiting number. */
final class SupportTickets
{
    private const WAITING_CACHE = 'vd.support.waiting';

    /**
     * New and open tickets whose last email is the customer's (the sidebar badge; cached ~30 s).
     */
    public static function waitingCount(): int
    {
        try {
            return (int) Cache::remember(self::WAITING_CACHE, 30, function () {
                if (! Schema::hasTable('vd_support_tickets')) {
                    return 0;
                }

                return VdSupportTicket::active()->whereIn('status', ['new', 'open'])->where('lastFrom', 'customer')->count();
            });
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function forgetCounts(): void
    {
        Cache::forget(self::WAITING_CACHE);
    }

    /** A new ticket, numbered from its id (PREFIX-000123). */
    public static function open(array $data, ?int $by = null): VdSupportTicket
    {
        $assignee = (int) SupportSettings::get('tickets.defaultAssignee', 0);
        $t = VdSupportTicket::create([
            'subject' => mb_substr(trim((string) ($data['subject'] ?? '')) ?: '(no subject)', 0, 255),
            'customerEmail' => strtolower(trim((string) $data['customerEmail'])),
            'customerName' => mb_substr(trim((string) ($data['customerName'] ?? '')), 0, 190) ?: null,
            'status' => $data['status'] ?? 'new', 'priority' => $data['priority'] ?? 'normal',
            'assigneeId' => $data['assigneeId'] ?? ($assignee > 0 && User::whereKey($assignee)->exists() ? $assignee : null),
            'tags' => [], 'lastFrom' => $data['lastFrom'] ?? 'customer', 'unread' => $data['unread'] ?? true,
            'lastMessageAt' => $data['lastMessageAt'] ?? Carbon::now('Asia/Manila'),
            'followUpOf' => $data['followUpOf'] ?? null, 'createdBy' => $by, 'delete_status' => 'active',
        ]);
        $t->forceFill(['number' => VdSupportTicket::numberFor((int) $t->id)])->save();
        self::forgetCounts();

        return $t;
    }

    /** The ticket a number names ("VD-000123", "vd-123", "123"), or null. */
    public static function byNumber(string $number): ?VdSupportTicket
    {
        if (! preg_match('/(\d{1,12})\s*$/', trim($number), $m)) {
            return null;
        }

        return VdSupportTicket::active()->where('number', VdSupportTicket::numberFor((int) $m[1]))->first();
    }

    /** The ticket number written in a subject as "[VD-000123]", or null. */
    public static function numberInSubject(string $subject): ?string
    {
        $prefix = preg_quote(strtoupper((string) config('vetdentistry.ticket_prefix', 'VD')), '/');
        if (preg_match('/\[\s*(' . $prefix . ')-(\d{1,12})\s*\]/i', $subject, $m)) {
            return VdSupportTicket::numberFor((int) $m[2]);
        }

        return null;
    }

    /** A subject without "Re:", "Fwd:", our number and extra spaces (to match a reply that lost its number). */
    public static function plainSubject(string $subject): string
    {
        $s = preg_replace('/\[\s*[A-Z]{1,10}-\d{1,12}\s*\]/i', ' ', $subject);
        do {
            $before = $s;
            $s = preg_replace('/^\s*(re|fw|fwd|aw|wg|sv|vs|antw|rif|r)\s*(\[\d+\])?\s*:\s*/iu', '', (string) $s);
        } while ($s !== $before);

        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $s)));
    }

    /** Our subject: the ticket's, with "Re: " for a reply and the number in it. */
    public static function outSubject(VdSupportTicket $t, ?string $subject = null, bool $reply = true): string
    {
        $subject = trim((string) ($subject ?? ''));
        if ($subject === '') {
            $base = trim((string) preg_replace('/\s*\[\s*[A-Z]{1,10}-\d{1,12}\s*\]\s*/i', ' ', (string) $t->subject));
            $subject = ($reply && ! preg_match('/^re\s*:/i', $base) ? 'Re: ' : '') . ($base !== '' ? $base : 'Your email');
        }
        if (stripos($subject, '[' . $t->number . ']') === false) {
            $subject = trim((string) preg_replace('/\s*\[\s*[A-Z]{1,10}-\d{1,12}\s*\]\s*/i', ' ', $subject)) . ' [' . $t->number . ']';
        }

        return mb_substr($subject, 0, 250);
    }

    /** The thread's Message-IDs, oldest first (for References), and the one to answer (In-Reply-To). */
    public static function threadRefs(VdSupportTicket $t): array
    {
        $ids = VdSupportMessage::active()->where('ticketId', $t->id)->whereIn('kind', ['in', 'out'])->whereNotNull('messageId')
            ->orderBy('id')->pluck('messageId')->filter()->values()->all();
        $last = VdSupportMessage::active()->where('ticketId', $t->id)->where('kind', 'in')->whereNotNull('messageId')->orderByDesc('id')->value('messageId');
        $ids = array_slice(array_values(array_unique($ids)), -20);

        return ['inReplyTo' => $last ?: (end($ids) ?: null), 'references' => $ids];
    }

    /** The reply in the making (a draft not sent or thrown away yet), newest. */
    public static function currentDraft(VdSupportTicket $t): ?VdSupportDraft
    {
        return VdSupportDraft::active()->where('ticketId', $t->id)->whereIn('status', VdSupportDraft::OPEN)->orderByDesc('id')->first();
    }

    public static function setStatus(VdSupportTicket $t, string $status, ?int $by, string $why = ''): void
    {
        if (! array_key_exists($status, VdSupportTicket::STATUSES) || $t->status === $status) {
            return;
        }
        $from = $t->status;
        $t->forceFill(['status' => $status])->save();
        VdSupportEvent::log($t->id, 'status', 'Status: ' . VdSupportTicket::STATUSES[$from] . ' → ' . VdSupportTicket::STATUSES[$status] . ($why !== '' ? ' (' . $why . ')' : ''), ['from' => $from, 'to' => $status], $by);
        self::forgetCounts();
    }

    /** Counts per status (and unread, mine) for the list's tabs. */
    public static function counts(?int $me = null): array
    {
        $rows = VdSupportTicket::active()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $out = ['all' => 0];
        foreach (array_keys(VdSupportTicket::STATUSES) as $s) {
            $out[$s] = (int) ($rows[$s] ?? 0);
            $out['all'] += $out[$s];
        }
        $out['waiting_for_us'] = VdSupportTicket::active()->whereIn('status', ['new', 'open'])->where('lastFrom', 'customer')->count();
        $out['unread'] = VdSupportTicket::active()->where('unread', true)->whereIn('status', ['new', 'open', 'waiting'])->count();
        if ($me) {
            $out['mine'] = VdSupportTicket::active()->where('assigneeId', $me)->whereIn('status', ['new', 'open', 'waiting'])->count();
        }

        return $out;
    }

    /**
     * The list's query. $f: status (new|open|waiting|solved|closed|all|active|ours = the customer wrote last), assignee (id | me | none),
     * q (a number, an email or words in the subject and the emails), unread (1), priority.
     */
    public static function query(array $f, ?int $me = null)
    {
        $q = VdSupportTicket::active();
        $status = (string) ($f['status'] ?? 'active');
        if ($status === 'active') {
            $q->whereIn('status', ['new', 'open', 'waiting']);
        } elseif ($status === 'ours') {
            $q->whereIn('status', ['new', 'open'])->where('lastFrom', 'customer');
        } elseif ($status !== 'all' && array_key_exists($status, VdSupportTicket::STATUSES)) {
            $q->where('status', $status);
        }
        $assignee = (string) ($f['assignee'] ?? '');
        if ($assignee === 'me' && $me) {
            $q->where('assigneeId', $me);
        } elseif ($assignee === 'none') {
            $q->whereNull('assigneeId');
        } elseif (ctype_digit($assignee) && $assignee !== '') {
            $q->where('assigneeId', (int) $assignee);
        }
        if (! empty($f['unread'])) {
            $q->where('unread', true);
        }
        if (! empty($f['priority']) && array_key_exists($f['priority'], VdSupportTicket::PRIORITIES)) {
            $q->where('priority', $f['priority']);
        }
        $words = trim((string) ($f['q'] ?? ''));
        if ($words !== '') {
            $prefix = preg_quote(strtoupper((string) config('vetdentistry.ticket_prefix', 'VD')), '/');
            $number = preg_match('/^\s*\[?\s*(?:' . $prefix . ')?\s*-?\s*(\d{1,12})\s*\]?\s*$/i', $words, $m) ? VdSupportTicket::numberFor((int) $m[1]) : null;
            $like = '%' . mb_substr($words, 0, 100) . '%';
            $q->where(function ($w) use ($like, $number) {
                if ($number) {
                    $w->orWhere('number', $number);
                }
                $w->orWhere('subject', 'like', $like)->orWhere('customerEmail', 'like', $like)->orWhere('customerName', 'like', $like)
                    ->orWhereIn('id', VdSupportMessage::active()->whereIn('kind', ['in', 'out', 'note'])->where(fn ($m) => $m->where('bodyText', 'like', $like)->orWhere('subject', 'like', $like))->select('ticketId'));
            });
        }

        return $q;
    }
}
