<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * What the AI is taught ("teach the AI"): kind about is the one "About us and our tone" entry,
 * kind rule the others (when it applies, what to look up and where, what to do, what never to do).
 * Every switched-on entry goes to the AI, in promptOrder.
 */
class VdSupportPrompt extends BaseModel
{
    protected $table = 'vd_support_prompts';

    protected $fillable = ['kind', 'title', 'whenText', 'lookText', 'doText', 'avoidText', 'isOn', 'promptOrder', 'createdBy', 'updatedBy', 'delete_status'];

    protected $casts = [
        'isOn' => 'boolean',
        'promptOrder' => 'integer',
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
