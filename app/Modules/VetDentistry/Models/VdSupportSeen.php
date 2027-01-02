<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/** A support mailbox email already read (its UID in its folder's UIDVALIDITY), and what became of it. */
class VdSupportSeen extends BaseModel
{
    protected $table = 'vd_support_seen';

    public $timestamps = false;

    protected $fillable = ['uid', 'uidValidity', 'messageId', 'result', 'seenAt'];

    protected $casts = ['seenAt' => 'datetime'];
}
