<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** A tag of the CRM: the admin's own, or one the CRM gives by itself (tagKey "lead"). */
class CrmTag extends BaseModel
{
    protected $table = 'crm_tags';

    protected $fillable = ['name', 'color', 'tagKey', 'tagOrder', 'createdBy', 'delete_status'];

    protected $casts = ['tagOrder' => 'integer', 'createdBy' => 'integer'];

    public const LEAD = 'lead';

    public const COLORS = ['#556ee6', '#34c38f', '#f1b44c', '#f46a6a', '#50a5f1', '#343a40', '#e83e8c', '#6f42c1', '#20c997', '#fd7e14'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('createdBy', $userId);
    }
}
