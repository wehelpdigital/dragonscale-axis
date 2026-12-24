<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Schema;

/**
 * One mailbox's sender health for one day (Lead Finder > Flows > Sender health, 2026-12-24): the
 * day's last reading. score 0-100 (null: not enough to go on yet), grade good | watch | risk | bad |
 * unknown, action none | slow | half | pause (what the flows do about it), parts (each part's score,
 * weight, words and figures) and notes (what moved it). See Services\Health\SenderHealth.
 */
class OutreachSenderHealth extends BaseModel
{
    protected $table = 'outreach_sender_health';

    protected $fillable = [
        'usersId', 'mailbox', 'address', 'day', 'score', 'grade', 'action', 'actionSince', 'actionWhy',
        'parts', 'notes', 'checkedAt', 'resumeUntil', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'score' => 'integer',
        'parts' => 'array',
        'notes' => 'array',
        // day stays a 'Y-m-d' string: a date cast would store '... 00:00:00', which SQLite never matches
        'actionSince' => 'datetime:Y-m-d H:i:s',
        'checkedAt' => 'datetime:Y-m-d H:i:s',
        'resumeUntil' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('outreach_sender_health');
            } catch (\Throwable $e) {
                self::$tableExists = false;
            }
        }

        return self::$tableExists;
    }

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
