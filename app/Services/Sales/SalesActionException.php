<?php

namespace App\Services\Sales;

use RuntimeException;

/** A sale that cannot be approved or rejected (as asked), in words for the admin. */
class SalesActionException extends RuntimeException
{
    public function __construct(string $message, private int $status = 422)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
