<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;

/**
 * A platform class that reads an account's totals itself for Studio > Page
 * growth (StudioAccountStats::read asks it first). 2026-12-09.
 */
interface ReadsAccountStats
{
    /**
     * [numbers, note]: numbers keyed by StudioAccountStat::NUMBERS (followers,
     * pageLikes, following, posts, totalViews; dayViews / dayReach /
     * dayEngagements for yesterday when the platform gives them), missing ones
     * left out; note says what could not be read (or null). Throws a
     * RuntimeException (code StudioPlatform::RETRY / SIGNED_OUT) like publish().
     *
     * @return array{0: array<string, int>, 1: ?string}
     */
    public function accountStats(StudioAccount $a): array;
}
