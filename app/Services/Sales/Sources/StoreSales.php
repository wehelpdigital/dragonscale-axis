<?php

namespace App\Services\Sales\Sources;

use App\Models\SalesOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The E-commerce stores (ecom_orders), less the orders other businesses log there
 * (SAL- the games', MLY- LemonJuice's: they come in from their own tables; STR- the
 * removed Streamr's, never store sales). ANI- orders are anee.io's old checkout,
 * counted as anee.io's. A store order's payment is verified in E-commerce > Orders,
 * not here.
 *
 * A refund in part (E-commerce > Refunds, 2026-12-31): the store marks the whole order
 * refunded, but here it stays a paid sale worth the rest, with what was sent back
 * (the processed refund requests' amounts) beside it.
 */
class StoreSales extends SaleSource
{
    /** Order numbers that belong to another source, or to none. */
    public const SKIP_PREFIXES = ['SAL-', 'MLY-', 'STR-'];

    private ?bool $hasRefunds = null;

    public function key(): string
    {
        return 'store';
    }

    public function label(): string
    {
        return 'E-commerce';
    }

    public function available(): bool
    {
        return Schema::hasTable('ecom_orders');
    }

    public function changed(?Carbon $since): iterable
    {
        // An order is read again when it changed, or when one of its refund requests did.
        $query = $this->query()->when($since, function ($q) use ($since) {
            $at = $since->format('Y-m-d H:i:s');
            $q->where(fn ($w) => $w->where('o.updated_at', '>=', $at)
                ->when($this->refunds(), fn ($w) => $w->orWhereIn('o.id', DB::table('ecom_refund_requests')->select('orderId')->where('updated_at', '>=', $at))));
        });
        foreach ($query->lazyById(500, 'o.id', 'id') as $row) {
            yield $this->row($row);
        }
    }

    public function one(int $sourceId): ?array
    {
        $row = $this->query()->where('o.id', $sourceId)->first();

        return $row ? $this->row($row) : null;
    }

    private function query()
    {
        $query = DB::table('ecom_orders as o')->select('o.*');
        foreach (self::SKIP_PREFIXES as $prefix) {
            $query->where('o.orderNumber', 'not like', $prefix.'%');
        }
        if (Schema::hasTable('ecom_order_items')) {
            $first = fn (string $column) => DB::table('ecom_order_items as i')->select('i.'.$column)
                ->whereColumn('i.orderId', 'o.id')->where('i.deleteStatus', 1)->orderBy('i.id')->limit(1);
            $query->addSelect([
                'storeName' => $first('productStore'),
                'firstItem' => $first('productName'),
                'itemCount' => DB::table('ecom_order_items as i')->selectRaw('COUNT(*)')->whereColumn('i.orderId', 'o.id')->where('i.deleteStatus', 1),
            ]);
        }
        if ($this->refunds()) {
            $processed = fn () => DB::table('ecom_refund_requests as r')->whereColumn('r.orderId', 'o.id')->where('r.status', 'processed')->where('r.deleteStatus', 1);
            $query->addSelect([
                'refundedSum' => $processed()->selectRaw('COALESCE(SUM(r.approvedAmount), 0)'),
                'fullRefunds' => $processed()->where('r.refundType', 'full')->selectRaw('COUNT(*)'),
            ]);
        }

        return $query;
    }

    /** E-commerce's refund requests are in this database. */
    private function refunds(): bool
    {
        return $this->hasRefunds ??= Schema::hasTable('ecom_refund_requests');
    }

    private function row(object $o): array
    {
        $number = (string) ($o->orderNumber ?? '');
        $anee = str_starts_with($number, 'ANI-');
        $store = trim((string) ($o->storeName ?? ''));
        $total = round((float) ($o->grandTotal ?? 0), 2);
        $count = (int) ($o->itemCount ?? 0);
        $title = trim((string) ($o->firstItem ?? ''));
        if ($title !== '' && $count > 1) {
            $title .= ' + '.($count - 1).' more';
        }
        $status = (string) ($o->orderStatus ?? 'pending');
        $verify = (string) ($o->paymentVerificationStatus ?? 'not_required');
        $sentProof = ! empty($o->paymentScreenshot) || ! empty($o->paymentReferenceNumber);
        $refunded = round((float) ($o->refundedSum ?? 0), 2);
        $inPart = $status === 'refunded' && (int) ($o->fullRefunds ?? 0) === 0 && $refunded > 0 && $refunded < $total;
        $ledger = match (true) {
            $status === 'cancelled' => SalesOrder::CANCELLED,
            $status === 'refunded' => $inPart ? SalesOrder::PAID : SalesOrder::REFUNDED,
            $verify === 'rejected' => SalesOrder::REJECTED,
            in_array($status, ['paid', 'complete'], true) => SalesOrder::PAID,
            $verify === 'pending' && $sentProof => SalesOrder::REVIEW,
            default => SalesOrder::PENDING,
        };
        $method = match ((string) ($o->paymentMethod ?? '')) {
            'manual_gcash' => 'gcash',
            'manual_bank', 'manual_instapay' => 'bank',
            'manual_maya' => 'maya',
            'online_payment' => 'card',
            'cod' => 'cod',
            'cop' => 'cop',
            '' => null,
            default => 'other',
        };
        $buyer = trim(implode(' ', array_filter([$o->clientFirstName ?? null, $o->clientLastName ?? null])));

        return [
            'source' => $this->key(),
            'sourceId' => (int) $o->id,
            'orderNo' => self::cut($number, 60),
            'businessKey' => $anee ? 'anee' : 'store',
            'company' => $anee ? 'anee.io' : ($store !== '' ? mb_substr($store, 0, 100) : 'E-commerce'),
            'product' => $anee ? 'anee.io (old checkout)' : ($store !== '' ? mb_substr($store, 0, 100) : 'Store order'),
            'itemType' => 'product',
            'itemTitle' => self::cut($title, 191),
            'buyerName' => self::cut($buyer, 150),
            'buyerEmail' => self::cut($o->clientEmail ?? null, 191),
            'buyerRef' => ! empty($o->clientId) ? 'client '.$o->clientId : null,
            'amount' => $total,
            'currency' => 'PHP',
            'amountPhp' => $total,
            'refundedAmount' => $inPart ? $refunded : null,
            'refundedPhp' => $inPart ? $refunded : null,
            'method' => $method,
            'payAccountId' => null,
            'payAccountLabel' => self::cut(trim(implode(' · ', array_filter([$o->paymentBankName ?? null, $o->paymentBankAccountNumber ?? null]))), 120),
            'reference' => self::cut($o->paymentReferenceNumber ?? null, 100),
            'channel' => 'store',
            'status' => $ledger,
            'sourceStatus' => self::cut($status.($verify !== 'not_required' ? ' / '.$verify : ''), 40),
            'aiVerdict' => null,
            'isTest' => false,
            'orderedAt' => self::at($o->created_at ?? null),
            'paidAt' => $ledger === SalesOrder::PAID || $ledger === SalesOrder::REFUNDED ? self::at($o->paymentVerifiedAt ?? ($o->created_at ?? null)) : null,
            'decidedAt' => self::at($o->paymentVerifiedAt ?? null),
            'delete_status' => (int) ($o->deleteStatus ?? 1) === 1 ? 'active' : 'deleted',
        ];
    }

    public function detail(SalesOrder $order): array
    {
        $o = DB::table('ecom_orders')->where('id', $order->sourceId)->first();
        if (! $o) {
            return [];
        }
        $facts = [];
        if (! empty($o->shippingStatus) && $o->shippingStatus !== 'not_applicable') {
            $facts[] = ['Shipping', ucfirst((string) $o->shippingStatus)];
        }
        if (! empty($o->paymentPayerName)) {
            $facts[] = ['Paid by', (string) $o->paymentPayerName];
        }
        if (! empty($o->paymentAmountSent)) {
            $facts[] = ['Amount sent', SalesOrder::formatMoney((float) $o->paymentAmountSent)];
        }
        if (! empty($o->clientPhone)) {
            $facts[] = ['Phone', (string) $o->clientPhone];
        }

        return [
            'facts' => $facts,
            'proofUrl' => null,
            'proofIsPdf' => false,
            'ai' => null,
            'gives' => 'A store order\'s payment is checked in E-commerce › Orders, where the order is shipped or its access given.',
            'link' => route('ecom-orders'),
            'linkLabel' => 'Open E-commerce › Orders',
        ];
    }
}
