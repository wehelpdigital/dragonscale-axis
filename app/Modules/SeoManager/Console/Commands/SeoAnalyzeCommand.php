<?php

namespace App\Modules\SeoManager\Console\Commands;

use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use Illuminate\Console\Command;

/** Check one site now, in this terminal: php artisan seo:analyze 3 */
class SeoAnalyzeCommand extends Command
{
    protected $signature = 'seo:analyze {site : The site id (SEO Manager > Sites)}';

    protected $description = 'SEO Manager: check one site now';

    public function handle(): int
    {
        $site = SeoSite::active()->find((int) $this->argument('site'));
        if (!$site) {
            $this->error('No such site.');

            return self::FAILURE;
        }
        @set_time_limit(0);
        $run = Analyzer::queue($site, 'command');
        (new Analyzer($run))->handle();
        $run->refresh();
        foreach ($run->toBrief()['steps'] as $s) {
            $this->line(str_pad($s['label'], 20) . ' ' . str_pad($s['state'], 8) . ' ' . ($s['note'] ?? ''));
        }
        if ($run->status !== SeoRun::DONE) {
            $this->error($run->error ?: 'The check did not finish (status ' . $run->status . ').');

            return self::FAILURE;
        }
        $this->info('Score ' . $run->score . '/100.');

        return self::SUCCESS;
    }
}
