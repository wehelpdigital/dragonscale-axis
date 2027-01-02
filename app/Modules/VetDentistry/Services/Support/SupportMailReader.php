<?php

namespace App\Modules\VetDentistry\Services\Support;

/**
 * Reads the support mailbox (ImapSupportReader in use; tests bind their own with
 * app()->instance(SupportMailReader::class, ...): sockets cannot be faked with Http::fake).
 */
interface SupportMailReader
{
    /**
     * The emails not read yet: every email of the last $sinceDays days minus the $known ones
     * ("uid@uidvalidity"), newest $limit at most, each as ImapClientService::parseRaw gives it
     * (uid, uidValidity, messageId, inReplyTo, references, from, fromName, subject, text, html, date, isBounce).
     *
     * @return array{ok: bool, error: ?string, messages: array<int, array>}
     */
    public function fetch(int $limit, int $sinceDays, array $known): array;

    /** @return array{success: bool, error: ?string} */
    public function test(): array;
}
