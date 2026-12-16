<?php

namespace App\Modules\OutreachEngine\Models;

/**
 * The account's settings as seen through one company's own mailbox: everything from the
 * account's row (sending hours and days, the on/off switch, the AI, the email check), with
 * the company's SMTP, IMAP, From address, daily limit and slow start laid over it.
 *
 * It lets the mailer, the IMAP reader, the unsubscribe headers and the sending rules work
 * unchanged for any mailbox. It is a view and is never written: save() does nothing, so
 * the company's credentials can never end up in the account's settings row.
 */
class MailboxSettings extends OutreachSetting
{
    /** The account's real settings row. */
    public ?OutreachSetting $base = null;

    public ?OutreachCompany $company = null;

    public static function over(OutreachSetting $base, OutreachCompany $company): self
    {
        $view = new static();
        $view->setConnection($base->getConnectionName());
        $view->setRawAttributes($base->getAttributes(), true);
        $view->exists = true;

        $raw = $company->getAttributes();
        $copy = [
            'smtpHost' => $raw['smtpHost'] ?? null,
            'smtpPort' => $raw['smtpPort'] ?? null,
            'smtpUsername' => $raw['smtpUsername'] ?? null,
            'smtpPassword' => $raw['smtpPassword'] ?? null,     // encrypted the same way: copied as stored
            'smtpEncryption' => $raw['smtpEncryption'] ?? 'tls',
            'smtpFromEmail' => $raw['fromEmail'] ?? null,
            'smtpFromName' => trim((string) ($raw['fromName'] ?? '')) !== '' ? $raw['fromName'] : ($raw['name'] ?? null),
            'imapHost' => $raw['imapHost'] ?? null,
            'imapPort' => $raw['imapPort'] ?? null,
            'imapUsername' => $raw['imapUsername'] ?? null,
            'imapPassword' => $raw['imapPassword'] ?? null,
            'imapEncryption' => $raw['imapEncryption'] ?? 'ssl',
            'imapFolder' => $raw['imapFolder'] ?? 'INBOX',
            'dailySendCap' => $raw['dailySendCap'] ?? 20,
            'warmupEnabled' => $raw['warmupEnabled'] ?? 1,
            'warmupStartCap' => $raw['warmupStartCap'] ?? 5,
            'warmupIncrementPerDay' => $raw['warmupIncrementPerDay'] ?? 1,
            'warmupStartedOn' => $raw['warmupStartedOn'] ?? null,
        ];

        foreach ($copy as $key => $value) {
            $view->attributes[$key] = $value;
        }

        $view->base = $base;
        $view->company = $company;

        return $view;
    }

    /** A view: never written. */
    public function save(array $options = [])
    {
        return true;
    }

    public function delete()
    {
        return false;
    }
}
