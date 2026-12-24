<?php

namespace App\Modules\OutreachEngine\Services\Health;

use App\Modules\OutreachEngine\Services\DnsAuthService;

/**
 * The blocklist part of Sender health (2026-12-24): the sending servers' addresses and the
 * sending domain looked up on the public DNS blocklists receivers use, the way they do it (a DNS
 * question per list: "is 4.3.2.1.zen.spamhaus.org there?"). Nothing is sent to anyone.
 *
 * Spamhaus, SURBL and URIBL do not answer questions that come through the big public resolvers
 * (Google's, Cloudflare's), which most servers use: they reply with a "refused" code (127.255.255.x
 * for Spamhaus, 127.0.0.1 for URIBL and SURBL) and that is "could not check", never "listed". A
 * free Spamhaus Data Query Service key (Settings on the Sender health tab) asks Spamhaus through
 * its own zones instead, which always answer.
 *
 * Only IPv4 addresses are looked up. Mailboxes that send through a big provider (Google, Microsoft,
 * Zoho, Yahoo, a sending service) skip the server lists: the provider's shared servers are its to
 * keep clean, and there is nothing to do about them here. The domain lists are still asked.
 */
class Blocklists
{
    /**
     * The server (IP) lists. major: receivers refuse or bin mail from a listed server.
     * listed: the answers that mean listed (anything else under 127/8 that is not "refused" counts too).
     */
    const IP_LISTS = [
        ['key' => 'spamhaus', 'name' => 'Spamhaus ZEN', 'zone' => 'zen.spamhaus.org', 'dqs' => 'zen.dq.spamhaus.net', 'major' => true,
            'lookup' => 'https://check.spamhaus.org/'],
        ['key' => 'barracuda', 'name' => 'Barracuda', 'zone' => 'b.barracudacentral.org', 'major' => true,
            'lookup' => 'https://www.barracudacentral.org/lookups'],
        ['key' => 'spamcop', 'name' => 'SpamCop', 'zone' => 'bl.spamcop.net', 'major' => true,
            'lookup' => 'https://www.spamcop.net/bl.shtml'],
        ['key' => 'psbl', 'name' => 'PSBL', 'zone' => 'psbl.surriel.com', 'major' => false,
            'lookup' => 'https://psbl.org/'],
        ['key' => 'mailspike', 'name' => 'Mailspike', 'zone' => 'bl.mailspike.net', 'major' => false,
            'lookup' => 'https://mailspike.org/iplookup.html'],
    ];

    /** The domain lists (a domain in an email's From or links). */
    const DOMAIN_LISTS = [
        ['key' => 'spamhaus-dbl', 'name' => 'Spamhaus DBL', 'zone' => 'dbl.spamhaus.org', 'dqs' => 'dbl.dq.spamhaus.net', 'major' => true,
            'lookup' => 'https://check.spamhaus.org/'],
        ['key' => 'surbl', 'name' => 'SURBL', 'zone' => 'multi.surbl.org', 'major' => false,
            'lookup' => 'https://surbl.org/surbl-analysis'],
        ['key' => 'uribl', 'name' => 'URIBL', 'zone' => 'multi.uribl.com', 'major' => false,
            'lookup' => 'https://admin.uribl.com/'],
    ];

    /** SMTP servers of big providers (their shared servers are theirs to keep clean). */
    const PROVIDER_SMTP = [
        'smtp.gmail.com' => 'Google', 'smtp-relay.gmail.com' => 'Google', 'smtp.googlemail.com' => 'Google',
        'smtp.office365.com' => 'Microsoft', 'smtp-mail.outlook.com' => 'Microsoft', 'outlook.office365.com' => 'Microsoft',
        'smtp.zoho.com' => 'Zoho', 'smtp.zoho.eu' => 'Zoho', 'smtp.zoho.in' => 'Zoho', 'smtppro.zoho.com' => 'Zoho', 'smtppro.zoho.eu' => 'Zoho',
        'smtp.mail.yahoo.com' => 'Yahoo', 'smtp.aol.com' => 'AOL', 'smtp.mail.me.com' => 'Apple',
        'smtp.sendgrid.net' => 'SendGrid', 'smtp.mailgun.org' => 'Mailgun', 'smtp.eu.mailgun.org' => 'Mailgun',
        'smtp.postmarkapp.com' => 'Postmark', 'smtp-relay.brevo.com' => 'Brevo', 'smtp-relay.sendinblue.com' => 'Brevo',
        'smtp.resend.com' => 'Resend', 'smtp.sparkpostmail.com' => 'SparkPost', 'smtp.mailjet.com' => 'Mailjet', 'in-v3.mailjet.com' => 'Mailjet',
    ];

    protected DnsAuthService $dns;

    public function __construct(?DnsAuthService $dns = null)
    {
        $this->dns = $dns ?? app(DnsAuthService::class);
    }

    /** The big provider an SMTP server belongs to ('' when it is not one). */
    public static function provider(string $smtpHost): string
    {
        $host = strtolower(rtrim(trim($smtpHost), '.'));

        if (isset(self::PROVIDER_SMTP[$host])) {
            return self::PROVIDER_SMTP[$host];
        }

        if (preg_match('/^email-smtp\.[a-z0-9-]+\.amazonaws\.com$/', $host)) {
            return 'Amazon SES';
        }

        return '';
    }

