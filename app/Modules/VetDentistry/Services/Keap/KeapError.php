<?php

namespace App\Modules\VetDentistry\Services\Keap;

use RuntimeException;

/**
 * A Keap call that did not work. reason: no_key | bad_key (401) | forbidden (403) | not_found (404) |
 * rate_limited (429) | no_answer (timeout / no connection) | bad_request (400) | keap_down (5xx) |
 * failed (Keap answered but said it did not do it) | http_NNN. The message is plain words for the page;
 * it never carries the key.
 */
class KeapError extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 0, public readonly int $retryAfter = 0)
    {
        parent::__construct($message);
    }

    /** No answer at all: the change may or may not have been made. */
    public function unclear(): bool
    {
        return $this->reason === 'no_answer';
    }
}
