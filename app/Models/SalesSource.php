<?php

namespace App\Models;

/**
 * Sales & Orders: per source (LemonJuice, anee.io, ...), when it was last read into
 * sales_orders and how it went (sales_sources). lastSyncAt is the start of the last
 * read that went through: the next one reads what changed since (a little before).
 */
class SalesSource extends BaseModel
{
    protected $table = 'sales_sources';

    protected $fillable = ['sourceKey', 'lastSyncAt', 'lastTriedAt', 'lastError', 'rowCount'];

    protected $casts = [
        'lastSyncAt' => 'datetime',
        'lastTriedAt' => 'datetime',
        'rowCount' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];
}
