<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowEvent;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Models\OutreachInboundMessage;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\OpenTracker;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\UnsubscribeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Sends flow emails from inside outreach:process-queue (the only sender since the Email
 * Flow became a flow): the on/off switch, sending days and hours, the daily cap and slow
 * start, the random gap between sends (all checked by the command before this runs),
 * plus, per email, the do-not-email list, bounces, the unsubscribe link and headers.
 *
 * On top of that, per lead: never two flow emails within MIN_GAP_MINUTES, at most
 * MAX_PER_LEAD_PER_DAY in 24 hours, and a first email only to a verified, never-emailed
 * address. Order: replies to people who answered, then follow-ups, then first emails.
 *
 * And per email its time (SendTime): a flow at reading times sends first emails and
 * follow-ups only in the lead's reading time; replies, and every email of a flow at "any
 * time in sending hours", only in the sending hours. One that may not go now waits.
 *
 * Each flow sends from its company's mailbox (Mailboxes): the email goes out through that
 * mailbox's SMTP, with its From address, and is logged under its key, which is what that
 * mailbox's daily limit, slow start and gap count. A lead moved here from the Inbox
 * (run entry "moved") may already have had emails from another flow; that is allowed.
 */
class FlowSender
{
    const MIN_GAP_MINUTES = 30;

    const MAX_PER_LEAD_PER_DAY = 3;

    const MAX_SEND_ATTEMPTS = 3;

    const SCAN = 20;

    const SUBJECT_LIMIT = 500;

    protected OutreachSetting $settings;

    protected int $userId;

    protected FlowEngine $engine;

    protected Mailboxes $mailboxes;

    protected SendTime $sendTime;

