<?php

namespace App\Services\Sales;

use App\Models\PayAccount;
use App\Models\SalesOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Sales & Orders' filters and report, on the ledger (sales_orders). One set of
 * filters for the list, the report and the exports, read from the address so a view
 * can be shared or kept:
 *
 *   range (7, 30, 90, 365, all, custom with from / to), by (ordered: when the order
 *   was made; paid: when the money came), business[], product, method[], status[],
 *   channel, account (a Settings > Payments account), tests (1: count test payments
 *   too), q (order number, buyer, email, reference, item), min / max (pesos), sort,
 *   ignored (1: the Ignored tab, only the ignored sales; else they are left out),
 *   refunds (1: only the sales refunded, in full or in part).
 *
 * The tiles and the report's charts never count an ignored sale; the status counts
 * give the ignored ones their own line.
 *
 * Money totals are in pesos (amountPhp) and count paid sales only, less what was sent
 * back of a sale refunded in part (refundedPhp): what was kept. A sale in another
 * currency with no peso value is counted and said, not summed. Days are Philippine.
 */
final class SalesReport
{
    public const RANGES = ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'all' => 'All time', 'custom' => 'Custom'];

    public const SORTS = ['newest' => 'Newest first', 'oldest' => 'Oldest first', 'amount_desc' => 'Biggest first', 'amount_asc' => 'Smallest first'];

    public const TZ = 'Asia/Manila';

    /** The filters, cleaned. */
    public static function filters(Request $request): array
    {
        $list = fn (string $key, array $allowed) => array_values(array_intersect(array_map('strval', (array) $request->input($key, [])), $allowed));
        $range = (string) $request->input('range', '30');
        if (! array_key_exists($range, self::RANGES)) {
            $range = '30';
        }
        $date = function (string $key) use ($request): ?Carbon {
            $v = trim((string) $request->input($key, ''));
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('Y-m-d', $v, self::TZ);
            } catch (\Throwable $e) {
                return null;
            }
        };
        $now = Carbon::now(self::TZ);
        [$from, $to] = match ($range) {
            'all' => [null, null],
            'custom' => [$date('from')?->startOfDay(), $date('to')?->endOfDay()],
            default => [$now->copy()->subDays((int) $range - 1)->startOfDay(), $now->copy()->endOfDay()],
        };
        if ($from && $to && $from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $money = fn (string $key) => is_numeric($request->input($key)) ? max(0, round((float) $request->input($key), 2)) : null;

        return [
            'range' => $range,
            'from' => $from,
            'to' => $to,
            'by' => $request->input('by') === 'paid' ? 'paid' : 'ordered',
            'business' => $list('business', array_keys(SalesLedger::BUSINESSES)),
            'product' => mb_substr(trim((string) $request->input('product', '')), 0, 100),
            'method' => $list('method', array_keys(SalesOrder::METHODS)),
            'status' => $list('status', array_keys(SalesOrder::STATUSES)),
            'channel' => array_key_exists((string) $request->input('channel'), SalesOrder::CHANNELS) ? (string) $request->input('channel') : '',
            'account' => max(0, (int) $request->input('account', 0)),
            'tests' => $request->boolean('tests'),
            'q' => mb_substr(trim((string) $request->input('q', '')), 0, 100),
            'min' => $money('min'),
            'max' => $money('max'),
            'sort' => array_key_exists((string) $request->input('sort'), self::SORTS) ? (string) $request->input('sort') : 'newest',
            'ignored' => $request->boolean('ignored') && SalesLedger::canIgnore(),
            'refunds' => $request->boolean('refunds'),
        ];
    }

    /** The same filters without the Ignored tab: what the tiles and the charts count. */
    private static function counted(array $f): array
    {
        return array_replace($f, ['ignored' => false]);
    }

    /** The filters as an address's query (for links, the exports and the other tab). */
    public static function query(array $f, array $over = []): array
    {
        $q = array_filter([
            'range' => $f['range'] !== '30' ? $f['range'] : null,
            'from' => $f['range'] === 'custom' ? $f['from']?->format('Y-m-d') : null,
            'to' => $f['range'] === 'custom' ? $f['to']?->format('Y-m-d') : null,
            'by' => $f['by'] === 'paid' ? 'paid' : null,
            'business' => $f['business'] ?: null,
            'product' => $f['product'] !== '' ? $f['product'] : null,
            'method' => $f['method'] ?: null,
            'status' => $f['status'] ?: null,
            'channel' => $f['channel'] !== '' ? $f['channel'] : null,
            'account' => $f['account'] ?: null,
            'tests' => $f['tests'] ? 1 : null,
            'q' => $f['q'] !== '' ? $f['q'] : null,
            'min' => $f['min'],
            'max' => $f['max'],
            'sort' => $f['sort'] !== 'newest' ? $f['sort'] : null,
            'ignored' => ! empty($f['ignored']) ? 1 : null,
            'refunds' => ! empty($f['refunds']) ? 1 : null,
        ], fn ($v) => $v !== null);

        return array_filter(array_replace($q, $over), fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** How many filters beyond the range are set (for "Clear filters"). */
    public static function narrowed(array $f): int
    {
        return count(array_filter([$f['business'], $f['product'], $f['method'], $f['status'], $f['channel'], $f['account'], $f['tests'], $f['q'], $f['min'], $f['max'], ! empty($f['refunds'])],
            fn ($v) => $v !== null && $v !== '' && $v !== [] && $v !== 0 && $v !== false));
    }

    /** The filtered sales (without the status filter when $withStatus is false: the status counts). */
    public static function base(array $f, bool $withStatus = true): Builder
    {
        $date = $f['by'] === 'paid' ? 'paidAt' : 'orderedAt';
        $query = SalesOrder::query()->active()
            ->when(SalesLedger::canIgnore(), fn ($q) => ! empty($f['ignored']) ? $q->whereNotNull('ignoredAt') : $q->whereNull('ignoredAt'))
            ->when(! $f['tests'], fn ($q) => $q->where('isTest', false))
            ->when($f['from'], fn ($q) => $q->where($date, '>=', $f['from']->format('Y-m-d H:i:s')))
            ->when($f['to'], fn ($q) => $q->where($date, '<=', $f['to']->format('Y-m-d H:i:s')))
            ->when($f['by'] === 'paid', fn ($q) => $q->whereNotNull('paidAt'))
            ->when($f['business'], fn ($q) => $q->whereIn('businessKey', $f['business']))
            ->when($f['product'] !== '', fn ($q) => $q->where('product', $f['product']))
            ->when($f['method'], fn ($q) => $q->whereIn('method', $f['method']))
            ->when($f['channel'] !== '', fn ($q) => $q->where('channel', $f['channel']))
            ->when($f['account'], fn ($q) => $q->where('payAccountId', $f['account']))
            ->when($f['min'] !== null, fn ($q) => $q->where('amountPhp', '>=', $f['min']))
            ->when($f['max'] !== null, fn ($q) => $q->where('amountPhp', '<=', $f['max']))
            ->when(! empty($f['refunds']), fn ($q) => $q->where(fn ($w) => self::refundedOnly($w)))
            ->when($f['q'] !== '', function ($q) use ($f) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $f['q']).'%';
                $q->where(fn ($w) => $w->where('orderNo', 'like', $like)->orWhere('buyerName', 'like', $like)->orWhere('buyerEmail', 'like', $like)
                    ->orWhere('reference', 'like', $like)->orWhere('itemTitle', 'like', $like)->orWhere('buyerRef', 'like', $like));
            });

        return $withStatus ? $query->when($f['status'], fn ($q) => $q->whereIn('status', $f['status'])) : $query;
    }

    /** Refunded in full, or paid with part of it sent back. */
    private static function refundedOnly(Builder $query): void
    {
        $query->where('status', SalesOrder::REFUNDED)
            ->when(SalesLedger::hasRefunds(), fn ($q) => $q->orWhere(fn ($w) => $w->where('status', SalesOrder::PAID)->where('refundedAmount', '>', 0)));
    }

    /** What a paid sale brought in, in pesos, as SQL: its worth less what was sent back of it. */
    private static function kept(): string
    {
        return SalesLedger::hasRefunds() ? '(amountPhp - COALESCE(refundedPhp, 0))' : 'amountPhp';
    }

    public static function sorted(Builder $query, array $f): Builder
    {
        $date = $f['by'] === 'paid' ? 'paidAt' : 'orderedAt';

        return match ($f['sort']) {
            'oldest' => $query->orderBy($date)->orderBy('id'),
            'amount_desc' => $query->orderByDesc('amountPhp')->orderByDesc('id'),
            'amount_asc' => $query->orderBy('amountPhp')->orderBy('id'),
            default => $query->orderByDesc($date)->orderByDesc('id'),
        };
    }

    /**
     * The tiles: paid sales (what was kept), orders, average, waiting for a person, waiting
     * for money, refunded (in full, or in part: partlyRefunded of them, partlyRefundedPhp sent back).
     */
    public static function kpis(array $f): array
    {
        $f = self::counted($f);
        $paid = self::base($f)->where('status', SalesOrder::PAID);
        $sum = (clone $paid)->selectRaw('COUNT(*) AS n, COALESCE(SUM('.self::kept().'), 0) AS php, SUM(CASE WHEN amountPhp IS NULL THEN 1 ELSE 0 END) AS noPhp')->first();
        $review = self::base($f, false)->where('status', SalesOrder::REVIEW)->when($f['status'], fn ($q) => $q->whereIn('status', $f['status']))
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(amountPhp), 0) AS php')->first();
        $pending = self::base($f, false)->where('status', SalesOrder::PENDING)->when($f['status'], fn ($q) => $q->whereIn('status', $f['status']))->count();
        $refunded = self::base($f, false)->where(fn ($q) => self::refundedOnly($q))->when($f['status'], fn ($q) => $q->whereIn('status', $f['status']))
            ->when(SalesLedger::hasRefunds(),
                fn ($q) => $q->selectRaw('COUNT(*) AS n, COALESCE(SUM(CASE WHEN status = ? THEN amountPhp ELSE refundedPhp END), 0) AS php,'
                    .' SUM(CASE WHEN status = ? THEN 0 ELSE 1 END) AS part, COALESCE(SUM(CASE WHEN status = ? THEN 0 ELSE refundedPhp END), 0) AS partPhp',
                    [SalesOrder::REFUNDED, SalesOrder::REFUNDED, SalesOrder::REFUNDED]),
                fn ($q) => $q->selectRaw('COUNT(*) AS n, COALESCE(SUM(amountPhp), 0) AS php, 0 AS part, 0 AS partPhp'))
            ->first();
        $n = (int) ($sum->n ?? 0);
        $php = round((float) ($sum->php ?? 0), 2);

        return [
            'sales' => $php,
            'orders' => $n,
            'average' => $n - (int) ($sum->noPhp ?? 0) > 0 ? round($php / ($n - (int) $sum->noPhp), 2) : 0.0,
            'noPhp' => (int) ($sum->noPhp ?? 0),
            'review' => (int) ($review->n ?? 0),
            'reviewPhp' => round((float) ($review->php ?? 0), 2),
            'pending' => (int) $pending,
            'refunded' => (int) ($refunded->n ?? 0),
            'refundedPhp' => round((float) ($refunded->php ?? 0), 2),
            'partlyRefunded' => (int) ($refunded->part ?? 0),
            'partlyRefundedPhp' => round((float) ($refunded->partPhp ?? 0), 2),
        ];
    }

    /**
     * Sales by status (counts and pesos), every status whatever the status filter, the
     * ignored sales left out of them and given their own last line (key "ignored").
     * Each line has the query that lists it (query: status, ignored).
     */
    /**
     * Sales that need a person (the sidebar's number) but are not in this view: ordered
     * before its dates, or left out by another filter. The list says so, with a link.
     */
    public static function waitingElsewhere(array $f): int
    {
        if ($f['ignored']) {
            return 0;
        }
        $here = self::base(self::counted($f), false)->where('status', SalesOrder::REVIEW)->where('isTest', false)->count();

        return max(0, SalesLedger::waiting()->count() - $here);
    }

    public static function byStatus(array $f): array
    {
        $counted = self::counted($f);
        // A paid sale counts what was kept of it.
        $rows = self::base($counted, false)->selectRaw('status, COUNT(*) AS n, COALESCE(SUM(CASE WHEN status = ? THEN '.self::kept().' ELSE amountPhp END), 0) AS php', [SalesOrder::PAID])
            ->groupBy('status')->get()->keyBy('status');
        $out = [];
        foreach (SalesOrder::STATUSES as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label, 'n' => (int) ($rows[$key]->n ?? 0), 'php' => round((float) ($rows[$key]->php ?? 0), 2),
                'badge' => SalesOrder::STATUS_BADGES[$key], 'icon' => SalesOrder::STATUS_ICONS[$key], 'query' => ['status' => [$key], 'ignored' => null]];
        }
        if (SalesLedger::canIgnore()) {
            $ignored = self::base(array_replace($f, ['ignored' => true]), false)->selectRaw('COUNT(*) AS n, COALESCE(SUM(amountPhp), 0) AS php')->first();
            $out[] = ['key' => 'ignored', 'label' => 'Ignored', 'n' => (int) ($ignored->n ?? 0), 'php' => round((float) ($ignored->php ?? 0), 2),
                'badge' => 'bg-light text-dark', 'icon' => 'bx-hide', 'query' => ['status' => null, 'ignored' => 1], 'ignored' => true];
        }

        return $out;
    }

    /**
     * Everything the report's charts and tables need, for the paid sales: over time by
     * company (days up to 62 days, weeks up to a year, else months), by company, by way
     * of paying, by product and item, by channel, and by status.
     */
    public static function report(array $f): array
    {
        $byStatus = self::byStatus($f);
        $f = self::counted($f);
        $date = $f['by'] === 'paid' ? 'paidAt' : 'orderedAt';
        $paid = self::base($f)->where('status', SalesOrder::PAID);

        $rows = (clone $paid)->get(array_merge(['businessKey', 'company', 'product', 'itemTitle', 'method', 'channel', 'amountPhp', $date], SalesLedger::hasRefunds() ? ['refundedPhp'] : []));
        $first = $f['from'] ?? ($rows->min($date) ? Carbon::parse($rows->min($date), self::TZ) : Carbon::now(self::TZ));
        $last = $f['to'] ?? Carbon::now(self::TZ);
        $days = (int) $first->copy()->startOfDay()->diffInDays($last->copy()->startOfDay()) + 1;
        $group = $days <= 62 ? 'day' : ($days <= 370 ? 'week' : 'month');

        $periods = [];
        $cursor = match ($group) {
            'week' => $first->copy()->startOfWeek(Carbon::MONDAY),
            'month' => $first->copy()->startOfMonth(),
            default => $first->copy()->startOfDay(),
        };
        $guard = 0;
        while ($cursor->lte($last) && $guard++ < 800) {
            $periods[self::periodKey($cursor, $group)] = match ($group) {
                'week' => 'Week of '.$cursor->format('M j'),
                'month' => $cursor->format('M Y'),
                default => $cursor->format('M j'),
            };
            match ($group) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonthNoOverflow(),
                default => $cursor->addDay(),
            };
        }

        $businesses = array_keys(SalesLedger::BUSINESSES);
        $series = array_fill_keys($businesses, array_fill_keys(array_keys($periods), 0.0));
        $orders = array_fill_keys(array_keys($periods), 0);
        $byCompany = [];
        $byMethod = [];
        $byProduct = [];
        $byChannel = [];
        foreach ($rows as $row) {
            $php = $row->amountPhp !== null ? (float) $row->amountPhp - (float) ($row->refundedPhp ?? 0) : 0.0;
            $at = $row->{$date} ? Carbon::parse($row->{$date}, self::TZ) : null;
            $key = $at ? self::periodKey($at, $group) : null;
            if ($key !== null && isset($orders[$key])) {
                $orders[$key]++;
                if (isset($series[$row->businessKey])) {
                    $series[$row->businessKey][$key] += $php;
                }
            }
            $b = $row->businessKey;
            $byCompany[$b] ??= ['key' => $b, 'label' => SalesLedger::BUSINESSES[$b] ?? $row->company, 'n' => 0, 'php' => 0.0];
            $byCompany[$b]['n']++;
            $byCompany[$b]['php'] += $php;
            $m = $row->method ?: 'other';
            $byMethod[$m] ??= ['key' => $m, 'label' => SalesOrder::METHODS[$m] ?? ucfirst($m), 'n' => 0, 'php' => 0.0];
            $byMethod[$m]['n']++;
            $byMethod[$m]['php'] += $php;
            $p = $row->product.' · '.($row->itemTitle ?: '—');
            $byProduct[$p] ??= ['label' => $p, 'product' => $row->product, 'item' => $row->itemTitle, 'company' => $row->company, 'n' => 0, 'php' => 0.0];
            $byProduct[$p]['n']++;
            $byProduct[$p]['php'] += $php;
            $c = $row->channel;
            $byChannel[$c] ??= ['key' => $c, 'label' => SalesOrder::CHANNELS[$c] ?? ucfirst($c), 'n' => 0, 'php' => 0.0];
            $byChannel[$c]['n']++;
            $byChannel[$c]['php'] += $php;
        }
        $round = fn (array $list) => array_values(array_map(fn ($r) => ['php' => round($r['php'], 2)] + $r, $list));
        $sortDesc = fn (array $list) => collect($list)->sortByDesc('php')->values()->all();

        // The companies in their fixed order (the colours follow the company, never its rank).
        $companies = array_values(array_filter($businesses, fn ($b) => isset($byCompany[$b])));
        $products = $sortDesc($round($byProduct));

        return [
            'group' => $group,
            'periods' => array_values($periods),
            'periodKeys' => array_keys($periods),
            'orders' => array_values($orders),
            'series' => array_values(array_map(fn ($b) => [
                'key' => $b,
                'name' => SalesLedger::BUSINESSES[$b],
                'data' => array_values(array_map(fn ($v) => round($v, 2), $series[$b])),
            ], $companies)),
            'colorOrder' => $businesses,
            'byCompany' => array_values(array_map(fn ($b) => ['php' => round($byCompany[$b]['php'], 2)] + $byCompany[$b], $companies)),
            'byMethod' => $sortDesc($round($byMethod)),
            'byProduct' => array_slice($products, 0, 12),
            'productsMore' => max(0, count($products) - 12),
            'byChannel' => $sortDesc($round($byChannel)),
            'byStatus' => $byStatus,
        ];
    }

    private static function periodKey(Carbon $at, string $group): string
    {
        $at = $at->copy()->timezone(self::TZ);

        return match ($group) {
            'week' => $at->startOfWeek(Carbon::MONDAY)->format('Y-m-d'),
            'month' => $at->format('Y-m'),
            default => $at->format('Y-m-d'),
        };
    }

    // ------------------------------------------------------------------
    // Pick lists for the filters

    public static function options(): array
    {
        $products = SalesOrder::query()->active()->select('product', 'businessKey')->distinct()->orderBy('product')->get()
            ->map(fn ($r) => ['value' => $r->product, 'business' => $r->businessKey])->unique('value')->values()->all();
        $accounts = PayAccount::query()->whereIn('id', SalesOrder::query()->whereNotNull('payAccountId')->distinct()->pluck('payAccountId'))
            ->orWhere('delete_status', 'active')->orderBy('method')->orderBy('sortOrder')->get()
            ->map(fn (PayAccount $a) => ['id' => $a->id, 'label' => $a->shortLabel().($a->label ? ' ('.$a->label.')' : '').($a->delete_status === 'deleted' ? ' · removed' : '')])->all();

        return ['products' => $products, 'accounts' => $accounts];
    }

    // ------------------------------------------------------------------
    // Exports

    /** Every filtered sale, one line each, for a spreadsheet. */
    public static function exportRows(array $f, callable $write): void
    {
        $write(['Order', 'Company', 'Product', 'Item', 'Item type', 'Buyer', 'Email', 'Buyer ref', 'Amount', 'Currency', 'Amount (PHP)',
            'Paid with', 'Paid into', 'Reference', 'Channel', 'Status', 'Status in its business', 'Refunded', 'Refunded (PHP)', 'AI check', 'Test', 'Ordered', 'Paid', 'Decided',
            'Ignored', 'Why ignored', 'Source', 'Source id']);
        self::sorted(self::base($f), $f)->chunk(1000, function ($orders) use ($write) {
            foreach ($orders as $o) {
                /** @var SalesOrder $o */
                $all = $o->status === SalesOrder::REFUNDED;
                $refunded = $all ? $o->amount : $o->refundedAmount;
                $refundedPhp = $all ? $o->amountPhp : $o->refundedPhp;
                $write([
                    $o->orderNo, $o->company, $o->product, $o->itemTitle, $o->itemType, $o->buyerName, $o->buyerEmail, $o->buyerRef,
                    number_format((float) $o->amount, 2, '.', ''), $o->currency, $o->amountPhp !== null ? number_format((float) $o->amountPhp, 2, '.', '') : '',
                    $o->methodLabel(), $o->payAccountLabel, $o->reference, $o->channelLabel(), $o->statusLabel(), $o->sourceStatus,
                    $refunded !== null ? number_format((float) $refunded, 2, '.', '') : '', $refundedPhp !== null ? number_format((float) $refundedPhp, 2, '.', '') : '', $o->aiVerdict,
                    $o->isTest ? 'yes' : '', $o->orderedAt?->format('Y-m-d H:i:s'), $o->paidAt?->format('Y-m-d H:i:s'), $o->decidedAt?->format('Y-m-d H:i:s'),
                    $o->ignoredAt?->format('Y-m-d H:i:s'), $o->ignoreNote, $o->source, $o->sourceId,
                ]);
            }
        });
    }

    /** The report as a table: each period, its orders and pesos per company. */
    public static function exportSummary(array $f, callable $write): void
    {
        $r = self::report($f);
        $write(array_merge([ucfirst($r['group']), 'Paid orders', 'Sales (PHP)'], array_map(fn ($s) => $s['name'].' (PHP)', $r['series'])));
        foreach ($r['periodKeys'] as $i => $key) {
            $total = array_sum(array_map(fn ($s) => $s['data'][$i], $r['series']));
            $write(array_merge([$key, $r['orders'][$i], number_format($total, 2, '.', '')],
                array_map(fn ($s) => number_format($s['data'][$i], 2, '.', ''), $r['series'])));
        }
    }

    /** A CSV cell that a spreadsheet will not run as a formula. */
    public static function cell(mixed $v): string
    {
        $v = (string) ($v ?? '');

        return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($v) ? "'".$v : $v;
    }

    public static function totalsByCompany(array $f): array
    {
        return self::base(self::counted($f))->where('status', SalesOrder::PAID)
            ->select('businessKey', DB::raw('COUNT(*) AS n'), DB::raw('COALESCE(SUM('.self::kept().'), 0) AS php'))
            ->groupBy('businessKey')->get()->keyBy('businessKey')->all();
    }
}
