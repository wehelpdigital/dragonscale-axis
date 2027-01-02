<?php

namespace App\Modules\VetDentistry\Services\Support;

/** Which reader and sender are in use: the bound one (tests), else the mailbox's IMAP and SMTP. */
final class SupportMail
{
    public static function reader(): SupportMailReader
    {
        return app()->bound(SupportMailReader::class) ? app(SupportMailReader::class) : new ImapSupportReader(SupportSettings::outreach());
    }

    public static function sender(): SupportMailSender
    {
        return app()->bound(SupportMailSender::class) ? app(SupportMailSender::class) : new SmtpSupportSender(SupportSettings::outreach());
    }

    /** Whether sending can be tried (a bound sender in tests, else the SMTP settings). */
    public static function canSend(): bool
    {
        return app()->bound(SupportMailSender::class) || SupportSettings::smtpReady();
    }

    public static function canRead(): bool
    {
        return app()->bound(SupportMailReader::class) || SupportSettings::imapReady();
    }
}
