<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * The cron brain: may we send right now, and to whom?
 *
 * outreach:process-queue runs every minute and asks this class before it touches
 * SMTP. Nothing here sends, writes or throws - it only reads settings and counts
 * rows, which keeps the guard rails cheap to run and easy to unit test.
 *
 * evaluateWindow() returns the FIRST failing check in a fixed order and the reason
 * string is shown to the admin verbatim on the dashboard, so neither the order nor
 * the wording may drift.
 */
class OutreachDecisionService
{
    /**
     * Candidates inspected per status before giving up on finding an eligible lead.
     * Bounds the per-lead queries isLeadEligible() runs inside the loop.
     */
    const CANDIDATE_SCAN_LIMIT = 50;

    // Verbatim dashboard reasons - see the class docblock before editing.
    const REASON_READY = 'Ready to send';
    const REASON_DISABLED = 'Outreach is disabled';
    const REASON_NOT_SENDING_DAY = 'Not a sending day';
    const REASON_OUTSIDE_HOURS = 'Outside business hours';
    const REASON_CAP_REACHED = 'Daily cap reached';
    const REASON_THROTTLED = 'Throttled';

    protected OutreachSetting $settings;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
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
     * The next lead worth a first touch, or null when the list is exhausted.
     *
     * Leads already marked 'queued' go first - something has already decided they
     * are next - then the oldest uncontacted ones.
     */
    public function nextLead(): ?OutreachLead
    {
        $userId = (int) $this->settings->usersId;

        if ($userId <= 0) {
            return null;
        }

        foreach ([OutreachLead::OUTREACH_QUEUED, OutreachLead::OUTREACH_UNCONTACTED] as $status) {
            $candidates = $this->withoutFlowLeads(OutreachLead::query()
                ->active()
                ->forUser($userId)
                ->hasEmail()
                ->where('outreachStatus', $status))
                ->orderBy('id')
                ->limit(self::CANDIDATE_SCAN_LIMIT)
                ->get();

            foreach ($candidates as $lead) {
                if ($this->isLeadEligible($lead)['eligible']) {
                    return $lead;
                }
            }
        }

        return null;
    }

