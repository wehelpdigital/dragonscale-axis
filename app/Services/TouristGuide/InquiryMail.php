<?php

namespace App\Services\TouristGuide;

use App\Models\MailFlow;
use App\Models\MailFlowSend;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * TouristGuide.ph > Business inquiries > Email (2026-12-29): the email window on an inquiry.
 *
 *  - mailbox(): the mailbox TouristGuide.ph writes from, the signed-in owner's company whose
 *    business is TouristGuide.ph in Mailbox > Settings > Company mailboxes (its own mailbox, or
 *    the main one when it is set to use it), or what to set up first.
 *  - history(): every email with the person's address, newest first: what was written to them
 *    from here or the Inbox and what they wrote back (the Mailbox reads every minute), the
 *    Email flows' emails (TouristGuide.ph > Email flows) and Lead Finder's flow emails.
 *
 * Sending is the Mailbox's (MailboxInbox::compose, module "touristguide"), so the email and
 * the answers are in Mailbox > Inbox too, in the person's conversation for that mailbox.
 */
class InquiryMail
{
    /** config/outreach.php's business key for TouristGuide.ph. */
    const BUSINESS = 'touristguideph';

    /** The Email flows' audience for TouristGuide.ph. */
    const AUDIENCE = 'touristguide';

    const MAX_ITEMS = 60;

    /**
     * @return array{ok: bool, problem: ?string, key: ?string, companyId: ?int, company: ?string,
     *               from: ?string, fromName: ?string, usesMain: bool, canRead: bool}
     */
    public static function mailbox(int $userId): array
    {
        $none = ['ok' => false, 'problem' => null, 'key' => null, 'companyId' => null, 'company' => null,
            'from' => null, 'fromName' => null, 'usesMain' => false, 'canRead' => false];

        try {
            $boxes = new Mailboxes(app(SettingsResolver::class)->forUser($userId));
            $companies = $boxes->companies()->filter(function ($company) {
                return $company->businessKey === self::BUSINESS;
            })->values();

            if ($companies->isEmpty()) {
                return ['problem' => 'TouristGuide.ph has no mailbox yet. Add the company TouristGuide.ph in Mailbox > Settings > Company mailboxes, with its sending (SMTP) details.'] + $none;
            }

            // the first one whose mailbox can send, else the first one
            $company = $companies->first();
            foreach ($companies as $each) {
                if ($boxes->forCompanyId((int) $each->id)->smtpReady()) {
                    $company = $each;
                    break;
                }
            }
            $box = $boxes->forCompanyId((int) $company->id);

            return [
                'ok' => $box->smtpReady(),
                'problem' => $box->smtpReady() ? null : self::cannotSendYet($box, (string) $company->name),
                'key' => $box->key,
                'companyId' => (int) $company->id,
                'company' => (string) $company->name,
                'from' => $box->address() !== '' ? $box->address() : null,
                'fromName' => $box->fromName() !== '' ? $box->fromName() : null,
                'usesMain' => $box->isMain(),
                'canRead' => $box->imapReady(),
            ];
        } catch (\Throwable $e) {
            Log::error('[TouristGuide] The inquiry email\'s mailbox could not be read: ' . $e->getMessage());

            return ['problem' => 'The mailboxes could not be read just now. Try again in a minute.'] + $none;
        }
    }

    /**
     * Every email with this address, newest first.
     *
     * @return array<int, array{kind: string, who: string, at: string, ago: string, subject: string, snippet: string,
     *               text: string, mailbox: ?string, status: ?string, error: ?string, url: ?string, sendId: ?int}>
     */
    public static function history(int $userId, string $email): array
    {
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [];
        }

        $items = [];
        $boxes = null;
        $leadIds = [];

        try {
            if (Schema::hasTable('outreach_leads')) {
                $boxes = new Mailboxes(app(SettingsResolver::class)->forUser($userId));
                $leadIds = OutreachLead::query()->active()->forUser($userId)->whereRaw('LOWER(email) = ?', [$email])->pluck('id')->map(function ($id) {
                    return (int) $id;
                })->all();
            }
        } catch (\Throwable $e) {
            Log::warning('[TouristGuide] An inquiry\'s email history (leads) could not be read: ' . $e->getMessage());
        }

        if ($leadIds) {
            $conversations = self::conversations($userId, $leadIds);
            $items = array_merge($items, self::inboxEmails($userId, $leadIds, $boxes, $conversations), self::leadFinderEmails($userId, $leadIds, $boxes, $conversations));
        }
        $items = array_merge($items, self::flowEmails($email, $boxes));

        usort($items, function ($a, $b) {
            return [$b['ts'], $b['order']] <=> [$a['ts'], $a['order']];
        });

