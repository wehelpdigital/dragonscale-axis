<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Http\Controllers\InboxController;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\SpamScore;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The Mailbox's one door for every module (2026-12-23): "put this conversation in the Inbox,
 * in this mailbox, from my module". The Mailbox is its own sidebar entry (Mailbox > Inbox,
 * Mailbox > Settings); Lead Finder's flows hand their conversations over through here, and
 * any other module can do the same:
 *
 *     use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
 *
 *     $conversation = MailboxInbox::handOver($userId, [
 *         'module'    => 'touristguide',        // who hands it over: a key of MODULES, or a new one (a-z, 0-9, _)
 *         'email'     => 'owner@resort.ph',      // the person: their address (+ 'name'), or 'leadId' => 12
 *         'name'      => 'Ana Cruz',
 *         'companyId' => 3,                      // the company whose mailbox answers them (its own, or the main one
 *                                                // when it is set to use the main one); or 'mailbox' => 'main' | 'c3'
 *         'note'      => 'Asked about the business account', // shown on the conversation (300 characters at most)
 *         'source'    => 'handoff',              // handoff (default), reply or manual
 *     ]);
 *
 * Returns the conversation (one per person and mailbox: a later handover opens the same one
 * again, out of Done or the Trash), or null when it could not be put in (logged): no module key,
 * no valid address, a lead that is not this user's, or the Inbox's tables missing.
 *
 * Sending and reading stay the Mailbox's: the owner answers from the Inbox, from the mailbox
 * given here, and what comes back is read every minute (outreach:fetch-replies). The tables
 * are Lead Finder's outreach_conversations / outreach_inbound_messages / outreach_leads (a
 * person who is not a lead yet becomes a contact, emailSource "inbox").
 *
 * A module can also write the person a new email itself (compose, 2026-12-29: TouristGuide.ph's
 * business inquiries), the same as the Inbox's Compose: sent from the mailbox given, kept in
 * their conversation as "Written by you", their answer read into the same conversation.
 */
class MailboxInbox
{
    const MODULE_LEAD_FINDER = 'lead_finder';
    const MODULE_MAILBOX = 'mailbox';
    const MODULE_TOURISTGUIDE = 'touristguide';
    const MODULE_CRM = 'crm';

    /** The name the Inbox shows for each module's conversations. A module not listed shows its key in words. */
    const MODULES = [
        self::MODULE_LEAD_FINDER => 'Lead Finder',
        self::MODULE_MAILBOX => 'Mailbox',
        self::MODULE_TOURISTGUIDE => 'TouristGuide.ph',
        self::MODULE_CRM => 'CRM',
    ];

    /** What a module may say happened. */
    const SOURCES = [
        OutreachConversation::SOURCE_HANDOFF,
        OutreachConversation::SOURCE_REPLY,
        OutreachConversation::SOURCE_MANUAL,
        OutreachConversation::SOURCE_SKIP,
    ];

