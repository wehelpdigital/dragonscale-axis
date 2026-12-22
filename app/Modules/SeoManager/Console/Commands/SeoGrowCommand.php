<?php

namespace App\Modules\SeoManager\Console\Commands;

use App\Modules\SeoManager\Services\Growth\Growth;
use Illuminate\Console\Command;

/**
 * Every minute: the content growth. Starts the week's runs that are due (SEO Manager > Content growth >
 * Settings: the day and time), takes every open run one step further (a research round, the questions,
 * the ideas, one writing step of one article, the action plan), and publishes the anee.io and
 * TouristGuide.ph articles whose batch is switched "Ready to be fixed".
 */
class SeoGrowCommand extends Command
{
    protected $signature = 'seo:grow {--seconds=50 : Stop taking runs further after this long}';

    protected $description = 'SEO Manager: the weekly content growth (keywords, questions, articles)';

    public function handle(): int
    {
        @set_time_limit(0);
        $n = Growth::work(max(10, (int) $this->option('seconds')));
        if ($n) {
            $this->info($n . ' growth step(s).');
        }

        return self::SUCCESS;
    }
}
