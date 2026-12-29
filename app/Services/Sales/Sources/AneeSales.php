<?php

namespace App\Services\Sales\Sources;

use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Anee\AneeOrderActions;
use App\Services\Sales\SalesActionException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * anee.io (as_orders, the shared database): plans and AI credits paid with GCash, a
 * bank transfer or PayPal. Approving and rejecting are sent to anee.io
 * (AneeOrderActions), whose OrderService starts the plan or grants the credits and
 * emails the buyer. Its old checkout's orders (ANI- in /ecom-orders) come in through
 * StoreSales.
 */
class AneeSales extends SaleSource
{
    public function key(): string
    {
        return 'anee';
    }

    public function label(): string
    {
        return 'anee.io';
    }

    public function available(): bool
    {
        return Schema::hasTable('as_orders');
    }

    public function changed(?Carbon $since): iterable
    {
        $query = $this->query()->when($since, fn ($q) => $q->where('o.updated_at', '>=', $since->format('Y-m-d H:i:s')));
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
        $users = Schema::hasTable('anisystem_users');

        return DB::table('as_orders as o')
            ->when($users, fn ($q) => $q->leftJoin('anisystem_users as u', 'u.id', '=', 'o.userId')
                ->select('o.*', 'u.firstName as buyerFirst', 'u.lastName as buyerLast', 'u.email as buyerMail'))
            ->when(! $users, fn ($q) => $q->select('o.*'));
    }

    private function row(object $o): array
    {
        $currency = strtoupper((string) ($o->currency ?? 'PHP')) ?: 'PHP';
        $total = round((float) ($o->total ?? 0), 2);
        $status = (string) ($o->status ?? '');

        return [
            'source' => $this->key(),
            'sourceId' => (int) $o->id,
            'orderNo' => self::cut($o->orderNumber ?? null, 60),
            'businessKey' => 'anee',
            'company' => 'anee.io',
            'product' => 'anee.io',
            'itemType' => self::cut($o->kind ?? null, 30),
            'itemTitle' => self::cut($o->itemName ?? null, 191),
            'buyerName' => self::cut(trim(($o->buyerFirst ?? '').' '.($o->buyerLast ?? '')), 150),
            'buyerEmail' => self::cut($o->buyerMail ?? null, 191),
            'buyerRef' => isset($o->userId) ? 'user '.$o->userId : null,
            'amount' => $total,
            'currency' => $currency,
            'amountPhp' => $currency === 'PHP' ? $total : null,
            'method' => self::cut($o->method ?? null, 20),
            'payAccountId' => null,
            'payAccountLabel' => null,
            'reference' => self::cut($o->refNumber ?? null, 100),
            'channel' => 'web',
            'status' => match ($status) {
                'approved' => SalesOrder::PAID,
                'review' => SalesOrder::REVIEW,
                'rejected' => SalesOrder::REJECTED,
                'revoked' => SalesOrder::REFUNDED,
                'cancelled' => SalesOrder::CANCELLED,
                default => SalesOrder::PENDING,
            },
            'sourceStatus' => self::cut($status, 40),
            'aiVerdict' => self::cut($o->aiStatus ?? null, 12),
            'isTest' => false,
            'orderedAt' => self::at($o->created_at ?? null),
            'paidAt' => self::at($o->approvedAt ?? null),
            'decidedAt' => self::at($o->approvedAt ?? ($o->rejectedAt ?? ($o->revokedAt ?? null))),
            'delete_status' => 'active',
        ];
    }

    /** anee.io: a waiting order's checkout (/checkout?order=), else the plans; why it was rejected. */
    public function forBuyer(SalesOrder $order): array
    {
        $o = DB::table('as_orders')->where('id', $order->sourceId)->first();
        $site = rtrim((string) config('anisystem.url'), '/');
        if (! $o || $site === '') {
            return [];
        }
        $waiting = in_array((string) ($o->status ?? ''), ['pending', 'awaiting'], true) && ! empty($o->orderNumber);

        return array_filter([
            'pay_link' => $waiting ? $site.'/checkout?order='.rawurlencode((string) $o->orderNumber) : $site.'/pricing',
            'reason' => $order->status === SalesOrder::REJECTED ? trim((string) ($o->rejectReason ?? '')) : null,
        ]);
    }

    public function detail(SalesOrder $order): array
    {
        $o = DB::table('as_orders')->where('id', $order->sourceId)->first();
        if (! $o) {
            return [];
        }
        $facts = [['Item', (string) ($o->itemName ?? '')]];
        if ((float) ($o->fee ?? 0) > 0) {
            $facts[] = ['Price + fee', SalesOrder::formatMoney((float) $o->price, (string) $o->currency).' + '.SalesOrder::formatMoney((float) $o->fee, (string) $o->currency)];
        }
        if (! empty($o->refNumber)) {
            $facts[] = ['Reference', (string) $o->refNumber];
        }
        if (! empty($o->buyerNote)) {
            $facts[] = ['Buyer\'s note', (string) $o->buyerNote];
        }
        if (! empty($o->rejectReason)) {
            $facts[] = ['Why it was rejected', (string) $o->rejectReason];
        }
        $ai = self::aiReport($o->aiReport ?? null);
        if ($ai === null && ! empty($o->aiStatus)) {
            $ai = ['verdict' => (string) $o->aiStatus, 'summary' => 'Anee read the receipt'.(isset($o->aiScore) ? ' (score '.(int) $o->aiScore.')' : '').'.', 'checks' => []];
        }

        return [
            'facts' => $facts,
            'proofUrl' => ! empty($o->proofFileId) ? route('anisenso-orders.file', ['id' => $o->id]) : null,
            'proofIsPdf' => ($o->proofKind ?? '') === 'pdf',
            'ai' => $ai,
            'gives' => ($o->kind ?? '') === 'credits'
                ? 'Approving it is sent to anee.io, which adds the AI credits and emails the buyer.'
                : 'Approving it is sent to anee.io, which starts (or lines up) the plan and emails the buyer.',
            'link' => route('anisenso-orders.index'),
            'linkLabel' => 'Open anee.io › Orders',
        ];
    }

    public function canApprove(SalesOrder $order): bool
    {
        return in_array($order->sourceStatus, ['review', 'awaiting', 'rejected'], true);
    }

    public function canReject(SalesOrder $order): bool
    {
        return in_array($order->sourceStatus, ['review', 'awaiting'], true);
    }

    public function approve(SalesOrder $order, User $by, ?string $note = null): string
    {
        return $this->send($order, 'approve', $by, (string) self::trimNote($note));
    }

    public function reject(SalesOrder $order, User $by, string $reason): string
    {
        return $this->send($order, 'reject', $by, $reason);
    }

    private function send(SalesOrder $order, string $action, User $by, string $reason): string
    {
        $done = AneeOrderActions::act((int) $order->sourceId, $action, (string) $by->name, $reason);
        if (! $done['ok']) {
            throw new SalesActionException($done['message'], $done['status']);
        }

        return $done['message'];
    }
}
