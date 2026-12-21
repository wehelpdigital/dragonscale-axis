<?php

namespace App\Modules\SeoManager\Services;

use RuntimeException;

/** Why PageSpeed Insights gave no numbers, in words for the admin, with the Google page that puts it right. */
final class PageSpeedError extends RuntimeException
{
    /**
     * key = Google does not know the key; type = a kind of key PageSpeed does not take; off = the API is not
     * turned on in its project; limited = the key is not allowed to ask from here; account = the service
     * account cannot sign in; quota = used up; page = Google could not test this page; slow = no answer in
     * time (a wrong key is refused at once, so it is fine); down = no answer at all.
     * $said: Google's own words, shown small, so nobody has to guess.
     */
    public function __construct(public readonly string $kind, string $message, public readonly ?string $link = null, public readonly ?string $said = null)
    {
        parent::__construct($message);
    }

    /** The key, the account or their project: trying another page changes nothing. */
    public function aboutKey(): bool
    {
        return in_array($this->kind, ['key', 'type', 'off', 'limited', 'account', 'quota'], true);
    }
}
