<?php

namespace App\Services\Sales\Sources;

use App\Models\MeetlyPayment;
use App\Models\PayAccount;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Meetly\MeetlyEcomOrderLogger;
use App\Services\Meetly\MeetlyPaymentException;
use App\Services\Meetly\MeetlyPayments;
use App\Services\Meetly\MeetlyReceiptCheck;
use App\Services\Meetly\MeetlySettings;
use App\Services\Sales\SalesActionException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * LemonJuice (meetly_payments): plans, webinar time, AI credits, team accounts and
 * extra storage, paid with GCash, a bank transfer or PayPal. Approving runs
 * LemonJuice's own approve (MeetlyPayments): the payment is paid, Meetly is told,
 * and Meetly gives what was bought.
 */
class LemonJuiceSales extends SaleSource
{
    public function key(): string
    {
        return 'lemonjuice';
    }

    public function label(): string
    {
        return 'LemonJuice';
    }

    public function available(): bool
    {
        return Schema::hasTable('meetly_payments');
    }

    public function changed(?Carbon $since): iterable
    {
        $query = MeetlyPayment::query()->when($since, fn ($q) => $q->where('updated_at', '>=', $since->format('Y-m-d H:i:s')));
        foreach ($query->lazyById(500) as $payment) {
            yield $this->row($payment);
        }
    }

    public function one(int $sourceId): ?array
    {
        $payment = MeetlyPayment::find($sourceId);

        return $payment ? $this->row($payment) : null;
    }

    public function row(MeetlyPayment $p): array
    {
        $account = is_array($p->payAccount) ? $p->payAccount : null;
        $accountLabel = null;
        if ($account && ($account['accountNumber'] ?? '') !== '') {
            $digits = (string) preg_replace('/\D/', '', (string) $account['accountNumber']);
            $accountLabel = ($account['method'] ?? '') === 'bank'
                ? trim(($account['bankName'] ?? 'Bank').' · '.(strlen($digits) > 4 ? '···· '.substr($digits, -4) : $digits))
                : 'GCash · '.PayAccount::spaced($digits, true);
        }
        $amount = round((float) $p->amount, 2);
        $currency = strtoupper((string) ($p->currency ?: 'PHP'));
        // A payment in US dollars keeps its worth in pesos at that day's rate (meetly_payments.amountPhp).
        $amountPhp = $currency === 'PHP' ? $amount : ($p->amountPhp !== null ? round((float) $p->amountPhp, 2) : null);
        // Refunded in part (LemonJuice › Payments › Refund): it stays paid, worth the rest.
        $refunded = $p->status === MeetlyPayment::PAID ? min($amount, round((float) $p->refundedAmount, 2)) : 0.0;

        return [
            'source' => $this->key(),
            'sourceId' => (int) $p->id,
            'orderNo' => MeetlyEcomOrderLogger::orderNumber($p),
            'businessKey' => 'meetly',
            'company' => 'LemonJuice.io',
            'product' => 'LemonJuice',
            'itemType' => self::cut($p->itemType, 30),
            'itemTitle' => self::cut(MeetlyPayments::itemLabel($p), 191),
            'buyerName' => self::cut($p->name, 150),
            'buyerEmail' => self::cut($p->email, 191),
            'buyerRef' => self::cut($p->ref, 100),
            'amount' => $amount,
            'currency' => $currency,
            'amountPhp' => $amountPhp,
            'refundedAmount' => $refunded > 0 ? $refunded : null,
            'refundedPhp' => $refunded > 0 && $amountPhp !== null && $amount > 0 ? round($refunded * $amountPhp / $amount, 2) : null,
            'method' => self::cut($p->method, 20),
            'payAccountId' => $p->payAccountId ?: null,
            'payAccountLabel' => self::cut($accountLabel, 120),
            'reference' => self::cut($p->method === 'paypal' ? ($p->paypalCaptureId ?: $p->paypalOrderId) : $p->reference, 100),
            'channel' => 'web',
            'status' => match ($p->status) {
                MeetlyPayment::PAID => SalesOrder::PAID,
                MeetlyPayment::REVIEW => SalesOrder::REVIEW,
                MeetlyPayment::REJECTED => SalesOrder::REJECTED,
                MeetlyPayment::CANCELLED => SalesOrder::CANCELLED,
                MeetlyPayment::EXPIRED => SalesOrder::EXPIRED,
                MeetlyPayment::REFUNDED => SalesOrder::REFUNDED,
                default => SalesOrder::PENDING,
            },
            'sourceStatus' => self::cut($p->status, 40),
            'aiVerdict' => self::cut($p->aiStatus, 12),
            'isTest' => (bool) $p->isTest,
            'orderedAt' => self::at($p->created_at),
            'paidAt' => self::at($p->paidAt),
            'decidedAt' => self::at($p->reviewedAt),
            'delete_status' => $p->delete_status === 'deleted' ? 'deleted' : 'active',
        ];
    }

