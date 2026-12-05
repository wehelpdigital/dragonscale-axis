<?php

namespace App\Models;

/**
 * A recording of a room, made in the host's browser. The video (and an
 * audio-only copy for transcription) are Studio library files; the speaker
 * timeline, layout, transcript and AI notes are kept here.
 */
class MeetRecording extends BaseModel
{
    protected $table = 'meet_recordings';

    protected $fillable = [
        'roomId', 'usersId', 'title', 'status', 'startedAtMs', 'durationMs', 'width', 'height', 'mediaId',
        'audioMediaId', 'speakers', 'layout', 'transcriptStatus', 'transcriptSource', 'transcript',
        'transcriptError', 'aiStatus', 'aiError', 'notes', 'isPublic', 'publicToken', 'error', 'delete_status',
        // "Edit a copy" (2026-12-05): the draft edit (JSON, App\Services\Meet\MeetEdit) and the copy made from it
        'edit', 'editedMediaId', 'editedAt', 'episodeUsesEdit',
    ];

    protected $casts = [
        'roomId' => 'integer',
        'startedAtMs' => 'integer',
        'durationMs' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'mediaId' => 'integer',
        'audioMediaId' => 'integer',
        'isPublic' => 'boolean',
        'editedMediaId' => 'integer',
        'editedAt' => 'datetime',
        'episodeUsesEdit' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }

    public function room()
    {
        return $this->belongsTo(MeetRoom::class, 'roomId');
    }

    public function media()
    {
        return $this->belongsTo(StudioMedia::class, 'mediaId');
    }

    public function audioMedia()
    {
        return $this->belongsTo(StudioMedia::class, 'audioMediaId');
    }

    public function clips()
    {
        return $this->hasMany(MeetClip::class, 'recordingId');
    }

    /** One of the JSON text columns (speakers, layout, transcript, notes) as an array. */
    public function json(string $column): ?array
    {
        $raw = $this->getAttribute($column);
        if (is_array($raw)) {
            return $raw;
        }
        $v = $raw ? json_decode($raw, true) : null;

        return is_array($v) ? $v : null;
    }
}
