<?php

namespace App\Console\Commands;

use App\Services\Meetly\MeetlyCallbacks;
use App\Services\Meetly\MeetlyPayments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Meetly's round, every minute (App\Console\Kernel): pending checkouts past
 * 72 hours are marked expired, PayPal orders a buyer approved but never came
 * back from are captured, and events Meetly did not take are sent again when
 * their retry is due (1 min, 5 min, 30 min, 2 h, 12 h).
 *
 *   php artisan meetly:run
 */
class MeetlyRunCommand extends Command
{
    protected $signature = 'meetly:run';

    protected $description = 'Meetly: expire unpaid checkouts, follow PayPal orders up, retry events to Meetly';

    public function handle(MeetlyPayments $payments, MeetlyCallbacks $callbacks): int
    {
        try {
            if (! Schema::hasTable('meetly_payments') || ! Schema::hasTable('meetly_events')) {
                $this->warn('The Meetly tables are not installed (php artisan migrate).');

                return self::SUCCESS;
            }
        } catch (\Throwable $e) {
            return self::SUCCESS;
        }

        try {
            $done = $payments->sweep();
            $this->info("Expired {$done['expired']}, PayPal paid {$done['paypal']}.");
        } catch (\Throwable $e) {
            report($e);
            $this->error('Payments round failed: '.$e->getMessage());
        }

        try {
            $sent = $callbacks->retryDue();
            $this->info("Events: delivered {$sent['delivered']}, waiting {$sent['waiting']}, failed {$sent['failed']}.");
        } catch (\Throwable $e) {
            report($e);
            $this->error('Event retries failed: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