        return array_map(function ($item) {
            unset($item['ts'], $item['order']);

            return $item;
        }, array_slice($items, 0, self::MAX_ITEMS));
    }

    // ==================== the sources ====================

    /** @return array<string, int> "leadId|mailbox" => the conversation's id */
    protected static function conversations(int $userId, array $leadIds): array
    {
        try {
            if (!OutreachConversation::tableExists()) {
                return [];
            }

            $out = [];
            foreach (OutreachConversation::query()->active()->forUser($userId)->whereIn('leadId', $leadIds)->orderBy('id')->get(['id', 'leadId', 'mailbox']) as $c) {
                $out[(int) $c->leadId . '|' . ($c->mailbox ?: 'main')] = (int) $c->id;
            }

            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** What was written to them from the Inbox (or here) and what they wrote back. */
    protected static function inboxEmails(int $userId, array $leadIds, ?Mailboxes $boxes, array $conversations): array
    {
        try {
            if (!Schema::hasTable('outreach_inbound_messages')) {
                return [];
            }

            $rows = OutreachInboundMessage::query()->active()->forUser($userId)->whereIn('leadId', $leadIds)
                ->orderByDesc('receivedAt')->orderByDesc('id')->limit(self::MAX_ITEMS)
                ->get(['id', 'leadId', 'senderEmail', 'toEmail', 'subject', 'bodyText', 'bodyHtml', 'direction', 'outKind', 'isBounce', 'receivedAt', 'created_at', 'mailbox']);
        } catch (\Throwable $e) {
            Log::warning('[TouristGuide] An inquiry\'s email history (Inbox) could not be read: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $m) {
            $mailbox = $m->mailbox ?: 'main';
            $outbound = $m->direction === OutreachInboundMessage::DIRECTION_OUTBOUND;
            if ($m->isBounce) {
                [$kind, $who] = ['bounce', 'Bounced back'];
            } elseif ($outbound && $m->outKind === OutreachInboundMessage::OUT_FORWARD) {
                [$kind, $who] = ['forward', 'Forwarded to ' . ($m->toEmail ?: 'someone')];
            } elseif ($outbound) {
                [$kind, $who] = ['out', 'You wrote'];
            } else {
                [$kind, $who] = ['in', 'They wrote'];
            }
            $text = trim((string) $m->bodyText) !== '' ? (string) $m->bodyText : self::plain((string) $m->bodyHtml);
            $conversationId = $conversations[(int) $m->leadId . '|' . $mailbox] ?? null;

            $out[] = self::item($kind, $who, $m->receivedAt ?: $m->created_at, (string) $m->subject, $text, [
                'mailbox' => self::mailboxName($boxes, $mailbox),
                'url' => $conversationId ? route('mailbox.index', ['c' => $conversationId]) : null,
                'order' => (int) $m->id,
            ]);
        }

        return $out;
    }

    /** Lead Finder's flow emails to them (a TouristGuide.ph inquirer may be a lead from a search too). */
    protected static function leadFinderEmails(int $userId, array $leadIds, ?Mailboxes $boxes, array $conversations): array
    {
        try {
            if (!Schema::hasTable('outreach_email_logs')) {
                return [];
            }

            $rows = OutreachEmailLog::query()->active()->forUser($userId)->whereIn('leadId', $leadIds)
                ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_FAILED, OutreachEmailLog::STATUS_BOUNCED])
                ->orderByDesc('id')->limit(self::MAX_ITEMS)
                ->get(['id', 'leadId', 'flowId', 'subjectUsed', 'bodyUsed', 'status', 'errorMessage', 'sentAt', 'openedAt', 'created_at', 'mailbox']);
            $flowIds = $rows->pluck('flowId')->filter()->unique()->values()->all();
            $flows = $flowIds ? OutreachFlow::query()->forUser($userId)->whereIn('id', $flowIds)->pluck('name', 'id')->all() : [];
        } catch (\Throwable $e) {
            Log::warning('[TouristGuide] An inquiry\'s email history (Lead Finder) could not be read: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $log) {
            $mailbox = $log->mailbox ?: 'main';
            $flow = $log->flowId ? ($flows[$log->flowId] ?? 'a deleted flow') : null;
            $conversationId = $conversations[(int) $log->leadId . '|' . $mailbox] ?? null;
            $status = $log->status === OutreachEmailLog::STATUS_SENT ? ($log->openedAt ? 'opened' : null) : (string) $log->status;

            $out[] = self::item('leadflow', $flow ? 'Lead Finder flow "' . $flow . '"' : 'Lead Finder', $log->sentAt ?: $log->created_at,
                (string) $log->subjectUsed, self::plain((string) $log->bodyUsed), [
                    'mailbox' => self::mailboxName($boxes, $mailbox),
                    'status' => $status,
                    'error' => $log->status === OutreachEmailLog::STATUS_FAILED ? mb_substr((string) $log->errorMessage, 0, 300) : null,
                    'url' => $conversationId ? route('mailbox.index', ['c' => $conversationId]) : null,
                    'order' => (int) $log->id,
                ]);
        }

        return $out;
    }

    /** TouristGuide.ph > Email flows' emails to this address (tests left out). */
    protected static function flowEmails(string $email, ?Mailboxes $boxes): array
    {
        try {
            if (!Schema::hasTable('mailflow_sends')) {
                return [];
            }

            $rows = MailFlowSend::query()->where('audience', self::AUDIENCE)->where('delete_status', 'active')
                ->whereRaw('LOWER(toEmail) = ?', [$email])->where('status', '!=', 'test')
                ->orderByDesc('id')->limit(self::MAX_ITEMS)
                ->get(['id', 'flowId', 'subject', 'html', 'status', 'error', 'sentAt', 'openedAt', 'clickedAt', 'created_at', 'via']);
            $flows = MailFlow::query()->where('audience', self::AUDIENCE)->pluck('name', 'id')->all();
        } catch (\Throwable $e) {
            Log::warning('[TouristGuide] An inquiry\'s email history (Email flows) could not be read: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $s) {
            $flow = $flows[$s->flowId] ?? 'a deleted flow';
            $status = $s->status === 'failed' ? 'failed' : ($s->clickedAt ? 'clicked' : ($s->openedAt ? 'opened' : null));

            $out[] = self::item('flow', 'Email flow "' . $flow . '"', $s->sentAt ?: $s->created_at, (string) $s->subject, self::plain((string) $s->html), [
                'mailbox' => $s->via === 'resend' ? 'Resend' : ($s->via ? self::mailboxName($boxes, (string) $s->via) : null),
                'status' => $status,
                'error' => $s->status === 'failed' ? mb_substr((string) $s->error, 0, 300) : null,
                'sendId' => (int) $s->id,
                'order' => (int) $s->id,
            ]);
        }

        return $out;
    }

    // ==================== helpers ====================

    protected static function item(string $kind, string $who, $at, string $subject, string $text, array $extra = []): array
    {
        $when = $at ? Carbon::parse($at, 'Asia/Manila') : null;
        $text = trim($text);
        $snippet = trim(preg_replace('/\s+/u', ' ', $text));

        return [
            'kind' => $kind,
            'who' => $who,
            'at' => $when ? $when->format('M j, Y g:i A') : '',
            'ago' => $when ? $when->diffForHumans() : '',
            'subject' => $subject !== '' ? $subject : '(no subject)',
            'snippet' => mb_strlen($snippet) > 180 ? mb_substr($snippet, 0, 179) . '…' : $snippet,
            'text' => mb_substr($text, 0, 20000),
            'mailbox' => $extra['mailbox'] ?? null,
            'status' => $extra['status'] ?? null,
            'error' => $extra['error'] ?? null,
            'url' => $extra['url'] ?? null,
            'sendId' => $extra['sendId'] ?? null,
            'ts' => $when ? $when->getTimestamp() : 0,
            'order' => (int) ($extra['order'] ?? 0),
        ];
    }

    /** The mailbox's name: its company, or "Main mailbox". */
    protected static function mailboxName(?Mailboxes $boxes, string $key): ?string
    {
        if ($key === 'main') {
            return 'Main mailbox';
        }

        if ($boxes && preg_match('/^c(\d+)$/', $key, $m)) {
            $company = $boxes->company((int) $m[1]);

            return $company ? (string) $company->name : null;
        }

        return null;
    }

    /** An email's HTML as plain text: paragraphs and line breaks kept, styles and scripts left out. */
    public static function plain(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $html = preg_replace('~<(style|script|head)\b[^>]*>.*?</\1>~is', '', $html);
        $html = preg_replace('~<br\s*/?>~i', "\n", $html);
        $html = preg_replace('~</(p|div|h[1-6]|li|tr|table|blockquote)>~i', "\n\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = preg_replace("/ *\n */", "\n", $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }

    protected static function cannotSendYet(Mailbox $box, string $company): string
    {
        return $box->isMain()
            ? $company . ' is set to use the main mailbox, which cannot send yet. Add its SMTP details in Mailbox > Settings > Sending.'
            : $company . '\'s mailbox cannot send yet. Add its SMTP details in Mailbox > Settings > Company mailboxes.';
    }
}
