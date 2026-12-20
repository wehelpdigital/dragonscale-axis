<?php

namespace App\Models;

/**
 * One Meetly checkout (meetly_payments): a plan (1 or 12 months), webinar time
 * (itemType hours) or extra storage (itemType storage; credits are retired),
 * priced by AXIS from Meetly > Settings (never by Meetly), paid with GCash (a receipt the AI and/or a person checks) or PayPal (an order
 * captured here). Found by its 40-character token. Every change of status to
 * paid, rejected or review is sent to Meetly as a payment.updated event
 * (App\Services\Meetly\MeetlyPayments, MeetlyCallbacks).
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

    public const STATUSES = [
        self::PENDING => 'Waiting for payment',
        self::REVIEW => 'Needs a person',
        self::PAID => 'Paid',
        self::REJECTED => 'Rejected',
        self::CANCELLED => 'Cancelled',
        self::EXPIRED => 'Expired',
    ];

    public const STATUS_BADGES = [
        self::PENDING => 'bg-secondary',
        self::REVIEW => 'bg-warning text-dark',
        self::PAID => 'bg-success',
        self::REJECTED => 'bg-danger',
        self::CANCELLED => 'bg-light text-dark',
        self::EXPIRED => 'bg-light text-dark',
    ];

    public const METHODS = [
        'gcash' => 'GCash',
        'paypal' => 'PayPal',
    ];

    /** The statuses Meetly hears about (payment.updated). */
    public const NOTIFY = [self::PAID, self::REJECTED, self::REVIEW];

    protected $fillable = [
        'token', 'clientId', 'ref', 'name', 'email', 'itemType', 'plan', 'months', 'packs', 'hours', 'credits', 'storagePack', 'storageMb', 'validDays', 'title', 'amount',
        'currency', 'status', 'method', 'reference', 'referenceKey', 'senderNumber', 'senderName', 'proofPath', 'proofMime', 'proofSha',
        'aiVerdict', 'aiStatus', 'note', 'adminNote', 'paypalOrderId', 'paypalCaptureId', 'paypalPayer', 'paypalCheckedAt', 'ip',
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
        'aiVerdict' => 'array',
        'paypalCheckedAt' => 'datetime',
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

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForRef($query, string $ref)
    {
        return $query->where('ref', $ref);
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
