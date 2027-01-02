<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use RuntimeException;

/**
 * Something Google (or the saved service account) said no to. $reason: setup, key, auth, not_shared,
 * not_found, api_off, no_template, rate, http, answer. The message is short and plain, for the screen.
 */
class SheetError extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'answer')
    {
        parent::__construct($message);
    }
}
