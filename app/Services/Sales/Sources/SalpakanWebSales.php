<?php

namespace App\Services\Sales\Sources;

use App\Models\GamePayment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Games\GamePaymentException;
use App\Services\Games\GamePayments;
use App\Services\Sales\SalesActionException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Salpakan Generals' web checkouts (games_payments): an item bought on the studio
 * website with GCash or PayPal. Approving runs the games' own approve (GamePayments):
 * the game server gives the item to the player's account, then the payment is paid.
 * Its app-store orders (Google Play, Steam) are SalpakanAppSales.
 */
class SalpakanWebSales extends SaleSource
{
    public function key(): string
    {
        return 'salpakan_web';
    }

    public function label(): string
    {
        return 'Salpakan Generals (website)';
    }

    public function available(): bool
    {
        return Schema::hasTable('games_payments');
    }

    public function changed(?Carbon $since): iterable
    {
        $query = GamePayment::query()->when($since, fn ($q) => $q->where('updated_at', '>=', $since->format('Y-m-d H:i:s')));
        foreach ($query->lazyById(500) as $payment) {
            yield $this->row($payment);
        }
    }

    public function one(int $sourceId): ?array
    {
        $payment = GamePayment::find($sourceId);

        return $payment ? $this->row($payment) : null;
    }

    private function row(GamePayment $p): array
    {
        $total = round((float) $p->totalPhp, 2);

        return [
            'source' => $this->key(),
            'sourceId' => (int) $p->id,
            'orderNo' => $p->orderId ? self::cut((string) config('games.salpakan.ecom_order_prefix', 'SAL').'-'.$p->orderId, 60) : 'SALW-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT),
            'businessKey' => 'dragonscalegames',
            'company' => 'Dragon Scale Games',
            'product' => self::gameName((string) $p->gameKey),
            'itemType' => self::cut($p->itemCategory ?: 'item', 30),
            'itemTitle' => self::cut($p->itemName, 191),
            'buyerName' => self::cut($p->username, 150),
            'buyerEmail' => self::cut($p->email, 191),
            'buyerRef' => $p->playerId ? 'player '.$p->playerId : null,
            'amount' => $total,
            'currency' => 'PHP',
            'amountPhp' => $total,
            'method' => self::cut($p->method, 20),
            'payAccountId' => null,
            'payAccountLabel' => null,
            'reference' => self::cut($p->method === 'paypal' ? ($p->paypalCaptureId ?: $p->paypalOrderId) : $p->refNumber, 100),
            'channel' => 'web',
            'status' => match ($p->status) {
                GamePayment::PAID, GamePayment::APPROVED => SalesOrder::PAID,
                GamePayment::REVIEW, GamePayment::CHECKING => SalesOrder::REVIEW,
                GamePayment::REJECTED => SalesOrder::REJECTED,
                GamePayment::EXPIRED => SalesOrder::EXPIRED,
                default => SalesOrder::PENDING,
            },
            'sourceStatus' => self::cut($p->status, 40),
            'aiVerdict' => self::cut($p->aiStatus, 12),
            'isTest' => false,
            'orderedAt' => self::at($p->created_at),
            'paidAt' => in_array($p->status, [GamePayment::PAID, GamePayment::APPROVED], true) ? self::at($p->reviewedAt ?? $p->fulfilledAt ?? $p->updated_at) : null,
            'decidedAt' => self::at($p->reviewedAt),
            'delete_status' => $p->delete_status === 'deleted' ? 'deleted' : 'active',
        ];
    }

    public static function gameName(string $gameKey): string
    {
        return (string) (config('games.'.$gameKey.'.name') ?: ucfirst($gameKey ?: 'Game'));
    }

    /** Salpakan Generals on the web: the note the player was given. */
    public function forBuyer(SalesOrder $order): array
    {
        $p = GamePayment::find($order->sourceId);

        return array_filter(['reason' => $order->status === SalesOrder::REJECTED ? trim((string) ($p?->reviewNote ?? '')) : null]);
    }

    public function detail(SalesOrder $order): array
    {
        $p = GamePayment::find($order->sourceId);
        if (! $p) {
            return [];
        }
        $facts = [['Item', (string) $p->itemName], ['Player', trim((string) $p->username.($p->playerId ? ' (#'.$p->playerId.')' : ''))]];
        if ((float) $p->feePhp > 0) {
            $facts[] = ['Price + fee', SalesOrder::formatMoney((float) $p->pricePhp).' + '.SalesOrder::formatMoney((float) $p->feePhp)];
        }
        if ($p->refNumber) {
            $facts[] = ['Reference', (string) $p->refNumber];
        }
        if ($p->senderNumber) {
            $facts[] = ['Paid from (number)', (string) $p->senderNumber];
        }
        if ($p->status === GamePayment::APPROVED) {
            $facts[] = ['The item', $p->fulfillError ? 'Not given yet: '.$p->fulfillError.' (tried again by itself)' : 'Being given by the game'];
        } elseif ($p->fulfilledAt) {
            $facts[] = ['The item', 'Given '.self::at($p->fulfilledAt)];
        }
        if ($p->reviewNote) {
            $facts[] = ['Note', (string) $p->reviewNote];
        }

        return [
            'facts' => $facts,
            'proofUrl' => $p->proofPath ? route('games-payments.proof', ['id' => $p->id]) : null,
            'proofIsPdf' => false,
            'ai' => self::aiReport($p->aiReport),
            'gives' => 'Approving it tells the game, which gives '.($p->itemName ?: 'the item').' to the player\'s account.',
            'link' => route('games-payments.show', ['id' => $p->id]),
            'linkLabel' => 'Open Games › Website › Payments',
        ];
    }

    public function canApprove(SalesOrder $order): bool
    {
        return in_array($order->sourceStatus, [GamePayment::REVIEW, GamePayment::CHECKING, GamePayment::REJECTED], true)
            || ($order->sourceStatus === GamePayment::AWAITING && GamePayment::whereKey($order->sourceId)->whereNotNull('proofPath')->exists());
    }

    public function canReject(SalesOrder $order): bool
    {
        return in_array($order->sourceStatus, [GamePayment::AWAITING, GamePayment::CHECKING, GamePayment::REVIEW], true);
    }

    public function approve(SalesOrder $order, User $by, ?string $note = null): string
    {
        $p = $this->payment($order);
        try {
            $p = app(GamePayments::class)->approve($p, (int) $by->id, self::trimNote($note));
        } catch (GamePaymentException $e) {
            throw new SalesActionException($e->getMessage(), 409);
        }

        return $p->status === GamePayment::PAID
            ? 'Approved: the game gave '.($p->itemName ?: 'the item').' to the player.'
            : 'Approved. The game has not taken it yet'.($p->fulfillError ? ' ('.$p->fulfillError.')' : '').': it is tried again by itself.';
    }

    public function reject(SalesOrder $order, User $by, string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new SalesActionException('Say why, in words the player will read.');
        }
        try {
            app(GamePayments::class)->reject($this->payment($order), (int) $by->id, $reason);
        } catch (GamePaymentException $e) {
            throw new SalesActionException($e->getMessage(), 409);
        }

        return 'Rejected. The player sees your reason on the website.';
    }

    private function payment(SalesOrder $order): GamePayment
    {
        $p = GamePayment::active()->find($order->sourceId);
        if (! $p) {
            throw new SalesActionException('That payment is not there any more.', 404);
        }

        return $p;
    }
}
