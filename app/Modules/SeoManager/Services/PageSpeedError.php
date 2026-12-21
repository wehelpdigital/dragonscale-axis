<?php

namespace App\Modules\SeoManager\Services;

use RuntimeException;

/** Why PageSpeed Insights gave no numbers, in words for the admin, with the Google page that puts it right. */
final class PageSpeedError extends RuntimeException
{
    /**
     * key = Google does not know the key; off = the API is not turned on in its project; limited = the key is
     * not allowed to ask from here; quota = used up; page = Google could not test this page; slow = no answer
     * in time (the key is fine: a wrong one is refused at once); down = no answer at all.
     */
    public function __construct(public readonly string $kind, string $message, public readonly ?string $link = null)
    {
        parent::__construct($message);
    }

    /** The key or its project: trying another page changes nothing. */
    public function aboutKey(): bool
    {
        return in_array($this->kind, ['key', 'off', 'limited', 'quota'], true);
    }
}
