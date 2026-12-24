<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\Flows\FlowEngine;
use App\Modules\OutreachEngine\Services\Inbox\Contacts;
use App\Modules\OutreachEngine\Services\Inbox\Conversations;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Modules\OutreachEngine\Services\Health\DmarcReader;
use App\Modules\OutreachEngine\Services\Inbox\DmarcReports;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Turns raw mailbox traffic into campaign decisions.
 *
 * run() is the cron path (outreach:fetch-replies, every five minutes): pull unseen
 * mail, match each message to a lead, store it, and auto-stop the campaign for that
 * lead. ingest() is the same store-and-decide half on its own, so the inbound
 * webhook can feed an already-parsed message through identical logic.
 *
 * De-duplication rides on the (usersId, messageUid) unique index rather than a
 * SELECT: the poller reads with BODY.PEEK[] and therefore sees the same UIDs on
 * every run, and two overlapping cron ticks would both pass a "does it exist?"
 * check before either inserted. Catching the unique violation cannot race.
 *
 * One processor reads one mailbox (the main one, or a company's own): every message is
 * stored under that mailbox's key, and a company mailbox's UIDs carry its key
 * ("c12:345") so two mailboxes' UID 345 never collide in that unique index.
 */
class InboundProcessor
{
    /** Longest body text/html we store per message - well under max_allowed_packet. */
    const MAX_BODY_CHARS = 500000;

    /** References headers can list dozens of ids; only the newest handful can plausibly match. */
    const MAX_THREAD_CANDIDATES = 20;

    /** Each poll looks at this many days of mail, read or unread. */
    const RECENT_DAYS = 3;

    protected OutreachSetting $settings;

    /** The account's own settings row (the flows and the do-not-email list run on it). */
    protected OutreachSetting $base;

    protected ImapClientService $imap;

    protected Mailbox $mailbox;

    /** The last email ingest() stored was a DMARC report (in the Trash, not counted). */
    protected bool $wasReport = false;

    public function __construct(OutreachSetting $settings, ImapClientService $imap, ?Mailbox $mailbox = null)
    {
        $this->settings = $settings;
        $this->base = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->imap = $imap;
        $this->mailbox = $mailbox ?? (new Mailboxes($this->base))->main();
    }

    /**
     * Poll the mailbox and process everything unseen.
     *
     * @return array ['fetched'=>int,'stored'=>int,'matched'=>int,'bounces'=>int,'reports'=>int,'error'=>?string]
     *               reports: DMARC reports, put in the Trash and not counted in the others
     */
    public function run(int $userId, int $limit = 50): array
    {
        // found: the emails in the folder in the window, stored before or not (null: not searched)
        $result = ['fetched' => 0, 'stored' => 0, 'matched' => 0, 'bounces' => 0, 'reports' => 0, 'error' => null, 'found' => null];

        if ($userId <= 0) {
            $result['error'] = 'No user was given for the inbound run.';

            return $result;
        }

        $settingsUser = (int) $this->settings->usersId;
        if ($settingsUser > 0 && $settingsUser !== $userId) {
            // Mail would land under the wrong owner; refuse rather than cross the streams.
            Log::error('[OutreachEngine] Inbound run for user ' . $userId . ' was handed settings for user ' . $settingsUser . '.');
            $result['error'] = 'The IMAP settings do not belong to this user.';

            return $result;
        }

        if (!$this->settings->imapConfigured()) {
            $result['error'] = 'IMAP is not configured.';

            return $result;
        }

        try {
            // The last few days, read or not, minus what is already stored: a reply the
            // owner opened on their phone first must still stop the follow-ups.
            // Each as "uid@uidvalidity" (skipped only while the folder still has that
            // UIDVALIDITY: a mailbox switched to another account, or renumbered, starts
            // its UIDs again), or a bare "uid" for rows stored without one.
            $known = $this->knownUids($userId);

            $messages = $this->imap->fetchUnseen($limit, self::RECENT_DAYS, $known);
            $result['fetched'] = count($messages);
            $result['found'] = $this->imap->lastFound();

            // fetchUnseen() returns [] for both "empty mailbox" and "server refused us",
            // so the client's own error is the only way to report the second.
            $imapError = $this->imap->lastError();
            if ($imapError !== null) {
                $result['error'] = $imapError;
            }

            // emails from people who were no lead, stored before every email came into the Inbox
            $this->takeInOtherMail($userId);

            foreach ($messages as $message) {
                $row = $this->ingest($userId, $message);

                if (!$row) {
                    continue;
                }

                if ($this->wasReport) {
                    $result['reports']++;

                    continue;
                }

                $result['stored']++;

                if (!empty($row->leadId)) {
                    $result['matched']++;
                }

                if ($row->isBounce) {
                    $result['bounces']++;
                }
            }
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Inbound run failed for user ' . $userId . ': ' . $e->getMessage());
            $result['error'] = 'Inbound processing failed: ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * Store one already-parsed message, match it to a lead and apply the auto-stop.
     *
     * Returns null when the message is unusable or was already stored on an earlier
     * poll - neither is an error worth failing the whole run over.
     *
     * @param  array<string,mixed>  $message  Shape produced by ImapClientService::fetchUnseen()
     */
    public function ingest(int $userId, array $message): ?OutreachInboundMessage
    {
        $this->wasReport = false;
        $senderEmail = strtolower(trim((string) ($message['from'] ?? '')));

        if ($senderEmail === '') {
            Log::warning('[OutreachEngine] Skipped an inbound message with no sender address (uid ' . (string) ($message['uid'] ?? '') . ').');

            return null;
        }

        $isBounce = !empty($message['isBounce']);
        $direction = ($message['direction'] ?? '') === OutreachInboundMessage::DIRECTION_OUTBOUND
            ? OutreachInboundMessage::DIRECTION_OUTBOUND
            : OutreachInboundMessage::DIRECTION_INBOUND;

        // The same email read again under another number (moved out of Spam, a mailbox
        // renumbered, or brought in by hand from "Look for an answer"): already stored.
        if ($this->alreadyStored($userId, $message)) {
            return null;
        }

        $threadIds = $this->threadCandidates($message);
        $matchedLog = null;
        $lead = $this->matchLead($userId, $senderEmail, $threadIds, $matchedLog);

        // A DMARC report goes to the Trash, read, under its hidden sender (2026-12-20). Not when
        // the address is a lead of a search or the email answers one of ours: that is a person.
        $report = $direction === OutreachInboundMessage::DIRECTION_INBOUND && !$isBounce && !$matchedLog
            && (!$lead || $lead->emailSource === OutreachLead::SOURCE_INBOX)
            && DmarcReports::is($senderEmail, (string) ($message['subject'] ?? ''));
        if ($report) {
            $lead = DmarcReports::sender($userId, $senderEmail, (string) ($message['fromName'] ?? ''));
        }

        $uid = trim((string) ($message['uid'] ?? ''));

        $payload = [
            'usersId' => $userId,
            'leadId' => $lead ? $lead->id : null,
            'uidValidity' => $this->clip($message['uidValidity'] ?? null, 60),
            // A null UID keeps a row out of the unique index - the webhook has no UID
            // to offer and must never collide with a polled message.
            'messageUid' => $uid !== '' ? $this->clip($this->mailbox->uidPrefix() . $uid, 120) : null,
            'mailbox' => $this->mailbox->key,
            'companyId' => $this->companyFor($lead),
            'messageId' => $this->clip($message['messageId'] ?? null, 255),
            'inReplyTo' => $this->clip($message['inReplyTo'] ?? null, 255),
            'senderEmail' => $this->clip($senderEmail, 255),
            'senderName' => $this->clip($message['fromName'] ?? null, 255),
            'subject' => $this->clip($message['subject'] ?? null, 500),
            'bodyText' => $this->clip($message['text'] ?? null, self::MAX_BODY_CHARS),
            'bodyHtml' => $this->clip($message['html'] ?? null, self::MAX_BODY_CHARS),
            'direction' => $direction,
            'isBounce' => $isBounce,
            'isReplied' => false,
            'readAt' => $report ? Carbon::now('Asia/Manila') : null,
            'receivedAt' => $this->receivedAt($message['date'] ?? null),
            'delete_status' => 'active',
        ];

        try {
            try {
                $row = OutreachInboundMessage::create($payload);
            } catch (QueryException $e) {
                // Another email holds that number (the mailbox was switched to another account
                // or renumbered since): store this one under its number and UIDVALIDITY.
                $other = $this->isDuplicate($e) && $payload['messageUid'] !== null ? $this->otherEmailAt($userId, $payload) : null;
                if (!$other) {
                    throw $e;
                }

                $payload['messageUid'] = $this->clip($payload['messageUid'] . '#' . ($payload['uidValidity'] ?: substr(sha1((string) $payload['messageId']), 0, 10)), 120);
                Log::info('[OutreachEngine] Inbound: UID ' . $uid . ' of mailbox ' . $this->mailbox->key . ' already held another email (#' . $other->id . '); stored as ' . $payload['messageUid'] . '.');
                $row = OutreachInboundMessage::create($payload);
            }
        } catch (QueryException $e) {
            if ($this->isDuplicate($e)) {
                // Already stored on an earlier poll. Expected, not an error.
                return null;
            }

            Log::error('[OutreachEngine] Could not store inbound message from ' . $senderEmail . ': ' . $e->getMessage());

            return null;
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Could not store inbound message from ' . $senderEmail . ': ' . $e->getMessage());

            return null;
        }

        if ($report) {
            $this->wasReport = true;
            try {
                DmarcReports::trash($userId, $lead, $this->mailbox->key, $row->companyId, $row->receivedAt ? Carbon::parse($row->receivedAt) : null);
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] Could not put a DMARC report in the Trash: ' . $e->getMessage());
            }

            // what it reports is read for Sender health (2026-12-24)
            try {
                DmarcReader::store($userId, $row, $this->mailbox->key, (array) ($message['reports'] ?? []));
            } catch (\Throwable $e) {
                Log::warning('[OutreachEngine] Could not read a DMARC report: ' . $e->getMessage());
            }

            return $row;   // no flow and no status hears about it
        }

        // Every email that comes into the mailbox shows in the Inbox (2026-12-17, the user: "any
        // email should also go to the inbox as long as it is sent to hello@..."): a sender who
        // matches no lead becomes a contact (status replied, so no flow writes to them) and the
        // email opens their conversation below. A bounce that matches no lead stays in Other mail.
        if (!$lead && $direction === OutreachInboundMessage::DIRECTION_INBOUND && !$isBounce && filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
            try {
                $lead = Contacts::forSender($userId, $senderEmail, (string) ($message['fromName'] ?? ''));
                $row->leadId = $lead->id;
                $row->companyId = $row->companyId ?: $this->companyFor($lead);
                $row->save();
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] Could not make ' . $senderEmail . ' a contact: ' . $e->getMessage());
                $lead = null;   // it stays in Other mail
            }
        }

        if ($lead && $direction === OutreachInboundMessage::DIRECTION_INBOUND) {
            $unsubscribe = !$isBounce && $this->isUnsubscribeRequest($message);

            if ($unsubscribe) {
                $this->applyUnsubscribe($lead, $matchedLog);
            } else {
                $this->applyAutoStop($lead, $isBounce, $matchedLog);
            }

            // Lead Finder > AI Flows: the lead's flow run hears about it (a reply moves it
            // on, a bounce or an unsubscribe stops it). Never fails the poll.
            try {
                (new FlowEngine($this->base))->onInbound(
                    $lead->fresh() ?? $lead,
                    $row,
                    $isBounce ? 'bounce' : ($unsubscribe ? 'unsubscribe' : 'reply')
                );
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] Flow hook failed for lead ' . $lead->id . ': ' . $e->getMessage());
            }
        }

        return $row;
    }

    // ==================== MATCHING ====================

    /**
     * The company a message is for: the mailbox's own company, or (in the main mailbox,
     * which companies may share) the company of the last email or conversation the lead
     * had in it.
     */
    private function companyFor(?OutreachLead $lead): ?int
    {
        if ($this->mailbox->companyId()) {
            return $this->mailbox->companyId();
        }

        if (!$lead) {
            return null;
        }

        try {
            $fromLog = OutreachEmailLog::query()->forUser((int) $lead->usersId)->where('leadId', $lead->id)
                ->where('mailbox', 'main')->whereNotNull('companyId')->orderByDesc('id')->value('companyId');

            if ($fromLog) {
                return (int) $fromLog;
            }

            $fromConversation = OutreachConversation::tableExists()
                ? OutreachConversation::query()->forUser((int) $lead->usersId)->where('leadId', $lead->id)
                    ->where('mailbox', 'main')->whereNotNull('companyId')->orderByDesc('id')->value('companyId')
                : null;

            return $fromConversation ? (int) $fromConversation : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Find the lead a message belongs to: sender address first, then the thread.
     *
     * @param  array<int,string>  $threadIds
     * @param  OutreachEmailLog|null  $matchedLog  Set to the log the thread matched, for the bounce path.
     */
    private function matchLead(int $userId, string $senderEmail, array $threadIds, ?OutreachEmailLog &$matchedLog): ?OutreachLead
    {
        $matchedLog = null;

        // The email it answers first (2026-12-17): it names the very lead, even when several
        // leads share the address (a test address, a business listed twice) or the answer
        // comes from another address. A bounce arrives from the mail server, not from the
        // lead, so the Message-ID we set at send time is its only link back too.
        if (!empty($threadIds)) {
            $log = OutreachEmailLog::query()
                ->active()
                ->forUser($userId)
                ->whereIn('messageId', $threadIds)
                ->orderByDesc('id')
                ->first();

            $lead = $log ? OutreachLead::query()->active()->forUser($userId)->where('id', $log->leadId)->first() : null;
            if ($lead) {
                $matchedLog = $log;

                return $lead;
            }

            // An email written or replied in the Inbox. Not a forward: its answer is the
            // colleague's, not the lead's.
            $ours = OutreachInboundMessage::query()
                ->active()
                ->forUser($userId)
                ->where('direction', OutreachInboundMessage::DIRECTION_OUTBOUND)
                ->whereNotNull('leadId')
                ->whereIn('messageId', $threadIds)
                ->where(function ($q) {
                    $q->whereNull('outKind')->orWhere('outKind', '!=', OutreachInboundMessage::OUT_FORWARD);
                })
                ->orderByDesc('id')
                ->first();

            $lead = $ours ? OutreachLead::query()->active()->forUser($userId)->where('id', $ours->leadId)->first() : null;
            if ($lead) {
                return $lead;
            }
        }

        // Then the sender. Several leads with the address: the one talked with in this
        // mailbox last, else the one emailed last, else the first.
        $leads = OutreachLead::query()
            ->active()
            ->forUser($userId)
            ->where('email', $senderEmail)
            ->orderBy('id')
            ->limit(50)
            ->get();

        if ($leads->count() <= 1) {
            return $leads->first();
        }

        $ids = $leads->pluck('id')->all();
        $talked = OutreachConversation::tableExists()
            ? OutreachConversation::query()->forUser($userId)->whereIn('leadId', $ids)->where('mailbox', $this->mailbox->key)
                ->orderByDesc('lastMessageAt')->orderByDesc('id')->value('leadId')
            : null;
        if ($talked) {
            return $leads->firstWhere('id', $talked);
        }

        $emailed = $leads->filter(function ($l) { return $l->lastContactedAt !== null; })
            ->sortByDesc(function ($l) { return (string) $l->lastContactedAt; })->first();

        return $emailed ?: $leads->first();
    }

    /**
     * Other mail of this mailbox from the last 30 days (stored before every email came into the
     * Inbox, 2026-12-17): each sender a contact with a conversation here, as answering them
     * from Other mail does. Bounces stay. A few hundred at a time.
     */
    private function takeInOtherMail(int $userId): int
    {
        try {
            $rows = OutreachInboundMessage::query()->active()->forUser($userId)->whereNull('leadId')->inbound()
                ->where('isBounce', false)->where('mailbox', $this->mailbox->key)
                ->where('created_at', '>=', Carbon::now('Asia/Manila')->subDays(30)->format('Y-m-d H:i:s'))
                ->orderBy('id')->limit(300)->get(['id', 'usersId', 'senderEmail', 'senderName', 'subject', 'mailbox', 'companyId', 'readAt', 'receivedAt', 'created_at'])
                ->reject(function ($r) { return DmarcReports::is((string) $r->senderEmail, (string) $r->subject) && DmarcReports::file($r); });
        } catch (\Throwable $e) {
            return 0;
        }

        $taken = 0;
        foreach ($rows->groupBy(function ($r) { return strtolower(trim((string) $r->senderEmail)); }) as $email => $theirs) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            try {
                $last = $theirs->last();
                $lead = Contacts::forSender($userId, $email, (string) $last->senderName);
                OutreachInboundMessage::query()->forUser($userId)->whereIn('id', $theirs->pluck('id')->all())->update(['leadId' => $lead->id]);
                Conversations::open($userId, (int) $lead->id, $this->mailbox->key, $last->companyId ? (int) $last->companyId : $this->mailbox->companyId(),
                    OutreachConversation::SOURCE_REPLY, ['module' => MailboxInbox::MODULE_MAILBOX, 'at' => $last->receivedAt ? Carbon::parse($last->receivedAt) : null]);
                $taken += $theirs->count();
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] Taking Other mail from ' . $email . ' into the Inbox failed: ' . $e->getMessage());
            }
        }

        return $taken;
    }

    /** The UIDs stored for this mailbox lately, as fetchUnseen() takes them. */
    private function knownUids(int $userId): array
    {
        $prefix = $this->mailbox->uidPrefix();

        return OutreachInboundMessage::query()
            ->forUser($userId)
            ->where('mailbox', $this->mailbox->key)
            ->whereNotNull('messageUid')
            ->where('created_at', '>=', Carbon::now('Asia/Manila')->subDays(self::RECENT_DAYS + 2)->format('Y-m-d H:i:s'))
            ->get(['messageUid', 'uidValidity'])
            ->map(function ($row) use ($prefix) {
                $uid = (string) $row->messageUid;
                $uid = $prefix !== '' && strpos($uid, $prefix) === 0 ? substr($uid, strlen($prefix)) : $uid;
                $uid = explode('#', $uid, 2)[0];

                return $row->uidValidity !== null && $row->uidValidity !== '' ? $uid . '@' . $row->uidValidity : $uid;
            })
            ->unique()
            ->values()
            ->all();
    }

    /** This mailbox already has this email (by its Message-ID). */
    private function alreadyStored(int $userId, array $message): bool
    {
        $messageId = trim((string) ($message['messageId'] ?? ''));
        if ($messageId === '') {
            return false;
        }

        return OutreachInboundMessage::query()
            ->forUser($userId)
            ->where('mailbox', $this->mailbox->key)
            ->where('direction', OutreachInboundMessage::DIRECTION_INBOUND)
            ->where('messageId', $this->clip($messageId, 255))
            ->exists();
    }

    /** The row holding this number, when it is another email (another Message-ID or UIDVALIDITY). */
    private function otherEmailAt(int $userId, array $payload): ?OutreachInboundMessage
    {
        $held = OutreachInboundMessage::query()->forUser($userId)->where('messageUid', $payload['messageUid'])->first();
        if (!$held) {
            return null;
        }

        $sameId = (string) $held->messageId !== '' && (string) $held->messageId === (string) $payload['messageId'];
        $otherId = (string) $held->messageId !== '' && (string) $payload['messageId'] !== '' && !$sameId;
        $otherValidity = (string) $held->uidValidity !== '' && (string) $payload['uidValidity'] !== ''
            && (string) $held->uidValidity !== (string) $payload['uidValidity'];

        return !$sameId && ($otherId || $otherValidity) ? $held : null;
    }

    /**
     * Message-IDs from In-Reply-To and References, with and without angle brackets.
     *
     * Both forms are tried because the send path decides how it stores its own
     * Message-ID and this side must match either way.
     *
     * @param  array<string,mixed>  $message
     * @return array<int,string>
     */
    private function threadCandidates(array $message): array
    {
        $raw = trim((string) ($message['inReplyTo'] ?? '')) . ' ' . trim((string) ($message['references'] ?? ''));

        if (trim($raw) === '') {
            return [];
        }

        $tokens = [];

        if (preg_match_all('/<([^<>]+)>/', $raw, $matches)) {
            foreach ($matches[1] as $token) {
                $tokens[] = trim($token);
            }
        }

        // Our own parser strips the brackets from In-Reply-To before it gets here.
        foreach (preg_split('/\s+/', $raw) as $piece) {
            $piece = trim((string) $piece, " \t<>,;");
            if ($piece !== '' && strpos($piece, '@') !== false) {
                $tokens[] = $piece;
            }
        }

        $tokens = array_values(array_unique(array_filter($tokens, 'strlen')));

        // The newest ids sit at the end of a References chain; keep those.
        if (count($tokens) > self::MAX_THREAD_CANDIDATES) {
            $tokens = array_slice($tokens, -self::MAX_THREAD_CANDIDATES);
        }

        $candidates = [];
        foreach ($tokens as $token) {
            $candidates[] = $token;
            $candidates[] = '<' . $token . '>';
        }

        return array_values(array_unique($candidates));
    }

    // ==================== AUTO-STOP ====================

    /**
     * A reply or a bounce closes the lead and cancels whatever is still queued for it.
     *
     * This is the whole point of polling: nothing must go out to somebody who has
     * already answered, and nothing must keep going to an address that does not exist.
     */
    private function applyAutoStop(OutreachLead $lead, bool $isBounce, ?OutreachEmailLog $matchedLog): void
    {
        try {
            if ($isBounce) {
                // A real reply outranks a later bounce notification - do not overwrite it.
                if (!in_array($lead->outreachStatus, [OutreachLead::OUTREACH_REPLIED, OutreachLead::OUTREACH_UNSUBSCRIBED], true)) {
                    $lead->update(['outreachStatus' => OutreachLead::OUTREACH_BOUNCED]);
                }

                $this->markLogBounced($lead, $matchedLog);

                // Never mail a dead address again, from any sequence.
                if ((bool) ($this->settings->autoSuppressBounced ?? true) && !empty($lead->email)) {
                    OutreachSuppression::record(
                        (int) $lead->usersId,
                        (string) $lead->email,
                        OutreachSuppression::REASON_BOUNCED,
                        OutreachSuppression::BOUNCE_UNKNOWN,
                        'bounce message',
                        null,
                        (int) $lead->id,
                        $matchedLog ? (int) $matchedLog->id : null
                    );
                }

                return;
            }

            if ($lead->outreachStatus !== OutreachLead::OUTREACH_UNSUBSCRIBED) {
                $lead->update([
                    'outreachStatus' => OutreachLead::OUTREACH_REPLIED,
                    'repliedAt' => Carbon::now('Asia/Manila'),
                ]);
            }

            OutreachEmailLog::query()
                ->active()
                ->forUser((int) $lead->usersId)
                ->where('leadId', $lead->id)
                ->queued()
                ->update([
                    'status' => OutreachEmailLog::STATUS_FAILED,
                    'errorMessage' => 'Cancelled: lead replied',
                ]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Auto-stop failed for lead ' . $lead->id . ': ' . $e->getMessage());
        }
    }

    /**
     * The List-Unsubscribe mailto sends "unsubscribe" as the subject; people also just
     * reply with the word. Only a first line that is nothing but that word counts, so
     * "how do I unsubscribe my guests from your newsletter?" stays a normal reply.
     */
    private function isUnsubscribeRequest(array $message): bool
    {
        $subject = trim((string) ($message['subject'] ?? ''));

        if (preg_match('/^((re|aw|sv|fwd?)\s*:\s*)*unsubscribe\s*$/i', $subject)) {
            return true;
        }

        // The first non-empty line, so the quoted original email below it does not count.
        $firstLine = '';
        foreach (preg_split('/\r\n|\r|\n/', (string) ($message['text'] ?? '')) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $firstLine = $line;
                break;
            }
        }

        return preg_match('/^(please\s+)?(unsubscribe|remove me|stop)(\s+(me|please))?[\s.!]*$/i', $firstLine) === 1;
    }

    /**
     * Stop everything for this person and keep them off every future list.
     */
    private function applyUnsubscribe(OutreachLead $lead, ?OutreachEmailLog $matchedLog): void
    {
        try {
            $lead->update(['outreachStatus' => OutreachLead::OUTREACH_UNSUBSCRIBED]);

            if (!empty($lead->email)) {
                OutreachSuppression::record(
                    (int) $lead->usersId,
                    (string) $lead->email,
                    OutreachSuppression::REASON_UNSUBSCRIBED,
                    OutreachSuppression::BOUNCE_UNKNOWN,
                    'unsubscribe reply',
                    null,
                    (int) $lead->id,
                    $matchedLog ? (int) $matchedLog->id : null
                );
            }
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Unsubscribe-by-reply failed for lead ' . $lead->id . ': ' . $e->getMessage());
        }
    }

    /**
     * Flag the send this bounce refers to - the threaded one when we know it, else
     * the most recent successful send to that lead.
     */
    private function markLogBounced(OutreachLead $lead, ?OutreachEmailLog $matchedLog): void
    {
        $log = $matchedLog;

        if (!$log) {
            $log = OutreachEmailLog::query()
                ->active()
                ->forUser((int) $lead->usersId)
                ->where('leadId', $lead->id)
                ->sent()
                ->orderByDesc('sentAt')
                ->orderByDesc('id')
                ->first();
        }

        if (!$log || $log->status === OutreachEmailLog::STATUS_BOUNCED) {
            return;
        }

        $log->update(['status' => OutreachEmailLog::STATUS_BOUNCED]);
    }

    // ==================== HELPERS ====================

    /**
     * Is this the (usersId, messageUid) unique index rejecting a message we already have?
     */
    private function isDuplicate(QueryException $e): bool
    {
        if ((string) $e->getCode() === '23000') {
            return true;
        }

        $message = $e->getMessage();

        return strpos($message, 'outreach_inbound_user_uid_unique') !== false
            || strpos($message, 'Duplicate entry') !== false
            || strpos($message, '1062') !== false;
    }

    /**
     * The message's own Date header when it parses, otherwise the moment we read it.
     *
     * @param  mixed  $raw
     */
    private function receivedAt($raw): Carbon
    {
        $raw = trim((string) $raw);

        if ($raw !== '') {
            try {
                return Carbon::parse($raw)->timezone('Asia/Manila');
            } catch (\Throwable $e) {
                // A malformed Date header is not worth losing the message over.
                Log::warning('[OutreachEngine] Unparseable inbound date "' . $raw . '"; using the current time.');
            }
        }

        return Carbon::now('Asia/Manila');
    }

    /**
     * Trim a value to its column width, or null when there is nothing to store.
     *
     * @param  mixed  $value
     */
    private function clip($value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }
}
