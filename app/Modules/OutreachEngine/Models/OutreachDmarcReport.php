<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Schema;

/**
 * One DMARC aggregate report (2026-12-24): what a receiver (Google, Microsoft, Yahoo, ...) saw of
 * one domain's email over a day, read from the report's attachment. state read | none (the email
 * had no report in it) | missing (it could not be read again from the mailbox). sources: one entry
 * per sending address [{ip, count, dkim, spf, disposition, from}]. See Services\Health\DmarcReader.
 */
class OutreachDmarcReport extends BaseModel
{
    protected $table = 'outreach_dmarc_reports';

    const STATE_READ = 'read';
    const STATE_NONE = 'none';
    const STATE_MISSING = 'missing';

    protected $fillable = [
        'usersId', 'inboundId', 'mailbox', 'state', 'reporter', 'reportId', 'domain', 'beginAt', 'endAt', 'policy',
        'messages', 'passed', 'dkimAligned', 'spfAligned', 'sources', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'inboundId' => 'integer',
        'messages' => 'integer',
        'passed' => 'integer',
        'dkimAligned' => 'integer',
        'spfAligned' => 'integer',
        'sources' => 'array',
        'beginAt' => 'datetime:Y-m-d H:i:s',
        'endAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('outreach_dmarc_reports');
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
