<?php

namespace App\Models;

/** A chat message in a room. */
class MeetMessage extends BaseModel
{
    protected $table = 'meet_messages';

    protected $fillable = ['roomId', 'participantId', 'peerId', 'name', 'body', 'kind', 'uid', 'delete_status'];

    protected $casts = ['roomId' => 'integer', 'participantId' => 'integer'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function toClient(): array
    {
        return [
            'id' => $this->id,
            'uid' => $this->uid,
            'peerId' => $this->peerId,
            'name' => $this->name,
            'body' => $this->body,
            'kind' => $this->kind,
            'at' => $this->created_at ? $this->created_at->getTimestampMs() : null,
        ];
    }
}
