<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** A contact has a tag (source: auto, manual, import or flow). */
class CrmContactTag extends BaseModel
{
    protected $table = 'crm_contact_tags';

    protected $fillable = ['contactId', 'tagId', 'source'];

    protected $casts = ['contactId' => 'integer', 'tagId' => 'integer'];
}
