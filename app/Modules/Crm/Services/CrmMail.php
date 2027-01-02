<?php

namespace App\Modules\Crm\Services;

use App\Models\MailFlow;
use App\Models\MailFlowSend;
use App\Models\User;
use App\Modules\Crm\Models\CrmContact;
use App\Modules\Crm\Models\CrmContactLead;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Inbox\MailboxInbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Services\MailFlows\MailFlows;
use App\Services\MailFlows\MailFlowSender;
use App\Services\TouristGuide\InquiryMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * CRM > a contact > Email (2027-01-02): one email written by hand to a contact, from the
 * mailbox of one of our companies, and every email with them.
 *
 *  - mailboxes(): per company of ours, the mailbox that writes for it: the Lead Finder company
 *    with that business in Mailbox > Settings > Company mailboxes (its own, or the main one when
 *    it uses it); the company of the main mailbox (Settings' "noCompanyBusiness", John Tugare)
 *    is the main mailbox itself; or what to set up first.
 *  - send(): checks whyNot (Do not email, bounced, Lead Finder's do-not-email list, unsubscribed
 *    from that company's CRM emails), fills the merge fields ({first_name|there}, the custom
 *    fields by key), refuses unknown ones, and sends through the Mailbox (MailboxInbox::compose,
 *    module "crm"): kept in Mailbox > Inbox in the person's conversation, their answer read into
 *    it, and the contact brought up to date from it (CrmCollector::refresh).
 *  - history(): the Inbox's emails with them, Lead Finder's flow emails and every Email flow's
 *    emails to the address (the CRM's own and the other modules'), newest first.
 *
 * The mailboxes are Lead Finder's, which are kept per account: the contact's owner's (the account
 * whose lead it came from), else the first account's, as the Email flows do.
 */
class CrmMail extends InquiryMail
{
    public const MODULE = 'crm';

    /** The account whose Lead Finder mailboxes write to this contact. */
    public static function owner(?CrmContact $contact = null): int
    {
        $id = (int) ($contact->usersId ?? 0);
        if ($id > 0 && User::whereKey($id)->exists()) {
            return $id;
        }

        return (int) User::query()->min('id');
    }

