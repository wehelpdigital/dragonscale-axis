<?php

namespace App\Modules\VetDentistry\Services\Support;

use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\SmtpMailerService;

/** Sends from the support mailbox through DS AXIS's own SMTP code (PHPMailer; it makes the Message-ID and returns it). */
final class SmtpSupportSender implements SupportMailSender
{
    public function __construct(private OutreachSetting $settings)
    {
    }

    public function send(string $to, string $toName, string $subject, string $html, ?string $inReplyTo, array $references, array $cc = []): array
    {
        $smtp = new SmtpMailerService($this->settings);
        if ($cc) {
            $smtp->withCc($cc);
        }
        $r = $smtp->send($to, $toName, $subject, $html, $inReplyTo, $references);

        return ['success' => (bool) $r['success'], 'messageId' => $r['messageId'] ?? null, 'error' => $r['error'] ?? null];
    }

    public function test(): array
    {
        return (new SmtpMailerService($this->settings))->testConnection();
    }
}