    /**
     * Per-lead guard rails - the last thing checked before a send.
     *
     * @return array ['eligible'=>bool,'reason'=>string]
     */
    public function isLeadEligible(OutreachLead $lead): array
    {
        if ($lead->delete_status !== 'active') {
            return ['eligible' => false, 'reason' => 'Lead has been deleted'];
        }

        if (empty($lead->email)) {
            return ['eligible' => false, 'reason' => 'Lead has no email address'];
        }

        if (!$lead->hasValidEmail()) {
            return ['eligible' => false, 'reason' => 'Lead email is not a valid address'];
        }

        // Syntax is not deliverability. When the account pays for verification and
        // asks for it to be respected, an address the verifier has not confirmed
        // must not be mailed - a bounce flips the lead to 'bounced' and spends
        // sender reputation that costs far more to rebuild than a check does.
        if ($this->requiresVerifiedEmail()) {
            if (!$lead->isEmailValid) {
                $verdict = trim((string) $lead->verificationResult);

                return [
                    'eligible' => false,
                    'reason' => $lead->verificationStatus === OutreachLead::VERIFY_VERIFIED
                        ? 'Verifier rejected this address' . ($verdict !== '' ? ' (' . $verdict . ')' : '')
                        : 'Address has not been verified yet',
                ];
            }
        }

        if (OutreachSuppression::blocks((int) $lead->usersId, (string) $lead->email)) {
            return ['eligible' => false, 'reason' => 'Address is on the do-not-email list'];
        }

        switch ($lead->outreachStatus) {
            case OutreachLead::OUTREACH_REPLIED:
                return ['eligible' => false, 'reason' => 'Lead already replied'];
            case OutreachLead::OUTREACH_UNSUBSCRIBED:
                return ['eligible' => false, 'reason' => 'Lead unsubscribed'];
            case OutreachLead::OUTREACH_BOUNCED:
                return ['eligible' => false, 'reason' => 'Lead address bounced'];
        }

        if (!in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED], true)) {
            return ['eligible' => false, 'reason' => 'Lead is not awaiting a first touch'];
        }

        // The status can lag behind reality if a previous run died between the send
        // and the status update, so the log is the authority on "already contacted".
        $alreadySent = OutreachEmailLog::query()
            ->active()
            ->forUser((int) $lead->usersId)
            ->where('leadId', $lead->id)
            ->sent()
            ->exists();

        if ($alreadySent) {
            return ['eligible' => false, 'reason' => 'Lead already received an email'];
        }

        // A lead an AI flow has taken (even a paused one) is the flow's, never the sequence's.
        if ($this->inAFlow($lead)) {
            return ['eligible' => false, 'reason' => 'Lead is in an AI flow'];
        }

        return ['eligible' => true, 'reason' => 'Eligible'];
    }

    /**
     * Leave out leads that are, or were, in an AI flow (Lead Finder > AI Flows): the flow
     * sends their emails, so the sequence must never also mail them.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    protected function withoutFlowLeads($query)
    {
        if (!OutreachFlow::tablesExist()) {
            return $query;
        }

        return $query->whereNotExists(function ($q) {
            $q->selectRaw('1')->from('outreach_flow_runs')->whereColumn('outreach_flow_runs.leadId', 'outreach_leads.id');
        });
    }

    protected function inAFlow(OutreachLead $lead): bool
    {
        return OutreachFlow::tablesExist()
            && OutreachFlowRun::query()->where('leadId', $lead->id)->exists();
    }

    /**
     * The email sequence: every switched-on template in sendOrder. The first is
     * Email 1; each one after it is a follow-up that waits its own waitDays after
     * the previous email, and only goes to people who have not replied.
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
     * What to send next: a follow-up that is due goes before a new first email, so
     * people already in the sequence hear back on time even on a busy day.
     *
     * @return array{type:string,lead:OutreachLead,template:OutreachEmailTemplate,step:int,thread:Collection}|null
     */
    public function nextAction(?Carbon $now = null): ?array
    {
        $sequence = $this->sequence();

        if ($sequence->isEmpty()) {
            return null;
        }

        $followUp = $this->nextFollowUp($sequence, $now);

        if ($followUp !== null) {
            return $followUp;
        }

        $lead = $this->nextLead();

        if (!$lead) {
            return null;
        }

        return [
            'type' => 'first',
            'lead' => $lead,
            'template' => $sequence->first(),
            'step' => 1,
            'thread' => collect(),
        ];
    }

    /**
     * The longest-waiting person whose next follow-up is due, or null.
     */
    public function nextFollowUp(?Collection $sequence = null, ?Carbon $now = null): ?array
    {
        $sequence = $sequence ?? $this->sequence();
        $userId = (int) $this->settings->usersId;

        if ($userId <= 0 || $sequence->count() < 2) {
            return null;
        }

        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');
        $minWait = (int) $sequence->slice(1)->map(function ($template) {
            return max(0, (int) $template->waitDays);
        })->min();

        $candidates = $this->withoutFlowLeads(OutreachLead::query()
            ->active()
            ->forUser($userId)
            ->hasEmail()
            ->where('outreachStatus', OutreachLead::OUTREACH_CONTACTED))
            ->whereNotNull('lastContactedAt')
            ->where('lastContactedAt', '<=', $now->copy()->subDays($minWait)->format('Y-m-d H:i:s'))
            ->orderBy('lastContactedAt')
            ->orderBy('id')
            ->limit(self::CANDIDATE_SCAN_LIMIT)
            ->get();

        foreach ($candidates as $lead) {
            $plan = $this->followUpPlan($lead, $sequence, $now);

            if ($plan !== null) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Where one contacted person stands: the follow-up that is due now, or null when
     * nothing is (still waiting, sequence finished, or no longer eligible).
     */
    public function followUpPlan(OutreachLead $lead, Collection $sequence, ?Carbon $now = null): ?array
    {
        if (!$this->isFollowUpEligible($lead)['eligible']) {
            return null;
        }

        $now = $now ? $now->copy()->timezone('Asia/Manila') : Carbon::now('Asia/Manila');
        $thread = $this->sentThread($lead);
        $done = $thread->count();

        if ($done === 0 || $done >= $sequence->count()) {
            return null;
        }

        $template = $sequence->values()->get($done);
        $last = $thread->last();

        if (!$template || empty($last->sentAt)) {
            return null;
        }

        $dueAt = Carbon::parse($last->sentAt)->timezone('Asia/Manila')->addDays(max(0, (int) $template->waitDays));

        if ($dueAt->greaterThan($now)) {
            return null;
        }

        return [
            'type' => 'followup',
            'lead' => $lead,
            'template' => $template,
            'step' => $done + 1,
            'thread' => $thread,
        ];
    }

    /**
     * Every email that actually went to this person, oldest first.
     *
     * @return Collection<int, OutreachEmailLog>
     */
    public function sentThread(OutreachLead $lead): Collection
    {
        return OutreachEmailLog::query()
            ->active()
            ->forUser((int) $lead->usersId)
            ->where('leadId', $lead->id)
            ->sent()
            ->whereNotNull('sentAt')
            ->orderBy('sentAt')
            ->orderBy('id')
            ->get();
    }

    /**
     * May this person get their next follow-up? Only while they are 'contacted' -
     * a reply, bounce or unsubscribe moves them out of that status and so stops the
     * sequence for good.
     *
     * @return array{eligible:bool,reason:string}
     */
    public function isFollowUpEligible(OutreachLead $lead): array
    {
        if ($lead->delete_status !== 'active') {
            return ['eligible' => false, 'reason' => 'Lead has been deleted'];
        }

        if (empty($lead->email) || !$lead->hasValidEmail()) {
            return ['eligible' => false, 'reason' => 'Lead has no valid email address'];
        }

        if ($lead->outreachStatus !== OutreachLead::OUTREACH_CONTACTED) {
            return ['eligible' => false, 'reason' => 'Lead is no longer waiting for a follow-up'];
        }

        if ($this->inAFlow($lead)) {
            return ['eligible' => false, 'reason' => 'Lead is in an AI flow'];
        }

        if (OutreachSuppression::blocks((int) $lead->usersId, (string) $lead->email)) {
            return ['eligible' => false, 'reason' => 'Address is on the do-not-email list'];
        }

        return ['eligible' => true, 'reason' => 'Eligible'];
    }

    /**
     * A random gap in minutes between sends, so the pattern never looks automated.
     */
    public function randomDelayMinutes(): int
    {
        $min = max(0, (int) $this->settings->minDelayMinutes);
        $max = max($min, (int) $this->settings->maxDelayMinutes);

        try {
            return random_int($min, $max);
        } catch (\Throwable $e) {
            // random_int only fails when the platform has no CSPRNG; any delay beats none.
            return $min;
        }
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
     * Should the send queue insist on a verified address?
     *
     * Both switches have to be on. requireVerifiedEmail alone would block every
     * send on an account that never turned verification on in the first place,
     * which would look like the queue silently doing nothing.
     */
    protected function requiresVerifiedEmail(): bool
    {
        return (bool) ($this->settings->verificationEnabled ?? true)
            && (bool) ($this->settings->requireVerifiedEmail ?? true);
    }
}
