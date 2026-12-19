<?php

namespace App\Modules\SeoManager\Console\Commands;

use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\UbResearch;
use App\Modules\SeoManager\Services\Ubersuggest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Every minute: run the queued site checks (two at most, about four minutes) and fail stuck ones,
 * ask Ubersuggest for the waiting look-ups, move the automatic Ubersuggest researches on (analyze
 * the finished ones, start the next one that is due).
 */
class SeoWorkCommand extends Command
{
    protected $signature = 'seo:work {--max=2 : Checks to run at most} {--seconds=240 : Stop starting new checks after this long}';

    protected $description = 'SEO Manager: run the queued site checks and Ubersuggest look-ups';

    public function handle(): int
    {
        if (!Schema::hasTable('seo_runs')) {
            return self::SUCCESS;
        }
        @set_time_limit(0);
        if (Schema::hasTable('seo_ext_jobs')) {
            Ubersuggest::expire();
        }
        $n = Analyzer::work(max(1, (int) $this->option('max')), max(30, (int) $this->option('seconds')));
        if ($n) {
            $this->info($n . ' check(s) run.');
        }
        if (Schema::hasTable('seo_ext_jobs')) {
            $a = UbResearch::work();
            if ($a) {
                $this->info($a . ' research(es) analyzed.');
            }
        }

        return self::SUCCESS;
    }
}
