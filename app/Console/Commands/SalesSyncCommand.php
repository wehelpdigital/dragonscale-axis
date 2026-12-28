<?php

namespace App\Console\Commands;

use App\Services\Sales\SalesLedger;
use Illuminate\Console\Command;

/**
 * Sales & Orders, every five minutes (App\Console\Kernel): every business's sales
 * that changed since the last read are written into the ledger (sales_orders).
 * --full reads every sale again; --source reads one (lemonjuice, anee, touristguide,
 * salpakan_web, salpakan_app, store).
 *
 *   php artisan sales:sync [--full] [--source=anee]
 */
class SalesSyncCommand extends Command
{
    protected $signature = 'sales:sync {--full : Read every sale again, not only what changed} {--source= : Only this source}';

    protected $description = 'Sales & Orders: read every business\'s sales into the one ledger';

    public function handle(): int
    {
        if (! SalesLedger::installed()) {
            $this->warn('The Sales & Orders tables are not installed (php artisan migrate).');

            return self::SUCCESS;
        }
        $only = $this->option('source') ?: null;
        if ($only !== null && ! array_key_exists($only, SalesLedger::SOURCES)) {
            $this->error('No such source. One of: '.implode(', ', array_keys(SalesLedger::SOURCES)).'.');

            return self::FAILURE;
        }
        foreach (SalesLedger::sync($only, (bool) $this->option('full')) as $key => $r) {
            $r['ok'] ? $this->info($key.': '.$r['rows'].' read'.($r['message'] ? ' ('.$r['message'].')' : '').'.') : $this->warn($key.': '.$r['message']);
        }

        return self::SUCCESS;
    }
}
