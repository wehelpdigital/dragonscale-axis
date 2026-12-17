<?php

namespace App\Modules\SeoManager\Support;

use App\Modules\SeoManager\Models\SeoIssue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The number beside "SEO Manager" in the sidebar: the admin's open problems (not the by-hand
 * to-do list, not fixed or dismissed ones) on sites still in SEO Manager. Read at most once a
 * minute per admin; 0 when the module's tables are not on this server yet.
 *
 *     {{ \App\Modules\SeoManager\Support\SeoBadge::count(Auth::id()) }}
 */
final class SeoBadge
{
    public static function count(?int $userId): int
    {
        if (!$userId) {
            return 0;
        }
        try {
            return (int) Cache::remember('seo_badge:' . $userId, 60, function () use ($userId) {
                if (!Schema::hasTable('seo_issues') || !Schema::hasTable('seo_sites')) {
                    return 0;
                }

                return SeoIssue::active()->forUser($userId)->where('status', SeoIssue::OPEN)
                    ->whereIn('siteId', fn ($q) => $q->select('id')->from('seo_sites')->where('usersId', $userId)->where('delete_status', 'active'))
                    ->count();
            });
        } catch (\Throwable $e) {
            return 0;   // the sidebar must never break a page
        }
    }

    /** After a change the admin should see at once (Approve, Dismiss, a check finishing). */
    public static function forget(?int $userId): void
    {
        if ($userId) {
            Cache::forget('seo_badge:' . $userId);
        }
    }
}