    /**
     * Look the addresses and the domain up.
     *
     * @param  string[]  $ips
     * @return array{ips: array, domain: array, listed: array, unknown: int, checked: int}
     *   ips: [{ip, ptr: ?string[], ptrOk: ?bool, lists: [{key, name, state listed|clear|unknown, code, major, lookup}]}];
     *   domain: {name, lists: [...]}; listed: [{what, name, major, code, lookup}]
     */
    public function check(array $ips, string $domain, string $spamhausKey = ''): array
    {
        $out = ['ips' => [], 'domain' => ['name' => $domain, 'lists' => []], 'listed' => [], 'unknown' => 0, 'checked' => 0];

        foreach (array_slice(array_values(array_unique(array_filter($ips, function ($ip) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }))), 0, 4) as $ip) {
            $reversed = implode('.', array_reverse(explode('.', $ip)));
            $row = ['ip' => $ip, 'ptr' => $this->dns->reverseNames($ip), 'ptrOk' => null, 'lists' => []];
            $row['ptrOk'] = $this->forwardConfirmed($ip, $row['ptr']);

            foreach (self::IP_LISTS as $list) {
                $one = $this->ask($list, $reversed, $spamhausKey, 'ip');
                $row['lists'][] = $one;
                $this->count($out, $one, $ip);
            }

            $out['ips'][] = $row;
        }

        if ($domain !== '') {
            foreach (self::DOMAIN_LISTS as $list) {
                $one = $this->ask($list, $domain, $spamhausKey, 'domain');
                $out['domain']['lists'][] = $one;
                $this->count($out, $one, $domain);
            }
        }

        return $out;
    }

    /** Does a reverse name point back at the address (what receivers call FCrDNS)? null: not known. */
    protected function forwardConfirmed(string $ip, ?array $names): ?bool
    {
        if ($names === null) {
            return null;
        }

        foreach (array_slice($names, 0, 3) as $name) {
            $back = $this->dns->addresses($name);
            if (is_array($back) && in_array($ip, $back, true)) {
                return true;
            }
        }

        return false;
    }

    protected function ask(array $list, string $name, string $spamhausKey, string $kind): array
    {
        $zone = $list['zone'];
        if (!empty($list['dqs']) && $spamhausKey !== '' && preg_match('/^[a-z0-9]{10,64}$/i', $spamhausKey)) {
            $zone = strtolower($spamhausKey) . '.' . $list['dqs'];
        }

        $codes = $this->dns->listedCodes($name . '.' . $zone);
        $state = 'clear';
        $code = null;

        if ($codes === null) {
            $state = 'unknown';
        } else {
            foreach ($codes as $answer) {
                $verdict = self::verdict($list['key'], $answer);
                if ($verdict === 'listed') {
                    $state = 'listed';
                    $code = $answer;
                    break;
                }
                if ($verdict === 'unknown') {
                    $state = 'unknown';
                    $code = $answer;
                }
            }
        }

        return ['key' => $list['key'], 'name' => $list['name'], 'state' => $state, 'code' => $code,
            'major' => (bool) $list['major'], 'lookup' => $list['lookup'], 'kind' => $kind];
    }

    /**
     * What one answer means: listed, clear (an answer that lists nothing, such as URIBL's grey
     * list) or unknown (the list refused to answer this server).
     */
    public static function verdict(string $list, string $answer): string
    {
        $parts = array_map('intval', explode('.', $answer));
        if (count($parts) !== 4 || $parts[0] !== 127) {
            return 'unknown';
        }

        // Spamhaus: 127.255.255.252 / .254 / .255 = refused (public resolver, over the limit, bad key)
        if ($parts[1] === 255 && $parts[2] === 255) {
            return 'unknown';
        }

        switch ($list) {
            case 'spamhaus-dbl':
                // 127.0.1.2-99 listed; 127.0.1.255 = a question it does not take
                return $parts[2] === 1 && $parts[3] >= 2 && $parts[3] < 255 ? 'listed' : 'unknown';
            case 'surbl':
                // 127.0.0.1 = refused; the last number is a mask of its lists
                return $parts[3] === 1 ? 'unknown' : ($parts[3] > 1 ? 'listed' : 'clear');
            case 'uribl':
                // 127.0.0.1 = refused; mask 2 black, 4 grey (not a listing), 8 red
                if ($parts[3] === 1) {
                    return 'unknown';
                }

                return ($parts[3] & 2) || ($parts[3] & 8) ? 'listed' : 'clear';
            default:
                return $parts[3] >= 2 ? 'listed' : 'clear';
        }
    }

    protected function count(array &$out, array $one, string $what): void
    {
        if ($one['state'] === 'unknown') {
            $out['unknown']++;

            return;
        }

        $out['checked']++;
        if ($one['state'] === 'listed') {
            $out['listed'][] = ['what' => $what, 'name' => $one['name'], 'major' => $one['major'], 'code' => $one['code'], 'lookup' => $one['lookup']];
        }
    }
}
