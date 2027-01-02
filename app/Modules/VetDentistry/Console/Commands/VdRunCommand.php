<?php

namespace App\Modules\VetDentistry\Console\Commands;

use App\Modules\VetDentistry\Services\VdWork;
use Illuminate\Console\Command;

/** Veterinary Dentistry's minute: every sub-module's worker (VdWork). */
class VdRunCommand extends Command
{
    protected $signature = 'vd:run {--only=* : Only these workers (support, classmarker, events, wordpress)}';

    protected $description = 'Veterinary Dentistry: read the support mailbox, write the AI drafts, and the other sub-modules\' work';

    public function handle(): int
    {
        $only = array_values(array_filter((array) $this->option('only')));
        foreach (VdWork::run(null, $only ?: null) as $key => $said) {
            $this->line($key . ': ' . ($said !== '' ? $said : 'nothing to do'));
        }

        return self::SUCCESS;
    }
}
