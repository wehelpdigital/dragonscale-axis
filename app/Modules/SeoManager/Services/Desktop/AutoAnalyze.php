<?php

namespace App\Modules\SeoManager\Services\Desktop;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * DS AXIS analyzes every company by itself on the days set in Settings (default Monday and Thursday
 * at 6:00; the user: "twice a week as well do a complete analysis as well in the ds axis"), as
 * "Analyze everything" on the action plan does: fresh checks of its sites, the research when due,
 * then Claude writes the batch. The server is always on, so nothing is missed; the first time it
 * only begins to count (no analysis right after an update).
 */
final class AutoAnalyze
{
    /** seo:work. Returns how many analyses it began. */
    public static function work(): int
    {
        if (!DesktopApp::ready()) {
            return 0;
        }
        $n = 0;
        foreach (SeoSetting::active()->where('autoAnalyze', true)->get() as $s) {
            if (!$s->lastAutoAnalyzeAt) {
                $s->forceFill(['lastAutoAnalyzeAt' => Carbon::now()])->save();
                continue;
            }
            if (!Schedule::due($s->analyzeDays(), $s->analyzeTime(), $s->lastAutoAnalyzeAt)) {
                continue;
            }
            $s->forceFill(['lastAutoAnalyzeAt' => Carbon::now()])->save();
            $uid = (int) $s->usersId;
            foreach (SeoSite::active()->forUser($uid)->distinct()->orderBy('businessKey')->pluck('businessKey') as $key) {
                try {
                    if (!PlanMaker::running($uid, $key)) {
                        PlanMaker::start($uid, $key);
                        $n++;
                    }
                } catch (\Throwable $e) {
                    Log::error('SEO automatic analysis failed to start', ['user' => $uid, 'business' => $key, 'error' => $e->getMessage()]);
                }
            }
        }

        return $n;
    }
}
