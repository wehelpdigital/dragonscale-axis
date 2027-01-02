<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** A contact is a contact of this company of ours (businessKey of config/outreach.php businesses). */
class CrmContactCompany extends BaseModel
{
    protected $table = 'crm_contact_companies';

    protected $fillable = ['contactId', 'businessKey', 'source'];

    protected $casts = ['contactId' => 'integer'];
}
