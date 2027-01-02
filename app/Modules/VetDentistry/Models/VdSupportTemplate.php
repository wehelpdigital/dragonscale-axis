<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/** A reply template with merge fields ({customer.first_name}, …: Services/Support/SupportMerge). */
class VdSupportTemplate extends BaseModel
{
    protected $table = 'vd_support_templates';

    protected $fillable = ['name', 'subject', 'body', 'isOn', 'templateOrder', 'createdBy', 'updatedBy', 'delete_status'];

    protected $casts = [
        'isOn' => 'boolean',
        'templateOrder' => 'integer',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('createdBy', $userId);
    }
}
