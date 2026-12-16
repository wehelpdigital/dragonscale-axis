<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachSetting;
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

    protected OutreachSetting $settings;

    /**
     * Only this mailbox's emails count ('main' or 'c{companyId}'), for the per-mailbox daily
     * limit, slow start and gap; null = every email of the account.
     */
    protected ?string $mailbox;

    public function __construct(OutreachSetting $settings, ?string $mailbox = null)
    {
        $this->settings = $settings;
        $this->mailbox = $mailbox;
    }

    /**
     * May the campaign send at this moment?
     *
     * Checks in order, first failure wins: master switch, sending day, business
     * hours, daily cap, per-send throttle.
     *
     * @return array ['allowed'=>bool,'reason'=>string,'sentToday'=>int,'cap'=>int,'nextEligibleAt'=>?Carbon]
     */
    public function evaluateWindow(?Carbon $now = null): array
    {
        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');

        $cap = $this->settings->effectiveDailyCap();
        $sentToday = $this->sentToday($now);

        if (!$this->settings->outreachEnabled) {
            // No nextEligibleAt: only a human flipping the switch changes this.
            return $this->windowResult(false, self::REASON_DISABLED, $sentToday, $cap, null);
        }

        $sendDays = $this->settings->sendDaysArray();
        if (!in_array((int) $now->isoWeekday(), $sendDays, true)) {
            return $this->windowResult(false, self::REASON_NOT_SENDING_DAY, $sentToday, $cap, $this->nextWindowOpening($now));
        }

        // sendWindowStart / sendWindowEnd are MySQL TIME columns and reach us as raw
        // 'HH:MM:SS' strings, never Carbon. Compare seconds-of-day so only the clock
        // time matters and the calendar date never enters into it.
        $nowSeconds = $now->hour * 3600 + $now->minute * 60 + $now->second;
        $startSeconds = $this->timeOfDaySeconds($this->settings->sendWindowStart, 8 * 3600 + 30 * 60);
        $endSeconds = $this->timeOfDaySeconds($this->settings->sendWindowEnd, 17 * 3600);

        if ($nowSeconds < $startSeconds || $nowSeconds > $endSeconds) {
            return $this->windowResult(false, self::REASON_OUTSIDE_HOURS, $sentToday, $cap, $this->nextWindowOpening($now));
        }

        if ($sentToday >= $cap) {
            // Today is spent; the next chance is the next sending day's opening.
            return $this->windowResult(false, self::REASON_CAP_REACHED, $sentToday, $cap, $this->nextWindowOpening($now));
        }

        $throttledUntil = $this->throttledUntil();
        if ($throttledUntil !== null && $now->lessThan($throttledUntil)) {
            return $this->windowResult(false, self::REASON_THROTTLED, $sentToday, $cap, $throttledUntil);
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

    // ==================== INTERNALS ====================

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
    private function throttledUntil(): ?Carbon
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
     * a non-sending day, and a cap that is already spent.
     */
    private function nextWindowOpening(Carbon $now): ?Carbon
    {
        $sendDays = $this->settings->sendDaysArray();

        if (empty($sendDays)) {
            return null;
        }

        $startSeconds = $this->timeOfDaySeconds($this->settings->sendWindowStart, 8 * 3600 + 30 * 60);

        for ($offset = 0; $offset <= 7; $offset++) {
            $candidate = $now->copy()->addDays($offset)->startOfDay()->addSeconds($startSeconds);

            if (!in_array((int) $candidate->isoWeekday(), $sendDays, true)) {
                continue;
            }

            if ($candidate->greaterThan($now)) {
                return $candidate;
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
