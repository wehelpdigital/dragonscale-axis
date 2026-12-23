<?php

namespace App\Modules\SeoManager\Console\Commands;

use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\AutoApprove;
use App\Modules\SeoManager\Services\IndexWatch;
use App\Modules\SeoManager\Services\PictureMend;
use App\Modules\SeoManager\Services\Desktop\AutoAnalyze;
use App\Modules\SeoManager\Services\Accounts\AccountWork;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Desktop\SitemapPing;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\UbResearch;
use App\Modules\SeoManager\Services\Ubersuggest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Every minute: run the queued site checks (two at most, about four minutes) and fail stuck ones,
 * ask Ubersuggest for the waiting look-ups, move the automatic Ubersuggest researches on (analyze
 * the finished ones, start the next one that is due), and the action plan (write the plans whose
 * data is in, look at the things marked done that are due, record what the done batches changed),
 * the automatic analyses on their days, the sitemaps of changed sites sent to Google again, and
 * the desktop app's runs it stopped telling about closed, and the batches it finished marked done; the
 * autopilot's own Approve (the AI's titles and descriptions on the pages DS AXIS keeps), the broken pictures it
 * mends on anee.io's pages (PictureMend), and the pages it asks Google about (IndexWatch: is what DS AXIS put up on Google yet, are the busiest pages still there).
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
        foreach (['analyses begun' => fn () => AutoAnalyze::work(), 'sitemap(s) sent to Google' => fn () => SitemapPing::work(), 'desktop run(s) closed' => fn () => DesktopApp::ready() ? DesktopApp::expire() : 0,
            'finished batch(es) marked done' => fn () => DesktopApp::closeFinished(),
            'thing(s) done in the accounts' => fn () => AccountWork::work(),
            'title(s) and description(s) put on their pages by the autopilot' => fn () => AutoApprove::work(),
            'page(s) whose broken pictures the autopilot mended' => fn () => PictureMend::work(),
            'page(s) asked of Google' => fn () => IndexWatch::work()] as $what => $do) {
            try {
                if ($k = $do()) {
                    $this->info($k . ' ' . $what . '.');
                }
            } catch (\Throwable $e) {
                Log::error('SEO work failed', ['step' => $what, 'error' => $e->getMessage()]);
            }
        }
        $p = Plans::work();
        if ($p['plans'] || $p['added'] || $p['looked'] || $p['archived'] || $p['recorded']) {
            $this->info($p['plans'] . ' action plan(s) written, ' . $p['added'] . ' new thing(s) put in, ' . $p['looked'] . ' done thing(s) looked at, ' . $p['archived'] . ' finished batch(es) archived, ' . $p['recorded'] . ' batch result(s) recorded.');
        }

        return self::SUCCESS;
    }
}
