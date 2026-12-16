<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachSenderDomain;
use Carbon\Carbon;

/**
 * Sender DNS for each address Lead Finder sends from (2026-12-17, the user: "have dmarc
 * settings and instructions as well to set it up per company email").
 *
 * Per domain (OutreachSenderDomain): where its mail is (Google Workspace, Microsoft 365, Zoho,
 * Hostinger, Namecheap Private Email, other: guessed from its MX) and where its DNS is
 * (Cloudflare, Hostinger, GoDaddy, Namecheap, Squarespace, other: guessed from its NS), the
 * DMARC policy the owner wants and the reports address. From that and the last check
 * (DnsAuthService: SPF, DKIM under the provider's selectors, DMARC, MX) it works out the exact
 * records to add or change, the steps for that DNS host and mail provider, and the next step
 * of the usual DMARC rollout (monitor, then quarantine, then reject).
 *
 * Nothing here writes DNS: the owner adds the records where the domain's DNS is kept.
 */
class SenderDns
{
    /** Mail providers: SPF include, DKIM selectors to look under, MX hosts that give them away, DKIM steps. */
    const PROVIDERS = [
        'google' => [
            'name' => 'Google Workspace (Gmail)',
            'spf' => '_spf.google.com',
            'spfAny' => ['_spf.google.com'],
            'selectors' => ['google'],
            'mx' => ['google.com', 'googlemail.com'],
            'dkim' => [
                'Open admin.google.com > Apps > Google Workspace > Gmail > Authenticate email.',
                'Pick {domain}, press "Generate new record" (2048-bit, prefix "google") and copy the TXT value it shows.',
                'Add it where the DNS is kept as a TXT record named google._domainkey (the steps below).',
                'Back in the admin console press "Start authentication". It can take up to 48 hours to turn on.',
            ],
        ],
        'microsoft' => [
            'name' => 'Microsoft 365 (Outlook)',
            'spf' => 'spf.protection.outlook.com',
            'spfAny' => ['spf.protection.outlook.com'],
            'selectors' => ['selector1', 'selector2'],
            'mx' => ['outlook.com'],
            'dkim' => [
                'Open security.microsoft.com > Email & collaboration > Policies & rules > Threat policies > Email authentication settings > DKIM.',
                'Pick {domain}: it shows two CNAME records (selector1._domainkey and selector2._domainkey) and their values. Add both where the DNS is kept.',
                'Back there, switch on "Sign messages for this domain with DKIM signatures".',
            ],
        ],
        'zoho' => [
            'name' => 'Zoho Mail',
            'spf' => 'zoho.com',
            'spfAny' => ['zoho.com', 'zohomail.com', 'zoho.eu', 'zoho.in', 'zoho.com.au', 'one.zoho.com'],
            'selectors' => ['zmail', 'zoho', 'default'],
            'mx' => ['zoho.com', 'zoho.eu', 'zoho.in', 'zohomail.com'],
            'dkim' => [
                'Open mailadmin.zoho.com > Domains > {domain} > Email configuration > DKIM.',
                'Press "Add", type a selector (for example zmail) and copy the TXT value Zoho makes.',
                'Add it where the DNS is kept as a TXT record named <selector>._domainkey, then press "Verify" in Zoho. Type the selector here too.',
                'Zoho\'s SPF page there shows the include for your region (zoho.com, zoho.eu, zoho.in, ...). If it differs from the SPF value below, use Zoho\'s.',
            ],
        ],
        'hostinger' => [
            'name' => 'Hostinger Email',
            'spf' => '_spf.mail.hostinger.com',
            'spfAny' => ['_spf.mail.hostinger.com'],
            'selectors' => ['hostingermail-a', 'hostingermail-b', 'hostingermail-c'],
            'mx' => ['hostinger.com'],
            'dkim' => [
                'Open hPanel > Emails > {domain} and find its DNS records ("Connect domain" or "DNS records").',
                'When the domain\'s DNS is at Hostinger, its button adds the records for you.',
                'Elsewhere, add the three CNAME records it lists: hostingermail-a._domainkey, hostingermail-b._domainkey and hostingermail-c._domainkey, each pointing to the value shown (like hostingermail-a.dkim.mail.hostinger.com).',
            ],
        ],
        'privateemail' => [
            'name' => 'Namecheap Private Email',
            'spf' => 'spf.privateemail.com',
            'spfAny' => ['spf.privateemail.com'],
            'selectors' => ['privateemail', 'default'],
            'mx' => ['privateemail.com'],
            'dkim' => [
                'With the DNS at Namecheap: Domain List > Manage > Advanced DNS > Mail settings, pick "Private Email" and it adds the records.',
                'With the DNS elsewhere: copy the DKIM TXT record from the Private Email dashboard. Its name is privateemail._domainkey (subscriptions from June 2026) or default._domainkey (older ones).',
            ],
        ],
        'other' => [
            'name' => 'Another provider',
            'spf' => null,
            'spfAny' => [],
            'selectors' => ['default', 'mail', 'dkim', 's1', 'k1', 'selector1'],
            'mx' => [],
            'dkim' => [
                'In your mail provider\'s settings, find "DKIM" or "Email authentication" for {domain} and turn it on.',
                'It gives a record (TXT or CNAME) named <selector>._domainkey. Add it where the DNS is kept and type that selector here so the check finds it.',
            ],
        ],
    ];

