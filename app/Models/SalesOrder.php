<?php

namespace App\Models;

/**
 * One sale of any business (sales_orders, Sales & Orders): copied from where it was
 * made (source + sourceId) and kept in step by App\Services\Sales\SalesLedger.
 * Shared by every admin: no usersId.
 */
class SalesOrder extends BaseModel
{
    protected $table = 'sales_orders';

    public const PENDING = 'pending';

    public const REVIEW = 'review';

    public const PAID = 'paid';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const REFUNDED = 'refunded';

    public const STATUSES = [
        self::REVIEW => 'Needs a person',
        self::PENDING => 'Waiting for payment',
        self::PAID => 'Paid',
        self::REJECTED => 'Rejected',
        self::REFUNDED => 'Refunded / taken back',
        self::CANCELLED => 'Cancelled',
        self::EXPIRED => 'Expired',
    ];

    public const STATUS_BADGES = [
        self::REVIEW => 'bg-warning text-dark',
        self::PENDING => 'bg-secondary',
        self::PAID => 'bg-success',
        self::REJECTED => 'bg-danger',
        self::REFUNDED => 'bg-info text-white',
        self::CANCELLED => 'bg-light text-dark',
        self::EXPIRED => 'bg-light text-dark',
    ];

    public const STATUS_ICONS = [
        self::REVIEW => 'bx-time-five',
        self::PENDING => 'bx-hourglass',
        self::PAID => 'bx-check-circle',
        self::REJECTED => 'bx-x-circle',
        self::REFUNDED => 'bx-undo',
        self::CANCELLED => 'bx-minus-circle',
        self::EXPIRED => 'bx-minus-circle',
    ];

    public const METHODS = [
        'gcash' => 'GCash',
        'bank' => 'Bank transfer',
        'paypal' => 'PayPal',
        'google_play' => 'Google Play',
        'steam' => 'Steam',
        'maya' => 'Maya',
        'card' => 'Card / online',
        'cod' => 'Cash on delivery',
        'cop' => 'Cash on pick-up',
        'other' => 'Other',
    ];

    public const CHANNELS = ['web' => 'Website', 'app_store' => 'App store', 'store' => 'Online store'];

    /** A sale in these cannot be ignored: the money came (or went back). */
    public const NOT_IGNORABLE = [self::PAID, self::REFUNDED];

    protected $fillable = [
        'source', 'sourceId', 'orderNo', 'businessKey', 'company', 'product', 'itemType', 'itemTitle',
        'buyerName', 'buyerEmail', 'buyerRef', 'amount', 'currency', 'amountPhp', 'refundedAmount', 'refundedPhp', 'method', 'payAccountId', 'payAccountLabel',
        'reference', 'channel', 'status', 'sourceStatus', 'aiVerdict', 'isTest', 'orderedAt', 'paidAt', 'decidedAt', 'syncedAt',
        'ignoredAt', 'ignoredBy', 'ignoredStatus', 'ignoreNote', 'delete_status',
    ];

    protected $casts = [
        'sourceId' => 'integer',
        'amount' => 'decimal:2',
        'amountPhp' => 'decimal:2',
        'refundedAmount' => 'decimal:2',
        'refundedPhp' => 'decimal:2',
        'payAccountId' => 'integer',
        'isTest' => 'boolean',
        'orderedAt' => 'datetime',
        'paidAt' => 'datetime',
        'decidedAt' => 'datetime',
        'syncedAt' => 'datetime',
        'ignoredAt' => 'datetime',
        'ignoredBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    /** Shared by every admin: the "user" scope is every sale. */
    public function scopeForUser($query, $userId)
    {
        return $query;
    }

    /** Real money only: not a test (PayPal's Sandbox, a store's test purchase). */
    public function scopeReal($query)
    {
        return $query->where('isTest', false);
    }

    /** Not ignored (every list, count and flow but the Ignored tab). */
    public function scopeNotIgnored($query)
    {
        return $query->whereNull('ignoredAt');
    }

    public function isIgnored(): bool
    {
        return $this->ignoredAt !== null;
    }

    /** It can be put in the Ignored tab: active, not ignored yet, and not paid or refunded. */
    public function canIgnore(): bool
    {
        return $this->delete_status === 'active' && ! $this->isIgnored() && ! in_array($this->status, self::NOT_IGNORABLE, true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst((string) $this->status);
    }

    public function statusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'bg-secondary';
    }

    public function statusIcon(): string
    {
        return self::STATUS_ICONS[$this->status] ?? 'bx-circle';
    }

    public function methodLabel(): string
    {
        return $this->method ? (self::METHODS[$this->method] ?? ucfirst(str_replace('_', ' ', (string) $this->method))) : '—';
    }

    public function channelLabel(): string
    {
        return self::CHANNELS[$this->channel] ?? ucfirst((string) $this->channel);
    }

    /** "₱1,234.00", or "US$4.99" for another currency. */
    public function money(): string
    {
        return self::formatMoney((float) $this->amount, (string) $this->currency);
    }

    /** Paid, with part of it sent back (a refund in part): it is worth the rest. */
    public function isPartlyRefunded(): bool
    {
        return $this->status === self::PAID && (float) $this->refundedAmount > 0;
    }

    /** What was sent back of it, as money() writes it. */
    public function refundedMoney(): string
    {
        return self::formatMoney((float) $this->refundedAmount, (string) $this->currency);
    }

    /** What it still brings in after a refund in part, as money() writes it. */
    public function keptMoney(): string
    {
        return self::formatMoney(max(0.0, (float) $this->amount - (float) $this->refundedAmount), (string) $this->currency);
    }

    public static function formatMoney(float $amount, string $currency = 'PHP'): string
    {
        return match (strtoupper($currency)) {
            'PHP' => '₱'.number_format($amount, 2),
            'USD' => 'US$'.number_format($amount, 2),
            default => strtoupper($currency).' '.number_format($amount, 2),
        };
    }
}
