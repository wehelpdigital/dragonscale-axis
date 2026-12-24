<?php

namespace App\Modules\OutreachEngine\Console\Commands;

use App\Modules\OutreachEngine\Models\OutreachSenderHealth;
use App\Modules\OutreachEngine\Services\Health\DmarcReader;
use App\Modules\OutreachEngine\Services\Health\InboxTests;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lead Finder > Flows > Sender health (2026-12-24): every ten minutes, per account,
 *  - looks for the copies of the inbox tests still waiting, and sends the tests that are due
 *    (each mailbox's real first email to the owner's own test inboxes, a few times a week);
 *  - reads the DMARC reports that came in before they were read (8 a run, last 30 days);
 *  - reads each mailbox's health again once an hour (sooner when one of its tests finished), which
 *    slows down or pauses its flows when it falls (SenderHealth).
 */
class SenderHealthCommand extends Command
{
    protected $signature = 'outreach:sender-health
                            {--user= : Only this usersId (default: every user with saved settings)}
                            {--force : Read everything again now (blocklists, DNS, the spam score too)}';

    protected $description = 'Sender health: inbox tests, DMARC reports and each mailbox\'s score';

    /** A mailbox's health is read again after this long, or at once when one of its tests finished. */
    const EVERY_MINUTES = 60;

    public function handle(SettingsResolver $resolver)
    {
        if (!OutreachSenderHealth::tableExists()) {
            $this->warn('The Sender health tables are not there yet (run the migrations).');

            return Command::SUCCESS;
        }

        $option = trim((string) $this->option('user'));
        $userIds = $option === '' ? $resolver->configuredUserIds() : [(int) $option];

        foreach (array_filter($userIds) as $userId) {
            try {
                $this->forUser($resolver, $userId);
            } catch (\Throwable $e) {
                Log::error('[OutreachEngine] outreach:sender-health for user #' . $userId . ' failed: ' . $e->getMessage());
                $this->error('User #' . $userId . ': ' . $e->getMessage());
            }
        }

        return Command::SUCCESS;
    }

    protected function forUser(SettingsResolver $resolver, int $userId): void
    {
        try {
            $settings = $resolver->requireForUser($userId);
        } catch (OutreachException $e) {
            $this->line('User #' . $userId . ': ' . $e->getMessage());

            return;
        }

        $force = (bool) $this->option('force');
        $mailboxes = new Mailboxes($settings);
        $tests = new InboxTests($settings);

        $finished = $tests->finishWaiting();
        $started = $tests->startDue($mailboxes);

        foreach ($mailboxes->all() as $mailbox) {
            if ($mailbox->imapReady()) {
                try {
                    DmarcReader::backfill($mailbox);
                } catch (\Throwable $e) {
                    Log::warning('[OutreachEngine] DMARC reports of ' . $mailbox->label() . ' could not be read: ' . $e->getMessage());
                }
            }
        }

        $health = new SenderHealth($settings);
        $read = 0;

        foreach ($mailboxes->all() as $key => $mailbox) {
            if ($mailbox->address() === '') {
                continue;
            }

            $last = OutreachSenderHealth::query()->active()->forUser($userId)->where('mailbox', $key)
                ->orderByDesc('day')->value('checkedAt');
            $stale = !$last || Carbon::parse($last)->lt(Carbon::now('Asia/Manila')->subMinutes(self::EVERY_MINUTES));

            if ($force || $stale || in_array($key, $finished, true)) {
                try {
                    $row = $health->refresh($mailbox, $force);
                    $read++;
                    $this->line('User #' . $userId . ' ' . $mailbox->label() . ': ' . ($row->score === null ? 'not enough to go on yet' : $row->score . '/100')
                        . ($row->action !== 'none' ? ' (' . SenderHealth::actionLabel($row->action) . ')' : '') . '.');
                } catch (\Throwable $e) {
                    Log::error('[OutreachEngine] Sender health of ' . $mailbox->label() . ' failed: ' . $e->getMessage());
                    $this->error('User #' . $userId . ' ' . $mailbox->label() . ': ' . $e->getMessage());
                }
            }
        }

        if ($started || $finished || $read) {
            $this->info('User #' . $userId . ': ' . count($started) . ' inbox test(s) sent, ' . count($finished) . ' finished, ' . $read . ' mailbox(es) read.');
        }
    }
}
