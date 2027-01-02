<?php

namespace App\Modules\VetDentistry\Services\Support;

/**
 * Sends from the support mailbox (SmtpSupportSender in use; tests bind their own with
 * app()->instance(SupportMailSender::class, ...)).
 */
interface SupportMailSender
{
    /**
     * @param  string[]  $references  every earlier Message-ID of the thread, oldest first
     * @param  string[]  $cc
     * @return array{success: bool, messageId: ?string, error: ?string}
     */
    public function send(string $to, string $toName, string $subject, string $html, ?string $inReplyTo, array $references, array $cc = []): array;

    /** @return array{success: bool, error: ?string} */
    public function test(): array;
}
