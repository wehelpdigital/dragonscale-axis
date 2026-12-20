<?php

namespace App\Modules\OutreachEngine\Services\Inbox;

use App\Modules\OutreachEngine\Models\OutreachConversation;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * DMARC reports: the emails Google, Yahoo, Microsoft and others send by themselves to the address
 * named in a domain's DMARC record (2026-12-20, the user: "all dmarc emails should not be counted
 * and should be auto put to trash"). They go straight to the Trash, already read, and count
 * nowhere: not as new or unread, not as a reply, not as a lead.
 *
 * Every conversation belongs to a lead, so a report's sender gets a hidden one (emailSource dmarc,
 * delete_status deleted): only the Trash knows it, every list and number of leads leaves it out. A
 * sender's other emails (a real question from the same address) stay in their own conversation.
 */
class DmarcReports
{
    /** Is this email a DMARC report? */
    public static function is(string $email, string $subject): bool
    {
        $email = strtolower(trim($email));
        $local = Str::before($email, '@');
        $host = Str::after($email, '@');

        // noreply-dmarc-support@google.com, dmarcreport@microsoft.com, noreply@dmarc.yahoo.com
        if (str_contains($local, 'dmarc') || preg_match('/(^|\.)dmarc[.\-]/', $host)) {
            return true;
        }

        // RFC 7489's subject, "Report Domain: example.com Submitter: ...", from any address
        if (preg_match('/^\s*(\[[^\]]{0,40}\]\s*)?(dmarc\s+)?(aggregate\s+)?report\s+domain\s*:/i', $subject)) {
            return true;
        }

        // "DMARC aggregate report for ...": not a person's answer about one
        return !preg_match('/^\s*(re|fw|fwd)\s*:/i', $subject)
            && preg_match('/\bdmarc\b/i', $subject)
            && preg_match('/\b(reports?|aggregate|digest|forensic)\b/i', $subject);
    }

    /** The sender's hidden lead. */
    public static function sender(int $userId, string $email, string $name): OutreachLead
    {
        $email = strtolower(trim($email));
        $lead = OutreachLead::query()->forUser($userId)->where('emailSource', OutreachLead::SOURCE_DMARC)
            ->where('email', $email)->orderBy('id')->first();

        if ($lead) {
            return $lead;
        }

        $lead = new OutreachLead();
        $lead->forceFill([
            'usersId' => $userId,
            'placeId' => 'dmarc:' . $userId . ':' . sha1($email),
            'businessName' => mb_substr(trim($name) !== '' ? trim($name) : $email, 0, 255),
            'email' => $email,
            'emailSource' => OutreachLead::SOURCE_DMARC,
            'enrichmentStatus' => OutreachLead::ENRICHMENT_SKIPPED,
            'outreachStatus' => OutreachLead::OUTREACH_REPLIED,   // no flow ever writes to it
            'notes' => 'Sends DMARC reports. Hidden: its emails go to the Inbox\'s Trash.',
            'delete_status' => 'deleted',
        ])->save();

        return $lead;
    }

    /** The sender's conversation in this mailbox, in the Trash. */
    public static function trash(int $userId, OutreachLead $sender, string $mailbox, ?int $companyId, ?Carbon $at = null): void
    {
        if (!OutreachConversation::tableExists()) {
            return;
        }

        $at = $at ?: Carbon::now('Asia/Manila');
        $mailbox = $mailbox !== '' ? $mailbox : 'main';
        $c = OutreachConversation::query()->active()->forUser($userId)->where('leadId', $sender->id)->where('mailbox', $mailbox)->orderByDesc('id')->first();

        if ($c) {
            $last = $c->lastMessageAt && $c->lastMessageAt->gt($at) ? $c->lastMessageAt : $at;
            $c->update(['trashedAt' => $c->trashedAt ?: Carbon::now('Asia/Manila'), 'lastMessageAt' => $last]);

            return;
        }

        OutreachConversation::create([
            'usersId' => $userId, 'leadId' => $sender->id, 'companyId' => $companyId ?: null, 'mailbox' => $mailbox,
            'status' => OutreachConversation::STATUS_OPEN, 'source' => OutreachConversation::SOURCE_REPLY,
            'handedAt' => $at, 'lastMessageAt' => $at, 'trashedAt' => Carbon::now('Asia/Manila'), 'delete_status' => 'active',
        ]);
    }

    /** A stored email that is a report: under its hidden sender, read, in the Trash. */
    public static function file(OutreachInboundMessage $row): bool
    {
        try {
            $sender = self::sender((int) $row->usersId, (string) $row->senderEmail, (string) $row->senderName);
            $at = $row->receivedAt ?: $row->created_at;
            OutreachInboundMessage::query()->where('id', $row->id)->update(['leadId' => $sender->id, 'readAt' => $row->readAt ?: Carbon::now('Asia/Manila')]);
            self::trash((int) $row->usersId, $sender, (string) $row->mailbox, $row->companyId ? (int) $row->companyId : null, $at ? Carbon::parse($at) : null);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Moving a DMARC report (email #' . $row->id . ') to the Trash failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * The reports that came in before this (a contact each, or in Other mail): to the Trash, read.
     * A contact that only ever sent reports is taken off the leads. Returns how many emails moved.
     */
    public static function sweep(): int
    {
        $moved = 0;

        OutreachInboundMessage::query()->active()->inbound()->where('isBounce', false)
            ->where(function ($q) {
                $q->where('senderEmail', 'like', '%dmarc%')->orWhere('subject', 'like', '%dmarc%')->orWhere('subject', 'like', '%report%domain%');
            })
            ->select(['id', 'usersId', 'leadId', 'senderEmail', 'senderName', 'subject', 'mailbox', 'companyId', 'readAt', 'receivedAt', 'created_at'])
            ->chunkById(200, function ($rows) use (&$moved) {
                $leads = OutreachLead::query()->whereIn('id', $rows->pluck('leadId')->filter()->unique()->all())->get(['id', 'emailSource'])->keyBy('id');
                $left = [];

                foreach ($rows as $row) {
                    $lead = $row->leadId ? $leads->get((int) $row->leadId) : null;
                    if (!self::is((string) $row->senderEmail, (string) $row->subject) || ($lead && $lead->emailSource !== OutreachLead::SOURCE_INBOX)) {
                        continue;   // not one, filed already, or from a lead of a search
                    }

                    if (self::file($row)) {
                        $moved++;
                        if ($lead) {
                            $left[(int) $lead->id] = true;
                        }
                    }
                }

                foreach (array_keys($left) as $id) {
                    if (OutreachInboundMessage::query()->active()->where('leadId', $id)->exists() || OutreachEmailLog::query()->active()->where('leadId', $id)->exists()) {
                        continue;   // they wrote something else too, or we wrote to them
                    }
                    OutreachConversation::query()->where('leadId', $id)->update(['delete_status' => 'deleted']);
                    OutreachLead::query()->where('id', $id)->update(['delete_status' => 'deleted']);
                }
            });

        return $moved;
    }
}
