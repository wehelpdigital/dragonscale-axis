<?php

namespace App\Modules\VetDentistry\Services\Classmarker;

use App\Modules\VetDentistry\Models\VdCmSetting;
use Carbon\Carbon;

/**
 * ClassMarker's part of vd:run (every minute, VdWork): reads new results by itself about once a day
 * (after 6 AM Manila, when the last complete read is 20 hours old), a few pages a minute, and goes on
 * the next minute when there are more. Cheap when there is nothing to do: a few settings reads.
 * Off with Settings > "Read new results by itself"; waits an hour after a problem (a wrong key), and
 * for ClassMarker's hour when it asked us to wait.
 */
final class ClassmarkerWorker
{
    private const DAILY_AFTER_HOUR = 6;

    private const EVERY = 20 * 3600;

    private const PAGES_A_MINUTE = 3;

    private const AFTER_ERROR = 3600;

    public static function minute(Carbon $now): string
    {
        if (! ClassmarkerApi::ready()) {
            return '';
        }
        if (VdCmSetting::get('fetch.auto', '1') !== '1') {
            return '';
        }
        $st = ClassmarkerFetch::state();
        $ts = $now->timestamp;
        $halfway = $st['runFrom'] !== null;
        $due = $halfway || $st['doneAt'] === null
            || ($ts - (int) $st['doneAt'] >= self::EVERY && (int) $now->copy()->setTimezone('Asia/Manila')->format('G') >= self::DAILY_AFTER_HOUR);
        if (! $due) {
            return '';
        }
        if ($st['errorAt'] !== null && $ts - (int) $st['errorAt'] < self::AFTER_ERROR) {
            return '';
        }
        $next = ClassmarkerApi::nextCallAt();
        if ($next !== null) {
            return 'waiting for ClassMarker until ' . ClassmarkerApi::clock($next);
        }
        try {
            $r = ClassmarkerFetch::run(null, self::PAGES_A_MINUTE);
        } catch (ClassmarkerError $e) {
            return 'could not read the results: ' . $e->getMessage();
        }

        return $r['saved'] . ' result(s) read, ' . $r['new'] . ' new' . ($r['more'] ? ', more next minute' : '');
    }
}
