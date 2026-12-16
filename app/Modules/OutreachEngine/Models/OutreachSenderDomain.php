<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;
use Illuminate\Support\Facades\Schema;

/**
 * A domain Lead Finder sends from (2026-12-17): its DMARC settings and its last DNS check.
 * One row per domain, shared by every mailbox on it (two companies on one domain, or a
 * company and the main mailbox). See Services\SenderDns.
 */
class OutreachSenderDomain extends BaseModel
{
    protected $table = 'outreach_sender_domains';

    const POLICIES = ['none', 'quarantine', 'reject'];

    const PERCENTS = [10, 25, 50, 100];

    protected $fillable = [
        'usersId', 'domain', 'mailProvider', 'dnsHost', 'dkimSelector', 'dmarcPolicy', 'dmarcPct', 'dmarcReportEmail',
        'checkedAt', 'checkResult', 'delete_status',
    ];

    protected $casts = [
        'usersId' => 'integer',
        'dmarcPct' => 'integer',
        'checkResult' => 'array',
        'checkedAt' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    protected static ?bool $tableExists = null;

    public static function tableExists(): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = Schema::hasTable('outreach_sender_domains');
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
