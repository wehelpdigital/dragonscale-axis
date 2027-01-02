<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmCourse;
use Illuminate\Support\Facades\Cache;

/**
 * For the sidebar: how many rows of last month's reports (the switched-on courses) need a look, the
 * ones flagged red (a state nobody could read). Counted without asking the AI, kept 10 minutes.
 */
final class ClassmarkerStatus
{
    public static function needsYou(): int
    {
        try {
            return (int) Cache::remember('vd_cm_needs_you', 600, function () {
                $month = CmRules::previousMonth();
                $n = 0;
                foreach (VdCmCourse::active()->on()->get() as $course) {
                    $n += MonthReport::build($course, $month, false)['counts']['flagged'];
                }

                return $n;
            });
        } catch (\Throwable $e) {
            return 0; // the tables may not be there yet
        }
    }

    public static function forget(): void
    {
        Cache::forget('vd_cm_needs_you');
    }
}
