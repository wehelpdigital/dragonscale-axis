<?php

namespace App\Modules\Crm\Services;

use App\Models\MailFlowSend;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactLead;
use App\Modules\OutreachEngine\Models\OutreachBatchCompany;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\EmailVerifierService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Brings Lead Finder's live emails into the CRM by itself (2027-01-02; the owner: "all the real
 * emails with or without results from the flows should be collected ... that includes those
 * at least opened the emails so that we know who are those people with live emails in which
 * we can send later on another offers in the future ... by company (tagged) ... tag them as
 * leads as well").
 *
 * Who comes in (Crm::settings, CRM > Settings): a Lead Finder lead whose address
 *   - wrote back to one of our mailboxes (replied),
 *   - opened a flow email (the open tracker),
 *   - got a flow email that did not bounce for deliveredDays days ("with or without results"),
 *   - or, when switched on, passed the email check (Reoon: the address exists) without an email.
 * A bounced address never comes in by itself; one on the do-not-email list comes in marked
 * "Do not email" (collectStopped), so nobody emails it from the CRM by mistake.
 *
 * Each comes in tagged with the companies its emails were for (outreach_email_logs.companyId,
 * the reply's mailbox; the main mailbox with no company = noCompanyBusiness) and "Lead". The
 * same address on several leads (or several accounts) is one contact; every lead is linked
 * (crm_contact_leads). A contact already in the CRM (added by hand, imported) is kept up to
 * date the same way: its email status, counts, companies and "Do not email", never its own
 * details or tags.
 *
 * How it knows what changed: cursors (crm_settings state.cursor.*) over the email logs
 * (updated_at: a send, an open or a bounce changes the row), the replies (id), the sends that
 * became deliveredDays old (sentAt), the leads whose check passed (updated_at), the CRM's own
 * flow emails (mailflow_sends of crm_* audiences) and the do-not-email list. The first run goes
 * through everything, a part at a time. crm:collect runs it every 5 minutes.
 */
class CrmCollector
{
    /** Rows read from each source in one round. */
    public const CHUNK = 500;

    /** Addresses looked at together. */
    private const BATCH = 150;

    /** @var array<int, ?string> outreach company id => businessKey */
    private array $businessOf = [];

    private array $settings;

    private Carbon $now;

    private array $counts = ['looked' => 0, 'added' => 0, 'updated' => 0];

    public function __construct(?Carbon $now = null)
    {
        $this->now = $now ?? Carbon::now();
        $this->settings = Crm::settings();
    }

    public static function leadFinderThere(): bool
    {
        try {
            return Schema::hasTable('outreach_leads') && Schema::hasTable('outreach_email_logs');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Goes through what changed since the last run, a round at a time, until nothing is left
     * or $seconds have gone. @return array{looked: int, added: int, updated: int, done: bool}
     */
    public function run(int $seconds = 45): array
    {
        if (! Crm::installed() || ! self::leadFinderThere()) {
            return $this->counts + ['done' => true];
        }
        $started = microtime(true);
        $done = false;
        while (! $done && microtime(true) - $started < $seconds) {
            $done = $this->round() === 0;
        }
        Crm::putState('lastRun', ['at' => $this->now->toDateTimeString(), 'done' => $done] + $this->counts);

        return $this->counts + ['done' => $done];
    }

    /** One round over every source. Returns how many source rows it read. */
    public function round(): int
    {
        $read = 0;
        $emails = [];
        $leadIds = [];

        // 1. the flow emails: sent, opened or bounced since the last look
        [$rows, $n] = $this->after('log', OutreachEmailLog::query()->whereNotNull('leadId')
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED]), 'updated_at', ['id', 'leadId', 'updated_at']);
        $read += $n;
        $leadIds = array_merge($leadIds, $rows->pluck('leadId')->all());

        // 2. the Mailbox: replies, bounces and what was written from it (the CRM's own emails too)
        [$rows, $n] = $this->after('inbound', OutreachInboundMessage::query(), 'id', ['id', 'leadId', 'senderEmail', 'direction']);
        $read += $n;
        $leadIds = array_merge($leadIds, $rows->pluck('leadId')->filter()->all());
        $emails = array_merge($emails, $rows->where('direction', OutreachInboundMessage::DIRECTION_INBOUND)->pluck('senderEmail')->all());

        // 3. the emails that have now gone deliveredDays without a bounce
        if ($this->settings['collectDelivered']) {
            $edge = $this->now->copy()->subDays($this->settings['deliveredDays']);
            [$rows, $n] = $this->after('delivered', OutreachEmailLog::query()->whereNotNull('leadId')->where('status', OutreachEmailLog::STATUS_SENT)
                ->whereNotNull('sentAt')->where('sentAt', '<=', $edge), 'sentAt', ['id', 'leadId', 'sentAt']);
            $read += $n;
            $leadIds = array_merge($leadIds, $rows->pluck('leadId')->all());
        }

        // 4. the leads whose address passed the email check
        if ($this->settings['collectChecked']) {
            [$rows, $n] = $this->after('checked', OutreachLead::query()->where('verificationStatus', OutreachLead::VERIFY_VERIFIED)
                ->whereIn('verificationResult', EmailVerifierService::GOOD_RESULTS), 'updated_at', ['id', 'updated_at']);
            $read += $n;
            $leadIds = array_merge($leadIds, $rows->pluck('id')->all());
        }

        // 5. the CRM's own flow emails (sent, opened, clicked)
        if (Schema::hasTable('mailflow_sends')) {
            [$rows, $n] = $this->after('crmSends', MailFlowSend::query()->where('audience', 'like', CrmFlows::PREFIX . '%'), 'updated_at', ['id', 'toEmail', 'updated_at']);
            $read += $n;
            $emails = array_merge($emails, $rows->pluck('toEmail')->all());
        }

        // 6. the do-not-email list
        if (Schema::hasTable('outreach_suppressions')) {
            [$rows, $n] = $this->after('stops', OutreachSuppression::query(), 'updated_at', ['id', 'email', 'updated_at']);
            $read += $n;
            $emails = array_merge($emails, $rows->pluck('email')->all());
        }

        if ($leadIds) {
            foreach (array_chunk(array_unique(array_map('intval', $leadIds)), 900) as $ids) {
                $emails = array_merge($emails, OutreachLead::query()->whereIn('id', $ids)->whereNotNull('email')->pluck('email')->all());
            }
        }

        $emails = array_values(array_unique(array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)), $emails),
            fn ($e) => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL))));
        foreach (array_chunk($emails, self::BATCH) as $batch) {
            $this->collect($batch, true);
        }

        return $read;
    }

    /**
     * Brings these addresses up to date in the CRM: a contact that is there is updated; one
     * that is not comes in when Lead Finder shows it is live ($create) and the settings say so.
     */
    public function collect(array $emails, bool $create): void
    {
        if (! $emails) {
            return;
        }
        $evidence = $this->evidence($emails);
        $contacts = CrmContact::whereIn('email', $emails)->get()->keyBy('email');
        foreach ($emails as $email) {
            $ev = $evidence[$email] ?? null;
            if (! $ev) {
                continue;
            }
            $this->counts['looked']++;
            $contact = $contacts[$email] ?? null;
            try {
                if ($contact) {
                    if ($contact->delete_status === 'active' && $this->apply($contact, $ev, false)) {
                        $this->counts['updated']++;
                    }
                } elseif ($create && ($why = $this->why($ev)) !== null) {
                    $this->make($email, $ev, $why);
                    $this->counts['added']++;
                }
            } catch (QueryException $e) {
                // the same address made at the same moment by another run: the next run updates it
                Log::info('[CRM] ' . $email . ' was not collected this time: ' . $e->getMessage());
            }
        }
    }

    /** Brings one contact up to date from Lead Finder now (after it is added or its address changes). */
    public static function refresh(CrmContact $contact): void
    {
        if (! $contact->email || ! self::leadFinderThere()) {
            return;
        }
        $me = new self();
        $ev = $me->evidence([$contact->email])[$contact->email] ?? null;
        if ($ev) {
            $me->apply($contact, $ev, false);
        }
    }

    // ==================== what Lead Finder knows ====================

    /**
     * What is known about each address: its leads, the flow emails, opens, bounces, replies,
     * the email check, the do-not-email list, the companies and the CRM's own flow emails.
     *
     * @return array<string, array>
     */
    public function evidence(array $emails): array
    {
        $out = [];
        $leads = $this->emailIn(OutreachLead::query()->active(), 'email', $emails)
            ->get(['id', 'usersId', 'batchId', 'businessName', 'category', 'aiCategory', 'address', 'city', 'province', 'phone', 'website',
                'email', 'emailSource', 'verificationStatus', 'verificationResult', 'aiSearchNote', 'outreachStatus', 'updated_at']);
        $byLead = [];
        foreach ($leads as $l) {
            $e = mb_strtolower(trim((string) $l->email));
            $out[$e] = $out[$e] ?? self::blank();
            $out[$e]['leads'][] = $l;
            $byLead[(int) $l->id] = $e;
            if ($l->verificationStatus === OutreachLead::VERIFY_VERIFIED && in_array((string) $l->verificationResult, EmailVerifierService::GOOD_RESULTS, true)) {
                $out[$e]['checked'] = true;
            }
            if ($l->outreachStatus === OutreachLead::OUTREACH_UNSUBSCRIBED) {
                $out[$e]['stopped'] = $out[$e]['stopped'] ?? 'Unsubscribed from a Lead Finder email';
            }
            if ($l->outreachStatus === OutreachLead::OUTREACH_BOUNCED) {
                $out[$e]['bounced'] = true;
            }
        }

        if ($byLead) {
            foreach (array_chunk(array_keys($byLead), 900) as $ids) {
                $logs = OutreachEmailLog::query()->whereIn('leadId', $ids)->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])
                    ->where(fn ($q) => $q->whereNull('delete_status')->orWhere('delete_status', 'active'))
                    ->get(['id', 'leadId', 'status', 'sentAt', 'openedAt', 'lastOpenedAt', 'openCount', 'bouncedAt', 'companyId', 'mailbox', 'flowId', 'subjectUsed', 'updated_at']);
                foreach ($logs as $log) {
                    $e = $byLead[(int) $log->leadId] ?? null;
                    if ($e === null) {
                        continue;
                    }
                    $ev = &$out[$e];
                    $sentAt = $log->sentAt ? Carbon::parse($log->sentAt) : null;
                    $ev['sent']++;
                    if ($log->flowId) {
                        $ev['fromFlows'] = true;
                    }
                    if ($sentAt && (! $ev['lastSentAt'] || $sentAt->gt($ev['lastSentAt']))) {
                        $ev['lastSentAt'] = $sentAt;
                        $ev['lastSubject'] = (string) $log->subjectUsed;
                    }
                    if ($log->status === OutreachEmailLog::STATUS_BOUNCED || $log->bouncedAt) {
                        $at = $log->bouncedAt ? Carbon::parse($log->bouncedAt) : Carbon::parse($log->updated_at);
                        $ev['bounced'] = true;
                        $ev['bouncedAt'] = $ev['bouncedAt'] && $ev['bouncedAt']->gt($at) ? $ev['bouncedAt'] : $at;
                    } elseif ($sentAt && $sentAt->lte($this->now->copy()->subDays($this->settings['deliveredDays']))) {
                        $ev['deliveredOld'] = true;
                    }
                    if ($log->openedAt) {
                        $first = Carbon::parse($log->openedAt);
                        $last = $log->lastOpenedAt ? Carbon::parse($log->lastOpenedAt) : $first;
                        $ev['opens'] += max(1, (int) $log->openCount);
                        $ev['firstOpenedAt'] = $ev['firstOpenedAt'] && $ev['firstOpenedAt']->lt($first) ? $ev['firstOpenedAt'] : $first;
                        $ev['lastOpenedAt'] = $ev['lastOpenedAt'] && $ev['lastOpenedAt']->gt($last) ? $ev['lastOpenedAt'] : $last;
                        $ev['openedSubject'] = $ev['openedSubject'] ?? (string) $log->subjectUsed;
                    }
                    if (($key = $this->businessFor($log->companyId, $log->mailbox)) !== null) {
                        $ev['companies'][$key] = true;
                    }
                    unset($ev);
                }
            }
        }

        // the Mailbox: their replies (by lead, or by the sender's address), bounces, and what was written to them
        $inbound = OutreachInboundMessage::query()
            ->where(fn ($q) => $q->whereNull('delete_status')->orWhere('delete_status', 'active'))
            ->where(function ($q) use ($byLead, $emails) {
                $q->whereIn('leadId', array_keys($byLead) ?: [0]);
                $q->orWhere(function ($in) use ($emails) {
                    $in->where('direction', OutreachInboundMessage::DIRECTION_INBOUND);
                    $this->emailIn($in, 'senderEmail', $emails);
                });
            })->get(['id', 'leadId', 'senderEmail', 'direction', 'outKind', 'isBounce', 'receivedAt', 'created_at', 'companyId', 'mailbox', 'subject']);
        $seen = [];
        foreach ($inbound as $m) {
            $inboundOne = $m->direction === OutreachInboundMessage::DIRECTION_INBOUND;
            $e = $byLead[(int) $m->leadId] ?? ($inboundOne ? mb_strtolower(trim((string) $m->senderEmail)) : null);
            if ($e === null || ! in_array($e, $emails, true) || isset($seen[$m->id])) {
                continue;
            }
            $seen[$m->id] = true;
            $out[$e] = $out[$e] ?? self::blank();
            $ev = &$out[$e];
            $at = Carbon::parse($m->receivedAt ?: $m->created_at);
            if (! $inboundOne) {
                // written from the Mailbox (or the CRM): an email sent, not a forward to someone else
                if ($m->outKind !== OutreachInboundMessage::OUT_FORWARD) {
                    $ev['mailboxSent']++;
                    if (! $ev['lastSentAt'] || $at->gt($ev['lastSentAt'])) {
                        $ev['lastSentAt'] = $at;
                    }
                }
                unset($ev);
                continue;
            }
            if ($m->isBounce) {
                $ev['bounced'] = true;
                $ev['bouncedAt'] = $ev['bouncedAt'] && $ev['bouncedAt']->gt($at) ? $ev['bouncedAt'] : $at;
                unset($ev);
                continue;
            }
            $ev['replies']++;
            if (! $ev['lastRepliedAt'] || $at->gt($ev['lastRepliedAt'])) {
                $ev['lastRepliedAt'] = $at;
                $ev['replySubject'] = (string) $m->subject;
            }
            if (($key = $this->businessFor($m->companyId, $m->mailbox)) !== null) {
                $ev['companies'][$key] = true;
            }
            unset($ev);
        }

        // the do-not-email list (any account)
        if (Schema::hasTable('outreach_suppressions')) {
            $labels = OutreachSuppression::getReasonLabels();
            foreach ($this->emailIn(OutreachSuppression::query()->active()->blocking(), 'email', $emails)->get(['email', 'reason', 'suppressedAt']) as $s) {
                $e = mb_strtolower(trim((string) $s->email));
                if (! isset($out[$e])) {
                    continue; // only for an address the CRM has or Lead Finder knows
                }
                if ($s->reason === OutreachSuppression::REASON_BOUNCED) {
                    $out[$e]['bounced'] = true;
                    $out[$e]['bouncedAt'] = $out[$e]['bouncedAt'] ?? ($s->suppressedAt ? Carbon::parse($s->suppressedAt) : $this->now);
                } else {
                    $out[$e]['stopped'] = 'Lead Finder\'s do-not-email list: ' . mb_strtolower($labels[$s->reason] ?? $s->reason);
                }
            }
        }

        // the CRM's own flow emails
        if (Schema::hasTable('mailflow_sends')) {
            $sends = $this->emailIn(MailFlowSend::query()->where('audience', 'like', CrmFlows::PREFIX . '%')->where('status', 'sent'), 'toEmail', $emails)
                ->get(['toEmail', 'audience', 'sentAt', 'openedAt', 'clickedAt', 'opens', 'subject']);
            foreach ($sends as $s) {
                $e = mb_strtolower(trim((string) $s->toEmail));
                $out[$e] = $out[$e] ?? self::blank();
                $ev = &$out[$e];
                $ev['crmSent']++;
                $sentAt = $s->sentAt ? Carbon::parse($s->sentAt) : null;
                if ($sentAt && (! $ev['lastSentAt'] || $sentAt->gt($ev['lastSentAt']))) {
                    $ev['lastSentAt'] = $sentAt;
                }
                if ($s->clickedAt) {
                    $ev['clicked'] = true;
                }
                if ($s->openedAt) {
                    $first = Carbon::parse($s->openedAt);
                    $ev['opens'] += max(1, (int) $s->opens);
                    $ev['firstOpenedAt'] = $ev['firstOpenedAt'] && $ev['firstOpenedAt']->lt($first) ? $ev['firstOpenedAt'] : $first;
                    $ev['lastOpenedAt'] = $ev['lastOpenedAt'] && $ev['lastOpenedAt']->gt($first) ? $ev['lastOpenedAt'] : $first;
                }
                unset($ev);
            }
        }

        // a lead found by the email check but never emailed: the companies its search is for
        foreach ($out as $e => &$ev) {
            if (! $ev['companies'] && $ev['sent'] === 0 && $ev['leads']) {
                $batchIds = array_values(array_filter(array_map(fn ($l) => (int) $l->batchId, $ev['leads'])));
                if ($batchIds && Schema::hasTable('outreach_batch_companies')) {
                    foreach (OutreachBatchCompany::query()->whereIn('batchId', $batchIds)->pluck('companyId') as $cid) {
                        if (($key = $this->businessFor((int) $cid, null, false)) !== null) {
                            $ev['companies'][$key] = true;
                        }
                    }
                }
            }
        }
        unset($ev);

        return $out;
    }

    private static function blank(): array
    {
        return [
            'leads' => [], 'sent' => 0, 'crmSent' => 0, 'mailboxSent' => 0, 'fromFlows' => false, 'lastSentAt' => null, 'lastSubject' => null,
            'opens' => 0, 'firstOpenedAt' => null, 'lastOpenedAt' => null, 'openedSubject' => null, 'clicked' => false,
            'replies' => 0, 'lastRepliedAt' => null, 'replySubject' => null,
            'bounced' => false, 'bouncedAt' => null, 'deliveredOld' => false, 'checked' => false, 'stopped' => null, 'companies' => [],
        ];
    }

    /** Why this address comes into the CRM by itself, or null when it does not (yet). */
    public function why(array $ev): ?string
    {
        $s = $this->settings;
        if (! $s['collect'] || ! $ev['leads']) {
            return null;
        }
        // a real Lead Finder lead (found by a search or emailed by a flow), not just someone the Inbox wrote to
        $real = $ev['fromFlows'] || collect($ev['leads'])->contains(fn ($l) => ! in_array($l->emailSource, [OutreachLead::SOURCE_INBOX, OutreachLead::SOURCE_DMARC], true));
        if (! $real) {
            return null;
        }
        if ($ev['stopped'] && ! $s['collectStopped']) {
            return null;
        }
        if ($s['collectReplied'] && $ev['replies'] > 0) {
            return 'replied' . ($ev['replySubject'] ? ' ("' . mb_substr($ev['replySubject'], 0, 80) . '")' : '');
        }
        if ($ev['bounced']) {
            return null;
        }
        if ($s['collectOpened'] && $ev['opens'] > 0) {
            return 'opened a flow email' . ($ev['openedSubject'] ? ' ("' . mb_substr($ev['openedSubject'], 0, 80) . '")' : '');
        }
        if ($s['collectDelivered'] && $ev['deliveredOld']) {
            return 'got ' . $ev['sent'] . ' flow email' . ($ev['sent'] === 1 ? '' : 's') . ' and none bounced in ' . $s['deliveredDays'] . ' day' . ($s['deliveredDays'] === 1 ? '' : 's');
        }
        if ($s['collectChecked'] && $ev['checked'] && $ev['sent'] === 0) {
            return 'passed the email check (the address exists)';
        }

        return null;
    }

    /** The status the evidence shows: the strongest sign, or bounced when a bounce came after it. */
    public static function statusOf(array $ev): array
    {
        $positive = null;
        $at = null;
        if ($ev['replies'] > 0) {
            [$positive, $at] = ['replied', $ev['lastRepliedAt']];
        } elseif ($ev['clicked']) {
            [$positive, $at] = ['clicked', $ev['lastOpenedAt']];
        } elseif ($ev['opens'] > 0) {
            [$positive, $at] = ['opened', $ev['lastOpenedAt']];
        }
        if ($ev['bounced'] && (! $positive || ! $at || ($ev['bouncedAt'] && $ev['bouncedAt']->gt($at)))) {
            return ['bounced', $ev['bouncedAt']];
        }
        if ($positive) {
            return [$positive, $at];
        }
        if ($ev['sent'] + $ev['crmSent'] + $ev['mailboxSent'] > 0) {
            return ['delivered', $ev['lastSentAt']];
        }
        if ($ev['checked']) {
            return ['checked', null];
        }

        return ['unknown', null];
    }

    // ==================== into the CRM ====================

    private function make(string $email, array $ev, string $why): CrmContact
    {
        $lead = $this->bestLead($ev['leads']);
        [$first, $last] = self::personOf((string) ($lead->aiSearchNote ?? ''));
        $website = trim((string) ($lead->website ?? ''));
        if ($website !== '' && preg_match('#facebook\.com|fb\.com#i', $website)) {
            $website = '';
        }
        $contact = CrmContact::create([
            'email' => $email,
            'firstName' => $first,
            'lastName' => $last,
            'businessName' => $lead ? mb_substr((string) $lead->businessName, 0, 191) ?: null : null,
            'phone' => $lead && $lead->phone ? mb_substr((string) $lead->phone, 0, 60) : null,
            'website' => $website !== '' ? mb_substr($website, 0, 255) : null,
            'address' => $lead && $lead->address ? mb_substr((string) $lead->address, 0, 255) : null,
            'town' => $lead && $lead->city ? mb_substr((string) $lead->city, 0, 120) : null,
            'province' => $lead && $lead->province ? mb_substr((string) $lead->province, 0, 120) : null,
            'country' => 'Philippines',
            'category' => $lead ? (mb_substr((string) ($lead->aiCategory ?: $lead->category), 0, 120) ?: null) : null,
            'source' => CrmContact::SOURCE_LEAD_FINDER,
            'usersId' => $lead ? (int) $lead->usersId : null,
            'emailStatus' => 'unknown',
            'lastActivityAt' => $this->now,
            'delete_status' => 'active',
        ]);
        CrmContacts::log($contact, 'created', 'Came in from Lead Finder: ' . $why, null, ['leadIds' => array_map(fn ($l) => (int) $l->id, $ev['leads'])], 'created', null, $this->now);
        if ($this->settings['tagLead']) {
            CrmContacts::addTag($contact, (int) Crm::leadTag()->id, 'auto', null);
        }
        $this->apply($contact, $ev, true);

        return $contact;
    }

    /** Puts what Lead Finder knows on the contact. Returns whether anything changed. */
    public function apply(CrmContact $contact, array $ev, bool $isNew): bool
    {
        $changed = false;
        foreach ($ev['leads'] as $l) {
            $link = CrmContactLead::where('leadId', $l->id)->first();
            if (! $link) {
                try {
                    CrmContactLead::create(['contactId' => $contact->id, 'leadId' => (int) $l->id, 'usersId' => (int) $l->usersId]);
                } catch (QueryException $e) {
                    // linked at the same moment
                }
            } elseif ((int) $link->contactId !== (int) $contact->id) {
                $link->update(['contactId' => $contact->id]);
            }
        }
        if (! $contact->usersId && $ev['leads']) {
            $contact->usersId = (int) $this->bestLead($ev['leads'])->usersId;
        }

        foreach (array_keys($ev['companies']) as $key) {
            if (CrmContacts::addCompany($contact, $key, 'auto', null, 'Lead Finder emailed them for it')) {
                $changed = true;
            }
        }

        [$status, $at] = self::statusOf($ev);
        $was = (string) $contact->emailStatus;
        $counts = [
            'opens' => (int) $ev['opens'],
            'replies' => (int) $ev['replies'],
            'emailsSent' => (int) $ev['sent'] + (int) $ev['crmSent'] + (int) $ev['mailboxSent'],
            'firstOpenedAt' => $ev['firstOpenedAt'],
            'lastOpenedAt' => $ev['lastOpenedAt'],
            'lastRepliedAt' => $ev['lastRepliedAt'],
            'lastEmailedAt' => $ev['lastSentAt'],
            'bouncedAt' => $ev['bouncedAt'],
        ];
        foreach ($counts as $col => $v) {
            $old = $contact->{$col};
            if ($v instanceof Carbon || ($v === null && $old instanceof Carbon)) {
                // a date never goes back (a lead deleted in Lead Finder takes nothing away)
                if ($v === null || ($old && ($col === 'firstOpenedAt' ? $v->gte($old) : $v->lte($old)))) {
                    continue;
                }
            } elseif ($old == $v) {
                continue;
            }
            $contact->{$col} = $v;
            $changed = true;
        }
        if ($status !== $was && ($status === 'bounced' || (CrmContact::RANK[$status] ?? 0) > (CrmContact::RANK[$was] ?? 0) || $was === 'bounced')) {
            $contact->emailStatus = $status;
            $contact->emailStatusAt = $at ?? $this->now;
            $changed = true;
            if (! $isNew || $status !== 'unknown') {
                CrmContacts::log($contact, 'status', 'Email status: ' . CrmContact::STATUSES[$status], self::statusNote($status, $ev), null,
                    'status:' . $status . ':' . ($at ? $at->format('YmdHi') : 'x'), null, $at ?? $this->now);
            }
        }
        if ($ev['stopped'] && ! $contact->doNotEmail) {
            $contact->doNotEmail = true;
            $contact->doNotEmailWhy = mb_substr($ev['stopped'], 0, 255);
            $contact->doNotEmailAt = $this->now;
            $changed = true;
            CrmContacts::log($contact, 'donotemail', 'Marked "Do not email": ' . $ev['stopped'], null, null, 'stop:' . md5($ev['stopped']), null, $this->now);
            CrmFlows::stopContact($contact, $ev['stopped']);
        }
        if ($status === 'bounced' && $was !== 'bounced') {
            CrmFlows::stopContact($contact, 'Their address bounced');
        }
        if ($changed || $contact->isDirty()) {
            $contact->save();
        }

        return $changed;
    }

    private static function statusNote(string $status, array $ev): ?string
    {
        return match ($status) {
            'replied' => $ev['replySubject'] ? 'They wrote back: "' . mb_substr($ev['replySubject'], 0, 120) . '"' : 'They wrote back.',
            'opened' => $ev['opens'] . ' open' . ($ev['opens'] === 1 ? '' : 's') . ' so far. Opens are a rough sign: some mail apps open every email by themselves.',
            'clicked' => 'They clicked a link in a CRM email.',
            'delivered' => 'Emailed ' . ($ev['sent'] + $ev['crmSent'] + $ev['mailboxSent']) . '×, no bounce.',
            'bounced' => 'The mail server sent the email back: the address does not take email.',
            default => null,
        };
    }

    /** The lead to copy details from: one with a business name and a phone, the newest first. */
    private function bestLead(array $leads): ?OutreachLead
    {
        if (! $leads) {
            return null;
        }
        usort($leads, fn ($a, $b) => [(int) ((bool) $b->businessName), (int) ((bool) $b->phone), (int) $b->id] <=> [(int) ((bool) $a->businessName), (int) ((bool) $a->phone), (int) $a->id]);

        return $leads[0];
    }

    /** "Contact person: Ana Cruz" in the AI research's note: [first, last]. */
    public static function personOf(string $note): array
    {
        if (! preg_match('/Contact person:\s*([^|\n]{2,80})/u', $note, $m)) {
            return [null, null];
        }
        $name = trim(preg_replace('/\s*\(.*$/u', '', trim($m[1])));
        $name = preg_replace('/^(Mr|Mrs|Ms|Dr|Engr|Atty)\.?\s+/iu', '', $name);
        if ($name === '' || preg_match('/\d|@|owner|manager|staff|team/iu', $name)) {
            return [null, null];
        }
        $parts = preg_split('/\s+/u', $name);
        $first = array_shift($parts);

        return [mb_substr($first, 0, 80), $parts ? mb_substr(implode(' ', $parts), 0, 80) : null];
    }

    // ==================== helpers ====================

    /** The business an email was for: its company, else (the main mailbox) the setting's. */
    private function businessFor($companyId, ?string $mailbox, bool $mainFallback = true): ?string
    {
        $id = (int) $companyId;
        if ($id <= 0 && $mailbox && preg_match('/^c(\d+)$/', $mailbox, $m)) {
            $id = (int) $m[1];
        }
        if ($id > 0) {
            if (! array_key_exists($id, $this->businessOf)) {
                $this->businessOf[$id] = OutreachCompany::tableExists() ? (OutreachCompany::query()->where('id', $id)->value('businessKey') ?: null) : null;
            }
            $key = $this->businessOf[$id];

            return $key && Crm::company($key) ? $key : null;
        }
        if (! $mainFallback) {
            return null;
        }
        $key = $this->settings['noCompanyBusiness'];

        return $key !== '' ? $key : null;
    }

    /** $col IN (addresses), without case (MySQL's collation already ignores it, so its index is used). */
    private function emailIn($q, string $col, array $emails, bool $or = false)
    {
        $emails = $emails ?: ['-'];
        if (DB::connection()->getDriverName() === 'mysql') {
            return $or ? $q->orWhereIn($col, $emails) : $q->whereIn($col, $emails);
        }
        $marks = implode(',', array_fill(0, count($emails), '?'));

        return $or ? $q->orWhereRaw('LOWER(' . $col . ') IN (' . $marks . ')', $emails) : $q->whereRaw('LOWER(' . $col . ') IN (' . $marks . ')', $emails);
    }

    /**
     * The rows of a source after its cursor (by $col, then id), CHUNK at a time; moves the cursor.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: int}
     */
    private function after(string $name, Builder $q, string $col, array $select): array
    {
        $cursor = (array) Crm::state('cursor.' . $name, []);
        $atValue = $cursor['at'] ?? null;
        $atId = (int) ($cursor['id'] ?? 0);
        if (! in_array($col, $select, true)) {
            $select[] = $col;
        }
        if ($col === 'id') {
            $q->where('id', '>', $atId);
        } elseif ($atValue !== null) {
            $q->where(function ($w) use ($col, $atValue, $atId) {
                $w->where($col, '>', $atValue)->orWhere(function ($same) use ($col, $atValue, $atId) {
                    $same->where($col, $atValue)->where('id', '>', $atId);
                });
            });
        }
        $rows = $q->orderBy($col)->orderBy('id')->limit(self::CHUNK)->get($select);
        if ($rows->isNotEmpty()) {
            $last = $rows->last();
            $v = $last->getRawOriginal($col);
            Crm::putState('cursor.' . $name, ['at' => $col === 'id' ? null : (string) $v, 'id' => (int) $last->id]);
        }

        return [$rows, $rows->count()];
    }
}