    /**
     * @param  array{module: string, leadId?: int, email?: string, name?: string, mailbox?: string, companyId?: ?int,
     *               note?: ?string, source?: string, flowId?: ?int, runId?: ?int, at?: ?Carbon}  $item
     */
    public static function handOver(int $userId, array $item): ?OutreachConversation
    {
        $module = self::moduleKey((string) ($item['module'] ?? ''));

        if ($userId <= 0 || $module === null) {
            Log::warning('[Mailbox] A handover without a module key (or without a user) was not put in the Inbox.');

            return null;
        }

        try {
            $leadId = (int) ($item['leadId'] ?? 0);

            if ($leadId > 0) {
                if (!OutreachLead::query()->forUser($userId)->whereKey($leadId)->exists()) {
                    Log::warning('[Mailbox] ' . $module . ' handed over lead ' . $leadId . ', which is not user ' . $userId . '\'s.');

                    return null;
                }
            } else {
                $email = strtolower(trim((string) ($item['email'] ?? '')));

                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    Log::warning('[Mailbox] ' . $module . ' handed over a conversation without a valid address.');

                    return null;
                }

                $leadId = (int) Contacts::forSender($userId, $email, (string) ($item['name'] ?? ''))->id;
            }

            [$mailbox, $companyId] = self::mailboxFor($userId, $item);
            $source = in_array($item['source'] ?? null, self::SOURCES, true) ? (string) $item['source'] : OutreachConversation::SOURCE_HANDOFF;

            return Conversations::open($userId, $leadId, $mailbox, $companyId, $source, [
                'module' => $module,
                'flowId' => isset($item['flowId']) ? (int) $item['flowId'] : null,
                'runId' => isset($item['runId']) ? (int) $item['runId'] : null,
                'note' => $item['note'] ?? null,
                'at' => $item['at'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::error('[Mailbox] ' . $module . ' could not put a conversation in the Inbox: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * A new email from one of the user's mailboxes (the Inbox's Compose, and any module):
     *
     *     $sent = MailboxInbox::compose($userId, [
     *         'mailbox'   => 'c3',                   // the mailbox it goes from: main | c{id}
     *         'companyId' => 3,                      // optional: the company it is for, when that company uses the main mailbox
     *         'to'        => 'owner@resort.ph',
     *         'toName'    => 'Ana Cruz',             // optional (a lead's name when left out)
     *         'leadId'    => 12,                     // optional: the lead it is to (only when the address is theirs)
     *         'cc'        => 'boss@ours.ph',         // optional: addresses, comma or space between them
     *         'subject'   => 'Your listing',
     *         'body'      => "Hi Ana,\n\n...",       // plain text (links and line breaks become HTML)
     *         'module'    => 'touristguide',         // optional: shown on a new conversation (default mailbox)
     *         'note'      => 'Business inquiry #12', // optional: kept on the conversation when it has none
     *     ]);
     *
     * Refused (ok false, message says why, nothing sent) when the mailbox cannot send, the
     * address or a Cc is on the do-not-email list or the person unsubscribed or bounced, or the
     * mail server did not take it. Sent: kept as "Written by you" in the person's conversation
     * for that mailbox (opened again when it is done or in the Trash), the person a contact
     * when they were no lead (status contacted: no flow starts on them with a first email).
     * Exceptions are the caller's to catch.
     *
     * @return array{ok: bool, message: string, mailbox: ?Mailbox, lead: ?OutreachLead, newContact: bool,
     *               conversation: ?OutreachConversation, sent: ?OutreachInboundMessage}
     */
    public static function compose(int $userId, array $item): array
    {
        $out = ['ok' => false, 'message' => '', 'mailbox' => null, 'lead' => null, 'newContact' => false, 'conversation' => null, 'sent' => null];

        $boxes = new Mailboxes(app(SettingsResolver::class)->forUser($userId));
        $mailbox = $boxes->byKey((string) ($item['mailbox'] ?? ''));
        $to = strtolower(trim((string) ($item['to'] ?? '')));
        $out['mailbox'] = $mailbox;

        $why = self::cannotSend($mailbox, $to, $userId);
        if ($why !== null) {
            return ['message' => $why] + $out;
        }

        [$cc, $ccError] = InboxController::copies((string) ($item['cc'] ?? ''), $userId);
        if ($ccError !== null) {
            return ['message' => $ccError] + $out;
        }

        $lead = null;
        if ((int) ($item['leadId'] ?? 0) > 0) {
            $lead = OutreachLead::query()->active()->forUser($userId)->where('id', (int) $item['leadId'])->first();
            $lead = $lead && strtolower(trim((string) $lead->email)) === $to ? $lead : null;
        }
        $lead = $lead ?: self::leadByEmail($userId, $to);

        if ($lead && in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)) {
            return ['message' => 'They are on the do-not-email list (they unsubscribed, asked to stop, or the address bounced).'] + $out;
        }

        $subject = trim((string) ($item['subject'] ?? ''));
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($item['body'] ?? '')));
        $html = SpamScore::toHtml($text);
        $toName = trim((string) ($item['toName'] ?? '')) ?: ($lead ? (string) $lead->businessName : '');

        $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $mailbox->settings]);
        $sent = $mailer->withCc($cc)->send($to, $toName, $subject, $html);

        if (empty($sent['success'])) {
            return ['message' => self::notSent($sent, $mailbox)] + $out;
        }

        $now = Carbon::now('Asia/Manila');
        $created = false;

        if (!$lead) {
            $lead = Contacts::make($userId, $to, $toName, OutreachLead::OUTREACH_CONTACTED);
            $created = true;
        } elseif (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED, OutreachLead::OUTREACH_FAILED], true)) {
            // written to by hand: no flow starts on them with a first email now
            $lead->update(['outreachStatus' => OutreachLead::OUTREACH_CONTACTED, 'lastContactedAt' => $now]);
        }

        // a company that uses the main mailbox: its email is still its own
        $companyId = $mailbox->companyId() ?: ((int) ($item['companyId'] ?? 0) > 0 ? (int) $item['companyId'] : null);

        $message = OutreachInboundMessage::create([
            'usersId' => $userId,
            'leadId' => $lead->id,
            'messageUid' => null,
            'messageId' => $sent['messageId'] ?? null,
            'senderEmail' => $mailbox->address(),
            'senderName' => $mailbox->fromName(),
            'ccEmails' => $cc ? implode(', ', $cc) : null,
            'subject' => $subject,
            'bodyText' => $text,
            'bodyHtml' => $html,
            'direction' => OutreachInboundMessage::DIRECTION_OUTBOUND,
            'outKind' => OutreachInboundMessage::OUT_NEW,
            'isBounce' => false,
            'readAt' => $now,
            'isReplied' => false,
            'receivedAt' => $now,
            'mailbox' => $mailbox->key,
            'companyId' => $companyId,
            'delete_status' => 'active',
        ]);

