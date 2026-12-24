<?php

namespace App\Modules\OutreachEngine\Services\Health;

use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SeedCheckService;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Inbox placement tests by themselves (Sender health, 2026-12-24): each set-up mailbox sends its
 * real first email (its switched-on flow's Email 1) to the owner's own test inboxes a few times a
 * week (testsPerWeek, 2 by default), on a sending day, in the sending hours, at an hour picked for
 * that day, and the copies are looked for a few minutes later. Exactly the Flows tab's spam check
 * (SeedCheckService): it only looks, nothing is opened, moved or answered.
 */
class InboxTests
{
    protected OutreachSetting $base;

    protected int $userId;

    protected SeedCheckService $seeds;

    public function __construct(OutreachSetting $base, ?SeedCheckService $seeds = null)
    {
        $this->base = $base;
        $this->userId = (int) $base->usersId;
        $this->seeds = $seeds ?? app(SeedCheckService::class);
    }

    /**
     * Look again for the copies of every check still waiting (any mailbox). Returns the mailbox
     * keys whose check finished, so their health is read again.
     *
     * @return string[]
     */
    public function finishWaiting(): array
    {
        $done = [];

        $waiting = OutreachSeedTest::query()->active()->forUser($this->userId)->where('status', OutreachSeedTest::STATUS_CHECKING)
            ->where('sentAt', '<=', Carbon::now('Asia/Manila')->subMinute())->orderBy('id')->limit(10)->get();

        foreach ($waiting as $test) {
            try {
                $test = $this->seeds->check($test, $this->base);
            } catch (\Throwable $e) {
                Log::warning('[OutreachEngine] Looking for test email copies (check #' . $test->id . ') failed: ' . $e->getMessage());
                continue;
            }

            if ($test->status !== OutreachSeedTest::STATUS_CHECKING) {
                $done[] = $test->mailbox ?: 'main';
            }
        }

        return array_values(array_unique($done));
    }

    /** Start the checks that are due. Returns the mailbox keys that sent one. */
    public function startDue(Mailboxes $mailboxes, ?Carbon $now = null): array
    {
        $now = $now ?: Carbon::now('Asia/Manila');
        $started = [];

        if (!$this->base->healthOptions()['autoTests'] || !$this->base->seedInboxList()) {
            return $started;
        }

        foreach ($mailboxes->all() as $key => $mailbox) {
            if ($this->due($mailbox, $now) !== null) {
                continue;
            }

            try {
                $this->start($mailbox, true);
                $started[] = $key;
            } catch (OutreachException $e) {
                // nothing to send from it yet: the next run looks again
            } catch (\Throwable $e) {
                Log::warning('[OutreachEngine] The inbox test of ' . $mailbox->label() . ' could not start: ' . $e->getMessage());
            }
        }

        return $started;
    }

    /**
     * Why a mailbox's next check is not due now (null: it is due). Its last check (by itself or by
     * hand) must be 7 / testsPerWeek days old, less six hours; then it goes on a sending day, in the
     * sending hours, from the hour picked for that day (the same hour all day, a different one each day).
     */
    public function due(Mailbox $mailbox, Carbon $now): ?string
    {
        if (!$mailbox->smtpReady() || $mailbox->address() === '') {
            return 'Its sending email (SMTP) is not set up.';
        }

        $last = $this->lastTest($mailbox);
        $every = 7 / $this->base->healthOptions()['testsPerWeek'];

        if ($last && $last->sentAt && Carbon::parse($last->sentAt)->gt($now->copy()->subHours(max(1, $every * 24 - 6)))) {
            return 'Next after ' . Carbon::parse($last->sentAt)->addHours((int) round(max(1, $every * 24 - 6)))->format('D, M j') . '.';
        }

        if (OutreachSeedTest::query()->active()->forUser($this->userId)->where('status', OutreachSeedTest::STATUS_CHECKING)
            ->where('mailbox', $mailbox->key)->exists()) {
            return 'A test is being checked now.';
        }

        $settings = $mailbox->settings;
        if (!in_array((int) $now->isoWeekday(), $settings->sendDaysArray(), true)) {
            return 'Next on a sending day.';
        }

        $decision = new OutreachDecisionService($settings);
        if (!$decision->inSendingHours($now)) {
            return 'Next in your sending hours.';
        }

        if ((int) $now->hour < $this->pickedHour($mailbox, $now)) {
            return 'Next today from ' . $now->copy()->setTime($this->pickedHour($mailbox, $now), 0)->format('g A') . '.';
        }

        return null;
    }

    /** Send a check from this mailbox now (Test now, or by itself). */
    public function start(Mailbox $mailbox, bool $auto = false): OutreachSeedTest
    {
        if (!$mailbox->smtpReady()) {
            throw new OutreachException('This mailbox cannot send yet: add its sending email (SMTP) in Mailbox > Settings.');
        }

        $email = (new SenderHealth($this->base))->flowEmails($mailbox, 1, true)[0] ?? null;

        if (!$email) {
            throw new OutreachException('No flow sends from this mailbox yet: write the first email of a flow that sends from it, and test again.');
        }

        return $this->seeds->start($mailbox->settings, $email['templateId'],
            ['subject' => $email['rawSubject'], 'body' => $email['rawBody'], 'templateId' => $email['templateId']], $mailbox->key, $auto);
    }

    public function lastTest(Mailbox $mailbox): ?OutreachSeedTest
    {
        return OutreachSeedTest::query()->active()->forUser($this->userId)
            ->where(function ($q) use ($mailbox) {
                $q->where('mailbox', $mailbox->key);
                if ($mailbox->isMain()) {
                    $q->orWhereNull('mailbox');
                }
            })
            ->orderByDesc('sentAt')->orderByDesc('id')->first();
    }

    /** The hour a day's check may start from: a different one each day, inside the sending hours. */
    protected function pickedHour(Mailbox $mailbox, Carbon $now): int
    {
        $start = (int) substr((string) ($mailbox->settings->sendWindowStart ?: '08:30:00'), 0, 2);
        $end = (int) substr((string) ($mailbox->settings->sendWindowEnd ?: '17:00:00'), 0, 2);
        $span = max(1, $end - $start - 1);

        return $start + (crc32($this->userId . ':' . $mailbox->key . ':' . $now->toDateString()) % $span);
    }
}
