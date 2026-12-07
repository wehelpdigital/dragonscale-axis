<?php

namespace App\Models;

use Illuminate\Support\Carbon;

/**
 * A Meetly user (meetly_clients), keyed by Meetly's own ref ("u_123"). The
 * profile, plan, end date, dates and usage stats are what Meetly last sent
 * (POST /api/meetly/v1/clients); status (active / suspended), its reason and
 * the notes are decided here and sent to Meetly as events.
 */
class MeetlyClient extends BaseModel
{
    protected $table = 'meetly_clients';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const STATUSES = [
        self::ACTIVE => 'Active',
        self::SUSPENDED => 'Suspended',
    ];

    public const STATUS_BADGES = [
        self::ACTIVE => 'bg-success',
        self::SUSPENDED => 'bg-danger',
    ];

    protected $fillable = [
        'ref', 'name', 'email', 'phone', 'plan', 'planEndsAt', 'status', 'statusReason', 'registeredAt', 'lastSeenAt',
        'stats', 'notes', 'syncedAt', 'delete_status',
    ];

    protected $casts = [
        'planEndsAt' => 'datetime',
        'registeredAt' => 'datetime',
        'lastSeenAt' => 'datetime',
        'syncedAt' => 'datetime',
        'stats' => 'array',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    /** Clients whose paid plan is running now (not free, not ended). */
    public function scopePaying($query)
    {
        return $query->where('plan', '!=', 'free')
            ->where(fn ($q) => $q->whereNull('planEndsAt')->orWhere('planEndsAt', '>', now()));
    }

    /** The plan in force now: an ended paid plan falls back to free. */
    public function effectivePlan(?Carbon $at = null): string
    {
        $plan = (string) ($this->plan ?: 'free');
        if ($plan !== 'free' && $this->planEndsAt && $this->planEndsAt->lte($at ?? now())) {
            return 'free';
        }

        return $plan;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::SUSPENDED;
    }

    public function stat(string $key): int
    {
        return (int) (($this->stats ?? [])[$key] ?? 0);
    }

    public function payments()
    {
        return $this->hasMany(MeetlyPayment::class, 'clientId');
    }
}
