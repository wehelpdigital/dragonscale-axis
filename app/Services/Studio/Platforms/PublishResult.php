<?php

namespace App\Services\Studio\Platforms;

/**
 * What a platform said after a publish step: the post is out (its id and
 * link), or the platform is still working on the file and the publisher
 * should ask again in $checkInSeconds, carrying $state (a container id, a
 * publish id, an uploaded video's urn...) to the next check.
 */
final class PublishResult
{
    private function __construct(
        public readonly bool $done,
        public readonly ?string $externalId,
        public readonly ?string $url,
        public readonly array $state,
        public readonly int $checkInSeconds,
    ) {
    }

    public static function done(string $externalId, ?string $url): self
    {
        return new self(true, $externalId, ($url === null || $url === '') ? null : $url, [], 0);
    }

    public static function processing(array $state, int $checkInSeconds): self
    {
        return new self(false, null, null, $state, max(5, $checkInSeconds));
    }

    public function isDone(): bool
    {
        return $this->done;
    }

    public function isProcessing(): bool
    {
        return ! $this->done;
    }
}
