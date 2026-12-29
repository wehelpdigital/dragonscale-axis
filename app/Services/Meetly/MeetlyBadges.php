<?php

namespace App\Services\Meetly;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The sidebar's Meetly badges: payments waiting for a person (less the ones
 * ignored in Sales & Orders), and open support tickets. Kept for a minute. Any error (the tables not made yet on
 * this host, the database busy) gives zeros, so the sidebar always renders.
 */
final class MeetlyBadges
{
    public const CACHE_KEY = 'meetly:badges';

    /** @return array{reviews: int, support: int, total: int} */
    public static function counts(): array
    {
        try {
            $counts = Cache::remember(self::CACHE_KEY, 60, fn () => self::fresh());
        } catch (\Throwable $e) {
            $counts = null;
        }

        if (! is_array($counts)) {
            return ['reviews' => 0, 'support' => 0, 'total' => 0];
        }
        $reviews = max(0, (int) ($counts['reviews'] ?? 0));
        $support = max(0, (int) ($counts['support'] ?? 0));

        return ['reviews' => $reviews, 'support' => $support, 'total' => $reviews + $support];
    }

    public static function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable $e) {
            // Gone within the minute anyway.
        }
    }

    /** @return array{reviews: int, support: int} */
    private static function fresh(): array
    {
        try {
            $reviews = (int) DB::table('meetly_payments as p')->where('p.delete_status', 'active')->where('p.status', 'review')
                ->when(\App\Services\Sales\SalesLedger::canIgnore(), fn ($q) => $q->whereNotExists(fn ($s) => $s->select(DB::raw(1))
                    ->from('sales_orders as s')->where('s.source', 'lemonjuice')->whereColumn('s.sourceId', 'p.id')->whereNotNull('s.ignoredAt')))
                ->count();
        } catch (\Throwable $e) {
            $reviews = 0;
        }
        try {
            $support = (int) DB::table('meetly_support_tickets')->where('delete_status', 'active')->where('status', 'open')->count();
        } catch (\Throwable $e) {
            $support = 0;
        }

        return ['reviews' => $reviews, 'support' => $support];
    }
}