        $note = trim((string) ($item['note'] ?? ''));
        $conversation = Conversations::open($userId, (int) $lead->id, $mailbox->key, $companyId, OutreachConversation::SOURCE_COMPOSED, [
            'module' => self::moduleKey((string) ($item['module'] ?? '')) ?? self::MODULE_MAILBOX,
            'note' => $note !== '' ? $note : null,
            'at' => $now,
        ]);
        if ($conversation) {
            if ($note !== '' && !$conversation->note) {
                $conversation->note = mb_substr($note, 0, 300);
            }
            Conversations::touched($conversation, $now);
        }

        $live = OutreachFlowRun::query()->active()->forUser($userId)->where('activeLeadId', $lead->id)->first();
        $liveFlow = $live ? OutreachFlow::query()->find($live->flowId, ['id', 'name']) : null;

        return [
            'ok' => true,
            'message' => 'Sent to ' . $to . ' from ' . $mailbox->address() . '.'
                . ($created ? ' They are now a contact in your leads.' : '')
                // 2026-12-17: answers to a mailbox nothing reads never come in; say so now
                . (!$mailbox->imapReady() ? ' Their answer will not show here: ' . $mailbox->address() . ' has no IMAP (reading) details yet (Mailbox > Settings).' : '')
                . ($liveFlow ? ' Note: they are in the flow "' . $liveFlow->name . '" too.' : ''),
            'mailbox' => $mailbox,
            'lead' => $lead,
            'newContact' => $created,
            'conversation' => $conversation,
            'sent' => $message,
        ];
    }

    /** Why this mailbox may not send to this address now, or null. */
    public static function cannotSend(?Mailbox $mailbox, string $to, int $userId): ?string
    {
        if (!$mailbox) {
            return 'That mailbox was not found.';
        }

        if ($mailbox->company && $mailbox->company->delete_status !== 'active') {
            return $mailbox->company->name . ' was deleted, so its mailbox cannot send.';
        }

        if (!$mailbox->smtpReady()) {
            return $mailbox->label() . ' cannot send yet. Add its SMTP details in Mailbox > Settings.';
        }

        if (OutreachSuppression::blocks($userId, $to)) {
            return $to . ' is on the do-not-email list (they unsubscribed, asked to stop, or the address bounced).';
        }

        return null;
    }

    /** What to say when the mail server did not take an email. */
    public static function notSent(array $sent, Mailbox $mailbox): string
    {
        $why = trim((string) ($sent['error'] ?? ''));

        return 'Not sent: ' . ($why !== '' ? mb_substr($why, 0, 250) : 'the mail server did not take it.')
            . ' Check the sending details of ' . ($mailbox->isMain() ? 'the main mailbox (Mailbox > Settings > Sending)' : ($mailbox->company ? $mailbox->company->name : 'this company') . ' (Mailbox > Settings > Company mailboxes)') . ', then send again.';
    }

    /** The user's lead with this address (the oldest when there are more). */
    public static function leadByEmail(int $userId, string $email): ?OutreachLead
    {
        return OutreachLead::query()->active()->forUser($userId)->whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->orderBy('id')->first();
    }

    /** The module's name for the Inbox ('my_module' → "My module" when it is not in MODULES). */
    public static function moduleLabel(?string $key): string
    {
        $key = (string) $key;

        return self::MODULES[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    /** A module key as stored: lower case letters, digits and _, 2 to 40 long; null when it is not one. */
    public static function moduleKey(string $key): ?string
    {
        $key = strtolower(trim($key));

        return preg_match('/^[a-z][a-z0-9_]{1,39}$/', $key) ? $key : null;
    }

    /**
     * The mailbox key and company: 'mailbox' as given when it is one (main, c{id}), else the
     * company's mailbox (Mailboxes::forCompanyId: the main one for a company set to use it),
     * else the main mailbox.
     *
     * @return array{0: string, 1: ?int}
     */
    protected static function mailboxFor(int $userId, array $item): array
    {
        $key = trim((string) ($item['mailbox'] ?? ''));
        $companyId = isset($item['companyId']) && (int) $item['companyId'] > 0 ? (int) $item['companyId'] : null;

        if ($key !== '' && preg_match('/^(main|c\d+)$/', $key)) {
            if (!$companyId && preg_match('/^c(\d+)$/', $key, $m)) {
                $companyId = (int) $m[1];
            }

            return [$key, $companyId];
        }

        if ($companyId) {
            $boxes = new Mailboxes(app(SettingsResolver::class)->forUser($userId));

            return [$boxes->forCompanyId($companyId)->key, $companyId];
        }

        return ['main', null];
    }
}
