<?php

namespace App\Services\Games;

use RuntimeException;

/** Something Tupad Run's app asked for that cannot be done; $status is the HTTP status the app gets. */
class TupadException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