    /** Where a domain's DNS is kept: NS hosts that give it away, and how to add a record there. */
    const DNS_HOSTS = [
        'cloudflare' => [
            'name' => 'Cloudflare',
            'ns' => ['cloudflare.com'],
            'steps' => [
                'Sign in at dash.cloudflare.com and open {domain}.',
                'Go to DNS > Records and press "Add record".',
                'Type: {type}. Name: {name}. {valueLabel}: the value above. Leave TTL on Auto (a CNAME on "DNS only", the grey cloud).',
                'Press Save.',
            ],
        ],
        'hostinger' => [
            'name' => 'Hostinger',
            'ns' => ['dns-parking.com', 'hostinger'],
            'steps' => [
                'Sign in to hPanel and open Domains > {domain} > DNS / Nameservers.',
                'Under "Manage DNS records": Type {type}, Name {name}, paste the value above, keep the TTL.',
                'Press "Add Record".',
            ],
        ],
        'godaddy' => [
            'name' => 'GoDaddy',
            'ns' => ['domaincontrol.com'],
            'steps' => [
                'Sign in at godaddy.com > My Products and press DNS next to {domain}.',
                'Press "Add New Record": Type {type}, Name {name}, Value: the value above, TTL 1 hour.',
                'Press Save.',
            ],
        ],
        'namecheap' => [
            'name' => 'Namecheap',
            'ns' => ['registrar-servers.com'],
            'steps' => [
                'Sign in at namecheap.com > Domain List, press Manage next to {domain}, then open Advanced DNS.',
                'Press "Add New Record": {type} Record, Host {name}, Value: the value above, TTL Automatic.',
                'Press the green tick to save it.',
            ],
        ],
        'squarespace' => [
            'name' => 'Squarespace (was Google Domains)',
            'ns' => ['googledomains.com', 'squarespacedns.com'],
            'steps' => [
                'Sign in at domains.squarespace.com and open {domain} > DNS > DNS settings.',
                'Under "Custom records" press "Add record": Host {name}, Type {type}, Data: the value above.',
                'Press Save.',
            ],
        ],
        'other' => [
            'name' => 'Somewhere else',
            'ns' => [],
            'steps' => [
                'Sign in where {domain}\'s DNS is kept (where you bought the domain, or your web host) and find "DNS", "DNS records" or "Zone editor".',
                'Add a {type} record. Name or Host: {name} (if it wants the full name, {fqdn}). Value: the value above.',
                'Save it.',
            ],
        ],
    ];

    /** The rollout, step by step (shown under the policy choice). */
    const ROLLOUT = [
        ['none', 'Monitor only (p=none)', 'Nothing changes for your emails. Google, Microsoft and Yahoo send a daily report of every server that sent as your domain, and whether it passed.'],
        ['quarantine', 'Quarantine (p=quarantine)', 'Email that fails SPF and DKIM goes to spam. Start at 25% of it when your reports are clean, then 100%.'],
        ['reject', 'Reject (p=reject)', 'Email that fails is refused: nobody can send as your domain. Only once quarantine at 100% has run a few weeks with nothing of yours caught.'],
    ];

    protected DnsAuthService $dns;

    public function __construct(?DnsAuthService $dns = null)
    {
        $this->dns = $dns ?? app(DnsAuthService::class);
    }

    public function domainOf(string $email): string
    {
        return $this->dns->domainFromEmail($email);
    }

    /** The domain's row: made the first time, with its mail provider and DNS host guessed. */
    public function row(int $userId, string $domain, string $reportTo = ''): OutreachSenderDomain
    {
        $row = OutreachSenderDomain::query()->forUser($userId)->where('domain', $domain)->first();

        if ($row) {
            if ($row->delete_status !== 'active') {
                $row->delete_status = 'active';
                $row->save();
            }

            return $row;
        }

        $guess = $this->detect($domain);

        return OutreachSenderDomain::create([
            'usersId' => $userId,
            'domain' => $domain,
            'mailProvider' => $guess['mailProvider'],
            'dnsHost' => $guess['dnsHost'],
            'dkimSelector' => null,
            'dmarcPolicy' => 'none',
            'dmarcPct' => 100,
            'dmarcReportEmail' => filter_var($reportTo, FILTER_VALIDATE_EMAIL) ? strtolower($reportTo) : null,
            'delete_status' => 'active',
        ]);
    }

