<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\VetDentistry\Models\VdSupportSetting;

/**
 * Email support's settings by name (kept in vd_support_settings, secrets encrypted).
 *
 *   mail.imap.host / port / encryption (ssl|tls|none) / username / password* / folder
 *   mail.smtp.host / port / encryption / username / password*
 *   mail.from.email / mail.from.name / mail.signature
 *   mail.on               read the mailbox every minute
 *   mail.firstDays        the first read takes the emails of the last N days (default 2)
 *   mail.lastReadAt / mail.lastError / mail.lastFound
 *   keap.key* / keap.app  the Service Account Key; the Keap app name (ab123) for links to Keap
 *   course.siteId         which connected course site (vd_wp_sites.id), else the newest connected one
 *   ai.autoDraft / ai.perMinute / ai.maxLookups
 *   tickets.defaultAssignee / tickets.threadDays
 *                                                                    (* encrypted)
 */
final class SupportSettings
{
    public const SECRET = ['mail.imap.password', 'mail.smtp.password', 'keap.key'];

    public static function get(string $key, $default = null)
    {
        return VdSupportSetting::get($key, $default);
    }

    public static function put(string $key, $value, ?int $by = null): void
    {
        VdSupportSetting::put($key, $value, in_array($key, self::SECRET, true), $by);
    }

    /** The mailbox's own address (what we send from, and what is never a customer). */
    public static function address(): string
    {
        $from = strtolower(trim((string) self::get('mail.from.email', '')));
        if ($from === '') {
            $from = strtolower(trim((string) self::get('mail.smtp.username', '')));
        }

        return filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : '';
    }

    public static function fromName(): string
    {
        return trim((string) self::get('mail.from.name', '')) ?: (string) config('vetdentistry.company.name', 'Support');
    }

    /**
     * An OutreachSetting filled from these settings and never saved: DS AXIS's own IMAP and SMTP code
     * (ImapClientService, SmtpMailerService) reads its attributes. Its setters encrypt the passwords in
     * memory and its getters decrypt them.
     */
    public static function outreach(): OutreachSetting
    {
        $s = new OutreachSetting();
        $s->fill([
            'imapHost' => trim((string) self::get('mail.imap.host', '')),
            'imapPort' => (int) self::get('mail.imap.port', 993),
            'imapEncryption' => (string) self::get('mail.imap.encryption', 'ssl'),
            'imapUsername' => trim((string) self::get('mail.imap.username', '')),
            'imapPassword' => (string) self::get('mail.imap.password', ''),
            'imapFolder' => trim((string) self::get('mail.imap.folder', 'INBOX')) ?: 'INBOX',
            'smtpHost' => trim((string) self::get('mail.smtp.host', '')),
            'smtpPort' => (int) self::get('mail.smtp.port', 587),
            'smtpEncryption' => (string) self::get('mail.smtp.encryption', 'tls'),
            'smtpUsername' => trim((string) self::get('mail.smtp.username', '')),
            'smtpPassword' => (string) self::get('mail.smtp.password', ''),
            'smtpFromEmail' => self::address(),
            'smtpFromName' => self::fromName(),
        ]);

        return $s;
    }

    public static function imapReady(): bool
    {
        return self::outreach()->imapConfigured();
    }

    public static function smtpReady(): bool
    {
        return self::outreach()->smtpConfigured();
    }
}
