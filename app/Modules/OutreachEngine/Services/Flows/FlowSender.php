<?php

namespace App\Modules\OutreachEngine\Services\Flows;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachFlowDraft;
use App\Modules\OutreachEngine\Models\OutreachFlowRun;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Models\OutreachSuppression;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\UnsubscribeService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Sends AI flow emails from inside outreach:process-queue, so they share everything the
 * Email Flow sequence has: the on/off switch, sending days and hours, the daily cap and
 * slow start, the random gap between sends (all checked by the command before this runs),
 * plus, per email, the do-not-email list, bounces, the unsubscribe link and headers.
 *
 * On top of that, per lead: never two flow emails within MIN_GAP_MINUTES, at most
 * MAX_PER_LEAD_PER_DAY in 24 hours, and a first email only to a verified, never-emailed
 * address. Order: replies to people who answered, then follow-ups, then first emails.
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

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
        $this->userId = (int) $settings->usersId;
        $this->engine = new FlowEngine($settings);
    }

    public function accountUsesFlows(): bool
    {
        return OutreachFlow::anyOn($this->userId);
    }

    /**
     * Send the next flow email that is due.
     *
     * @return array{sent: bool, message: string}|null  null when no flow email is due
     */
    public function sendNext(bool $dryRun = false): ?array
    {
        if ($this->userId <= 0 || !OutreachFlow::tablesExist()) {
            return null;
        }

        $flowIds = OutreachFlow::query()->active()->forUser($this->userId)->on()->pluck('id')->all();

        if (empty($flowIds)) {
            return null;
        }

        $drafts = OutreachFlowDraft::query()->active()->forUser($this->userId)
            ->where('status', OutreachFlowDraft::STATUS_READY)
            ->whereIn('flowId', $flowIds)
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
            }

            return $skip;
        }

        $headers = FlowThread::headers($run, $lead, $draft);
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

        $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $this->settings]);

        if (!$mailer->isConfigured()) {
            return ['sent' => false, 'final' => true, 'message' => 'SMTP is not configured. Open Lead Finder > Settings and save a host, username, password and From address.'];
        }

        // Claim it, so two overlapping send loops can never both send it.
        $claimed = OutreachFlowDraft::query()->where('id', $draft->id)->where('status', OutreachFlowDraft::STATUS_READY)
            ->update(['status' => OutreachFlowDraft::STATUS_SENDING]);

        if ($claimed !== 1) {
            return $skip;
        }

        $unsubscribe = new UnsubscribeService();
        $trackingId = UnsubscribeService::newTrackingId();
        $url = $unsubscribe->url($this->settings, $trackingId);
        $body = $unsubscribe->apply((string) $draft->body, $url);
        $isFollowUp = $draft->purpose !== OutreachFlowDraft::PURPOSE_FIRST;

        $result = $mailer->send(
            (string) $lead->email,
            (string) $lead->businessName,
            $subject,
            $body,
            $headers['inReplyTo'],
            $headers['references'],
            $unsubscribe->headers($this->settings, $url)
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

        // The slow start counts from the first email that really went out.
        if ($this->settings->warmupEnabled && empty($this->settings->warmupStartedOn)) {
            $this->settings->warmupStartedOn = $now->toDateString();
            $this->settings->save();
        }

        $this->engine->afterSent($run, $draft->fresh(), $log);

        $what = $draft->purpose === OutreachFlowDraft::PURPOSE_REPLY ? 'an AI reply' : ($isFollowUp ? 'a flow follow-up' : 'a flow Email 1');

        return ['sent' => true, 'final' => true, 'message' => 'sent ' . $what . ' to ' . $lead->email . ' (lead #' . $lead->id . '): "' . $subject . '".'];
    }

    /**
     * Why this email may not go now. final = stop the lead's run; until = try again then.
     *
     * @return array{final: bool, reason: string, until: ?Carbon}|null
     */
    protected function blockReason(OutreachFlowRun $run, OutreachFlowDraft $draft, ?OutreachLead $lead): ?array
    {
        $stop = function (string $reason) {
            return ['final' => true, 'reason' => $reason, 'until' => null];
        };

        if (!$lead || $lead->delete_status !== 'active') {
            return $stop('The lead was deleted.');
        }

        if (empty($lead->email) || !$lead->hasValidEmail()) {
            return $stop('The lead has no valid email address.');
        }

        if (in_array($lead->outreachStatus, [OutreachLead::OUTREACH_UNSUBSCRIBED, OutreachLead::OUTREACH_BOUNCED], true)
            || OutreachSuppression::blocks($this->userId, (string) $lead->email)) {
            return $stop('The address is on the do-not-email list (unsubscribed, bounced or blocked).');
        }

        $sent = OutreachEmailLog::query()->active()->forUser($this->userId)->where('leadId', $lead->id)
            ->whereIn('status', [OutreachEmailLog::STATUS_SENT, OutreachEmailLog::STATUS_BOUNCED])->whereNotNull('sentAt');

        if ((int) $run->sentCount === 0 && $draft->purpose === OutreachFlowDraft::PURPOSE_FIRST) {
            $requireVerified = (bool) ($this->settings->verificationEnabled ?? true) && (bool) ($this->settings->requireVerifiedEmail ?? true);

            if ($requireVerified && !$lead->isEmailValid) {
                return $stop('The address has not passed the email check.');
            }

            if ((clone $sent)->exists()) {
                return $stop('This lead already got an email outside this flow.');
            }
        }

        $now = $this->now();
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
