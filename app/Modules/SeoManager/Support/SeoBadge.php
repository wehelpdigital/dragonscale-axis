<?php

namespace App\Modules\SeoManager\Support;

use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * The number beside "SEO Manager" and "Action plan" in the sidebar: the things still to do in the
 * admin's open batches. Read at most once a minute per admin; 0 when the module's tables are not on
 * this server yet. (Marked done but not on the website is its own number: Plans::attention.)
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
                if (!Schema::hasTable('seo_plan_items') || !Schema::hasTable('seo_plan_batches')) {
                    return 0;
                }

                return SeoPlanItem::active()->forUser($userId)->where('status', SeoPlanItem::TODO)
                    ->whereIn('batchId', SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::OPEN)->select('id'))->count();
            });
        } catch (\Throwable $e) {
            return 0;   // the sidebar must never break a page
        }
    }

    /** After a change the admin should see at once (a thing done or skipped, a new batch). */
    public static function forget(?int $userId): void
    {
        if ($userId) {
            Cache::forget('seo_badge:' . $userId);
        }
    }
}
