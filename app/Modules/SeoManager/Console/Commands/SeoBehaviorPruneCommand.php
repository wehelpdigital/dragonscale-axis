<?php

namespace App\Modules\SeoManager\Console\Commands;

use App\Modules\SeoManager\Services\Behavior\BehaviorReports;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Keeps the visitor behaviour tables (seo_bh_*, what the dsbh.js snippet records on our websites)
 * to a useful size, like TouristGuide.ph's own rg:behavior-prune: clicks for the heatmaps for 120
 * days, visits, page views and actions for 400 days (a year over year comparison). Daily (Kernel);
 * deletes in small batches so the collector never waits on it. Times in the tables are UTC.
 */
class SeoBehaviorPruneCommand extends Command
{
    protected $signature = 'seo:bh-prune {--clicks=120 : Days of clicks to keep} {--days=400 : Days of visits, views and actions to keep}';

    protected $description = 'SEO Manager: delete old visitor behaviour rows (clicks after 120 days, the rest after 400)';

    public function handle(): int
    {
        if (!BehaviorReports::ready()) {
            $this->warn('The seo_bh_* tables are missing: run the migrations first.');

            return self::SUCCESS;
        }
        $now = Carbon::now('UTC');
        $cut = $now->copy()->subDays(max(30, (int) $this->option('days')))->toDateTimeString();
        $clickCut = $now->copy()->subDays(max(7, (int) $this->option('clicks')))->toDateTimeString();
        $clickCut = max($clickCut, $cut);

        $n = [
            'clicks' => $this->chunked(fn () => DB::table('seo_bh_clicks')->where('created_at', '<', $clickCut)->orderBy('id')->limit(5000)->delete()),
            'actions' => $this->chunked(fn () => DB::table('seo_bh_events')->where('created_at', '<', $cut)->orderBy('id')->limit(5000)->delete()),
            'page views' => $this->chunked(fn () => DB::table('seo_bh_views')->where('created_at', '<', $cut)->orderBy('id')->limit(5000)->delete()),
            'visits' => $this->chunked(fn () => DB::table('seo_bh_visits')->where('lastAt', '<', $cut)->orderBy('id')->limit(5000)->delete()),
        ];
        $this->info('Deleted: ' . implode(', ', array_map(fn ($k, $v) => "$v $k", array_keys($n), $n)));

        return self::SUCCESS;
    }

    private function chunked(callable $delete): int
    {
        $total = 0;
        do {
            $done = (int) $delete();
            $total += $done;
            if ($done) {
                Sleep::usleep(100000);
            }
        } while ($done > 0);

        return $total;
    }
}
