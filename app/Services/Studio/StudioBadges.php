<?php

namespace App\Services\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPost;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The sidebar's counts (cached a minute, zero on any error): the admin's
 * posts that failed or only partly went out in the last two weeks, the
 * company accounts that need signing in again, and the shares to the admin's
 * Facebook profile waiting for their OK.
 */
final class StudioBadges
{
    public static function counts(): array
    {
        $none = ['failed' => 0, 'reconnect' => 0, 'review' => 0, 'total' => 0];
        $userId = (int) Auth::id();
        if ($userId < 1) {
            return $none;
        }
        try {
            return Cache::remember('studio-badges-' . $userId, 60, function () use ($userId, $none) {
                if (! Schema::hasTable('studio_posts')) {
                    return $none;
                }
                $failed = StudioPost::active()->forUser($userId)->whereIn('status', ['failed', 'partial'])
                    ->where('updated_at', '>=', now('Asia/Manila')->subDays(14))->count();
                // (2026-12-31) the companies' accounts and the admin's own personal account and LinkedIn, never another admin's
                $reconnect = StudioAccount::active()->where('status', '!=', 'connected')->usableBy($userId)
                    ->whereIn('brandId', \App\Models\StudioBrand::active()->visibleTo($userId)->select('id'))->count();
                $review = StudioProfileShares::installed()
                    ? \App\Models\StudioProfileShare::active()->forUser($userId)->whereIn('status', ['review', 'unsure'])->count() : 0;

                return ['failed' => $failed, 'reconnect' => $reconnect, 'review' => $review, 'total' => $failed + $reconnect + $review];
            });
        } catch (\Throwable $e) {
            return $none;
        }
    }
}
