<?php

namespace App\Modules\OutreachEngine\Console\Commands;

use App\Modules\OutreachEngine\Models\OutreachEmailLog;
use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Services\Flows\FlowSender;
use App\Modules\OutreachEngine\Services\OutreachDecisionService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Services\TemplateRenderService;
use App\Modules\OutreachEngine\Services\UnsubscribeService;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The send loop: at most ONE email per account, per invocation - either the next
 * follow-up that is due or a first email to a new lead (see nextAction()).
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

    /** Failed sends a lead absorbs before it stops being offered to the queue. */
    const MAX_CONTACT_ATTEMPTS = 3;

    /** subjectUsed is varchar(500); a rephrased subject is clipped rather than rejected. */
    const SUBJECT_LIMIT = 500;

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
     * Run the decision flow for one account and, if everything says yes, send one email.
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

        $decision = new OutreachDecisionService($settings);

        // 1. May this account send right now?
        $window = $decision->evaluateWindow();

        if (!$window['allowed']) {
            $next = $window['nextEligibleAt'] instanceof Carbon
                ? ' Next chance: ' . $window['nextEligibleAt']->format('Y-m-d H:i') . '.'
                : '';

            $this->line(
                'User #' . $userId . ': ' . $window['reason']
                . ' (' . $window['sentToday'] . '/' . $window['cap'] . ' sent today).' . $next
            );

            return false;
        }

        // 2. What is next. With an AI flow switched on (Lead Finder > AI Flows), the flows'
        //    emails go first (replies to people who answered, then follow-ups, then first
        //    emails); people already in the old sequence still get its follow-ups, and
        //    nobody new starts the old sequence. Without one: a due follow-up first, else
        //    a first email to a new lead, as before.
        $usesFlows = OutreachFlow::anyOn($userId);

        if ($usesFlows) {
            $flowResult = (new FlowSender($settings))->sendNext($dryRun);

            if ($flowResult !== null) {
                if ($flowResult['sent']) {
                    $this->info('User #' . $userId . ': ' . $flowResult['message']);
                } else {
                    $this->warn('User #' . $userId . ': ' . $flowResult['message']);
                }

                return (bool) $flowResult['sent'];
            }

            $action = $decision->nextFollowUp();
        } else {
            $action = $decision->nextAction();
        }

        if (!$action) {
            if (!$usesFlows && $decision->sequence()->isEmpty()) {
                // A configuration state, not a crash: the operator simply has not written or
                // switched on a template yet. Say so plainly and let the run finish clean.
                $this->warn(
                    'User #' . $userId . ': no active email template. '
                    . 'Open Lead Finder > Email Flow (or Templates), write Email 1 and switch it on.'
                );
            } else {
                $this->line('User #' . $userId . ': window is open but nobody is due an email right now.');
            }

            return false;
        }

        /** @var OutreachLead $lead */
        $lead = $action['lead'];
        /** @var OutreachEmailTemplate $template */
        $template = $action['template'];
        $isFollowUp = $action['type'] === 'followup';
        $thread = $action['thread'];

        // 3. Re-check the lead itself. nextAction() already asked, but this is the last gate
        //    before money and reputation are spent, and it costs one indexed query.
        $eligibility = $isFollowUp ? $decision->isFollowUpEligible($lead) : $decision->isLeadEligible($lead);

        if (!$eligibility['eligible']) {
            $this->warn('User #' . $userId . ': lead #' . $lead->id . ' is not eligible - ' . $eligibility['reason']);

            return false;
        }

        // 4. Render, and let the LLM vary the wording if that is enabled.
        $rendered = (new TemplateRenderService($settings))->personalize($template, $lead);
        $inReplyTo = null;
        $references = [];

        if ($isFollowUp) {
            // A follow-up is a reply in the same conversation as Email 1, so it threads
            // in the prospect's mail app instead of arriving as a second cold email.
            $subject = $this->replySubject((string) $thread->first()->subjectUsed);
            $inReplyTo = $thread->last()->messageId ?: null;
            $references = $thread->pluck('messageId')->filter()->values()->all();
        } else {
            $subject = trim((string) $rendered['subject']);

            if ($subject === '') {
                // A follow-up (whose own subject is unused) became Email 1 because the
                // real Email 1 was deleted or switched off. Never mail a blank subject.
                $this->warn(
                    'User #' . $userId . ': Email 1 ("' . $template->name . '") has no subject line. '
                    . 'Open Lead Finder > Email Flow and give it one.'
                );

                return false;
            }
        }

        $subject = mb_substr($subject, 0, self::SUBJECT_LIMIT);

        // Every email carries its own way out: a link in the body and the
        // List-Unsubscribe headers, keyed by a random per-send token.
        $unsubscribe = new UnsubscribeService();
        $trackingId = UnsubscribeService::newTrackingId();
        $unsubscribeUrl = $unsubscribe->url($settings, $trackingId);
        $body = $unsubscribe->apply((string) $rendered['body'], $unsubscribeUrl);
        $headers = $unsubscribe->headers($settings, $unsubscribeUrl);
        $stepLabel = $isFollowUp ? 'follow-up ' . ($action['step'] - 1) : 'Email 1';

        if ($dryRun) {
            $this->info('User #' . $userId . ': WOULD send ' . $stepLabel . ' now.');
            $this->line('  Lead     : #' . $lead->id . ' ' . $lead->businessName . ' <' . $lead->email . '>');
            $this->line('  Template : #' . $template->id . ' ' . $template->name . ' (step ' . $action['step'] . ')');
            $this->line('  Subject  : ' . $subject);
            $this->line('  Rephrased: ' . ($rendered['rephrased'] ? 'yes' : 'no'));
            $this->line('  Body     : ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($body))), 0, 160));
            $this->line('  Nothing was sent and no log row was written.');

            return true;
        }

        // 5. Send. A missing SMTP configuration is a config state like the missing template
        //    above, so it is caught here rather than becoming a failed log row for a message
        //    that was never even composed.
        $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $settings]);

        if (!$mailer->isConfigured()) {
            $this->warn(
                'User #' . $userId . ': SMTP is not configured. '
                . 'Open Lead Finder > Settings and save a host, username, password and From address.'
            );

            return false;
        }

        $result = $mailer->send(
            (string) $lead->email,
            (string) $lead->businessName,
            $subject,
            $body,
            $inReplyTo,
            $references,
            $headers
        );
        $success = !empty($result['success']);
        $now = Carbon::now('Asia/Manila');

        // 6. Log the attempt either way - the log, not the lead row, is what the daily cap,
        //    the sequence position and the reply threading all read from.
        OutreachEmailLog::create([
            'usersId' => $userId,
            'leadId' => $lead->id,
            'templateId' => $template->id,
            'messageId' => $result['messageId'] ?? null,
            'trackingId' => $trackingId,
            'subjectUsed' => $subject,
            'bodyUsed' => $body,
            'status' => $success ? OutreachEmailLog::STATUS_SENT : OutreachEmailLog::STATUS_FAILED,
            'smtpResponse' => $result['response'] ?? null,
            'errorMessage' => $result['error'] ?? null,
            'aiRephrased' => (bool) $rendered['rephrased'],
            'isFollowUp' => $isFollowUp,
            'sentAt' => $success ? $now : null,
            'delete_status' => 'active',
        ]);

        // 7. Move the lead on.
        $attempts = min(255, (int) $lead->contactAttempts + 1);

        if ($success) {
            $lead->update([
                'outreachStatus' => OutreachLead::OUTREACH_CONTACTED,
                'lastContactedAt' => $now,
                'contactAttempts' => $attempts,
            ]);

            $template->markUsed();

            // The slow start counts from the first email that really went out.
            if ($settings->warmupEnabled && empty($settings->warmupStartedOn)) {
                $settings->warmupStartedOn = $now->toDateString();
                $settings->save();
            }

            $this->info(
                'User #' . $userId . ': sent ' . $stepLabel . ' to ' . $lead->email . ' (lead #' . $lead->id . ') '
                . 'using template "' . $template->name . '"'
                . ($rendered['rephrased'] ? ' [AI rephrased]' : '') . '.'
            );

            // Report the real gap, which the decision service derives from the log row just
            // written - randomDelayMinutes() would print a different, unrelated number.
            $after = $decision->evaluateWindow();
            if ($after['nextEligibleAt'] instanceof Carbon) {
                $this->line('  Next send no earlier than ' . $after['nextEligibleAt']->format('Y-m-d H:i') . '.');
            }

            return true;
        }

        // A failed send leaves the lead where it was so the next tick retries it, but three
        // failures in a row for the same email give up on the lead: without that, one
        // permanently unreachable address at the head of the queue would block everyone
        // behind it forever.
        $failuresInARow = $this->failuresSinceLastSend($userId, (int) $lead->id);

        $lead->update([
            'outreachStatus' => $failuresInARow >= self::MAX_CONTACT_ATTEMPTS
                ? OutreachLead::OUTREACH_FAILED
                : $lead->outreachStatus,
            'contactAttempts' => $attempts,
        ]);

        Log::error('[OutreachEngine] Send to lead ' . $lead->id . ' failed: ' . ($result['error'] ?? 'unknown error'));
        $this->error(
            'User #' . $userId . ': send to ' . $lead->email . ' failed (' . $failuresInARow . ' in a row) - '
            . ($result['error'] ?? 'unknown error')
        );

        return false;
    }

    /**
     * "Re: <Email 1 subject>", without stacking "Re: Re:".
     */
    protected function replySubject(string $firstSubject): string
    {
        $base = trim((string) preg_replace('/^(\s*(re|fwd?)\s*:\s*)+/i', '', $firstSubject));

        return 'Re: ' . ($base !== '' ? $base : 'my last email');
    }

    /**
     * Failed attempts for this lead since the last email that went through.
     */
    protected function failuresSinceLastSend(int $userId, int $leadId): int
    {
        $lastSentId = (int) OutreachEmailLog::query()
            ->active()
            ->forUser($userId)
            ->where('leadId', $leadId)
            ->sent()
            ->max('id');

        return OutreachEmailLog::query()
            ->active()
            ->forUser($userId)
            ->where('leadId', $leadId)
            ->where('status', OutreachEmailLog::STATUS_FAILED)
            ->where('id', '>', $lastSentId)
            ->count();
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
