<?php

namespace App\Models;

/** Email flows: one person going through one flow (where they are, when they move on, what happened). */
class MailFlowRun extends BaseModel
{
    protected $table = 'mailflow_runs';

    protected $fillable = ['flowId', 'contactId', 'audience', 'cycleKey', 'status', 'stepId', 'stepSince', 'nextAt', 'tries',
        'enteredAt', 'endedAt', 'outcome', 'context', 'trail', 'delete_status'];

    protected $casts = [
        'flowId' => 'integer',
        'contactId' => 'integer',
        'tries' => 'integer',
        'stepSince' => 'datetime',
        'nextAt' => 'datetime',
        'enteredAt' => 'datetime',
        'endedAt' => 'datetime',
        'context' => 'array',
        'trail' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function flow()
    {
        return $this->belongsTo(MailFlow::class, 'flowId');
    }

    public function contact()
    {
        return $this->belongsTo(MailFlowContact::class, 'contactId');
    }

    /** Adds a line to the run's timeline (the last 60 are kept). */
    public function note(string $text, ?string $stepId = null): void
    {
        $trail = (array) ($this->trail ?? []);
        $trail[] = ['at' => now()->format('Y-m-d H:i:s'), 'step' => $stepId, 'text' => mb_substr($text, 0, 300)];
        $this->trail = array_slice($trail, -60);
    }
}
