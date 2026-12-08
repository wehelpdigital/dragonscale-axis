<?php

namespace App\Models;

/**
 * One reply on a Meetly support ticket (meetly_support_messages): a staff
 * answer (written here or in Meetly's /admin, sent to Meetly as
 * ticket.message) or the customer's answer from Meetly's Help & support page.
 * The ticket's first message stays on meetly_support_tickets.message.
 */
class MeetlySupportMessage extends BaseModel
{
    protected $table = 'meetly_support_messages';

    public const CUSTOMER = 'customer';

    public const STAFF = 'staff';

    protected $fillable = [
        'ticketId', 'author', 'authorName', 'authorEmail', 'body', 'via', 'createdBy', 'eventId', 'delete_status',
    ];

    protected $casts = [
        'ticketId' => 'integer',
        'createdBy' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function ticket()
    {
        return $this->belongsTo(MeetlySupportTicket::class, 'ticketId');
    }

    public function isStaff(): bool
    {
        return $this->author === self::STAFF;
    }
}
