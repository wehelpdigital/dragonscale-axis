<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** A custom field every contact has (its value in crm_contacts.fields, by fieldKey; {fieldKey} in emails). */
class CrmField extends BaseModel
{
    protected $table = 'crm_fields';

    protected $fillable = ['fieldKey', 'label', 'type', 'options', 'help', 'fieldOrder', 'createdBy', 'delete_status'];

    protected $casts = ['options' => 'array', 'fieldOrder' => 'integer', 'createdBy' => 'integer'];

    public const TYPES = [
        'text' => 'Short text',
        'textarea' => 'Long text',
        'number' => 'Number',
        'date' => 'Date',
        'select' => 'Pick one from a list',
        'checkbox' => 'Yes / no',
        'url' => 'Web address',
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
