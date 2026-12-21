<?php

namespace App\Modules\SeoManager\Services\Desktop\Content;

use RuntimeException;

/** A page that cannot be saved as it is. $problems: what to put right, one line each, for the Claude that wrote it. */
final class ContentError extends RuntimeException
{
    /**
     * @param string[] $problems
     * @param string $kind invalid | conflict (changed meanwhile) | gone | same (nothing is different)
     */
    public function __construct(public readonly array $problems, public readonly string $kind = 'invalid')
    {
        parent::__construct(implode(' ', $problems));
    }
}
