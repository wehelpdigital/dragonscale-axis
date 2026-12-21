<?php

namespace App\Modules\SeoManager\Services\Accounts;

use Illuminate\Http\Client\Response;
use RuntimeException;

/** What Google Analytics said, in plain words, and what to do about it. */
final class GaError extends RuntimeException
{
    const OFF = 'off';           // the Admin API is not turned on in the key's Google Cloud project
    const ROLE = 'role';         // the service account's role on the property is too small
    const GONE = 'gone';         // the property, or the thing to change, is not there
    const OTHER = 'other';

    public function __construct(public readonly string $kind, string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    public static function from(Response $res, string $email, bool $write): self
    {
        $said = trim((string) ($res->json('error.message') ?: mb_substr(trim($res->body()), 0, 300)));
        $reason = (string) collect((array) $res->json('error.details', []))->pluck('reason')->filter()->first();
        $google = $said !== '' ? ' Google said: "' . mb_substr($said, 0, 400) . '"' : '';
        if ($reason === 'SERVICE_DISABLED' || preg_match('/has not been used in project|is disabled|API not enabled/i', $said)) {
            return new self(self::OFF, 'The Google Analytics Admin API is not turned on for the DS AXIS key. Turn it on in Google Cloud (APIs & Services > Library > "Google Analytics Admin API" > Enable), in the same project as the key, wait a minute, then Try again.' . $google, $res->status());
        }
        if ($res->status() === 403 || $res->status() === 401) {
            return new self(self::ROLE, $write
                ? 'Google Analytics did not let DS AXIS change this. Give ' . $email . ' the Editor role on this property (Google Analytics > Admin > Property access management), then Try again.' . $google
                : 'Google Analytics did not let DS AXIS read this property. Add ' . $email . ' to it (Google Analytics > Admin > Property access management, Editor lets DS AXIS change settings too).' . $google, $res->status());
        }
        if ($res->status() === 404) {
            return new self(self::GONE, 'Google Analytics does not know it (HTTP 404).' . $google, 404);
        }

        return new self(self::OTHER, 'Google Analytics answered HTTP ' . $res->status() . '.' . $google, $res->status());
    }
}
