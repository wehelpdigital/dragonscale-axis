<?php

namespace App\Services\Studio;

use RuntimeException;
use Throwable;

/**
 * Which error messages may reach the screen. The Studio's own errors are
 * plain RuntimeExceptions written for the admin ("Add a Gemini key first").
 * Laravel's database errors (QueryException < PDOException) and the bucket's
 * (AwsException) are RuntimeExceptions too, but they carry SQL, hosts and
 * keys: those are logged and replaced (a production upload showed its SQL
 * and database host on 2026-11-30).
 */
final class StudioErrors
{
    public static function isOwn(Throwable $e): bool
    {
        return get_class($e) === RuntimeException::class;
    }

    /** The Studio's own message as it is; anything else logged and replaced by $fallback. */
    public static function say(Throwable $e, string $fallback): string
    {
        if (self::isOwn($e)) {
            return $e->getMessage();
        }
        report($e);

        return $fallback;
    }
}
