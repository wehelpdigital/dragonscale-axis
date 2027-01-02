<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** Something that happened to a contact (its timeline). refKey keeps the same thing from being written twice. */
class CrmActivity extends BaseModel
{
    protected $table = 'crm_activities';

    protected $fillable = ['contactId', 'type', 'title', 'body', 'data', 'refKey', 'usersId', 'happenedAt', 'delete_status'];

    protected $casts = ['data' => 'array', 'happenedAt' => 'datetime', 'contactId' => 'integer', 'usersId' => 'integer'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeForUser($query, $userId)
    {
        return $query->where('usersId', $userId);
    }
}
