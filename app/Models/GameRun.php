<?php

namespace App\Models;

/**
 * One run of a game DS AXIS hosts (games_runs): Tupad Run's app reports each
 * one as it ends (/api/tupad/v1/run). isFlagged: a score too big for the time
 * the run lasted; it is kept, but stays off the rankings and the best score.
 */
class GameRun extends BaseModel
{
    protected $table = 'games_runs';

    public const RESULTS = [
        'cleared' => 'Cleared',
        'died' => 'Caught',
        'quit' => 'Quit',
    ];

    protected $fillable = [
        'gameKey',
        'remotePlayerId',
        'level',
        'mapKey',
        'result',
        'caughtBy',
        'score',
        'trash',
        'money',
        'seconds',
        'characterKey',
        'platform',
        'appVersion',
        'isFlagged',
        'endedAt',
        'delete_status',
    ];

    protected $casts = [
        'remotePlayerId' => 'integer',
        'level' => 'integer',
        'score' => 'integer',
        'trash' => 'integer',
        'money' => 'integer',
        'seconds' => 'integer',
        'isFlagged' => 'boolean',
        'endedAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForGame($query, string $gameKey)
    {
        return $query->where('gameKey', $gameKey);
    }

    /** Runs that count for the rankings: not flagged. */
    public function scopeCounted($query)
    {
        return $query->where('isFlagged', false);
    }

    public function resultLabel(): string
    {
        return self::RESULTS[$this->result] ?? ucfirst((string) $this->result);
    }
}
