<?php

namespace App\Console\Commands;

use App\Services\MailFlows\MailFlowEngine;
use Illuminate\Console\Command;

/**
 * Email flows (TouristGuide.ph, Salpakan Generals): new people go into the switched-on flows
 * and everyone whose next step is due moves on (App\Services\MailFlows\MailFlowEngine).
 */
class MailFlowsRun extends Command
{
    protected $signature = 'mailflows:run';

    protected $description = 'Email flows: put new people in and send the emails that are due';

    public function handle(): int
    {
        $r = (new MailFlowEngine())->run();
        $this->line('Email flows: ' . $r['enrolled'] . ' went in, ' . $r['moved'] . ' moved, ' . $r['sent'] . ' sent, ' . $r['failed'] . ' failed.');

        return self::SUCCESS;
    }
}
