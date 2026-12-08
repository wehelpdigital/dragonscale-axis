<?php

namespace App\Models;

/**
 * A ticket from Meetly's support form (meetly_support_tickets), numbered
 * MTL-000123 from its id. Its status and internal notes are kept here
 * (Meetly > Support); the replies after the first message are
 * meetly_support_messages (App\Services\Meetly\MeetlySupport).
 */
class MeetlySupportTicket extends BaseModel
{
    protected $table = 'meetly_support_tickets';

    public const OPEN = 'open';

    public const ANSWERED = 'answered';

    public const CLOSED = 'closed';

    public const STATUSES = [
        self::OPEN => 'Open',
        self::ANSWERED => 'Answered',
        self::CLOSED => 'Closed',
    ];

    public const STATUS_BADGES = [
        self::OPEN => 'bg-warning text-dark',
        self::ANSWERED => 'bg-info text-white',
        self::CLOSED => 'bg-secondary',
    ];

    protected $fillable = [
        'number', 'ref', 'clientId', 'name', 'email', 'subject', 'message', 'category', 'status', 'internalNotes', 'answeredAt',
        'closedAt', 'handledBy', 'delete_status',
    ];

    protected $casts = [
        'clientId' => 'integer',
        'answeredAt' => 'datetime',
        'closedAt' => 'datetime',
        'handledBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public static function numberFor(int $id): string
    {
        return 'MTL-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function client()
    {
        return $this->belongsTo(MeetlyClient::class, 'clientId');
    }

    /** The replies after the first message (meetly_support_messages). */
    public function messages()
    {
        return $this->hasMany(MeetlySupportMessage::class, 'ticketId');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? (string) $this->status;
    }

    public function statusBadge(): string
    {
        return self::STATUS_BADGES[$this->status] ?? 'bg-secondary';
    }

    public function categoryLabel(): string
    {
        return (string) (config('meetly.support_categories')[$this->category] ?? ucfirst((string) $this->category));
    }
}
