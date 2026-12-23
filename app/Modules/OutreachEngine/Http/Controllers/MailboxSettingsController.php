<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\DnsAuthService;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Mailbox > Settings (2026-12-23): the mailboxes every module sends from and reads, outside
 * Lead Finder (they were its Settings' SMTP, IMAP and Companies tabs).
 *
 *  - Sending (main) / Reading (main): the main mailbox, kept on outreach_settings (smtp*,
 *    imap*), saved here with save(); its tests are SettingsController's testSmtp / testImap /
 *    testDns at /mailbox-test-*.
 *  - Company mailboxes: outreach_companies through CompaniesController (/outreach-companies-*),
 *    each with its own SMTP / IMAP, slow start and signature.
 *  - Push (webhook): the inbound webhook address (InboxController::webhookUrl).
 *  - DNS & DMARC per mailbox: SenderDnsController at /mailbox-dns*.
 *
 * The tables keep their outreach_ names: nothing moved, only the pages.
 */
class MailboxSettingsController extends Controller
{
    /** The tabs of this page. */
    const TABS = ['smtp', 'imap', 'companies', 'webhook'];

    /** Lead Finder > Settings' old ?tab= values, and the tab here each one opens. */
    const OLD_TABS = ['smtp' => 'smtp', 'imap' => 'imap', 'companies' => 'companies'];

    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    public function index(Request $request)
    {
        $settings = $this->resolver->forUser((int) Auth::id());

        // The page never sees a stored password: only its masked form.
        $maskedKeys = [];
        foreach (['smtpPassword', 'imapPassword'] as $attribute) {
            $maskedKeys[$attribute] = $settings->maskedKey($attribute);
        }

        $tab = (string) $request->query('tab', 'smtp');

        return view('outreach::mailbox-settings', [
            'settings' => $settings,
            'maskedKeys' => $maskedKeys,
            'sendingDomain' => (new DnsAuthService())->domainFromEmail((string) $settings->smtpFromEmail),
            'webhookUrl' => InboxController::webhookUrl($settings),
            'activeTab' => in_array($tab, self::TABS, true) ? $tab : 'smtp',
        ]);
    }

    /**
     * Save the main mailbox: its sending (smtp*) and reading (imap*) details, nothing else of
     * outreach_settings. A blank password keeps the stored one. A changed connection makes
     * the last test result "pending" again.
     */
    public function save(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            SettingsController::mailboxRules(),
            SettingsController::mailboxMessages()
        );

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $userId = (int) Auth::id();
            $settings = OutreachSetting::forUserOrNew($userId);
            $settings->usersId = $userId;
            $settings->delete_status = 'active';

            SettingsController::fillMailbox($settings, $request);

            foreach (['smtpPassword', 'imapPassword'] as $attribute) {
                $submitted = trim((string) $request->input($attribute, ''));
                if ($submitted !== '') {
                    $settings->{$attribute} = $submitted;
                }
            }

            if ($settings->exists && $settings->isDirty(SettingsController::CONNECTION_FIELDS)) {
                $settings->lastTestStatus = OutreachSetting::STATUS_PENDING;
                $settings->lastTestError = null;
            }

            $settings->save();

            Log::info('[Mailbox] Main mailbox saved for user ' . $userId);

            return response()->json([
                'success' => true,
                'message' => 'The main mailbox is saved.',
                'data' => [
                    'maskedKeys' => [
                        'smtpPassword' => $settings->maskedKey('smtpPassword'),
                        'imapPassword' => $settings->maskedKey('imapPassword'),
                    ],
                    'smtpConfigured' => $settings->smtpConfigured(),
                    'imapConfigured' => $settings->imapConfigured(),
                    'webhookUrl' => InboxController::webhookUrl($settings),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('[Mailbox] Saving the main mailbox failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The mailbox could not be saved.'], 500);
        }
    }
}
