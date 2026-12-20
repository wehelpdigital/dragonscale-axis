<?php

namespace App\Models;

/**
 * One signed event sent to Meetly (meetly_events): POST {MEETLY_APP_URL}/api/axis/v1/events
 * with body {id, type, occurredAt, data}. The body is kept as sent, so every
 * retry carries the same id (Meetly is idempotent by id). Failed deliveries
 * are tried again on config('meetly.callback_retry_minutes').
 */
class MeetlyEvent extends BaseModel
{
    protected $table = 'meetly_events';

    public const PENDING = 'pending';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    public const STATUSES = [
        self::PENDING => 'Waiting to retry',
        self::DELIVERED => 'Delivered',
        self::FAILED => 'Failed',
    ];

    public const STATUS_BADGES = [
        self::PENDING => 'bg-warning text-dark',
        self::DELIVERED => 'bg-success',
        self::FAILED => 'bg-danger',
    ];

    public const TYPES = [
        'payment.updated' => 'Payment updated',
        'client.plan' => 'Plan set',
        'client.status' => 'Status changed',
        'client.hours' => 'Webinar time changed',
        'client.credits' => 'Credits changed (retired)',
        'ticket.message' => 'Support reply',
        'ticket.status' => 'Ticket status',
    ];

    protected $fillable = [
        'eventId', 'type', 'paymentId', 'clientRef', 'body', 'status', 'attempts', 'lastHttpStatus', 'lastError', 'lastAttemptAt',
        'nextAttemptAt', 'deliveredAt', 'attemptLog', 'createdBy', 'delete_status',
    ];

    protected $casts = [
        'paymentId' => 'integer',
        'attempts' => 'integer',
        'lastHttpStatus' => 'integer',
        'lastAttemptAt' => 'datetime',
        'nextAttemptAt' => 'datetime',
        'deliveredAt' => 'datetime',
        'attemptLog' => 'array',
        'createdBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    /** The event as sent: {id, type, occurredAt, data}. */
    public function payload(): array
    {
        $decoded = json_decode((string) $this->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? (string) $this->status;
    }

    public function statusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'bg-secondary';
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? (string) $this->type;
    }
}