    /** @var array<int, OutreachFlow> the switched-on flows of this sendNext() */
    protected array $flows = [];

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings instanceof MailboxSettings && $settings->base ? $settings->base : $settings;
        $this->userId = (int) $this->settings->usersId;
        $this->engine = new FlowEngine($this->settings);
        $this->mailboxes = $this->engine->mailboxes();
        $this->sendTime = new SendTime($this->settings);
    }

    public function accountUsesFlows(): bool
    {
        return OutreachFlow::anyOn($this->userId);
    }

    /**
     * Send the next flow email that is due.
     *
     * @param  string|null  $mailbox  only emails of flows that send from this mailbox key
     * @param  bool  $repliesOnly  only replies to people who wrote (Sender health paused the mailbox)
     * @return array{sent: bool, message: string}|null  null when no flow email is due
     */
    public function sendNext(bool $dryRun = false, ?string $mailbox = null, bool $repliesOnly = false): ?array
    {
        if ($this->userId <= 0 || !OutreachFlow::tablesExist()) {
            return null;
        }

        $at = $this->now();
        // a flow set to send nothing (or to pause) on weekends keeps its emails until Monday (2026-12-17)
        $this->flows = OutreachFlow::query()->active()->forUser($this->userId)->on()->get(['id', 'companyId', 'weekends', 'sendTimes'])
            ->filter(function (OutreachFlow $flow) use ($mailbox, $at) {
                return !$flow->holdsEmailsAt($at) && ($mailbox === null || $this->mailboxes->forFlow($flow)->key === $mailbox);
            })->keyBy('id')->all();
        $flowIds = array_keys($this->flows);

        if (empty($flowIds)) {
            return null;
        }

        $drafts = OutreachFlowDraft::query()->active()->forUser($this->userId)
            ->where('status', OutreachFlowDraft::STATUS_READY)
            ->whereIn('flowId', $flowIds)
            ->when($repliesOnly, fn ($q) => $q->where('purpose', OutreachFlowDraft::PURPOSE_REPLY))
            ->where('sendAfter', '<=', $this->now()->format('Y-m-d H:i:s'))
            ->orderByRaw("CASE purpose WHEN 'reply' THEN 0 WHEN 'followup' THEN 1 ELSE 2 END")
            ->orderBy('sendAfter')->orderBy('id')
            ->limit(self::SCAN)->get();

        foreach ($drafts as $draft) {
            $result = $this->engine->withLock('outreach-flow-run:' . $draft->runId, function () use ($draft, $dryRun) {
                return $this->trySend($draft, $dryRun);
            });

            if ($result !== null && !empty($result['final'])) {
                return ['sent' => (bool) $result['sent'], 'message' => (string) $result['message']];
            }
        }

        return null;
    }

    /**
     * @return array{sent: bool, final: bool, message: string}
     */
    protected function trySend(OutreachFlowDraft $draft, bool $dryRun): array
    {
        $skip = ['sent' => false, 'final' => false, 'message' => ''];
        $draft = $draft->fresh();

        if (!$draft || $draft->status !== OutreachFlowDraft::STATUS_READY) {
            return $skip;
        }

        $run = OutreachFlowRun::query()->find($draft->runId);

        if (!$run || !$run->isLive()) {
            if (!$dryRun) {
                $draft->update(['status' => OutreachFlowDraft::STATUS_CANCELLED, 'error' => 'The lead is no longer in the flow.']);
            }

            return $skip;
        }

        if ($run->status !== OutreachFlowRun::STATUS_ACTIVE) {
            return $skip;
        }

        $lead = OutreachLead::query()->forUser($this->userId)->where('id', $draft->leadId)->first();
        $block = $this->blockReason($run, $draft, $lead);

        if ($block !== null) {
            if ($block['final']) {
                if (!$dryRun) {
                    $this->engine->finish($run, OutreachFlowRun::STATUS_STOPPED, $block['reason']);
                }
            } elseif (!$dryRun && $block['until']) {
                $draft->update(['sendAfter' => $block['until']]);

                if (!empty($block['note']) && $run->note !== $block['note']) {
                    $run->note = $block['note'];
                    $run->save();
                }
            }

            return $skip;
        }

        // An email to this lead that no flow sent (the old Email Flow sending in the
        // minute of the move to flows): never send the same email twice.
        if ($draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY && $this->outsideEmail($run, $draft, $lead, $dryRun)) {
            return $skip;
        }

        $mailbox = $this->mailboxes->forFlowId((int) $draft->flowId);
        $headers = FlowThread::headers($run, $lead, $draft, $mailbox->key);
        $subject = mb_substr(trim((string) $headers['subject']), 0, self::SUBJECT_LIMIT);

        if ($subject === '') {
            if (!$dryRun) {
                $draft->update(['status' => OutreachFlowDraft::STATUS_FAILED, 'error' => 'No subject line.']);
                $this->engine->needsYou($run, 'This email has no subject line. Add one in the flow, then press Try again.');
            }

            return $skip;
        }

        if ($dryRun) {
            return [
                'sent' => true,
                'final' => true,
                'message' => 'WOULD send a flow email (' . $draft->purpose . ') to ' . $lead->email . ': "' . $subject . '". Nothing was sent.',
            ];
        }

        $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $mailbox->settings]);

        if (!$mailbox->smtpReady() || !$mailer->isConfigured()) {
            return ['sent' => false, 'final' => true, 'message' => $mailbox->isMain()
                ? 'SMTP is not configured. Open Mailbox > Settings and save a host, username, password and From address.'
                : $mailbox->label() . ' is not set up to send. Add its SMTP details in Mailbox > Settings > Company mailboxes.'];
        }

        // Claim it, so two overlapping send loops can never both send it.
        $claimed = OutreachFlowDraft::query()->where('id', $draft->id)->where('status', OutreachFlowDraft::STATUS_READY)
            ->update(['status' => OutreachFlowDraft::STATUS_SENDING]);

        if ($claimed !== 1) {
            return $skip;
        }

        $unsubscribe = new UnsubscribeService();
        $trackingId = UnsubscribeService::newTrackingId();
        $url = $unsubscribe->url($mailbox->settings, $trackingId);
        // Web and email addresses go out as links (also a {unsubscribe_link} written in the text).
        $body = FlowText::linkify($unsubscribe->apply((string) $draft->body, $url));
        $isFollowUp = $draft->purpose !== OutreachFlowDraft::PURPOSE_FIRST;

        // The open tracker's 1x1 picture goes in the email only: the copy kept (bodyUsed)
        // has none, so looking at a sent email here never counts as the lead opening it.
        $tracked = OpenTracker::enabled($this->settings);
        $sentBody = $tracked ? OpenTracker::apply($body, OpenTracker::url($mailbox->settings, $trackingId)) : $body;

        $result = $mailer->send(
            (string) $lead->email,
            (string) $lead->businessName,
            $subject,
            $sentBody,
            $headers['inReplyTo'],
            $headers['references'],
            $unsubscribe->headers($mailbox->settings, $url)
        );

        $success = !empty($result['success']);
        $now = $this->now();

        $log = OutreachEmailLog::create([
            'usersId' => $this->userId,
            'leadId' => $lead->id,
            'templateId' => $draft->templateId,
            'messageId' => $result['messageId'] ?? null,
            'trackingId' => $trackingId,
            'subjectUsed' => $subject,
            'bodyUsed' => $body,
            'openTracked' => $tracked,
            'status' => $success ? OutreachEmailLog::STATUS_SENT : OutreachEmailLog::STATUS_FAILED,
            'smtpResponse' => $result['response'] ?? null,
            'errorMessage' => $result['error'] ?? null,
            'aiRephrased' => (bool) $draft->aiWritten,
            'isFollowUp' => $isFollowUp,
            'sentAt' => $success ? $now : null,
            'flowId' => $draft->flowId,
            'flowRunId' => $run->id,
            'flowNodeId' => $draft->nodeId,
            'flowDraftId' => $draft->id,
            'mailbox' => $mailbox->key,
            'companyId' => $this->mailboxes->companyIdOfFlow((int) $draft->flowId),
            'delete_status' => 'active',
        ]);

        if (!$success) {
            $attempts = (int) $draft->attempts + 1;
            $error = (string) ($result['error'] ?? 'unknown error');

            if ($attempts >= self::MAX_SEND_ATTEMPTS) {
                $draft->update(['status' => OutreachFlowDraft::STATUS_FAILED, 'attempts' => $attempts, 'error' => mb_substr($error, 0, 500)]);
                $this->engine->needsYou($run, 'Sending failed ' . $attempts . ' times: ' . FlowText::clip($error, 200));
            } else {
                $draft->update([
                    'status' => OutreachFlowDraft::STATUS_READY,
                    'attempts' => $attempts,
                    'error' => mb_substr($error, 0, 500),
                    'sendAfter' => $now->copy()->addMinutes(10),
                ]);
            }

            Log::error('[OutreachEngine] Flow email to lead ' . $lead->id . ' failed: ' . $error);

            return ['sent' => false, 'final' => true, 'message' => 'flow email to ' . $lead->email . ' failed - ' . $error];
        }

        $draft->update(['status' => OutreachFlowDraft::STATUS_SENT, 'sentAt' => $now, 'emailLogId' => $log->id, 'error' => null]);

        $leadChanges = [
            'lastContactedAt' => $now,
            'contactAttempts' => min(255, (int) $lead->contactAttempts + 1),
        ];
        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNCONTACTED, OutreachLead::OUTREACH_QUEUED, OutreachLead::OUTREACH_FAILED], true)) {
            $leadChanges['outreachStatus'] = OutreachLead::OUTREACH_CONTACTED;
        }
        $lead->update($leadChanges);

        if ($draft->templateId) {
            optional(OutreachEmailTemplate::query()->find($draft->templateId))->markUsed();
        }

        // The slow start counts from the first email that really went out of this mailbox.
        $mailbox->markFirstSend($now);

        $this->engine->afterSent($run, $draft->fresh(), $log);

        $what = $draft->purpose === OutreachFlowDraft::PURPOSE_REPLY ? 'an AI reply' : ($isFollowUp ? 'a flow follow-up' : 'a flow Email 1');

        return ['sent' => true, 'final' => true, 'message' => 'sent ' . $what . ' to ' . $lead->email . ' (lead #' . $lead->id . ') from ' . $mailbox->address() . ': "' . $subject . '".'];
    }

    /**
     * Emails that went to this lead with no flow behind them (only the old Email Flow sent
     * those, and since the move to flows nothing does), after the lead's run took over.
     * The same template already went out: that email counts as this step's (no second
     * copy). Anything else: it joins the run's thread and the owner looks first.
     *
     * @return bool true when this draft must not go now
     */
    protected function outsideEmail(OutreachFlowRun $run, OutreachFlowDraft $draft, OutreachLead $lead, bool $dryRun): bool
    {
        $outside = OutreachEmailLog::query()->active()->forUser($this->userId)->where('leadId', $lead->id)
            ->whereNull('flowRunId')
            ->when($run->entry === OutreachFlowRun::ENTRY_MOVED && $run->startedAt, function ($q) use ($run) {
                // a moved lead's emails from before it came here belong to its earlier flow
                $q->where('sentAt', '>=', Carbon::parse($run->startedAt)->format('Y-m-d H:i:s'));
            })
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt')
            ->orderBy('sentAt')->orderBy('id')->get();

        if ($outside->isEmpty() || (int) $run->sentCount === 0) {
            // a first email: blockReason() already stops a lead that was emailed before
            return false;
        }

        if ($dryRun) {
            return true;
        }

        $same = $draft->templateId ? $outside->firstWhere('templateId', (int) $draft->templateId) : null;

        foreach ($outside as $log) {
            $log->update([
                'flowId' => $draft->flowId,
                'flowRunId' => $run->id,
                'flowNodeId' => $same && (int) $log->id === (int) $same->id ? $draft->nodeId : null,
                'flowDraftId' => $same && (int) $log->id === (int) $same->id ? $draft->id : null,
            ]);
        }

        if ($same) {
            $draft->update(['status' => OutreachFlowDraft::STATUS_SENT, 'sentAt' => $same->sentAt, 'emailLogId' => $same->id, 'error' => null]);
            $this->engine->afterSent($run, $draft->fresh(), $same->fresh());

            return true;
        }

        $draft->update(['status' => OutreachFlowDraft::STATUS_FAILED, 'error' => 'The lead got another email outside the flow.']);
        $this->engine->needsYou($run, 'This lead got an email outside the flow ("' . FlowText::clip((string) $outside->last()->subjectUsed, 80)
            . '"). Look at its emails, then press Try again to send this step, or Stop.');

        return true;
    }

    /**
     * Why this email may not go now. final = stop the lead's run; until = try again then
     * (note = the lead's new line in the flow's people list).
     *
     * @return array{final: bool, reason: string, until: ?Carbon, note?: string}|null
     */
    protected function blockReason(OutreachFlowRun $run, OutreachFlowDraft $draft, ?OutreachLead $lead): ?array
    {
        $stop = function (string $reason) {
            return ['final' => true, 'reason' => $reason, 'until' => null];
        };

        if (!$lead || $lead->delete_status !== 'active') {
            return $stop('The lead was deleted.');
        }

        // A reply came in and the flow has not acted on it yet (it does within a minute):
        // nothing it was about to send goes before then (2026-12-17; this command runs first
        // in the minute, so a follow-up due then went out after the reply had come in).
        if ($run->replyId) {
            return ['final' => false, 'reason' => 'They replied.', 'until' => $this->now()->addMinutes(2),
                'note' => 'They replied: the flow acts on it within a minute.'];
        }

        if (empty($lead->email) || !$lead->hasValidEmail()) {
            return $stop('The lead has no valid email address.');
        }

        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
            || OutreachSuppression::blocks($this->userId, (string) $lead->email)) {
            return $stop('The address is on the do-not-email list (unsubscribed, bounced or blocked).');
        }

        // Marked "replied" without the flow hearing a reply (set by hand or by another
        // screen): nothing more goes, as the old Email Flow stopped on any reply. A run that
        // heard the reply goes on (its "Replied" path may send on purpose).
        // A lead moved here from the Inbox replied to another flow before; that is why it is here.
        $moved = $run->entry === OutreachFlowRun::ENTRY_MOVED;

        if (!$moved && $lead->outreachStatus === OutreachLead::OUTREACH_REPLIED && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY
            && !OutreachFlowEvent::query()->where('runId', $run->id)->where('type', OutreachFlowEvent::TYPE_REPLY)->exists()) {
            return $stop('The lead is marked as replied, so the flow sends nothing more. Answer them in the Inbox.');
        }

        $sent = OutreachEmailLog::query()->active()->forUser($this->userId)->where('leadId', $lead->id)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt');

        if ((int) $run->sentCount === 0 && $draft->purpose === OutreachFlowDraft::PURPOSE_FIRST) {
            $requireVerified = (bool) ($this->settings->verificationEnabled ?? true) && (bool) ($this->settings->requireVerifiedEmail ?? true);

            // A moved lead that wrote to us from this address: the address works.
            $wroteToUs = $moved && OutreachInboundMessage::query()->active()->forUser($this->userId)->where('leadId', $lead->id)
                ->inbound()->where('isBounce', false)->exists();

            if ($requireVerified && !$lead->isEmailValid && !$wroteToUs) {
                return $stop('The address has not passed the email check.');
            }

            if (!$moved && (clone $sent)->exists()) {
                return $stop('This lead already got an email outside this flow.');
            }

            // one email per address: listings of one business often share it (2026-12-17)
            if (!$moved && OutreachEmailLog::query()->active()->forUser($this->userId)
                ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt')
                ->whereIn('leadId', OutreachLead::query()->forUser($this->userId)->where('email', $lead->email)->where('id', '<>', $lead->id)->select('id'))
                ->exists()) {
                return $stop('Another lead with the same address (' . $lead->email . ') already got an email.');
            }
        }

        $now = $this->now();

        // Not its time: a flow at reading times waits for the lead's reading time; replies
        // and "any time in sending hours" flows for the sending hours (2026-12-17).
        $flow = $this->flows[(int) $draft->flowId] ?? OutreachFlow::query()->find($draft->flowId);
        $wait = $this->sendTime->waitUntil($flow, $draft, $lead, $now);

        if ($wait !== null) {
            $reading = $flow && $flow->usesReadingTimes() && $draft->purpose !== OutreachFlowDraft::PURPOSE_REPLY;

            return ['final' => false, 'reason' => 'Not its sending time.', 'until' => $wait,
                'note' => $reading ? 'Waiting for the lead\'s reading time: ' . SendTime::when($wait, $now) . '.' : 'Waiting for your sending hours: ' . SendTime::when($wait, $now) . '.'];
        }

        $last = (clone $sent)->max('sentAt');

        if ($last && Carbon::parse($last, 'Asia/Manila')->addMinutes(self::MIN_GAP_MINUTES)->greaterThan($now)) {
            return ['final' => false, 'reason' => 'Too soon after the last email.', 'until' => Carbon::parse($last, 'Asia/Manila')->addMinutes(self::MIN_GAP_MINUTES)];
        }

        $dayAgo = $now->copy()->subDay()->format('Y-m-d H:i:s');
        $recent = (clone $sent)->where('sentAt', '>', $dayAgo)->orderBy('sentAt')->pluck('sentAt');

        if ($recent->count() >= self::MAX_PER_LEAD_PER_DAY) {
            return ['final' => false, 'reason' => 'Enough emails to this lead today.', 'until' => Carbon::parse($recent->first(), 'Asia/Manila')->addDay()];
        }

        return null;
    }

    protected function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }
}
