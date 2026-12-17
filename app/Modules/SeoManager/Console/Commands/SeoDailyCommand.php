<?php

namespace App\Modules\SeoManager\Console\Commands;

use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Once a day: queue a check of every site whose admin left "Check every day" on
 * (SEO Manager > Settings). seo:work runs them; each check also keeps the day's Search
 * Console / GA4 numbers and the tracked keywords' positions.
 */
class SeoDailyCommand extends Command
{
    protected $signature = 'seo:daily';

    protected $description = 'SEO Manager: queue the daily check of every site';

    public function handle(): int
    {
        if (!Schema::hasTable('seo_sites')) {
            return self::SUCCESS;
        }
        $n = 0;
        foreach (SeoSite::active()->orderBy('id')->get() as $site) {
            $settings = SeoSetting::for((int) $site->usersId);
            if (!$settings->dailyAnalyze) {
                continue;
            }
            Analyzer::queue($site, 'daily');
            $n++;
        }
        $this->info($n . ' check(s) queued.');

        return self::SUCCESS;
    }
}
