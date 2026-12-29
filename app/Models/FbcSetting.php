<?php

namespace App\Models;

/** Facebook > Comments manager and Invite people: one admin's settings (values: FbComments::DEFAULTS) and the day's pace plan. */
class FbcSetting extends BaseModel
{
    protected $table = 'fbc_settings';

    protected $fillable = ['usersId', 'values', 'plan', 'planDate', 'pausedUntil', 'pauseReason', 'nextReadAt', 'readStepAt', 'lastReadAt', 'lastReadNote',
        'readAsked', 'nextReplyAt', 'nextInviteAt', 'inviteStepAt', 'lastInviteAt', 'lastInviteNote', 'delete_status'];

    protected $casts = [
        'usersId' => 'integer',
        'values' => 'array',
        'plan' => 'array',
        'planDate' => 'date:Y-m-d',
        'pausedUntil' => 'datetime',
        'nextReadAt' => 'datetime',
        'readStepAt' => 'datetime',
        'lastReadAt' => 'datetime',
        'readAsked' => 'boolean',
        'nextReplyAt' => 'datetime',
        'nextInviteAt' => 'datetime',
        'inviteStepAt' => 'datetime',
        'lastInviteAt' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
