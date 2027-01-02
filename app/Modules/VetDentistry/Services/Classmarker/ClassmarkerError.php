<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use RuntimeException;

/**
 * Something ClassMarker (or our own hourly guard) said no to. $reason: setup (no key yet), rate
 * (30 calls an hour; $retryAt says when), auth, clock, too_early, http, answer, or ClassMarker's own
 * error_code. The message is short and plain, for the screen; it never holds the key or the secret.
 */
class ClassmarkerError extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'answer', public readonly ?int $retryAt = null)
    {
        parent::__construct($message);
    }
}
