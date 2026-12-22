<?php

namespace App\Models;

/**
 * Email flows: a person who gets an audience's emails, once per address (a business that
 * sent an inquiry, a traveler or business owner on TouristGuide.ph, a Salpakan Generals player).
 */
class MailFlowContact extends BaseModel
{
    protected $table = 'mailflow_contacts';

    protected $fillable = ['audience', 'email', 'name', 'sourceType', 'sourceId', 'data', 'label', 'unsubscribedAt', 'bouncedAt', 'lastEmailAt', 'delete_status'];

    protected $casts = [
        'data' => 'array',
        'unsubscribedAt' => 'datetime',
        'bouncedAt' => 'datetime',
        'lastEmailAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeFor($query, string $audience)
    {
        return $query->where('audience', $audience);
    }

    public function firstName(): string
    {
        $name = trim((string) $this->name);

        return $name !== '' ? (preg_split('/\s+/', $name)[0] ?? $name) : '';
    }

    public function canEmail(): bool
    {
        return $this->delete_status === 'active' && ! $this->unsubscribedAt && ! $this->bouncedAt
            && filter_var($this->email, FILTER_VALIDATE_EMAIL);
    }
}
