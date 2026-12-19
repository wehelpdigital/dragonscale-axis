<?php

namespace App\Modules\SeoManager\Support;

use RuntimeException;

/**
 * Why Ubersuggest did not answer (Services\UbConnect). The message is for the admin; the kind
 * says what to do next.
 */
final class UbError extends RuntimeException
{
    const SIGNED_OUT = 'signed_out';   // no connection, or Ubersuggest ended it: the admin signs in again
    const PREPARING = 'preparing';     // the report is being made: ask again in a moment
    const OFFLINE = 'offline';         // no answer, or a passing fault: try again later
    const LIMIT = 'limit';             // today's searches are used up, or the plan does not cover it
    const REFUSED = 'refused';         // it answered with an error

    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
