<?php

namespace App\Models;

/**
 * One e-mail about a Meetly client's plan ending (meetly_plan_reminders), for one plan period:
 * kind "before:N" (N days before planEndsAt) or "ended". Unique per client, kind and planEndsAt,
 * so each goes once (App\Services\Meetly\MeetlyPlanReminders).
 */
class MeetlyPlanReminder extends BaseModel
{
    protected $table = 'meetly_plan_reminders';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected $fillable = ['clientId', 'ref', 'kind', 'planEndsAt', 'plan', 'toEmail', 'status', 'attempts', 'providerId', 'lastError', 'sentAt'];

    protected $casts = [
        'planEndsAt' => 'datetime',
        'sentAt' => 'datetime',
        'attempts' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function client()
    {
        return $this->belongsTo(MeetlyClient::class, 'clientId');
    }

    /** "7 days before", "1 day before", "When it ended". */
    public function kindLabel(): string
    {
        if ($this->kind === 'ended') {
            return 'When it ended';
        }
        $days = (int) substr((string) $this->kind, 7);

        return $days.' '.($days === 1 ? 'day' : 'days').' before';
    }
}
