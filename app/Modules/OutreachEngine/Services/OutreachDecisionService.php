<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Flows\SendTime;
use App\Modules\OutreachEngine\Services\Health\SenderHealth;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The cron brain: may we send right now?
 *
 * outreach:process-queue runs every minute and asks this class before it touches
 * SMTP; which email goes is the flows' business (FlowSender). Nothing here sends,
 * writes or throws - it only reads settings and counts rows, which keeps the guard
 * rails cheap to run and easy to unit test.
 *
 * evaluateWindow() returns the FIRST failing check in a fixed order and the reason
 * string is shown to the admin verbatim on the dashboard, so neither the order nor
 * the wording may drift.
 */
class OutreachDecisionService
{
    // Verbatim dashboard reasons - see the class docblock before editing.
    const REASON_READY = 'Ready to send';
    const REASON_DISABLED = 'Outreach is disabled';
    const REASON_NOT_SENDING_DAY = 'Not a sending day';
    const REASON_OUTSIDE_HOURS = 'Outside business hours';
    const REASON_CAP_REACHED = 'Daily cap reached';
    const REASON_THROTTLED = 'Throttled';
    // Sender health paused this mailbox (2026-12-24): first emails and follow-ups wait, replies still go.
    const REASON_HEALTH_PAUSED = 'Paused by Sender health';

    protected OutreachSetting $settings;

    /**
     * Only this mailbox's emails count ('main' or 'c{companyId}'), for the per-mailbox daily
     * limit, slow start and gap; null = every email of the account.
     */
    protected ?string $mailbox;

    protected ?SendTime $sendTime = null;

    /** The flows' "next email" times play the replies on through a pause (NextSend). */
    protected bool $ignorePause = false;

    public function __construct(OutreachSetting $settings, ?string $mailbox = null)
    {
        $this->settings = $settings;
        $this->mailbox = $mailbox;
    }

    /**
     * May the campaign send at this moment?
     *
     * Checks in order, first failure wins: master switch, sending day, business
     * hours, daily cap, per-send throttle, Sender health's pause.
     *
     * The hours are the sending hours of Settings > Sending, plus the reading times when a
     * switched-on flow sends at reading times (2026-12-17): FlowSender then lets each email
     * go only in its own time (SendTime::waitUntil).
     *
     * @return array ['allowed'=>bool,'reason'=>string,'sentToday'=>int,'cap'=>int,'nextEligibleAt'=>?Carbon]
     */
    public function evaluateWindow(?Carbon $now = null): array
    {
        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');

        return $this->decide($now, $this->sentToday($now), $this->throttledUntil(), $this->dailyCap($now));
    }

    /**
     * The day's limit: the slow start's (effectiveDailyCap), with Sender health's slow-down on a
     * mailbox (3/4 or half of it, 2026-12-24). A pause keeps the limit: decide() says "paused" itself.
     */
    public function dailyCap(?Carbon $on = null): int
    {
        $cap = $this->settings->effectiveDailyCap($on);

        return $this->mailbox === null ? $cap : SenderHealth::cap((int) $this->settings->usersId, $this->mailbox, $cap, true);
    }

    /** Play the replies on through a Sender health pause (NextSend: they still go). */
    public function ignorePause(bool $ignore = true): self
    {
        $this->ignorePause = $ignore;

        return $this;
    }

    /** Sender health paused this mailbox (only replies go). */
    public function healthPaused(): bool
    {
        return $this->mailbox !== null && SenderHealth::limitFor((int) $this->settings->usersId, $this->mailbox)['action'] === 'pause';
    }