    /**
     * The short DMARC state of the domain an address sends from, as last checked (for the
     * company cards). Read again only when that showed a problem more than 10 minutes ago:
     * the owner may have fixed it since. 'domain' is added; null when there is no address.
     */
    public function summaryFor(int $userId, string $email): ?array
    {
        $domain = $this->domainOf($email);
        if ($domain === '') {
            return null;
        }

        $row = OutreachSenderDomain::tableExists()
            ? OutreachSenderDomain::query()->active()->forUser($userId)->where('domain', $domain)->first()
            : null;

        $summary = $row ? $this->summary($row) : ['state' => 'unknown', 'label' => 'DMARC not checked yet', 'tone' => 'secondary'];

        if ($row && in_array($summary['state'], ['missing', 'duplicates', 'unread'], true)
            && (!$row->checkedAt || Carbon::parse($row->checkedAt)->lt(Carbon::now('Asia/Manila')->subMinutes(10)))) {
            try {
                $summary = $this->summary($this->check($row));
            } catch (\Throwable $e) {
                // keep what was read last
            }
        }

        return $summary + ['domain' => $domain];
    }

    /** ['mailProvider' => key, 'dnsHost' => key], from the domain's MX and NS ('other' when unknown). */
    public function detect(string $domain): array
    {
        $mx = $this->dns->mxHosts($domain) ?: [];
        $ns = $this->dns->nameServers($domain) ?: [];

        return [
            'mailProvider' => self::match($mx, array_map(function ($p) { return $p['mx']; }, self::PROVIDERS)),
            'dnsHost' => self::match($ns, array_map(function ($h) { return $h['ns']; }, self::DNS_HOSTS)),
        ];
    }

    /**
     * Read the domain's records now and keep the result on its row. With the server the mailbox
     * reads ($imapHost; else the one read last time), it also checks email to the domain is
     * delivered there (MailRoute): an MX record that names the website fails the MX check.
     */
    public function check(OutreachSenderDomain $row, ?string $imapHost = null): OutreachSenderDomain
    {
        $domain = (string) $row->domain;
        $all = $this->dns->check($domain, 'default');
        $before = is_array($row->checkResult) ? $row->checkResult : [];
        $imapHost = $imapHost ?? (string) ($before['route']['imap'] ?? '');
        $route = trim($imapHost) !== '' ? (new MailRoute($this->dns))->check($domain, $imapHost) : null;
        if ($route && in_array($route['state'], ['website', 'nowhere'], true)) {
            $all['mx'] = ['found' => true, 'record' => $route['mx'], 'status' => DnsAuthService::STATUS_FAIL, 'message' => (string) $route['message']];
        }
        $dkim = $this->dns->dkimAny($domain, $this->selectors($row));
        // null: this server could not read them (not the same as "there are none")
        $dmarcTxt = $this->dns->txtRecords('_dmarc.' . $domain);
        $spfTxt = $this->dns->txtRecords($domain);
        $dmarcAll = $dmarcTxt === null ? null : array_values(array_filter($dmarcTxt, function ($t) {
            return stripos($t, 'v=DMARC1') === 0;
        }));
        $spfAll = $spfTxt === null ? null : array_values(array_filter($spfTxt, function ($t) {
            return stripos($t, 'v=spf1') === 0;
        }));

        // The first time a domain is read, a DMARC record already there becomes the settings,
        // so the window never suggests weakening a record that someone set up on purpose.
        if (!$row->checkedAt && is_array($dmarcAll) && count($dmarcAll) === 1) {
            $this->adopt($row, $dmarcAll[0]);
        }

        $row->checkResult = [
            'spf' => $all['spf'],
            'dkim' => $dkim,
            'dmarc' => $all['dmarc'],
            'mx' => $all['mx'],
            'dmarcRecords' => $dmarcAll,
            'spfRecords' => $spfAll,
            'route' => $route,
        ];
        $row->checkedAt = Carbon::now('Asia/Manila');
        $row->save();

        return $row;
    }

    /** The settings a live DMARC record asks for: its policy, its percentage, its first reports address. */
    protected function adopt(OutreachSenderDomain $row, string $record): void
    {
        $tags = self::tags($record);
        $p = strtolower($tags['p'] ?? '');
        if (!in_array($p, OutreachSenderDomain::POLICIES, true)) {
            return;
        }

        $pct = isset($tags['pct']) ? max(1, min(100, (int) $tags['pct'])) : 100;

        $report = null;
        foreach (explode(',', (string) ($tags['rua'] ?? '')) as $uri) {
            $address = strtolower(trim(preg_replace('/^mailto:/i', '', trim($uri))));
            $address = preg_replace('/!\d+[kmgt]?$/i', '', $address); // a size limit ("!10m")
            if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $report = $address;
                break;
            }
        }

