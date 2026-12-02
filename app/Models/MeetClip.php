<?php

namespace App\Models;

/** A moment of a recording worth a reel: found by AI or marked by hand. */
class MeetClip extends BaseModel
{
    protected $table = 'meet_clips';

    protected $fillable = [
        'recordingId', 'usersId', 'startSec', 'endSec', 'title', 'hook', 'caption', 'hashtags', 'score', 'reason',
        'source', 'status', 'mediaId', 'projectId', 'delete_status',
    ];

    protected $casts = [
        'recordingId' => 'integer',
        'startSec' => 'float',
        'endSec' => 'float',
        'score' => 'integer',
        'mediaId' => 'integer',
        'projectId' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function recording()
    {
        return $this->belongsTo(MeetRecording::class, 'recordingId');
    }
}