    /**
     * The same checks for any moment, with that day's count, the end of the gap since the last
     * email and the day's limit given instead of read: evaluateWindow() asks it for now, and
     * the flows' "next email" times (NextSend, 2026-12-18) for the coming minutes and days, as
     * they play the queue forward. One set of rules, so the two never tell different stories.
     *
     * @return array ['allowed'=>bool,'reason'=>string,'sentToday'=>int,'cap'=>int,'nextEligibleAt'=>?Carbon]
     */
    public function decide(Carbon $now, int $sentToday, ?Carbon $throttledUntil, int $cap): array
    {
        $now = $now->copy()->timezone('Asia/Manila');

        if (!$this->settings->outreachEnabled) {
            // No nextEligibleAt: only a human flipping the switch changes this.
            return $this->windowResult(false, self::REASON_DISABLED, $sentToday, $cap, null);
        }

        $sendDays = $this->settings->sendDaysArray();
        if (!in_array((int) $now->isoWeekday(), $sendDays, true)) {
            return $this->windowResult(false, self::REASON_NOT_SENDING_DAY, $sentToday, $cap, $this->nextWindowOpening($now));
        }

        if (!$this->inHours($now) && !$this->inReadingTime($now)) {
            return $this->windowResult(false, self::REASON_OUTSIDE_HOURS, $sentToday, $cap, $this->nextWindowOpening($now));
        }

        if ($sentToday >= $cap) {
            // Today is spent; the next chance is the next sending day's opening.
            return $this->windowResult(false, self::REASON_CAP_REACHED, $sentToday, $cap, $this->nextWindowOpening($now));
        }

        if ($throttledUntil !== null && $now->lessThan($throttledUntil)) {
            return $this->windowResult(false, self::REASON_THROTTLED, $sentToday, $cap, $throttledUntil);
        }

        // Last, so it only shows when everything else would let an email go: process-queue then
        // sends the replies only (no time: it ends when the score is up again or the owner lifts it).
        if (!$this->ignorePause && $this->healthPaused()) {
            return $this->windowResult(false, self::REASON_HEALTH_PAUSED, $sentToday, $cap, null);
        }

        return $this->windowResult(true, self::REASON_READY, $sentToday, $cap, null);
    }

    /**
     * Every switched-on template in sendOrder (what "From my templates" builds a flow
     * from, and what the spam check falls back to when no flow has an Email 1 to test).
     *
     * @return Collection<int, OutreachEmailTemplate>
     */
    public function sequence(): Collection
    {
        $userId = (int) $this->settings->usersId;

        if ($userId <= 0) {
            return collect();
        }

        return OutreachEmailTemplate::query()
            ->active()
            ->forUser($userId)
            ->enabled()
            ->ordered()
            ->get()
            ->values();
    }

    /**
     * Emails this user actually sent today, Asia/Manila. The daily cap counts these.
     */
    public function sentToday(?Carbon $now = null): int
    {
        $userId = (int) $this->settings->usersId;

        if ($userId <= 0) {
            return 0;
        }

        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');

        return OutreachEmailLog::query()
            ->active()
            ->forUser($userId)
            ->sent()
            ->when($this->mailbox !== null, function ($query) {
                $query->where('mailbox', $this->mailbox);
            })
            ->whereDate('sentAt', $now->toDateString())
            ->count();
    }

    /**
     * Inside the sending hours of Settings > Sending, on a sending day (the reading times
     * left out): replies and "any time in sending hours" flows send only then.
     */
    public function inSendingHours(?Carbon $now = null): bool
    {
        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');

        return in_array((int) $now->isoWeekday(), $this->settings->sendDaysArray(), true) && $this->inHours($now);
    }

    /** When the sending hours of Settings > Sending next open (the reading times left out). */
    public function nextSendingHours(?Carbon $now = null): ?Carbon
    {
        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');

        return $this->nextOpening($now, [intdiv($this->timeOfDaySeconds($this->settings->sendWindowStart, 8 * 3600 + 30 * 60), 60)]);
    }

    // ==================== INTERNALS ====================

    /** The clock is inside the sending window (the day not checked). */
    private function inHours(Carbon $now): bool
    {
        // sendWindowStart / sendWindowEnd are MySQL TIME columns and reach us as raw
        // 'HH:MM:SS' strings, never Carbon. Compare seconds-of-day so only the clock
        // time matters and the calendar date never enters into it.
        $nowSeconds = $now->hour * 3600 + $now->minute * 60 + $now->second;
        $startSeconds = $this->timeOfDaySeconds($this->settings->sendWindowStart, 8 * 3600 + 30 * 60);
        $endSeconds = $this->timeOfDaySeconds($this->settings->sendWindowEnd, 17 * 3600);

        return $nowSeconds >= $startSeconds && $nowSeconds <= $endSeconds;
    }

    /** Inside a reading time, when a switched-on flow sends at reading times. */
    private function inReadingTime(Carbon $now): bool
    {
        $minute = SendTime::minuteOfDay($now);

        foreach ($this->sendTime()->spans() as [$start, $end]) {
            if ($minute >= $start && $minute < $end) {
                return true;
            }
        }

        return false;
    }

