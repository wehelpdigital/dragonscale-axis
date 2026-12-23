<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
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
 */
class MailboxInbox
{
    const MODULE_LEAD_FINDER = 'lead_finder';
    const MODULE_MAILBOX = 'mailbox';

    /** The name the Inbox shows for each module's conversations. A module not listed shows its key in words. */
    const MODULES = [
        self::MODULE_LEAD_FINDER => 'Lead Finder',
        self::MODULE_MAILBOX => 'Mailbox',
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

    /** The module's name for the Inbox ('touristguide' → "Touristguide" when it is not in MODULES). */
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
