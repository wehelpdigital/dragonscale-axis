<?php

namespace App\Modules\Crm\Models;

use App\Models\BaseModel;

/** One CRM setting (Services/Crm::settings), shared by the team. */
class CrmSetting extends BaseModel
{
    protected $table = 'crm_settings';

    protected $fillable = ['settingKey', 'value'];

    protected $casts = ['value' => 'array'];
}
