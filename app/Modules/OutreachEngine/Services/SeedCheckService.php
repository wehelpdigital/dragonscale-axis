<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachEmailTemplate;
use App\Modules\OutreachEngine\Models\OutreachSeedTest;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\Flows\FlowText;
use App\Modules\OutreachEngine\Support\OutreachException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * The spam check: send a template to the owner's own test inboxes, then look where
 * each copy landed - Inbox, Spam, or nowhere yet.
 *
 * It only LOOKS. Nothing is opened, moved out of spam, starred or answered: that kind
 * of fake engagement is what warm-up networks do, and since September 2026 Validity's
 * Heatwave blocklist lists domains built on it - permanently. ImapClientService::locate()
 * opens folders read-only (EXAMINE) to make that a protocol guarantee, not a promise.
 *
 * The copy is the real thing: same template, same unsubscribe footer and headers,
 * rendered for a sample business (the AI rewording is skipped so a check costs nothing).
 */
class SeedCheckService
{
    const MAX_SEEDS = 3;

    /** After this long, a copy that has not shown up in Inbox or Spam counts as missing. */
    const GIVE_UP_AFTER_MINUTES = 5;

    /**
     * Send the check. Throws OutreachException with a plain-English reason when it
     * cannot even start (no test inbox, no SMTP, nothing to send).
     *
     * @param  array|null  $email  ['subject' => ..., 'body' => HTML, 'templateId' => ?int]: send this
     *                             (a flow's Email 1) instead of a template from the list
     * @param  string  $mailbox  the mailbox $settings sends from ('main' or 'c{companyId}'), kept on the check
     * @param  bool  $auto  Sender health started it by itself (2026-12-24)
     */
    public function start(OutreachSetting $settings, ?int $templateId = null, ?array $email = null, string $mailbox = 'main', bool $auto = false): OutreachSeedTest
    {
        $userId = (int) $settings->usersId;
        $seeds = array_slice($settings->seedInboxList(), 0, self::MAX_SEEDS);

        if (empty($seeds)) {
            throw new OutreachException('Add at least one test inbox first.');
        }

        $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $settings]);

        if (!$mailer->isConfigured()) {
            throw new OutreachException('Your sending email is not set up yet. Add it in Lead Finder > Settings.');
        }

        $renderer = new TemplateRenderService($settings);
        $sample = $renderer->sampleLead();

        if ($email !== null && trim((string) ($email['subject'] ?? '')) !== '' && trim((string) ($email['body'] ?? '')) !== '') {
            $usedTemplateId = !empty($email['templateId']) ? (int) $email['templateId'] : null;
            $subject = $renderer->renderSubject((string) $email['subject'], $sample);
            $bodyHtml = (string) $email['body'];
        } else {
            $template = $this->pickTemplate($settings, $templateId);

            if (!$template) {
                throw new OutreachException('Write the first email of a flow first (as text or a saved template) - the check sends your real email.');
            }

            // A follow-up really goes out as "Re: <Email 1 subject>", so check it that way.
            $first = (new OutreachDecisionService($settings))->sequence()->first();
            $subject = $first && (int) $first->id !== (int) $template->id
                ? 'Re: ' . $renderer->renderSubject((string) $first->subjectTemplate, $sample)
                : $renderer->renderSubject((string) $template->subjectTemplate, $sample);
            $usedTemplateId = (int) $template->id;
            $bodyHtml = (string) $template->bodyTemplate;
        }

        $subject = mb_substr($subject, 0, 500);

        $unsubscribe = new UnsubscribeService();
        $trackingId = UnsubscribeService::newTrackingId();
        $url = $unsubscribe->url($settings, $trackingId);
        $body = FlowText::linkify($unsubscribe->apply($renderer->render($bodyHtml, $sample), $url));
        // With the open tracker on, real emails carry its picture: so does the check (its id
        // belongs to no send, so loading it counts nothing).
        if (OpenTracker::enabled($settings)) {
            $body = OpenTracker::apply($body, OpenTracker::url($settings, $trackingId));
        }
        $headers = $unsubscribe->headers($settings, $url);

        $results = [];
        foreach ($seeds as $seed) {
            $sent = $mailer->send($seed['email'], '', $subject, $body, null, [], $headers);

            $results[] = [
                'email' => $seed['email'],
                'messageId' => $sent['messageId'] ?? null,
                'result' => !empty($sent['success']) ? OutreachSeedTest::RESULT_WAITING : OutreachSeedTest::RESULT_ERROR,
                'detail' => !empty($sent['success']) ? null : ('Could not send: ' . ($sent['error'] ?? 'unknown error')),
                'checkedAt' => null,
            ];
        }

        $anySent = collect($results)->contains('result', OutreachSeedTest::RESULT_WAITING);
        $now = Carbon::now('Asia/Manila');

        return OutreachSeedTest::create([
            'usersId' => $userId,
            'mailbox' => $mailbox !== '' ? $mailbox : 'main',
            'auto' => $auto,
            'templateId' => $usedTemplateId,
            'subject' => $subject,
            'status' => $anySent ? OutreachSeedTest::STATUS_CHECKING : OutreachSeedTest::STATUS_FAILED,
            'results' => $results,
            'error' => $anySent ? null : 'None of the test emails could be sent.',
            'sentAt' => $now,
            'finishedAt' => $anySent ? null : $now,
            'delete_status' => 'active',
        ]);
    }

    /**
     * Look again for every copy still waiting. Safe to call repeatedly (the page polls).
     */
    public function check(OutreachSeedTest $test, OutreachSetting $settings): OutreachSeedTest
    {
        if ($test->status !== OutreachSeedTest::STATUS_CHECKING) {
            return $test;
        }

        $seeds = [];
        foreach ($settings->seedInboxList() as $seed) {
            $seeds[strtolower($seed['email'])] = $seed;
        }

        $results = is_array($test->results) ? $test->results : [];
        $now = Carbon::now('Asia/Manila');

        foreach ($results as $i => $row) {
            if (($row['result'] ?? '') !== OutreachSeedTest::RESULT_WAITING) {
                continue;
            }

            $seed = $seeds[strtolower((string) ($row['email'] ?? ''))] ?? null;

            if (!$seed || empty($row['messageId'])) {
                $results[$i]['result'] = OutreachSeedTest::RESULT_ERROR;
                $results[$i]['detail'] = $seed ? 'No message id was recorded for this copy.' : 'This test inbox was removed.';
                continue;
            }

            $found = $this->imapFor($seed)->locate((string) $row['messageId']);
            $results[$i]['checkedAt'] = $now->format('Y-m-d H:i:s');

            if ($found['found'] !== null) {
                $results[$i]['result'] = $found['found'];
                $results[$i]['detail'] = null;
            } elseif ($found['error'] !== null) {
                $results[$i]['detail'] = $found['error'];
            }
        }

        $stillWaiting = collect($results)->contains('result', OutreachSeedTest::RESULT_WAITING);
        $gaveUp = $test->sentAt && Carbon::parse($test->sentAt)->addMinutes(self::GIVE_UP_AFTER_MINUTES)->lessThanOrEqualTo($now);

        if ($stillWaiting && $gaveUp) {
            foreach ($results as $i => $row) {
                if (($row['result'] ?? '') === OutreachSeedTest::RESULT_WAITING) {
                    // A login problem the whole time is an error, not a lost email.
                    $results[$i]['result'] = empty($row['detail'])
                        ? OutreachSeedTest::RESULT_MISSING
                        : OutreachSeedTest::RESULT_ERROR;
                }
            }
            $stillWaiting = false;
        }

        $test->results = $results;

        if (!$stillWaiting) {
            $test->status = OutreachSeedTest::STATUS_DONE;
            $test->finishedAt = $now;
        }

        $test->save();

        return $test;
    }

    /**
     * A throwaway settings object carrying one test inbox's IMAP login, so the same
     * hand-written IMAP client can read it. Never saved.
     */
    protected function imapFor(array $seed): ImapClientService
    {
        $transient = new OutreachSetting();
        $transient->imapHost = $seed['host'];
        $transient->imapPort = $seed['port'];
        $transient->imapEncryption = $seed['encryption'];
        $transient->imapUsername = $seed['email'];
        $transient->imapPassword = $seed['password'];
        $transient->imapFolder = 'INBOX';

        return new ImapClientService($transient);
    }

    protected function pickTemplate(OutreachSetting $settings, ?int $templateId): ?OutreachEmailTemplate
    {
        if ($templateId) {
            return OutreachEmailTemplate::query()
                ->active()
                ->forUser((int) $settings->usersId)
                ->where('id', $templateId)
                ->first();
        }

        try {
            return (new OutreachDecisionService($settings))->sequence()->first();
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Spam check could not load the sequence: ' . $e->getMessage());

            return null;
        }
    }
}
