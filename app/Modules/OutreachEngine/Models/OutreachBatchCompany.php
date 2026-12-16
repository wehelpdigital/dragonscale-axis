<?php

namespace App\Modules\OutreachEngine\Models;

use App\Models\BaseModel;

/**
 * A search (batch) tagged with a company. A search can be tagged with several companies
 * (resorts are leads for John Tugare and for TouristGuide.ph). source: auto (the company's
 * auto-tag rule) or manual (ticked on the Batch Search page).
 */
class OutreachBatchCompany extends BaseModel
{
    protected $table = 'outreach_batch_companies';

    const SOURCE_AUTO = 'auto';
    const SOURCE_MANUAL = 'manual';

    protected $fillable = ['usersId', 'batchId', 'companyId', 'source'];

    protected $casts = [
        'usersId' => 'integer',
        'companyId' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
