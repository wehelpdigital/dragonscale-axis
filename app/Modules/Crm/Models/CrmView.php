<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** A saved filter of the contacts list. */
class CrmView extends BaseModel
{
    protected $table = 'crm_views';

    protected $fillable = ['name', 'filters', 'createdBy', 'delete_status'];

    protected $casts = ['filters' => 'array', 'createdBy' => 'integer'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('createdBy', $userId);
    }
}
