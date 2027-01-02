<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\ImapClientService;

/** The support mailbox through DS AXIS's own IMAP client (a socket, ext-imap is not installed; BODY.PEEK: nothing is marked read). */
final class ImapSupportReader implements SupportMailReader
{
    public function __construct(private OutreachSetting $settings)
    {
    }

    public function fetch(int $limit, int $sinceDays, array $known): array
    {
        $imap = new ImapClientService($this->settings);
        $messages = $imap->fetchUnseen($limit, max(1, $sinceDays), $known);
        $error = $imap->lastError();

        return ['ok' => $error === null, 'error' => $error, 'messages' => $messages];
    }

    public function test(): array
    {
        return (new ImapClientService($this->settings))->testConnection();
    }
}
