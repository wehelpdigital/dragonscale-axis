<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * Veterinary Dentistry > ClassMarker: one course, its ClassMarker test and link, and the two numbers
 * every row of its monthly report starts with (providerNumber = the old columnA, programNumber = the
 * old columnB). spreadsheetId: its Google Sheet (optional, for "Write to the Google Sheet").
 */
class VdCmCourse extends BaseModel
{
    protected $table = 'vd_cm_courses';

    protected $fillable = ['name', 'testId', 'linkId', 'providerNumber', 'programNumber', 'spreadsheetId', 'sortOrder', 'isOn', 'createdBy', 'updatedBy', 'delete_status'];

    protected $casts = [
        'testId' => 'integer',
        'linkId' => 'integer',
        'sortOrder' => 'integer',
        'isOn' => 'boolean',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeOn($query)
    {
        return $query->where('isOn', true);
    }

    public function scopeListed($query)
    {
        return $query->orderBy('sortOrder')->orderBy('name')->orderBy('id');
    }

    /** "Jump Start" -> "Jump_Start" (the old tool's file names used the course name as it is). */
    public function fileName(): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim($this->name));

        return trim((string) $name, '_') ?: 'Course_' . $this->id;
    }
}
