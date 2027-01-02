<?php

namespace App\Modules\VetDentistry\Models;

use App\Models\BaseModel;

/**
 * One ClassMarker result (a person's finished test through a link), as ClassMarker's
 * recent_results gave it. linkResultId is ClassMarker's own id (unique). timeStarted /
 * timeFinished are unix seconds. extraInfo = the state they typed, extraInfo2 = their license,
 * extraInfo3 = their profession (the course's sign-up form asks for them in that order).
 */
class VdCmResult extends BaseModel
{
    protected $table = 'vd_cm_results';

    protected $fillable = ['linkResultId', 'testId', 'linkId', 'cmUserId', 'firstName', 'lastName', 'email', 'percentage', 'pointsScored',
        'pointsAvailable', 'percentagePassmark', 'passed', 'status', 'duration', 'timeStarted', 'timeFinished', 'extraInfo', 'extraInfo2',
        'extraInfo3', 'extraInfo4', 'extraInfo5', 'accessCode', 'certificateSerial', 'fetchedAt', 'delete_status'];

    protected $casts = [
        'linkResultId' => 'integer',
        'testId' => 'integer',
        'linkId' => 'integer',
        'cmUserId' => 'integer',
        'percentage' => 'decimal:2',
        'pointsScored' => 'decimal:2',
        'pointsAvailable' => 'decimal:2',
        'percentagePassmark' => 'decimal:2',
        'passed' => 'boolean',
        'timeStarted' => 'integer',
        'timeFinished' => 'integer',
        'fetchedAt' => 'datetime',
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

    public function scopeActive($query)
    {
        return $query->where('delete_status', 'active');
    }

    public function scopeOfCourse($query, VdCmCourse $course)
    {
        return $query->where('testId', $course->testId)->where('linkId', $course->linkId);
    }

    public function fullName(): string
    {
        return trim(trim((string) $this->firstName) . ' ' . trim((string) $this->lastName));
    }
}
