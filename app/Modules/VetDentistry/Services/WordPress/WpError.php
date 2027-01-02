<?php

namespace App\Modules\VetDentistry\Services\WordPress;

use RuntimeException;

/** A WordPress plugin call that did not work: its code (CONTRACT.md), its words, the HTTP status (0 = no answer). */
class WpError extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
