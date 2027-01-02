<?php

namespace App\Modules\Crm\Console\Commands;

use App\Modules\Crm\Services\Crm;
use App\Modules\Crm\Services\CrmCollector;
use Illuminate\Console\Command;

/** CRM: brings Lead Finder's live emails into the CRM (every 5 minutes; CrmCollector). */
class CrmCollectCommand extends Command
{
    protected $signature = 'crm:collect {--seconds=45 : How long to read at most}';

    protected $description = 'CRM: bring in everyone Lead Finder emailed whose address is live (replied, opened, not bounced), tagged by company and as a Lead';

    public function handle(): int
    {
        if (! Crm::installed()) {
            $this->line('The CRM\'s tables are not there yet (php artisan migrate).');

            return self::SUCCESS;
        }
        if (! Crm::settings()['collect']) {
            $this->line('Switched off in CRM > Settings.');

            return self::SUCCESS;
        }
        $r = (new CrmCollector())->run(max(5, min(240, (int) $this->option('seconds'))));
        $this->line('Looked at ' . $r['looked'] . ' addresses: ' . $r['added'] . ' added, ' . $r['updated'] . ' brought up to date' . ($r['done'] ? '.' : ' (more next time).'));

        return self::SUCCESS;
    }
}
