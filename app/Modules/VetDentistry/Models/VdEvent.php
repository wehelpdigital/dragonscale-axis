<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;
use Carbon\Carbon;

/** An event of the AI Event Creator (Services/Events/EventPlanner). Shared by the team. */
class VdEvent extends BaseModel
{
    protected $table = 'vd_events';

    protected $fillable = [
        'title', 'kind', 'about', 'startsAt', 'durationMinutes', 'timezone', 'status', 'steps', 'drafts', 'draftedAt', 'draftError',
        'pageUrl', 'zoomUrl', 'keapCampaignId', 'replayUrl', 'replayAt', 'createdBy', 'updatedBy', 'delete_status',
    ];

    protected $casts = [
        'startsAt' => 'datetime',
        'durationMinutes' => 'integer',
        'steps' => 'array',
        'drafts' => 'array',
        'draftedAt' => 'datetime',
        'replayAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('createdBy', $userId);
    }

    /** When it ends (Manila time). */
    public function endsAt(): ?Carbon
    {
        return $this->startsAt ? $this->startsAt->copy()->addMinutes(max(1, (int) $this->durationMinutes)) : null;
    }

    /** Its start in the time zone it is announced in. */
    public function localStart(): ?Carbon
    {
        return $this->startsAt ? $this->startsAt->copy()->timezone($this->timezone ?: 'America/New_York') : null;
    }
}
