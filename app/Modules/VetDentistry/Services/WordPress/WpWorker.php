<?php

namespace App\Modules\VetDentistry\Services\WordPress;

use App\Modules\VetDentistry\Models\VdWpSite;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * The WordPress sites' minute (VdWork): each connected site (or one that stopped answering) is
 * asked again about every 30 minutes, two sites a minute at most, so their status on the pages
 * and in SEO Manager stays true. A site that was never connected waits for its plugin.
 */
final class WpWorker
{
    public const EVERY_MINUTES = 30;

    public static function minute(Carbon $now): string
    {
        if (! Schema::hasTable('vd_wp_sites')) {
            return 'no table';
        }
        $due = $now->copy()->timezone('Asia/Manila')->subMinutes(self::EVERY_MINUTES);
        $sites = VdWpSite::active()->whereIn('status', ['connected', 'error'])
            ->where(fn ($q) => $q->whereNull('lastSeenAt')->orWhere('lastSeenAt', '<=', $due))
            ->where('updated_at', '<=', $due)   // an error is asked again 30 minutes after it was noted, not every minute
            ->orderBy('updated_at')->limit(2)->get();
        $ok = 0;
        $bad = 0;
        foreach ($sites as $site) {
            try {
                WpSites::check($site);
                $ok++;
            } catch (\Throwable $e) {
                $bad++;
            }
        }

        return $sites->isEmpty() ? 'nothing to do' : "{$ok} answered, {$bad} did not";
    }
}