    /**
     * Each company of ours and the mailbox that writes for it.
     *
     * @return array<int, array{business: string, name: string, color: string, ok: bool, problem: ?string, mailbox: ?string,
     *               companyId: ?int, from: ?string, usesMain: bool, canRead: bool, theirs: bool}>
     */
    public static function mailboxes(?CrmContact $contact = null): array
    {
        $theirs = $contact ? $contact->businessKeys() : [];
        $owner = self::owner($contact);
        $mainBusiness = Crm::settings()['noCompanyBusiness'];
        $boxes = null;
        $byBusiness = [];
        try {
            if ($owner > 0 && OutreachCompany::tableExists()) {
                $boxes = new Mailboxes(OutreachSetting::forUserOrNew($owner));
                foreach ($boxes->companies() as $company) {
                    if ($company->businessKey) {
                        $byBusiness[$company->businessKey][] = $company;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[CRM] The mailboxes could not be read: ' . $e->getMessage());
        }

        $out = [];
        foreach (Crm::companies() as $key => $c) {
            $row = ['business' => $key, 'name' => $c['name'], 'color' => $c['color'], 'ok' => false, 'problem' => null, 'mailbox' => null,
                'companyId' => null, 'from' => null, 'usesMain' => false, 'canRead' => false, 'theirs' => in_array($key, $theirs, true)];
            if (! $boxes) {
                $out[] = ['problem' => 'Lead Finder\'s mailboxes are not set up yet (Mailbox > Settings).'] + $row;
                continue;
            }
            $box = null;
            $company = null;
            foreach ($byBusiness[$key] ?? [] as $each) {
                $try = $boxes->forCompanyId((int) $each->id);
                if (! $box || (! $box->smtpReady() && $try->smtpReady())) {
                    [$box, $company] = [$try, $each];
                }
            }
            if (! $box && $key === $mainBusiness) {
                $box = $boxes->main();
            }
            if (! $box) {
                $out[] = ['problem' => $c['name'] . ' has no mailbox yet. Add the company ' . $c['name'] . ' in Mailbox > Settings > Company mailboxes, with its sending (SMTP) details.'] + $row;
                continue;
            }
            $out[] = [
                'ok' => $box->smtpReady(),
                'problem' => $box->smtpReady() ? null : ($box->isMain()
                    ? 'The main mailbox cannot send yet. Add its SMTP details in Mailbox > Settings > Sending.'
                    : $c['name'] . '\'s mailbox cannot send yet. Add its SMTP details in Mailbox > Settings > Company mailboxes.'),
                'mailbox' => $box->key,
                'companyId' => $company ? (int) $company->id : null,
                'from' => $box->address() !== '' ? $box->address() : null,
                'usesMain' => $box->isMain(),
                'canRead' => $box->imapReady(),
            ] + $row;
        }

        // the contact's own companies first, then the ones that can send
        usort($out, fn ($a, $b) => [(int) $b['theirs'], (int) $b['ok']] <=> [(int) $a['theirs'], (int) $a['ok']]);

        return $out;
    }

    /** The company a new email to this contact starts from: theirs that can send, else any that can. */
    public static function defaultBusiness(array $mailboxes): ?string
    {
        foreach ($mailboxes as $m) {
            if ($m['ok']) {
                return $m['business'];
            }
        }

        return $mailboxes[0]['business'] ?? null;
    }

    /** The merge fields this email uses that the CRM does not know ({company_size} with no such field). */
    public static function unknownTokens(string $text): array
    {
        $known = ['site_link' => true];
        foreach (Crm::tokens() as $t) {
            $known[trim($t['token'], '{}')] = true;
        }
        preg_match_all('/\{([a-z_]{1,40})(?:\|[^{}]{0,200})?\}/i', $text, $m);
        $out = [];
        foreach (array_unique(array_map('strtolower', $m[1] ?? [])) as $k) {
            if (! isset($known[$k])) {
                $out[] = '{' . $k . '}';
            }
        }

        return $out;
    }

    /** The email's words with this contact's details in. */
    public static function fill(CrmContact $contact, string $business, string $text): string
    {
        $values = CrmFlows::values($contact);
        $values['site_link'] = rtrim((string) (Crm::company($business)['website'] ?? ''), '/');

        return MailFlowSender::fill($text, $values);
    }

    /**
     * Sends one email to the contact from this company's mailbox.
     *
     * @return array{ok: bool, message: string, conversationUrl: ?string}
     */
    public static function send(CrmContact $contact, string $business, string $subject, string $body, string $cc, ?int $by): array
    {
        $fail = fn (string $why) => ['ok' => false, 'message' => $why, 'conversationUrl' => null];
        if (! Crm::company($business)) {
            return $fail('Pick the company the email is from.');
        }
        if (($why = CrmContacts::whyNot($contact, $business)) !== null) {
            return $fail('Not sent: ' . $why);
        }
        $subject = trim($subject);
        $body = trim($body);
        if ($subject === '' || $body === '') {
            return $fail('Write a subject and the email.');
        }
        if ($unknown = self::unknownTokens($subject . "\n" . $body)) {
            return $fail('These merge fields are not known: ' . implode(', ', $unknown) . '. Take them out, or add the field in CRM > Fields & tags.');
        }
        $box = collect(self::mailboxes($contact))->firstWhere('business', $business);
        if (! $box || ! $box['ok']) {
            return $fail($box['problem'] ?? 'That company has no mailbox that can send.');
        }

        $owner = self::owner($contact);
        $leadId = (int) CrmContactLead::where('contactId', $contact->id)->where('usersId', $owner)->orderBy('id')->value('leadId');
        try {
            $sent = MailboxInbox::compose($owner, [
                'module' => self::MODULE,
                'mailbox' => $box['mailbox'],
                'companyId' => $box['companyId'],
                'to' => (string) $contact->email,
                'toName' => $contact->name() !== '' ? $contact->name() : (string) $contact->businessName,
                'leadId' => $leadId ?: null,
                'cc' => $cc,
                'subject' => self::fill($contact, $business, $subject),
                'body' => self::fill($contact, $business, $body),
                'note' => 'Written from the CRM',
            ]);
        } catch (\Throwable $e) {
            Log::error('[CRM] An email to contact #' . $contact->id . ' could not be sent: ' . $e->getMessage());

            return $fail('Not sent: the mailbox could not be reached just now. Try again in a minute.');
        }
        if (empty($sent['ok'])) {
            return $fail($sent['message'] ?: 'Not sent.');
        }

        $conversation = $sent['conversation'] ?? null;
        if (! empty($sent['lead']) && ! CrmContactLead::where('leadId', $sent['lead']->id)->exists()) {
            CrmContactLead::create(['contactId' => $contact->id, 'leadId' => (int) $sent['lead']->id, 'usersId' => $owner]);
        }
        CrmContacts::addCompany($contact, $business, 'email', $by, 'Emailed from the CRM');
        CrmContacts::log($contact, 'emailed', 'Emailed from ' . $box['name'] . ': ' . mb_substr(self::fill($contact, $business, $subject), 0, 200),
            self::fill($contact, $business, $body), ['business' => $business, 'mailbox' => $box['mailbox'], 'from' => $box['from'],
                'conversationId' => $conversation ? (int) $conversation->id : null], null, $by);
        $contact->lastEmailedAt = now();
        $contact->save();
        try {
            CrmCollector::refresh($contact->fresh());
        } catch (\Throwable $e) {
            Log::info('[CRM] Contact #' . $contact->id . ' was not brought up to date after an email: ' . $e->getMessage());
        }

        return ['ok' => true, 'message' => $sent['message'], 'conversationUrl' => $conversation ? route('mailbox.index', ['c' => $conversation->id]) : null];
    }

    /** Every email with this contact, newest first (the InquiryMail items). */
    public static function historyOf(CrmContact $contact): array
    {
        $email = mb_strtolower(trim((string) $contact->email));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [];
        }
        $owner = self::owner($contact);
        $items = [];
        $boxes = null;
        $leadIds = [];
        try {
            if (Schema::hasTable('outreach_leads')) {
                $boxes = new Mailboxes(OutreachSetting::forUserOrNew($owner));
                $leadIds = OutreachLead::query()->active()->forUser($owner)->whereRaw('LOWER(email) = ?', [$email])->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
        } catch (\Throwable $e) {
            Log::warning('[CRM] A contact\'s email history (leads) could not be read: ' . $e->getMessage());
        }
        if ($leadIds) {
            $conversations = self::conversations($owner, $leadIds);
            $items = array_merge($items, self::inboxEmails($owner, $leadIds, $boxes, $conversations), self::leadFinderEmails($owner, $leadIds, $boxes, $conversations));
        }
        $items = array_merge($items, self::everyFlowEmail($email, $boxes));

        usort($items, fn ($a, $b) => [$b['ts'], $b['order']] <=> [$a['ts'], $a['order']]);

        return array_map(function ($item) {
            unset($item['ts'], $item['order']);

            return $item;
        }, array_slice($items, 0, self::MAX_ITEMS));
    }

    /** Every Email flow's emails to the address, the CRM's and the other modules' (tests left out). */
    protected static function everyFlowEmail(string $email, ?Mailboxes $boxes): array
    {
        try {
            if (! Schema::hasTable('mailflow_sends')) {
                return [];
            }
            $rows = MailFlowSend::query()->where('delete_status', 'active')->whereRaw('LOWER(toEmail) = ?', [$email])->where('status', '!=', 'test')
                ->orderByDesc('id')->limit(self::MAX_ITEMS)
                ->get(['id', 'audience', 'flowId', 'subject', 'html', 'status', 'error', 'sentAt', 'openedAt', 'clickedAt', 'created_at', 'via']);
            $flows = MailFlow::query()->whereIn('id', $rows->pluck('flowId')->filter()->unique()->all())->pluck('name', 'id')->all();
        } catch (\Throwable $e) {
            Log::warning('[CRM] A contact\'s email history (Email flows) could not be read: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $s) {
            $flow = $flows[$s->flowId] ?? 'a deleted flow';
            $where = MailFlows::valid((string) $s->audience) ? MailFlows::audience((string) $s->audience)['name'] : (string) $s->audience;
            $status = $s->status === 'failed' ? 'failed' : ($s->clickedAt ? 'clicked' : ($s->openedAt ? 'opened' : null));
            $out[] = self::item('flow', (CrmFlows::is((string) $s->audience) ? 'CRM flow "' : $where . ' flow "') . $flow . '"', $s->sentAt ?: $s->created_at,
                (string) $s->subject, self::plain((string) $s->html), [
                    'mailbox' => $s->via === 'resend' ? 'Resend' : ($s->via ? self::mailboxName($boxes, (string) $s->via) : null),
                    'status' => $status,
                    'error' => $s->status === 'failed' ? mb_substr((string) $s->error, 0, 300) : null,
                    'sendId' => (int) $s->id,
                    'order' => (int) $s->id,
                ]);
        }

        return $out;
    }
}
