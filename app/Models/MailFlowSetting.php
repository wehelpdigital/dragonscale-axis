<?php

namespace App\Models;

/** Email flows: an audience's settings (who the emails come from, the footer, the AI's notes, the pace). */
class MailFlowSetting extends BaseModel
{
    protected $table = 'mailflow_settings';

    protected $fillable = ['audience', 'values'];

    protected $casts = ['values' => 'array'];
}
