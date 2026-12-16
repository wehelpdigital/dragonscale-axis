<?php

namespace App\Modules\OutreachEngine\Services;

/**
 * Is email to a domain delivered to the mail server a mailbox reads? (2026-12-17: the MX
 * record of johntugare.com named johntugare.com itself, and that name had moved to the
 * website's server, so every email to hello@ went to a server with no mail; the mailbox, on
 * mail.johntugare.com, never got one and nothing said why.)
 *
 * Only the sure cases are flagged, so a mail filter in front of the mailbox or a provider
 * whose reading and receiving servers differ (Google, Microsoft) is never called wrong:
 *  - website: the first MX host has the website's address (the domain's or www's A record)
 *    and not the address of the server the mailbox reads (its IMAP host);
 *  - nowhere: the first MX host has no address at all.
 */
class MailRoute
{
    protected DnsAuthService $dns;

    public function __construct(?DnsAuthService $dns = null)
    {
        $this->dns = $dns ?? app(DnsAuthService::class);
    }

    /**
     * @return array{state: string, message: ?string, mx: ?string, fix: ?string, imap: string}
     *   state: ok | website | nowhere | unknown (could not tell)
     */
    public function check(string $domain, string $imapHost): array
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        $imap = strtolower(rtrim(trim($imapHost), '.'));
        $out = ['state' => 'unknown', 'message' => null, 'mx' => null, 'fix' => null, 'imap' => $imap];

        if ($domain === '') {
            return $out;
        }

        $mx = $this->dns->mxHosts($domain);
        if (empty($mx)) {
            return $out; // none, or not readable: the MX check says so
        }

        $top = strtolower(rtrim((string) $mx[0], '.'));
        $out['mx'] = $top;
        // the mailbox's own server, when it is under the domain (mail.example.com): the MX to point at
        $out['fix'] = $imap !== '' && !filter_var($imap, FILTER_VALIDATE_IP) && ($imap === $domain || substr($imap, -strlen('.' . $domain)) === '.' . $domain) ? $imap : null;
        $pointAt = $out['fix'] ? 'Change the MX record to ' . $out['fix'] . '.' : 'Point the MX record at your mail provider\'s mail servers.';

        if ($imap !== '' && $top === $imap) {
            $out['state'] = 'ok';

            return $out;
        }

        $mxIps = $this->dns->addresses($top);
        if ($mxIps === null) {
            return $out;
        }

        if (!$mxIps) {
            $out['state'] = 'nowhere';
            $out['message'] = 'Email to ' . $domain . ' is delivered to ' . $top . ' (its MX record), which has no address, so no email sent to a '
                . $domain . ' address arrives anywhere. ' . $pointAt;

            return $out;
        }

        $imapIps = $imap !== '' ? $this->dns->addresses($imap) : null;
        if (!$imapIps) {
            return $out;
        }

        if (array_intersect($mxIps, $imapIps)) {
            $out['state'] = 'ok';

            return $out;
        }

        $site = array_merge($this->dns->addresses($domain) ?? [], $this->dns->addresses('www.' . $domain) ?? []);
        if (array_intersect($mxIps, $site)) {
            $out['state'] = 'website';
            $out['message'] = 'Email to ' . $domain . ' is delivered to ' . $top . ' (' . $mxIps[0] . '), which is your website\'s address, not the mail server this mailbox reads ('
                . $imap . ', ' . $imapIps[0] . '). So no email sent to a ' . $domain . ' address reaches it. ' . $pointAt
                . ($out['fix'] ? ' If your host uses cPanel, also set Email Routing to "Local Mail Exchanger".' : '');

            return $out;
        }

        $out['state'] = 'ok'; // another server (a mail filter in front, say): not ours to call wrong

        return $out;
    }

    /** For a mailbox that is read: the problem with where email to its address goes, or null. */
    public static function lostFor(Mailbox $box): ?string
    {
        if (!$box->imapReady()) {
            return null;
        }

        $dns = app(DnsAuthService::class);
        $domain = $dns->domainFromEmail($box->address());

        return $domain === '' ? null : (new self($dns))->problem($domain, (string) $box->settings->imapHost);
    }

    /** The problem in a sentence, or null when there is none (or it could not tell). */
    public function problem(string $domain, string $imapHost): ?string
    {
        try {
            $route = $this->check($domain, $imapHost);
        } catch (\Throwable $e) {
            return null;
        }

        return in_array($route['state'], ['website', 'nowhere'], true) ? $route['message'] : null;
    }
}