        $row->dmarcPolicy = $p;
        $row->dmarcPct = $p === 'none' ? 100 : $pct;
        $row->dmarcReportEmail = $report;
    }

    /** Everything the sender DNS window shows. */
    public function present(OutreachSenderDomain $row, string $address = ''): array
    {
        $provider = self::PROVIDERS[$row->mailProvider] ?? self::PROVIDERS['other'];
        $check = is_array($row->checkResult) ? $row->checkResult : [];
        $domain = (string) $row->domain;

        return [
            'domain' => $domain,
            'address' => $address,
            'settings' => [
                'mailProvider' => $row->mailProvider ?: 'other',
                'dnsHost' => $row->dnsHost ?: 'other',
                'dkimSelector' => (string) $row->dkimSelector,
                'dmarcPolicy' => $row->dmarcPolicy ?: 'none',
                'dmarcPct' => (int) ($row->dmarcPct ?: 100),
                'dmarcReportEmail' => (string) $row->dmarcReportEmail,
            ],
            'providers' => array_map(function ($p) { return $p['name']; }, self::PROVIDERS),
            'hosts' => array_map(function ($h) { return $h['name']; }, self::DNS_HOSTS),
            'percents' => self::percents((int) ($row->dmarcPct ?: 100)),
            'rollout' => array_map(function ($r) { return ['policy' => $r[0], 'name' => $r[1], 'text' => $r[2]]; }, self::ROLLOUT),
            'checkedAt' => $row->checkedAt ? Carbon::parse($row->checkedAt)->timezone('Asia/Manila')->format('M j, g:i A') : null,
            'check' => [
                'spf' => $this->spfShown($check),
                'dkim' => $check['dkim'] ?? null,
                'dmarc' => $check['dmarc'] ?? null,
                'mx' => $check['mx'] ?? null,
            ],
            'records' => $this->records($row, $check),
            'dkimSelectors' => $this->selectors($row),
            'dkimSteps' => array_map(function ($s) use ($domain) { return str_replace('{domain}', $domain, $s); }, $provider['dkim']),
            'hostSteps' => array_map(function ($s) use ($domain, $row) {
                return strtr($s, [
                    '{domain}' => $domain,
                    '{type}' => 'TXT',
                    '{name}' => 'the Name in the table (' . '_dmarc' . self::sub($domain) . ' for DMARC)',
                    '{fqdn}' => '_dmarc.' . $domain,
                    '{valueLabel}' => $row->dnsHost === 'cloudflare' ? 'Content' : 'Value',
                ]);
            }, (self::DNS_HOSTS[$row->dnsHost] ?? self::DNS_HOSTS['other'])['steps']),
            'stage' => $this->stage($row, $check),
            'summary' => $this->summary($row),
            'reportNote' => $this->reportNote($domain, (string) $row->dmarcReportEmail, $address),
        ];
    }

    /**
     * Reports sent to an address on another domain only arrive when that domain allows it
     * (RFC 7489 7.1: a TXT "v=DMARC1" at {domain}._report._dmarc.{its domain}); Gmail and the
     * like never do. Reports to the mailbox Lead Finder reads land in its Inbox (every email does).
     */
    protected function reportNote(string $domain, string $report, string $address): ?string
    {
        $report = strtolower(trim($report));
        if ($report === '') {
            return 'No reports address: DMARC still works, but nobody gets the daily reports that show what passes and what fails.';
        }

        $to = substr((string) strrchr($report, '@'), 1);
        $org = function ($d) {
            $labels = explode('.', $d);

            return implode('.', array_slice($labels, -self::registeredLabels($labels)));
        };

        if ($to !== '' && $org($to) !== $org($domain)) {
            return 'Reports to ' . $report . ' only arrive if ' . $to . ' allows it with a TXT record named '
                . $domain . '._report._dmarc.' . $to . ' saying v=DMARC1. Free addresses like Gmail cannot add it, '
                . 'so use an address on ' . $domain . '.';
        }

        if ($address !== '' && $report === strtolower($address)) {
            return 'The reports come to the address Lead Finder reads, so they show up in its Inbox '
                . '(an email a day or so from Google, Microsoft and Yahoo, with a .zip or .gz attached). '
                . 'A separate address on ' . $domain . ' (like dmarc@' . $domain . ') keeps them out of it.';
        }

        return null;
    }

    /** The percentages offered, with the one set (a record adopted from DNS may say 60). */
    protected static function percents(int $current): array
    {
        $list = array_unique(array_merge(OutreachSenderDomain::PERCENTS, [$current]));
        sort($list);

        return array_values($list);
    }

    /** The DMARC value for these settings. */
    public static function dmarcValue(string $policy, int $pct, ?string $reportTo): string
    {
        $policy = in_array($policy, OutreachSenderDomain::POLICIES, true) ? $policy : 'none';
        $parts = ['v=DMARC1', 'p=' . $policy];

        if ($policy !== 'none' && $pct > 0 && $pct < 100) {
            $parts[] = 'pct=' . $pct;
        }
        if ($reportTo !== null && trim($reportTo) !== '') {
            $parts[] = 'rua=mailto:' . strtolower(trim($reportTo));
        }

        return implode('; ', $parts);
    }

    /** A DMARC record's tags, keys lower-case ('p', 'pct', 'rua', ...). */
    public static function tags(string $record): array
    {
        $tags = [];
        foreach (explode(';', $record) as $part) {
            if (strpos($part, '=') === false) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $part, 2));
            if ($k !== '') {
                $tags[strtolower($k)] = $v;
            }
        }

        return $tags;
    }

    /**
     * For a company card: ['state' => missing|monitoring|partial|enforcing|duplicates|unknown,
     * 'label' => short words, 'tone' => success|warning|danger|secondary].
     */
    public function summary(OutreachSenderDomain $row): array
    {
        $check = is_array($row->checkResult) ? $row->checkResult : [];
        if (!$row->checkedAt || empty($check['dmarc'])) {
            return ['state' => 'unknown', 'label' => 'DMARC not checked yet', 'tone' => 'secondary'];
        }

        if (array_key_exists('dmarcRecords', $check) && $check['dmarcRecords'] === null) {
            return ['state' => 'unread', 'label' => 'DMARC could not be read', 'tone' => 'secondary'];
        }

        $records = $check['dmarcRecords'] ?? [];
        if (count($records) > 1) {
            return ['state' => 'duplicates', 'label' => 'DMARC: ' . count($records) . ' records, fix it', 'tone' => 'danger'];
        }
        if (!$records && empty($check['dmarc']['found'])) {
            return ['state' => 'missing', 'label' => 'No DMARC yet', 'tone' => 'danger'];
        }

        $tags = self::tags((string) ($records[0] ?? $check['dmarc']['record'] ?? ''));
        $p = strtolower($tags['p'] ?? 'none');
        $pct = isset($tags['pct']) ? (int) $tags['pct'] : 100;

        if ($p === 'reject' && $pct >= 100) {
            return ['state' => 'enforcing', 'label' => 'DMARC: reject', 'tone' => 'success'];
        }
        if ($p === 'quarantine' || $p === 'reject') {
            return ['state' => 'partial', 'label' => 'DMARC: ' . $p . ($pct < 100 ? ' ' . $pct . '%' : ''), 'tone' => 'success'];
        }

        return ['state' => 'monitoring', 'label' => 'DMARC: monitor only', 'tone' => 'warning'];
    }

    // ==================== the records ====================

    protected function records(OutreachSenderDomain $row, array $check): array
    {
        $domain = (string) $row->domain;
        $want = self::dmarcValue((string) $row->dmarcPolicy, (int) $row->dmarcPct, $row->dmarcReportEmail);
        $checked = (bool) $row->checkedAt;
        // the other tags of the record there (sp=, adkim=, ruf=, ...) stay as they are
        if (count($check['dmarcRecords'] ?? []) === 1) {
            foreach (self::tags($check['dmarcRecords'][0]) as $tag => $value) {
                if (!in_array($tag, ['v', 'p', 'pct', 'rua'], true) && preg_match('/^[a-z]{1,10}$/', $tag)) {
                    $want .= '; ' . $tag . '=' . $value;
                }
            }
        }
        $unreadDmarc = $checked && array_key_exists('dmarcRecords', $check) && $check['dmarcRecords'] === null;
        $unreadSpf = $checked && array_key_exists('spfRecords', $check) && $check['spfRecords'] === null;
        $dmarcLive = $check['dmarcRecords'] ?? [];
        $unread = 'This server could not read the records there, so check them yourself (for example on mxtoolbox.com) before adding: a domain may have only one.';

        // DMARC
        if (!$checked) {
            $state = 'add';
            $note = 'Press "Check now" to compare it with what is there.';
        } elseif ($unreadDmarc) {
            $state = 'add';
            $note = $unread;
        } elseif (count($dmarcLive) > 1) {
            $state = 'fix';
            $note = 'There are ' . count($dmarcLive) . ' DMARC records now, so receivers ignore them all. Delete them all but one, and make that one this value.';
        } elseif (!$dmarcLive) {
            $state = 'add';
            $note = 'Add this record: there is no DMARC record yet.';
        } elseif ($this->sameDmarc($dmarcLive[0], $row)) {
            $state = 'ok';
            $note = 'The record there already says this.';
        } else {
            $state = 'change';
            $note = 'Change the record there (now "' . $dmarcLive[0] . '") to this value. Edit it, do not add a second one.';
            if ($this->weaker($dmarcLive[0], $row)) {
                $note .= ' Careful: this is weaker than the record there. Only do it on purpose.';
            }
        }

        $records = [[
            'what' => 'DMARC', 'type' => 'TXT', 'name' => '_dmarc' . self::sub($domain), 'fqdn' => '_dmarc.' . $domain,
            'value' => $want, 'live' => $dmarcLive, 'state' => $state, 'note' => $note,
        ]];

        // MX: email to the domain goes to a server the mailbox does not read (MailRoute)
        $route = $check['route'] ?? null;
        if ($checked && is_array($route) && in_array($route['state'] ?? '', ['website', 'nowhere'], true)) {
            array_unshift($records, [
                'what' => 'MX (where email to ' . $domain . ' goes)', 'type' => 'MX', 'name' => ltrim(self::sub($domain), '.') ?: '@', 'fqdn' => $domain,
                'value' => $route['fix'] ?: 'your mail provider\'s mail server', 'live' => array_values(array_filter([(string) ($route['mx'] ?? '')])),
                'state' => 'fix',
                'note' => 'Change the MX record there (now "' . $route['mx'] . '"' . (($route['state'] ?? '') === 'website' ? ', your website' : ', which has no address')
                    . ') to this value; keep its priority. Edit it, do not add a second one.'
                    . ($route['fix'] ? ' If your host uses cPanel, also set Email Routing to "Local Mail Exchanger".' : ''),
            ]);
        }

        // SPF: the provider's include in the domain's one SPF record
        $provider = self::PROVIDERS[$row->mailProvider] ?? self::PROVIDERS['other'];
        $spfLive = $check['spfRecords'] ?? [];
        $at = ltrim(self::sub($domain), '.') ?: '@';
        if (!$provider['spf'] && $checked && !$unreadSpf) {
            // another provider: its include is theirs to say
            $ask = 'Ask your mail provider which "include:" it needs, and make sure the record names it.';
            if (count($spfLive) > 1) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => self::mergeSpf($spfLive, ''), 'live' => $spfLive, 'state' => 'fix',
                    'note' => 'There are ' . count($spfLive) . ' SPF records, and a domain may have only one. Delete them and add this one, which has them all.'];
            } elseif (!$spfLive) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => 'v=spf1 include:<your provider> ~all', 'live' => [], 'state' => 'add',
                    'note' => 'There is no SPF record yet. ' . $ask];
            } elseif (!self::spfSends($spfLive[0])) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => 'v=spf1 include:<your provider> ~all', 'live' => $spfLive, 'state' => 'fix',
                    'note' => 'The record there ("' . $spfLive[0] . '") lets no server send email for ' . $domain . ', so every email from it fails SPF. ' . $ask];
            } else {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => $spfLive[0], 'live' => $spfLive, 'state' => 'ok', 'note' => 'There is one. ' . $ask];
            }
        }
        if ($provider['spf']) {
            $include = 'include:' . $provider['spf'];
            if (!$checked || $unreadSpf) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => 'v=spf1 ' . $include . ' ~all', 'live' => [], 'state' => 'add',
                    'note' => $unreadSpf ? $unread . ' If there is one, add "' . $include . '" to it instead.' : 'Press "Check now" to compare it with what is there.'];
            } elseif (count($spfLive) > 1) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => self::mergeSpf($spfLive, $include), 'live' => $spfLive, 'state' => 'fix',
                    'note' => 'There are ' . count($spfLive) . ' SPF records, and a domain may have only one. Delete them and add this one, which has them all.'];
            } elseif (!$spfLive) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => 'v=spf1 ' . $include . ' ~all', 'live' => [], 'state' => 'add', 'note' => 'Add this record: there is no SPF record yet.'];
            } elseif (self::spfHas($spfLive[0], $provider['spfAny'])) {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => $spfLive[0], 'live' => $spfLive, 'state' => 'ok', 'note' => 'It already lets ' . $provider['name'] . ' send for ' . $domain . '.'];
            } else {
                $records[] = ['what' => 'SPF', 'type' => 'TXT', 'name' => $at, 'fqdn' => $domain,
                    'value' => self::mergeSpf($spfLive, $include), 'live' => $spfLive, 'state' => 'change',
                    'note' => 'Change the SPF record there to this value: it adds ' . $provider['name'] . ' and keeps what was in it. Edit it, do not add a second one.'];
            }
        }

        return $records;
    }

    /** The live record already asks for what the owner picked (policy, percentage, reports address). */
    protected function sameDmarc(string $live, OutreachSenderDomain $row): bool
    {
        $tags = self::tags($live);
        $p = strtolower($tags['p'] ?? '');
        $pct = isset($tags['pct']) ? (int) $tags['pct'] : 100;
        $wantPct = $row->dmarcPolicy === 'none' ? $pct : (int) ($row->dmarcPct ?: 100);
        $rua = strtolower($tags['rua'] ?? '');
        $wantRua = strtolower(trim((string) $row->dmarcReportEmail));

        return $p === $row->dmarcPolicy && $pct === $wantPct && ($wantRua === '' || strpos($rua, 'mailto:' . $wantRua) !== false);
    }

    /** The policy picked protects less than the live record (none < quarantine < reject, then the percentage). */
    protected function weaker(string $live, OutreachSenderDomain $row): bool
    {
        $rank = ['none' => 0, 'quarantine' => 1, 'reject' => 2];
        $tags = self::tags($live);
        $liveRank = $rank[strtolower($tags['p'] ?? 'none')] ?? 0;
        $wantRank = $rank[(string) $row->dmarcPolicy] ?? 0;
        $livePct = isset($tags['pct']) ? (int) $tags['pct'] : 100;

        return $wantRank < $liveRank || ($wantRank === $liveRank && $wantRank > 0 && (int) $row->dmarcPct < $livePct);
    }

    /** One SPF record with every mechanism of the ones there, plus the include, ending in their "all". */
    protected static function mergeSpf(array $records, string $include): string
    {
        $terms = [];
        $all = '~all';
        foreach ($records as $record) {
            foreach (preg_split('/\s+/', trim($record)) as $term) {
                if ($term === '' || strcasecmp($term, 'v=spf1') === 0) {
                    continue;
                }
                if (preg_match('/^[~\-?+]?all$/i', $term)) {
                    $all = strtolower($term);
                    continue;
                }
                $terms[strtolower($term)] = $term;
            }
        }
        if ($include !== '') {
            $terms[strtolower($include)] = $include;
        }

        return 'v=spf1 ' . implode(' ', array_values($terms)) . ' ' . $all;
    }

    /** The SPF check, except that a record naming no server at all ("v=spf1 -all") does not pass. */
    protected function spfShown(array $check): ?array
    {
        $spf = $check['spf'] ?? null;
        if (is_array($spf) && ($spf['status'] ?? '') === DnsAuthService::STATUS_PASS && !empty($spf['record']) && !self::spfSends((string) $spf['record'])) {
            $spf['status'] = DnsAuthService::STATUS_FAIL;
            $spf['message'] = 'The SPF record names no server that may send, so every email from this domain fails SPF. '
                . 'That is right only for a domain that never sends email.';
        }

        return $spf;
    }

    /** The SPF record names at least one server that may send ("v=spf1 -all" names none). */
    protected static function spfSends(string $record): bool
    {
        return (bool) preg_match('/\b(include|a|mx|ip4|ip6|exists|redirect)\b/i', preg_replace('/^v=spf1/i', '', trim($record)));
    }

    protected static function spfHas(string $record, array $any): bool
    {
        foreach ($any as $host) {
            if (preg_match('/\b(include|redirect)[:=]' . preg_quote($host, '/') . '(\s|$)/i', $record)) {
                return true;
            }
        }

        return false;
    }

    /** What to do next, in the usual order: one line, plus a caution when SPF or DKIM does not pass yet. */
    protected function stage(OutreachSenderDomain $row, array $check): array
    {
        $domain = (string) $row->domain;
        $spfOk = ($check['spf']['status'] ?? '') === DnsAuthService::STATUS_PASS
            && self::spfSends((string) (($check['spfRecords'] ?? [])[0] ?? ($check['spf']['record'] ?? '')));
        $dkimOk = ($check['dkim']['status'] ?? '') === DnsAuthService::STATUS_PASS;
        $summary = $this->summary($row);
        $tags = self::tags((string) (($check['dmarcRecords'] ?? [])[0] ?? ''));
        $pct = isset($tags['pct']) ? (int) $tags['pct'] : 100;

        switch ($summary['state']) {
            case 'unknown':
                $now = 'Press "Check now" to read ' . $domain . '\'s records.';
                break;
            case 'unread':
                $now = 'This server could not read ' . $domain . '\'s records just now. Try "Check now" again, or check them on mxtoolbox.com.';
                break;
            case 'duplicates':
                $now = 'Delete the extra DMARC records first: with more than one, none of them counts.';
                break;
            case 'missing':
                $now = 'No DMARC yet. Add the record below on "Monitor only": nothing changes for your emails, and the daily reports show who sends as ' . $domain . '.';
                break;
            case 'monitoring':
                $now = $spfOk && $dkimOk
                    ? 'Monitoring. SPF and DKIM pass: after a week or two of reports with nothing unexpected, move to "Quarantine" at 25%.'
                    : 'Monitoring. Get SPF and DKIM passing first (below), and stay on "Monitor only" until they do.';
                break;
            case 'partial':
                $now = strtolower($tags['p'] ?? '') === 'quarantine'
                    ? ($pct < 100 ? 'Quarantine for ' . $pct . '% of failing email. When nothing of yours lands in spam, raise it to 100%.'
                        : 'Quarantine: failing email goes to spam. After a few clean weeks, move to "Reject".')
                    : 'Reject for ' . $pct . '% of failing email. Raise it to 100% when nothing of yours is refused.';
                break;
            default:
                $now = $spfOk || $dkimOk
                    ? 'Fully protected: email pretending to be ' . $domain . ' is refused.'
                    : 'DMARC refuses failing email, and nothing of yours passes it yet: fix SPF or DKIM below now.';
        }

        // An email passes DMARC when SPF or DKIM passes for the domain, so one of them missing is
        // a risk (a forwarded email loses SPF) and both missing fails every email.
        $caution = null;
        $route = $check['route'] ?? null;
        $lost = is_array($route) && in_array($route['state'] ?? '', ['website', 'nowhere'], true) ? (string) $route['message'] : null;
        $livePolicy = strtolower($tags['p'] ?? 'none');
        $enforcing = in_array($livePolicy, ['quarantine', 'reject'], true) ? $livePolicy
            : ($row->dmarcPolicy !== 'none' ? (string) $row->dmarcPolicy : null);
        if ($enforcing && $row->checkedAt && !in_array($summary['state'], ['unknown', 'unread', 'duplicates'], true)) {
            if (!$spfOk && !$dkimOk) {
                $caution = 'Careful: SPF and DKIM do not pass yet, so with "' . ucfirst($enforcing) . '" your own emails go to spam or are refused. '
                    . 'Fix them first, or keep "Monitor only".';
            } elseif (!$dkimOk) {
                $caution = 'DKIM does not pass yet. Your emails still pass DMARC through SPF, but a forwarded email loses SPF and then fails. '
                    . 'Turn DKIM on (below) before going further than "Monitor only".';
            } elseif (!$spfOk) {
                $caution = 'SPF does not pass yet. Your emails still pass DMARC through DKIM; fix SPF too, so one problem does not send them to spam.';
            }
        }

        // email to the domain lost on the way comes before anything about DMARC
        if ($lost) {
            $caution = 'Answers do not arrive: ' . $lost . ($caution ? ' ' . $caution : '');
        }

        return ['now' => $now, 'caution' => $caution];
    }

    // ==================== helpers ====================

    /** The DKIM selectors to look under: the one typed, else the provider's. */
    protected function selectors(OutreachSenderDomain $row): array
    {
        $typed = trim((string) $row->dkimSelector);
        $provider = self::PROVIDERS[$row->mailProvider] ?? self::PROVIDERS['other'];

        return $typed !== '' ? [$typed] : $provider['selectors'];
    }

    /** The first key whose hints appear in one of the hosts ('other' when none). */
    protected static function match(array $hosts, array $hints): string
    {
        foreach ($hosts as $host) {
            $host = strtolower(rtrim((string) $host, '.'));
            foreach ($hints as $key => $list) {
                foreach ($list as $hint) {
                    if ($hint !== '' && (substr($host, -strlen($hint) - 1) === '.' . $hint || $host === $hint || strpos($host, $hint) !== false)) {
                        return $key;
                    }
                }
            }
        }

        return 'other';
    }

    /**
     * The part of a record's name under the registered domain, for a sending sub-domain
     * (news.example.com: "_dmarc.news"). DNS panels add the domain themselves.
     */
    protected static function sub(string $domain): string
    {
        $labels = explode('.', $domain);
        $keep = self::registeredLabels($labels);

        return count($labels) > $keep ? '.' . implode('.', array_slice($labels, 0, count($labels) - $keep)) : '';
    }

    /** How many labels the registered domain has: 2 (example.com), 3 for com.ph-style endings. */
    protected static function registeredLabels(array $labels): int
    {
        $n = count($labels);
        if ($n >= 3 && strlen($labels[$n - 1]) === 2 && in_array($labels[$n - 2], ['com', 'net', 'org', 'edu', 'gov', 'co', 'ac'], true)) {
            return 3;
        }

        return 2;
    }
}