    private function sendTime(): SendTime
    {
        return $this->sendTime ??= new SendTime($this->settings);
    }

    /**
     * Shape one evaluateWindow() answer.
     */
    private function windowResult(bool $allowed, string $reason, int $sentToday, int $cap, ?Carbon $nextEligibleAt): array
    {
        return [
            'allowed' => $allowed,
            'reason' => $reason,
            'sentToday' => $sentToday,
            'cap' => $cap,
            'nextEligibleAt' => $nextEligibleAt,
        ];
    }

    /**
     * When the throttle after the last send expires, or null when nothing was sent yet.
     *
     * The gap is derived from the last log id rather than stored anywhere: the same
     * id always yields the same delay, so two cron ticks a second apart agree, yet
     * the interval still varies from send to send.
     */
    public function throttledUntil(): ?Carbon
    {
        $userId = (int) $this->settings->usersId;

        if ($userId <= 0) {
            return null;
        }

        $lastSent = OutreachEmailLog::query()
            ->active()
            ->forUser($userId)
            ->sent()
            ->when($this->mailbox !== null, function ($query) {
                $query->where('mailbox', $this->mailbox);
            })
            ->whereNotNull('sentAt')
            ->orderByDesc('sentAt')
            ->orderByDesc('id')
            ->first();

        if (!$lastSent || empty($lastSent->sentAt)) {
            return null;
        }

        $min = max(0, (int) $this->settings->minDelayMinutes);
        $max = max($min, (int) $this->settings->maxDelayMinutes);
        $spread = max(1, $max - $min + 1);
        $delay = $min + ((int) $lastSent->id % $spread);

        return Carbon::parse($lastSent->sentAt)->timezone('Asia/Manila')->addMinutes($delay);
    }

    /**
     * The next moment the window opens, searching today plus the coming week.
     *
     * Covers every "come back later" case: before today's start, after today's end,
     * a non-sending day, and a cap that is already spent. The reading times count as
     * openings too when a switched-on flow sends at reading times.
     */
    private function nextWindowOpening(Carbon $now): ?Carbon
    {
        $starts = [intdiv($this->timeOfDaySeconds($this->settings->sendWindowStart, 8 * 3600 + 30 * 60), 60)];

        foreach ($this->sendTime()->spans() as [$start, $end]) {
            $starts[] = $start;
        }

        return $this->nextOpening($now, $starts);
    }

    /**
     * The first of these clock times (minutes past midnight) after now, on a sending day,
     * searching today plus the coming week.
     *
     * @param  int[]  $starts
     */
    private function nextOpening(Carbon $now, array $starts): ?Carbon
    {
        $sendDays = $this->settings->sendDaysArray();

        if (empty($sendDays)) {
            return null;
        }

        sort($starts);

        for ($offset = 0; $offset <= 7; $offset++) {
            $day = $now->copy()->addDays($offset)->startOfDay();

            if (!in_array((int) $day->isoWeekday(), $sendDays, true)) {
                continue;
            }

            foreach ($starts as $minutes) {
                $candidate = $day->copy()->addMinutes($minutes);

                if ($candidate->greaterThan($now)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * A raw 'HH:MM:SS' TIME column as seconds past midnight.
     *
     * @param  mixed  $raw
     */
    private function timeOfDaySeconds($raw, int $fallback): int
    {
        $raw = trim((string) $raw);

        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $raw, $matches)) {
            $hours = min(23, (int) $matches[1]);
            $minutes = min(59, (int) $matches[2]);
            $seconds = isset($matches[3]) ? min(59, (int) $matches[3]) : 0;

            return $hours * 3600 + $minutes * 60 + $seconds;
        }

        return $fallback;
    }

    /**
     * Must a first email go only to an address that passed the email check?
     *
     * Both switches have to be on. requireVerifiedEmail alone would block every
     * send on an account that never turned verification on in the first place,
     * which would look like the queue silently doing nothing.
     */
    public function requiresVerifiedEmail(): bool
    {
        return (bool) ($this->settings->verificationEnabled ?? true)
            && (bool) ($this->settings->requireVerifiedEmail ?? true);
    }
}