    /** LemonJuice: a waiting payment's own page (/pay/{token}), else Billing; the note the buyer sees. */
    public function forBuyer(SalesOrder $order): array
    {
        $p = MeetlyPayment::find($order->sourceId);
        $app = rtrim((string) config('meetly.app_url'), '/');
        if (! $p || $app === '') {
            return [];
        }

        return array_filter([
            'pay_link' => $p->status === MeetlyPayment::PENDING && $p->token ? $app.'/pay/'.$p->token : $app.'/billing',
            'reason' => $order->status === SalesOrder::REJECTED ? trim((string) $p->note) : null,
        ]);
    }

    public function detail(SalesOrder $order): array
    {
        $p = MeetlyPayment::find($order->sourceId);
        if (! $p) {
            return [];
        }
        $facts = [['Item', MeetlyPayments::itemLabel($p)], ['LemonJuice account', (string) $p->ref]];
        if (in_array($p->method, MeetlyPayment::TRANSFERS, true)) {
            $to = MeetlyReceiptCheck::account($p);
            $facts[] = ['Sent to', ($to['method'] === 'bank' ? (($to['bankName'] ?? '') ?: 'Bank').' · ' : 'GCash · ').$to['accountName'].' · '.PayAccount::spaced($to['accountNumber'], $to['method'] !== 'bank')];
            $facts[] = ['Reference the buyer typed', (string) ($p->reference ?: '—')];
            if ($p->senderNumber) {
                $facts[] = ['Paid from (number)', MeetlySettings::spacedNumber($p->senderNumber)];
            }
            if ($p->senderName) {
                $facts[] = ['Sender name', (string) $p->senderName];
            }
        }
        if ($p->paypalOrderId) {
            $facts[] = ['PayPal', trim(($p->paypalCaptureId ?: $p->paypalOrderId).' · '.($p->paypalMode === 'sandbox' ? 'Sandbox test (fake money)' : 'live'))];
        }
        if ($p->note) {
            $facts[] = ['Note the buyer sees', (string) $p->note];
        }

        return [
            'facts' => $facts,
            'proofUrl' => $p->proofPath ? route('meetly-payments.proof', ['id' => $p->id]) : null,
            'proofIsPdf' => false,
            'ai' => self::aiReport($p->aiVerdict),
            'gives' => match ($p->itemType) {
                'hours' => 'Approving it tells LemonJuice, which adds '.MeetlyPayments::hoursText((int) $p->hours).' of webinar time to the account.',
                'storage' => 'Approving it tells LemonJuice, which adds '.MeetlyPayments::storageText((int) $p->storageMb).' of extra storage for '.(int) $p->validDays.' days.',
                'ai' => 'Approving it tells LemonJuice, which adds '.MeetlyPayments::aiText((int) $p->credits).' to the account.',
                'team' => 'Approving it tells LemonJuice, which starts or extends team accounts for '.MeetlyPayments::monthsText((int) $p->months).'.',
                'credits' => 'Approving it tells LemonJuice, which adds the credits.',
                default => 'Approving it tells LemonJuice, which starts or extends the '.ucfirst((string) $p->plan).' plan.',
            },
            'link' => route('meetly-payments.show', ['id' => $p->id]),
            'linkLabel' => 'Open in LemonJuice › Payments',
        ];
    }

    public function canApprove(SalesOrder $order): bool
    {
        $p = MeetlyPayment::find($order->sourceId);
        if (! $p || $p->delete_status !== 'active') {
            return false;
        }

        return in_array($p->status, [MeetlyPayment::REVIEW, MeetlyPayment::REJECTED], true)
            || ($p->status === MeetlyPayment::PENDING && ($p->proofPath || $p->paypalCaptureId));
    }

    public function canReject(SalesOrder $order): bool
    {
        $p = MeetlyPayment::find($order->sourceId);

        return $p && $p->delete_status === 'active' && in_array($p->status, [MeetlyPayment::PENDING, MeetlyPayment::REVIEW], true);
    }

    public function approve(SalesOrder $order, User $by, ?string $note = null): string
    {
        $p = $this->payment($order);
        try {
            app(MeetlyPayments::class)->approve($p, (int) $by->id, self::trimNote($note), 'Approved in Sales & Orders by '.$by->name.'.');
        } catch (MeetlyPaymentException $e) {
            throw new SalesActionException($e->getMessage(), 409);
        }

        return 'Approved: the payment is paid and LemonJuice was told, which gives '.MeetlyPayments::itemLabel($p).'.';
    }

    public function reject(SalesOrder $order, User $by, string $reason): string
    {
        $p = $this->payment($order);
        try {
            app(MeetlyPayments::class)->reject($p, (int) $by->id, $reason, 'Rejected in Sales & Orders by '.$by->name.'.');
        } catch (MeetlyPaymentException $e) {
            throw new SalesActionException($e->getMessage(), 409);
        }

        return 'Rejected. The buyer sees your reason in LemonJuice.';
    }

    private function payment(SalesOrder $order): MeetlyPayment
    {
        $p = MeetlyPayment::active()->find($order->sourceId);
        if (! $p) {
            throw new SalesActionException('That LemonJuice payment is not there any more.', 404);
        }

        return $p;
    }
}
