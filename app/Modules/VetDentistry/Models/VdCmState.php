<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * What people typed as their state, province or country (writtenKey: upper case, spaces tidied) and
 * its 2-letter code, as the AI read it (source ai; code null = the AI could not tell) or as the admin
 * set it (source admin, which wins over everything). The fixed list in StateLookup is never stored.
 */
class VdCmState extends BaseModel
{
    protected $table = 'vd_cm_states';

    protected $fillable = ['writtenKey', 'written', 'code', 'source', 'updatedBy', 'delete_status'];

    protected $casts = [
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public const SOURCES = ['ai' => 'The AI', 'admin' => 'You'];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }
}
