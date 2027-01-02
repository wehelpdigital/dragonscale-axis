<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;
use App\Models\User;

/**
 * One conversation with a customer (Email support): numbered PREFIX-000123, the number rides in
 * every subject we send ("[VD-000123]"). Shared by the team: assigneeId is who looks after it,
 * createdBy who opened it by hand (null: an email opened it).
 */
class VdSupportTicket extends BaseModel
{
    protected $table = 'vd_support_tickets';

    protected $fillable = ['number', 'subject', 'customerEmail', 'customerName', 'status', 'priority', 'assigneeId', 'tags', 'lastFrom',
        'lastMessageAt', 'lastCustomerAt', 'lastAgentAt', 'unread', 'messageCount', 'keapContactId', 'followUpOf',
        'aiState', 'aiStartedAt', 'aiForMessage', 'aiError', 'createdBy', 'delete_status'];

    protected $casts = [
        'tags' => 'array',
        'unread' => 'boolean',
        'messageCount' => 'integer',
        'lastMessageAt' => 'datetime',
        'lastCustomerAt' => 'datetime',
        'lastAgentAt' => 'datetime',
        'aiStartedAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public const STATUSES = ['new' => 'New', 'open' => 'Open', 'waiting' => 'Waiting on customer', 'solved' => 'Solved', 'closed' => 'Closed'];

    public const PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    /** Kept for the house pattern: tickets are the team's, so this is "assigned to". */
    public function scopeForUser($query, $userId)
    {
        return $query->where('assigneeId', $userId);
    }

    public function messages()
    {
        return $this->hasMany(VdSupportMessage::class, 'ticketId')->where('delete_status', 'active')->orderBy('id');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigneeId');
    }

    public static function numberFor(int $id): string
    {
        return strtoupper((string) config('vetdentistry.ticket_prefix', 'VD')) . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    /** "Ann" from "Ann Lee", else the part of the email before the @. */
    public function firstName(): string
    {
        $name = trim((string) $this->customerName);
        if ($name !== '') {
            return (string) preg_split('/\s+/', $name)[0];
        }

        return ucfirst((string) preg_replace('/[._\-+0-9].*$/', '', strstr((string) $this->customerEmail, '@', true) ?: ''));
    }
}
