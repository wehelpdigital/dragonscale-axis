<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/** Per course and month: the rows of the last file made, the last download and the last write to the Google Sheet. */
class VdCmReport extends BaseModel
{
    protected $table = 'vd_cm_reports';

    protected $fillable = ['courseId', 'month', 'rowCount', 'downloadedAt', 'downloadedBy', 'downloadFormat', 'sheetAt', 'sheetBy', 'sheetError', 'delete_status'];

    protected $casts = [
        'courseId' => 'integer',
        'rowCount' => 'integer',
        'downloadedAt' => 'datetime',
        'sheetAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public static function note(int $courseId, string $month, array $values): self
    {
        $row = self::firstOrNew(['courseId' => $courseId, 'month' => $month]);
        $row->fill($values + ['delete_status' => 'active'])->save();

        return $row;
    }
}
