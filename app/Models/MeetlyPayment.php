<?php

namespace App\Models;

/**
 * One Meetly checkout (meetly_payments): a plan (1 or 12 months), webinar time
 * (itemType hours) or extra storage (itemType storage; credits are retired),
 * priced by AXIS from Meetly > Settings (never by Meetly), paid with GCash or a bank transfer (a receipt the AI and/or a person
 * checks, judged against the account the buyer picked in Settings > Payments: payAccountId, and payAccount, what that
 * account said then) or PayPal (an order captured here). Found by its 40-character token. Every change of status to
 * paid, rejected, review or refunded is sent to Meetly as a payment.updated event
 * (App\Services\Meetly\MeetlyPayments, MeetlyCallbacks). Refunded: a person sent the money back (only a paid payment).
 * Part of it can go back too: refundedAmount (in the payment's currency) grows and the payment stays paid until all
 * of it went back; Meetly hears each time.
 *
 * paypalMode: the PayPal account (live / sandbox) its order was made on; isTest:
 * PayPal's Sandbox took it (fake money): never logged into /ecom-orders and left
 * out of every money total (scopeReal).
 */
class MeetlyPayment extends BaseModel
{
    protected $table = 'meetly_payments';

    public const PENDING = 'pending';

    public const REVIEW = 'review';

    public const PAID = 'paid';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const REFUNDED = 'refunded';

    public const STATUSES = [
        self::PENDING => 'Waiting for payment',
        self::REVIEW => 'Needs a person',
        self::PAID => 'Paid',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
        self::EXPIRED => 'Expired',
        self::REFUNDED => 'Refunded',
    ];

    public const STATUS_BADGES = [
        self::PENDING => 'bg-secondary',
        self::REVIEW => 'bg-warning text-dark',
        self::PAID => 'bg-success',
        self::REJECTED => 'bg-danger',
        self::CANCELLED => 'bg-light text-dark',
        self::EXPIRED => 'bg-light text-dark',
        self::REFUNDED => 'bg-info text-white',
    ];

    public const METHODS = [
        'gcash' => 'GCash',
        'bank' => 'Bank transfer',
        'paypal' => 'PayPal',
    ];

    /** Paid by sending money to one of our accounts, with a receipt the AI and/or a person checks. */
    public const TRANSFERS = ['gcash', 'bank'];

    /** What a payment is worth in pesos, for money totals: amountPhp for a dollar payment (at that day's rate), else its amount. */
    public const PESOS = 'COALESCE(amountPhp, amount)';

    /** The statuses Meetly hears about (payment.updated). */
    public const NOTIFY = [self::PAID, self::REJECTED, self::REVIEW, self::REFUNDED];

    protected $fillable = [
        'token', 'clientId', 'ref', 'name', 'email', 'itemType', 'plan', 'months', 'packs', 'hours', 'credits', 'storagePack', 'storageMb', 'validDays', 'title', 'amount', 'amountPhp', 'refundedAmount',
        'currency', 'status', 'method', 'payAccountId', 'payAccount', 'reference', 'referenceKey', 'senderNumber', 'senderName', 'proofPath', 'proofMime', 'proofSha',
        'aiVerdict', 'aiStatus', 'note', 'adminNote', 'paypalOrderId', 'paypalMode', 'paypalCaptureId', 'paypalPayer', 'paypalCheckedAt', 'ip', 'isTest',
        'paidAt', 'reviewedAt', 'reviewedBy', 'expiresAt', 'callbackStatus', 'callbackAttempts', 'callbackLastError', 'callbackNextAt',
        'ecomOrderId', 'ecomError', 'delete_status',
    ];

    protected $casts = [
        'clientId' => 'integer',
        'months' => 'integer',
        'packs' => 'integer',
        'hours' => 'integer',
        'credits' => 'integer',
        'storageMb' => 'integer',
        'validDays' => 'integer',
        'amount' => 'decimal:2',
        'amountPhp' => 'decimal:2',
        'refundedAmount' => 'decimal:2',
        'aiVerdict' => 'array',
        'payAccountId' => 'integer',
        'payAccount' => 'array',
        'paypalCheckedAt' => 'datetime',
        'isTest' => 'boolean',
        'paidAt' => 'datetime',
        'reviewedAt' => 'datetime',
        'reviewedBy' => 'integer',
        'expiresAt' => 'datetime',
        'callbackAttempts' => 'integer',
        'callbackNextAt' => 'datetime',
        'ecomOrderId' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    /** An amount as buyers see it: "US$6.99" for dollars, "₱199.00" for pesos. */
    public static function money($amount, ?string $currency = 'PHP'): string
    {
        return strtoupper((string) $currency) === 'USD'
            ? 'US$'.number_format((float) $amount, 2)
            : '₱'.number_format((float) $amount, 2);
    }

    /** This payment's amount in the currency it was charged in. */
    public function amountLabel(): string
    {
        return self::money($this->amount, $this->currency);
    }

    /** What this payment is worth in pesos (see PESOS). */
    public function pesos(): float
    {
        return round((float) ($this->amountPhp ?? $this->amount), 2);
    }

    /** What is still paid and can be refunded, in the payment's currency. */
    public function refundable(): float
    {
        return max(0.0, round((float) $this->amount - (float) $this->refundedAmount, 2));
    }

    /** What was sent back, in pesos (at the payment's own rate for a dollar payment). */
    public function refundedPesos(): float
    {
        return (float) $this->amount > 0 ? round((float) $this->refundedAmount * $this->pesos() / (float) $this->amount, 2) : 0.0;
    }

    /** What a paid payment still brings in, in pesos: its worth less what was sent back. */
    public function keptPesos(): float
    {
        return round($this->pesos() - $this->refundedPesos(), 2);
    }

    /** Sales & Orders shows each change at once (the ledger row is read again once the change is committed). */
    protected static function booted(): void
    {
        static::saved(function (self $payment) {
            \Illuminate\Support\Facades\DB::afterCommit(fn () => \App\Services\Sales\SalesLedger::touch('lemonjuice', (int) $payment->id));
        });
    }

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForRef($query, string $ref)
    {
        return $query->where('ref', $ref);
    }

    /** Real money only: not a test PayPal's Sandbox took. */
    public function scopeReal($query)
    {
        return $query->where('isTest', false);
    }

    public function client()
    {
        return $this->belongsTo(MeetlyClient::class, 'clientId');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** A pending checkout whose time ran out (not yet marked). */
    public function isDue(): bool
    {
        return $this->status === self::PENDING && $this->expiresAt && $this->expiresAt->isPast();
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? (string) $this->status;
    }

    public function statusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'bg-secondary';
    }

    public function methodLabel(): ?string
    {
        return $this->method ? (self::METHODS[$this->method] ?? $this->method) : null;
    }
}
