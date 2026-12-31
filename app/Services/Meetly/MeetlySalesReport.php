<?php

namespace App\Services\Meetly;

use App\Models\MeetlyPayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Meetly sales between two Manila dates (Meetly > Sales report here, and
 * Meetly's /admin/sales through GET /api/meetly/v1/admin/sales).
 *
 *   totals   paid count and amount (less what was refunded of it), average order, rejected and refunded (all, or part)
 *   rows     one per day or month (empty periods included): count, amount,
 *            plans, extras (webinar time, storage, old credits), GCash, PayPal
 *   byItem   per plan, hours (webinar time), storage, credits (retired)
 *   byMethod GCash / PayPal
 *   lines    every paid (or refunded) payment, newest first (the CSV)
 *
 * A sale counts on the day it was paid (paidAt); rejections on the day they
 * were reviewed. Grouping is done here, not in SQL, so it reads the same on
 * MySQL and SQLite.
 */
class MeetlySalesReport
{
    public const MAX_DAYS = 400;

    public const GROUPS = ['day', 'month'];

    /** The CSV's columns, in order. */
    public const CSV_COLUMNS = [
        'date' => 'Date (Manila)',
        'status' => 'Status',
        'itemType' => 'Item type',
        'title' => 'Item',
        'ref' => 'Meetly ref',
        'name' => 'Name',
        'email' => 'Email',
        'method' => 'Method',
        'reference' => 'Reference',
        'amount' => 'Amount',
        'currency' => 'Currency',
    ];

    /**
     * The range from two "Y-m-d" strings (this month when blank or unreadable),
     * at most MAX_DAYS long.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function range(?string $from, ?string $to): array
    {
        $read = fn (?string $value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ? Carbon::createFromFormat('Y-m-d', $value, MeetlyTime::ZONE)
            : null;

        $start = ($read($from) ?? MeetlyTime::now()->startOfMonth())->startOfDay();
        $end = ($read($to) ?? MeetlyTime::now())->endOfDay();
        if ($end->lt($start)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }
        if ($start->diffInDays($end) > self::MAX_DAYS) {
            $start = $end->copy()->subDays(self::MAX_DAYS)->startOfDay();
        }

        return [$start, $end];
    }

    public function build(Carbon $from, Carbon $to, string $group = 'day'): array
    {
        $group = in_array($group, self::GROUPS, true) ? $group : 'day';
        $window = [$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')];

        // Real money only: a test PayPal's Sandbox took is no sale.
        $sold = MeetlyPayment::active()->real()->whereIn('status', [MeetlyPayment::PAID, 'refunded'])
            ->whereNotNull('paidAt')->whereBetween('paidAt', $window)
            ->orderByDesc('paidAt')->orderByDesc('id')->get();
        $paid = $sold->where('status', MeetlyPayment::PAID);
        $refunded = $sold->where('status', 'refunded');
        $partly = $paid->filter(fn (MeetlyPayment $p) => (float) $p->refundedAmount > 0);
        $rejected = MeetlyPayment::active()->real()->where('status', MeetlyPayment::REJECTED)
            ->whereNotNull('reviewedAt')->whereBetween('reviewedAt', $window)->get(['id', 'amount', 'amountPhp']);

        $paidAmount = self::sum($paid);

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'group' => $group,
            'totals' => [
                'paidCount' => $paid->count(),
                'paidAmount' => $paidAmount,
                'averageOrder' => $paid->isEmpty() ? 0.0 : round($paidAmount / $paid->count(), 2),
                'rejectedCount' => $rejected->count(),
                'rejectedAmount' => self::sum($rejected),
                // all of a payment sent back, and part of one (that one still counts as paid, for what it kept)
                'refundedCount' => $refunded->count() + $partly->count(),
                'refundedAmount' => round(self::sum($refunded) + $partly->sum(fn (MeetlyPayment $p) => $p->refundedPesos()), 2),
            ],
            'rows' => $this->rows($paid, $from, $to, $group),
            'byItem' => $this->byItem($paid),
            'byMethod' => $this->byMethod($paid),
            'lines' => $sold->map(fn (MeetlyPayment $p) => self::line($p))->values()->all(),
        ];
    }

    /** One CSV / table line. */
    public static function line(MeetlyPayment $payment): array
    {
        return [
            'date' => MeetlyTime::show($payment->paidAt, '', 'Y-m-d H:i'),
            'status' => (string) $payment->status,
            'itemType' => (string) $payment->itemType,
            'title' => (string) $payment->title,
            'ref' => (string) $payment->ref,
            'name' => (string) $payment->name,
            'email' => (string) $payment->email,
            'method' => (string) ($payment->methodLabel() ?? ''),
            'reference' => (string) ($payment->method === 'paypal' ? ($payment->paypalCaptureId ?: $payment->paypalOrderId) : $payment->reference),
            'amount' => round((float) $payment->amount, 2),
            'currency' => (string) ($payment->currency ?: 'PHP'),
        ];
    }

    /** A CSV cell that a spreadsheet will never run as a formula. */
    public static function cell($value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value) ? "'".$value : $value;
    }

    private function rows(Collection $paid, Carbon $from, Carbon $to, string $group): array
    {
        $format = $group === 'month' ? 'Y-m' : 'Y-m-d';
        $rows = [];
        $cursor = $from->copy();
        $cursor = $group === 'month' ? $cursor->startOfMonth() : $cursor->startOfDay();
        while ($cursor->lte($to)) {
            $rows[$cursor->format($format)] = [
                'period' => $cursor->format($format),
                'label' => $cursor->format($group === 'month' ? 'M Y' : 'M j'),
                'count' => 0, 'amount' => 0.0, 'plans' => 0.0, 'extras' => 0.0, 'gcash' => 0.0, 'bank' => 0.0, 'paypal' => 0.0,
            ];
            $group === 'month' ? $cursor->addMonthNoOverflow() : $cursor->addDay();
        }

        foreach ($paid as $payment) {
            $key = MeetlyTime::parse($payment->paidAt)?->format($format);
            if ($key === null || ! isset($rows[$key])) {
                continue;
            }
            $amount = $payment->keptPesos();
            $rows[$key]['count']++;
            $rows[$key]['amount'] += $amount;
            $rows[$key][$payment->itemType === 'plan' ? 'plans' : 'extras'] += $amount;
            if (in_array($payment->method, ['gcash', 'bank', 'paypal'], true)) {
                $rows[$key][$payment->method] += $amount;
            }
        }

        return array_values(array_map(function (array $row) {
            foreach (['amount', 'plans', 'extras', 'gcash', 'bank', 'paypal'] as $money) {
                $row[$money] = round($row[$money], 2);
            }

            return $row;
        }, $rows));
    }

    private function byItem(Collection $paid): array
    {
        $plans = MeetlySettings::plans();

        return $paid->groupBy(fn (MeetlyPayment $p) => $p->itemType === 'plan' ? 'plan:'.$p->plan : (string) $p->itemType)
            ->map(function (Collection $items, string $key) use ($plans) {
                $label = match (true) {
                    str_starts_with($key, 'plan:') => ($plans[substr($key, 5)]['name'] ?? ucfirst(substr($key, 5))).' plan',
                    $key === 'hours' => 'Webinar time',
                    $key === 'ai' => 'AI credits',
                    $key === 'team' => 'Team accounts',
                    $key === 'storage' => 'Extra storage',
                    $key === 'credits' => 'Credits (retired)',
                    default => ucfirst($key),
                };

                return ['key' => $key, 'label' => $label, 'count' => $items->count(), 'amount' => self::sum($items)];
            })
            ->sortByDesc('amount')->values()->all();
    }

    private function byMethod(Collection $paid): array
    {
        return $paid->groupBy(fn (MeetlyPayment $p) => (string) ($p->method ?: 'other'))
            ->map(fn (Collection $items, string $key) => [
                'key' => $key,
                'label' => MeetlyPayment::METHODS[$key] ?? ucfirst($key),
                'count' => $items->count(),
                'amount' => self::sum($items),
            ])
            ->sortByDesc('amount')->values()->all();
    }

    private static function sum(Collection $payments): float
    {
        // a paid payment counts what it kept (part of it may have been refunded)
        return round((float) $payments->sum(fn ($p) => $p instanceof MeetlyPayment ? ($p->status === MeetlyPayment::PAID ? $p->keptPesos() : $p->pesos()) : (float) $p->amount), 2);
    }
}
