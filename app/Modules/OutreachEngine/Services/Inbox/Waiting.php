<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What waits for an answer (2026-12-17, the user: "if there's a pending message or new message ...
 * have a notification number icon for me to easily see if i need to answer something"): the
 * conversations in the Inbox (open, not in the Trash) whose newest email came from them, new or
 * already read. Answering, Done, moving the lead to a flow or the Trash takes one off. Mail no one
 * can answer (bounces, no-reply senders, DMARC reports) never counts.
 *
 * The number shows on every page: the top bar's envelope (with the newest few in its menu) and
 * Mailbox > Inbox in the sidebar. Their red numbers are `unread` (2026-12-31, the user: "if emails
 * are set as read no need to put the red counter of those in the navigation"): a read one still
 * waits in the envelope's list, without a number. Pages read it kept for KEEP_SECONDS; the
 * envelope asks for it fresh every minute (the Inbox page, every time its list loads).
 */
class Waiting
{
    /** How many the top bar's menu lists. */
    const SHOW = 6;

    const KEEP_SECONDS = 30;

    /**
     * @return array{count: int, unread: int, items: array<int, array<string, mixed>>}
     */
    public static function summary(int $userId, bool $fresh = false): array
    {
        $none = ['count' => 0, 'unread' => 0, 'items' => []];

        if ($userId < 1) {
            return $none;
        }

        $key = 'outreach:waiting:' . $userId;

        try {
            if (!$fresh) {
                $kept = Cache::get($key);
                if (is_array($kept)) {
                    return $kept;
                }
            }

            if (!OutreachConversation::tableExists()) {
                return $none;
            }

            $out = self::read($userId);
            Cache::put($key, $out, self::KEEP_SECONDS);

            return $out;
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Counting the emails that wait for an answer failed: ' . $e->getMessage());

            return $none;
        }
    }

    /** Mail no one can answer: from a no-reply address, a mail server, or a DMARC report. */
    public static function unanswerable(string $email, string $subject): bool
    {
        $local = strtolower(Str::before(trim($email), '@'));

        if (preg_match('/no-?reply|do-?not-?reply|mailer-daemon|postmaster|dmarc/', $local)) {
            return true;
        }

        // DMARC aggregate reports (RFC 7489): "Report Domain: example.com Submitter: ..."
        return (bool) preg_match('/^\s*report\s+domain:/i', $subject);
    }

    protected static function read(int $userId): array
    {
        $open = OutreachConversation::query()->active()->forUser($userId)
            ->where('status', OutreachConversation::STATUS_OPEN)->whereNull('trashedAt')
            ->get(['id', 'leadId', 'mailbox']);

        $byKey = [];
        foreach ($open as $c) {
            $byKey[(int) $c->leadId . '|' . ($c->mailbox ?: 'main')] = (int) $c->id;
        }

        if (empty($byKey)) {
            return ['count' => 0, 'unread' => 0, 'items' => []];
        }

        $leadIds = array_values(array_unique(array_map(function ($k) {
            return (int) Str::before($k, '|');
        }, array_keys($byKey))));

        // The newest email of each lead and mailbox (ids grow with time, as on the Inbox page)
        $newestIds = [];
        foreach (array_chunk($leadIds, 500) as $chunk) {
            $ids = OutreachInboundMessage::query()->active()->forUser($userId)->whereIn('leadId', $chunk)
                ->selectRaw('MAX(id) as id')->groupBy('leadId', 'mailbox')->pluck('id')->all();
            $newestIds = array_merge($newestIds, $ids);
        }

        $newest = [];
        foreach (array_chunk($newestIds, 500) as $chunk) {
            OutreachInboundMessage::query()->whereIn('id', $chunk)
                ->get(['id', 'leadId', 'mailbox', 'direction', 'isBounce', 'senderEmail', 'subject', 'bodyText', 'bodyHtml', 'readAt', 'receivedAt', 'created_at'])
                ->each(function ($m) use (&$newest) {
                    $key = (int) $m->leadId . '|' . ($m->mailbox ?: 'main');
                    if (!isset($newest[$key]) || $m->id > $newest[$key]->id) {
                        $newest[$key] = $m;
                    }
                });
        }

        $waiting = [];
        foreach ($byKey as $key => $conversationId) {
            $m = $newest[$key] ?? null;

            if (!$m || $m->direction !== OutreachInboundMessage::DIRECTION_INBOUND || $m->isBounce
                || self::unanswerable((string) $m->senderEmail, (string) $m->subject)) {
                continue;
            }

            $waiting[] = ['conversationId' => $conversationId, 'message' => $m];
        }

        // a deleted lead's conversation does not show in the Inbox, so it does not count either
        $leads = empty($waiting) ? collect() : OutreachLead::query()->active()->forUser($userId)
            ->whereIn('id', array_map(function ($w) { return (int) $w['message']->leadId; }, $waiting))
            ->get(['id', 'businessName', 'email'])->keyBy('id');
        $waiting = array_values(array_filter($waiting, function ($w) use ($leads) {
            return $leads->has((int) $w['message']->leadId);
        }));

        usort($waiting, function ($a, $b) {
            return $b['message']->id <=> $a['message']->id;
        });

        $items = [];
        foreach (array_slice($waiting, 0, self::SHOW) as $w) {
            $m = $w['message'];
            $lead = $leads->get((int) $m->leadId);
            $at = $m->receivedAt ?: $m->created_at;

            $items[] = [
                'conversationId' => $w['conversationId'],
                'name' => (string) ($lead->businessName ?: $lead->email),
                'subject' => (string) $m->subject,
                'snippet' => mb_strlen($m->snippet) > 90 ? mb_substr($m->snippet, 0, 90) . '...' : $m->snippet,
                'at' => $at ? self::shortTime(Carbon::parse($at)) : '',
                'unread' => $m->readAt === null,
                'url' => route('mailbox.index', ['c' => $w['conversationId']]),
            ];
        }

        return [
            'count' => count($waiting),
            'unread' => count(array_filter($waiting, function ($w) { return $w['message']->readAt === null; })),
            'items' => $items,
        ];
    }

    /** As the Inbox list shows it: a time today, a weekday this week, else a date. */
    protected static function shortTime(Carbon $when): string
    {
        $when = $when->copy()->timezone('Asia/Manila');
        $now = Carbon::now('Asia/Manila');

        if ($when->isSameDay($now)) {
            return $when->format('g:i A');
        }

        if ($when->greaterThan($now->copy()->subDays(6)->startOfDay())) {
            return $when->format('D');
        }

        return $when->format($when->year === $now->year ? 'M j' : 'M j, Y');
    }
}
