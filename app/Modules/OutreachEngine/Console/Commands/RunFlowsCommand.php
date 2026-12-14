<?php

namespace App\Modules\OutreachEngine\Console\Commands;

use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Services\Flows\FlowEngine;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lead Finder > AI Flows: moves every lead in a switched-on flow along (waits end, replies
 * are sorted by the AI, AI replies are written, marks and notices are made) and lets new
 * leads in. It sends nothing: emails are drafts that outreach:process-queue sends inside
 * the account's caps and hours.
 */
class RunFlowsCommand extends Command
{
    protected $signature = 'outreach:flows
                            {--user= : Only this usersId (default: every account with a flow switched on)}
                            {--seconds=50 : Stop starting new work after this many seconds}';

    protected $description = 'Move leads through the AI flows (no sending; the send loop sends)';

    public function handle(SettingsResolver $resolver)
    {
        try {
            if (!OutreachFlow::tablesExist()) {
                $this->warn('The AI flow tables are not there yet (run the migrations).');

                return Command::SUCCESS;
            }

            $seconds = max(5, min(600, (int) $this->option('seconds')));
            $started = microtime(true);
            $option = trim((string) $this->option('user'));

            $userIds = $option !== ''
                ? [(int) $option]
                : OutreachFlow::query()->active()->on()->distinct()->orderBy('usersId')->pluck('usersId')->map(function ($id) {
                    return (int) $id;
                })->all();

            if (empty($userIds)) {
                $this->line('No AI flow is switched on.');

                return Command::SUCCESS;
            }

            foreach ($userIds as $userId) {
                $left = (int) ($seconds - (microtime(true) - $started));

                if ($left <= 1) {
                    break;
                }

                $settings = $resolver->forUser($userId);

                if (!$settings->exists) {
                    $this->warn('User #' . $userId . ': Lead Finder settings are not saved yet.');
                    continue;
                }

                $stats = (new FlowEngine($settings))->tick($left);
                $this->line('User #' . $userId . ': ' . $stats['advanced'] . ' lead(s) moved, ' . $stats['entered'] . ' new lead(s) let in.');
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] outreach:flows failed: ' . $e->getMessage());
            $this->error('Flow run failed: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }
}
