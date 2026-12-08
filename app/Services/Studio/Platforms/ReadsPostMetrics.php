<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioPostTarget;

/**
 * A platform class that reads a published post's numbers itself for Studio >
 * Results (StudioInsights::read asks it first). 2026-12-09.
 */
interface ReadsPostMetrics
{
    /**
     * [metrics, note]: metrics keyed by StudioInsights::KEYS (views, reach,
     * likes, comments, shares, saves), missing ones left out; note says what
     * could not be read (or null). Throws a RuntimeException like publish().
     *
     * @return array{0: array<string, int>, 1: ?string}
     */
    public function postMetrics(StudioPostTarget $t): array;
}
