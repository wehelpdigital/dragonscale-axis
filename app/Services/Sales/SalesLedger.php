<?php

namespace App\Services\Sales;

use App\Models\SalesOrder;
use App\Models\SalesSource;
use App\Models\User;
use App\Services\Sales\Sources\AneeSales;
use App\Services\Sales\Sources\LemonJuiceSales;
use App\Services\Sales\Sources\SaleSource;
use App\Services\Sales\Sources\SalpakanAppSales;
use App\Services\Sales\Sources\SalpakanWebSales;
use App\Services\Sales\Sources\StoreSales;
use App\Services\Sales\Sources\TouristGuideSales;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Sales & Orders (2026-12-29): every business's sales in one ledger (sales_orders),
 * read from where each is made (the sources) and kept in step:
 *
 *   sync()     every source reads what changed since its last read (10 minutes
 *              before it, so nothing between two reads is missed) and the ledger
 *              rows are written over (one per source + sourceId). sales:sync runs
 *              it every five minutes; the Orders page runs it when the last read
 *              is older than STALE_MINUTES; "Read again" runs it at once.
 *   touch()    one sale, read again now: LemonJuice's and the web games' payments
 *              call it whenever they change (their models' saved hook), and every
 *              approve / reject here.
 *   approve()  / reject(): done by the sale's own business (its source), then the
 *              row is read again.
 *   ignore()   / unignore(): a sale put in the Ignored tab (out of every list, count
 *              and sales flow) or brought back. An ignored sale comes back by itself
 *              when it is paid, refunded, or waits for a person again after it changed
 *              (bringBack(), after every write).
 *
 * A source that fails is said on the page (sales_sources.lastError) and never
 * stops the others.
 */
final class SalesLedger
{
    /** The sources, in the businesses' order (the colour order of the charts). */
    public const SOURCES = [
        'lemonjuice' => LemonJuiceSales::class,
        'anee' => AneeSales::class,
        'touristguide' => TouristGuideSales::class,
        'salpakan_web' => SalpakanWebSales::class,
        'salpakan_app' => SalpakanAppSales::class,
        'store' => StoreSales::class,
    ];

    /**
     * The companies, in a fixed order: the charts colour them in this order whatever a
     * filter leaves, the same order (so the same colour) as the dashboard's Reports tab
     * (DashboardReports::MONEY: anee, tgph, games, meetly, store).
     */
    public const BUSINESSES = [
        'anee' => 'anee.io',
        'touristguideph' => 'TouristGuide.ph',
        'dragonscalegames' => 'Dragon Scale Games',
        'meetly' => 'LemonJuice.io',
        'store' => 'E-commerce stores',
    ];

    /** The charts' first categorical colours (public/axis-charts), for the swatch beside a company's name. */
    private const SWATCHES = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac'];

    public const STALE_MINUTES = 5;

    public const OVERLAP_MINUTES = 10;

    /** The ledger's columns a source writes. */
    private const COLUMNS = [
        'orderNo', 'businessKey', 'company', 'product', 'itemType', 'itemTitle', 'buyerName', 'buyerEmail', 'buyerRef',
        'amount', 'currency', 'amountPhp', 'method', 'payAccountId', 'payAccountLabel', 'reference', 'channel', 'status',
        'sourceStatus', 'aiVerdict', 'isTest', 'orderedAt', 'paidAt', 'decidedAt', 'delete_status',
    ];

    /**
     * What was sent back of a sale that stays paid (a refund in part, 2026-12-31), once its
     * migration ran (hasRefunds()). A source that never refunds in part leaves them out: nothing.
     */
    private const REFUND_COLUMNS = ['refundedAmount', 'refundedPhp'];

    /** Asked on every page (the sidebar's badge): a yes is remembered for the request. */
    private static bool $installed = false;

    private static bool $ignorable = false;

    private static bool $refundable = false;

    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = Schema::hasTable('sales_orders') && Schema::hasTable('sales_sources');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** A company's colour, the same as in every chart (its place in BUSINESSES). */
    public static function color(string $businessKey): string
    {
        $at = array_search($businessKey, array_keys(self::BUSINESSES), true);

        return $at === false ? '#b5b5b5' : self::SWATCHES[$at];
    }

    public static function source(string $key): ?SaleSource
    {
        $class = self::SOURCES[$key] ?? null;

        return $class ? app($class) : null;
    }

    /**
     * Read every source (or one) into the ledger.
     *
     * @return array<string, array{ok: bool, rows: int, message: ?string}>
     */
    public static function sync(?string $only = null, bool $full = false): array
    {
        if (! self::installed()) {
            return [];
        }
        $out = [];
        foreach (self::SOURCES as $key => $class) {
            if ($only !== null && $only !== $key) {
                continue;
            }
            $out[$key] = self::syncSource($key, $full);
        }

        return $out;
    }

    /** sync() when the last read is older than STALE_MINUTES (one at a time; never more than one waits). */
    public static function syncIfStale(): void
    {
        if (! self::installed()) {
            return;
        }
        $last = SalesSource::query()->min('lastTriedAt');
        $missing = SalesSource::query()->count() < count(self::SOURCES);
        if (! $missing && $last && Carbon::parse($last)->gt(now()->subMinutes(self::STALE_MINUTES))) {
            return;
        }
        $lock = Cache::lock('sales-ledger-sync', 300);
        if (! $lock->get()) {
            return;
        }
        try {
            self::sync();
        } finally {
            $lock->release();
        }
    }

    private static function syncSource(string $key, bool $full): array
    {
        $source = self::source($key);
        $state = SalesSource::firstOrCreate(['sourceKey' => $key], ['rowCount' => 0]);
        $started = now();
        try {
            if (! $source->available()) {
                $state->update(['lastTriedAt' => $started, 'lastError' => null]);

                return ['ok' => true, 'rows' => 0, 'message' => 'Not in this database.'];
            }
            $since = $full || ! $state->lastSyncAt ? null : $state->lastSyncAt->copy()->subMinutes(self::OVERLAP_MINUTES);
            $rows = 0;
            $batch = [];
            foreach ($source->changed($since) as $row) {
                $batch[] = $row;
                if (count($batch) >= 200) {
                    $rows += self::write($batch);
                    $batch = [];
                }
            }
            $rows += self::write($batch);
            $state->update([
                'lastSyncAt' => $started,
                'lastTriedAt' => $started,
                'lastError' => null,
                'rowCount' => SalesOrder::where('source', $key)->count(),
            ]);

            return ['ok' => true, 'rows' => $rows, 'message' => null];
        } catch (\Throwable $e) {
            Log::warning('Sales & Orders: '.$key.' could not be read: '.$e->getMessage());
            $state->update(['lastTriedAt' => $started, 'lastError' => mb_substr($e->getMessage(), 0, 500)]);

            return ['ok' => false, 'rows' => 0, 'message' => $e->getMessage()];
        }
    }

    /** One sale read again now; quiet (a failure is logged, never thrown). */
    public static function touch(string $key, int $sourceId): ?SalesOrder
    {
        try {
            if (! self::installed() || ! ($source = self::source($key)) || ! $source->available()) {
                return null;
            }
            $row = $source->one($sourceId);
            if ($row === null) {
                SalesOrder::where('source', $key)->where('sourceId', $sourceId)->update(['delete_status' => 'deleted', 'syncedAt' => now()]);

                return null;
            }
            self::write([$row]);

            return SalesOrder::where('source', $key)->where('sourceId', $sourceId)->first();
        } catch (\Throwable $e) {
            Log::warning('Sales & Orders: '.$key.' #'.$sourceId.' could not be read: '.$e->getMessage());

            return null;
        }
    }

    /** Write rows over the ledger's (one per source + sourceId). */
    private static function write(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $now = now()->format('Y-m-d H:i:s');
        $columns = self::columns();
        $rows = array_map(function (array $row) use ($now, $columns) {
            $row += array_fill_keys(self::REFUND_COLUMNS, null);
            $row = array_intersect_key($row, array_flip(array_merge(['source', 'sourceId'], $columns)));
            $row['isTest'] = ! empty($row['isTest']) ? 1 : 0;
            $row['syncedAt'] = $now;
            $row['created_at'] = $now;
            $row['updated_at'] = $now;

            return $row;
        }, $rows);
        DB::table('sales_orders')->upsert($rows, ['source', 'sourceId'], array_merge($columns, ['syncedAt', 'updated_at']));
        self::bringBack();
        self::forgetCounts();

        return count($rows);
    }

    // ------------------------------------------------------------------
    // Ignoring

    /** Statuses that bring an ignored sale back when it changed into one of them. */
    public const BRING_BACK = [SalesOrder::PAID, SalesOrder::REFUNDED, SalesOrder::REVIEW];

    /**
     * Puts sales in the Ignored tab. Paid and refunded sales, and ones ignored already,
     * are skipped. @return array{ignored: int, skipped: int}
     */
    public static function ignore(array $ids, ?User $by, ?string $note = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $orders = SalesOrder::query()->active()->whereIn('id', $ids)->get();
        $note = trim((string) $note);
        $done = 0;
        foreach ($orders as $order) {
            if (! $order->canIgnore()) {
                continue;
            }
            $order->update([
                'ignoredAt' => now(),
                'ignoredBy' => $by?->id,
                'ignoredStatus' => $order->status,
                'ignoreNote' => $note !== '' ? mb_substr($note, 0, 300) : null,
            ]);
            $done++;
        }
        self::forgetCounts();

        return ['ignored' => $done, 'skipped' => count($ids) - $done];
    }

    /** Brings sales back from the Ignored tab. Returns how many. */
    public static function unignore(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $n = $ids === [] ? 0 : SalesOrder::query()->whereIn('id', $ids)->whereNotNull('ignoredAt')
            ->update(['ignoredAt' => null, 'ignoredBy' => null, 'ignoredStatus' => null, 'ignoreNote' => null]);
        self::forgetCounts();

        return $n;
    }

    /**
     * Ignored sales that were paid, refunded, or wait for a person again since they were
     * ignored come back. One that moved on to another status (rejected, expired) stays
     * ignored with that status kept, so a later new receipt still brings it back.
     */
    public static function bringBack(): int
    {
        if (! self::canIgnore()) {
            return 0;
        }
        SalesOrder::query()->whereNotNull('ignoredAt')->whereNotIn('status', self::BRING_BACK)
            ->where(fn ($q) => $q->whereNull('ignoredStatus')->orWhereColumn('status', '!=', 'ignoredStatus'))
            ->update(['ignoredStatus' => DB::raw('status')]);

        return SalesOrder::query()->whereNotNull('ignoredAt')->whereIn('status', self::BRING_BACK)
            ->where(fn ($q) => $q->whereNull('ignoredStatus')->orWhereColumn('status', '!=', 'ignoredStatus'))
            ->update(['ignoredAt' => null, 'ignoredBy' => null, 'ignoredStatus' => null, 'ignoreNote' => null]);
    }

    // ------------------------------------------------------------------
    // Deciding

    public static function canApprove(SalesOrder $order): bool
    {
        return $order->delete_status === 'active' && (bool) self::source($order->source)?->canApprove($order);
    }

    public static function canReject(SalesOrder $order): bool
    {
        return $order->delete_status === 'active' && (bool) self::source($order->source)?->canReject($order);
    }

    /** @throws SalesActionException */
    public static function approve(SalesOrder $order, User $by, ?string $note = null): array
    {
        $order = self::fresh($order);
        if (! self::canApprove($order)) {
            throw new SalesActionException('A sale that is '.strtolower($order->statusLabel()).' cannot be approved here.', 409);
        }
        $message = self::source($order->source)->approve($order, $by, $note);

        return ['message' => $message, 'order' => self::touch($order->source, (int) $order->sourceId) ?? $order];
    }

    /** @throws SalesActionException */
    public static function reject(SalesOrder $order, User $by, string $reason): array
    {
        $order = self::fresh($order);
        if (trim($reason) === '') {
            throw new SalesActionException('Say why, in words the buyer will read.');
        }
        if (! self::canReject($order)) {
            throw new SalesActionException('A sale that is '.strtolower($order->statusLabel()).' cannot be rejected here.', 409);
        }
        $message = self::source($order->source)->reject($order, $by, trim($reason));

        return ['message' => $message, 'order' => self::touch($order->source, (int) $order->sourceId) ?? $order];
    }

    /** The row read again from its source first, so a decision is made on how it stands now. */
    private static function fresh(SalesOrder $order): SalesOrder
    {
        $fresh = self::touch($order->source, (int) $order->sourceId);
        if (! $fresh || $fresh->delete_status !== 'active') {
            throw new SalesActionException('That sale is not there any more.', 404);
        }

        return $fresh;
    }

    // ------------------------------------------------------------------

    /** How each source was last read, for the page. */
    public static function states(): array
    {
        if (! self::installed()) {
            return [];
        }
        $states = SalesSource::all()->keyBy('sourceKey');
        $out = [];
        foreach (self::SOURCES as $key => $class) {
            $state = $states->get($key);
            $out[$key] = [
                'label' => app($class)->label(),
                'lastSyncAt' => $state?->lastSyncAt,
                'lastTriedAt' => $state?->lastTriedAt,
                'error' => $state?->lastError,
                'rows' => (int) ($state?->rowCount ?? 0),
            ];
        }

        return $out;
    }

    /**
     * How many sales need a person (the sidebar's badge). Counted on every page, not kept
     * (2026-12-31, the user: "i ignored the sales ... but i still see the counter"): a cached
     * number could stay a minute on another server after an ignore or a decision.
     */
    public static function waitingCount(): int
    {
        if (! self::installed()) {
            return 0;
        }

        try {
            return (int) self::waiting()->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * The sales that need a person, as the sidebar counts them: waiting for a person to
     * check, not ignored and not a test (the list leaves tests out unless asked).
     */
    public static function waiting()
    {
        return SalesOrder::active()->where('status', SalesOrder::REVIEW)->where('isTest', false)
            ->when(self::canIgnore(), fn ($q) => $q->whereNull('ignoredAt'));
    }

    /** The ignore columns are there (their migration ran): a yes is remembered. */
    public static function canIgnore(): bool
    {
        if (self::$ignorable) {
            return true;
        }
        try {
            return self::$ignorable = self::installed() && Schema::hasColumn('sales_orders', 'ignoredAt');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The refunded-in-part columns are there (their migration ran): a yes is remembered. */
    public static function hasRefunds(): bool
    {
        if (self::$refundable) {
            return true;
        }
        try {
            return self::$refundable = self::installed() && Schema::hasColumn('sales_orders', 'refundedAmount');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The columns a source writes here. */
    private static function columns(): array
    {
        return self::hasRefunds() ? array_merge(self::COLUMNS, self::REFUND_COLUMNS) : self::COLUMNS;
    }

    public static function forgetCounts(): void
    {
        Cache::forget('sales-ledger-waiting');   // kept until 2026-12-31: gone within the minute anyway
        // LemonJuice's own badge leaves out the payments ignored here
        \App\Services\Meetly\MeetlyBadges::forget();
    }
}
