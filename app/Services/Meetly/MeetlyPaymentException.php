<?php

namespace App\Services\Meetly;

use RuntimeException;

/** A checkout step refused, with the message Meetly shows the buyer and the HTTP status to answer. */
class MeetlyPaymentException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly array $errors = [])
    {
        parent::__construct($message, $status);
    }
}
