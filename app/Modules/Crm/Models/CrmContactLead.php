<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** A Lead Finder lead (outreach_leads) a contact came from or matches by address. */
class CrmContactLead extends BaseModel
{
    protected $table = 'crm_contact_leads';

    protected $fillable = ['contactId', 'leadId', 'usersId'];

    protected $casts = ['contactId' => 'integer', 'leadId' => 'integer', 'usersId' => 'integer'];
}
