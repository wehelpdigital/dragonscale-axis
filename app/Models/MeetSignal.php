<?php

namespace App\Models;

/** A WebRTC offer/answer/ICE candidate or an event between browsers (short-lived; meet:run prunes them). */
class MeetSignal extends BaseModel
{
    protected $table = 'meet_signals';

    public $timestamps = false;

    protected $fillable = ['roomId', 'fromPeer', 'toPeer', 'kind', 'payload', 'createdAt'];

    protected $casts = ['roomId' => 'integer', 'createdAt' => 'datetime'];
}
