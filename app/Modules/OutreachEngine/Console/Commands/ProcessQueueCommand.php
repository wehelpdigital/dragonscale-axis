<?php

namespace App\Modules\OutreachEngine\Console\Commands;

use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Services\Flows\FlowSender;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The send loop: at most ONE email per mailbox, per invocation - the next email a flow
 * has ready (Lead Finder > Flows; FlowSender picks it: replies, then follow-ups, then
 * first emails). Flows are the only thing that sends. Each company's own mailbox is
 * paced on its own (its daily limit, slow start and gap); sending days, hours and the
 * on/off switch are the account's.
 *
 * Cron runs this every minute and the decision service decides whether this particular
 * minute may send at all - kill switch, sending day, business hours, daily cap, then a
 * randomised gap since the last send. Sending one at a time is the point: a batch of
 * twenty identical messages leaving in the same second is exactly the pattern that gets
 * a young domain filed as spam.
 */
class ProcessQueueCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'outreach:process-queue
                            {--user= : Only this usersId (default: every user with saved settings)}
                            {--dry-run : Decide and render, but send nothing and write nothing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send the next scheduled outreach email (one per account per run)';

    /**
     * Execute the console command.
     */
    public function handle(SettingsResolver $resolver)
    {
        try {
            $dryRun = (bool) $this->option('dry-run');

            if ($dryRun) {
                $this->warn('Dry run: no email will be sent and nothing will be written.');
            }

            $userIds = $this->targetUserIds($resolver);

            if (empty($userIds)) {
                $this->warn('No user has saved Lead Finder settings yet - nothing to send.');

                return Command::SUCCESS;
            }

            $sent = 0;

            foreach ($userIds as $userId) {
                if ($this->processUser($resolver, $userId, $dryRun)) {
                    $sent++;
                }
            }

            $this->info($dryRun
                ? 'Dry run finished: ' . $sent . ' account(s) would have sent an email.'
                : 'Send run finished: ' . $sent . ' email(s) sent.');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] outreach:process-queue failed: ' . $e->getMessage());
            $this->error('Send run failed: ' . $e->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * Run the decision flow for one account and, if everything says yes, send one email
     * from each of its mailboxes (the main one, and each company's own).
     *
     * @return bool True when an email went out (or would have, on a dry run).
     */
    protected function processUser(SettingsResolver $resolver, int $userId, bool $dryRun): bool
    {
        try {
            $settings = $resolver->requireForUser($userId);
        } catch (OutreachException $e) {
            $this->warn('User #' . $userId . ': ' . $e->getMessage());

            return false;
        }

        // Flows are the only thing that sends; the old Email Flow became the flow "Email Flow".
        if (!OutreachFlow::anyOn($userId)) {
            if (!$settings->outreachEnabled) {
                $this->line('User #' . $userId . ': ' . OutreachDecisionService::REASON_DISABLED . '.');
            } else {
                // A configuration state, not a crash: say so plainly and let the run finish clean.
                $this->warn('User #' . $userId . ': no flow is switched on. Open Lead Finder > Flows and switch one on.');
            }

            return false;
        }

        $mailboxes = new Mailboxes($settings);
        $sender = new FlowSender($settings);
        $sentAny = false;

        // Each mailbox has its own daily limit, slow start and gap between emails: one
        // email per mailbox per minute at most, never a burst.
        foreach ($mailboxes->all() as $key => $mailbox) {
            $label = 'User #' . $userId . ($mailbox->isMain() ? '' : ' (' . $mailbox->label() . ')');
            $decision = new OutreachDecisionService($mailbox->settings, $key);

            // 1. May this mailbox send right now?
            $window = $decision->evaluateWindow();
            $repliesOnly = false;

            if (!$window['allowed'] && $window['reason'] === OutreachDecisionService::REASON_HEALTH_PAUSED) {
                // Sender health paused it (2026-12-24): people who wrote still get their answer.
                $repliesOnly = true;
                $this->line($label . ': ' . $window['reason'] . ' - only replies to people who wrote go out.');
            } elseif (!$window['allowed']) {
                $next = $window['nextEligibleAt'] instanceof Carbon
                    ? ' Next chance: ' . $window['nextEligibleAt']->format('Y-m-d H:i') . '.'
                    : '';

                $this->line($label . ': ' . $window['reason'] . ' (' . $window['sentToday'] . '/' . $window['cap'] . ' sent today).' . $next);

                if (!$settings->outreachEnabled) {
                    return false;   // the switch is for the whole account: no need to ask again
                }

                continue;
            }

            // 2. What is next from this mailbox: replies to people who answered first, then
            //    follow-ups, then first emails.
            $result = $sender->sendNext($dryRun, $key, $repliesOnly);

            if ($result === null) {
                $this->line($label . ($repliesOnly ? ': no reply is due right now.' : ': window is open but nobody is due an email right now.'));

                continue;
            }

            if ($result['sent']) {
                $sentAny = true;
                $this->info($label . ': ' . $result['message']);

                if (!$dryRun) {
                    $after = $decision->evaluateWindow();
                    if ($after['nextEligibleAt'] instanceof Carbon) {
                        $this->line('  Next send no earlier than ' . $after['nextEligibleAt']->format('Y-m-d H:i') . '.');
                    }
                }
            } else {
                $this->warn($label . ': ' . $result['message']);
            }
        }

        return $sentAny;
    }

    /**
     * Which accounts this run covers: the one named by --user, or everyone holding an
     * active settings row. Each account gets its own single send - the caps, windows and
     * throttles they are paced by are per account.
     *
     * @return int[]
     */
    protected function targetUserIds(SettingsResolver $resolver): array
    {
        $option = trim((string) $this->option('user'));

        if ($option === '') {
            return $resolver->configuredUserIds();
        }

        $userId = (int) $option;

        if ($userId <= 0) {
            $this->error('--user expects a numeric user id.');

            return [];
        }

        return [$userId];
    }
}
