<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * The admin's change to one result in one course's month (unique courseId + month + linkResultId):
 * license / state / profession typed by hand (null = as the rules made it), excluded (left out of
 * the file), added (a passing result with no usable license, put in with the license typed here).
 */
class VdCmReportRow extends BaseModel
{
    protected $table = 'vd_cm_report_rows';

    protected $fillable = ['courseId', 'month', 'linkResultId', 'license', 'state', 'profession', 'excluded', 'added', 'updatedBy', 'delete_status'];

    protected $casts = [
        'courseId' => 'integer',
        'linkResultId' => 'integer',
        'excluded' => 'boolean',
        'added' => 'boolean',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeFor($query, int $courseId, string $month)
    {
        return $query->where('courseId', $courseId)->where('month', $month);
    }
}
