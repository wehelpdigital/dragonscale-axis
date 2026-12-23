<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\MailboxSettings;
use App\Modules\OutreachEngine\Models\OutreachBatchCompany;
use App\Modules\OutreachEngine\Models\OutreachCompany;
use App\Modules\OutreachEngine\Models\OutreachFlow;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use App\Modules\OutreachEngine\Services\CompanyTagger;
use App\Modules\OutreachEngine\Services\ImapClientService;
use App\Modules\OutreachEngine\Services\SenderDns;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use App\Modules\OutreachEngine\Services\SmtpMailerService;
use App\Modules\OutreachEngine\Support\Businesses;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Mailbox > Settings > Company mailboxes (Lead Finder > Settings > Companies until 2026-12-23): which of our businesses (config/outreach.php 'businesses') Lead
 * Finder emails for, each with its own mailbox (SMTP to send, IMAP to read the replies,
 * its own daily limit and slow start) or the main one, and the rule that tags new searches
 * with it. A business is picked, never typed in: its name, website and colour come from
 * the list, and each one is set up once.
 *
 * As in Settings, passwords are write-only: a blank password field keeps the stored one,
 * and the browser only ever learns whether one is set.
 */
class CompaniesController extends Controller
{
    /** Changing any of these makes the last connection test stale. */
    const SMTP_FIELDS = ['smtpHost', 'smtpPort', 'smtpUsername', 'smtpPassword', 'smtpEncryption', 'fromEmail'];

    const IMAP_FIELDS = ['imapHost', 'imapPort', 'imapUsername', 'imapPassword', 'imapEncryption', 'imapFolder'];

    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    public function data()
    {
        try {
            $userId = (int) Auth::id();

            $businesses = Businesses::all();

            if (!OutreachCompany::tableExists()) {
                return response()->json(['success' => true, 'data' => ['companies' => [], 'businesses' => array_values($businesses)]]);
            }

            $companies = OutreachCompany::query()->active()->forUser($userId)->ordered()->get();
            $setUp = [];

            foreach ($companies as $company) {
                // A business renamed (or given a new colour) in the list shows so everywhere.
                if ($company->followBusiness()) {
                    $company->save();
                }

                if ($company->businessKey) {
                    $setUp[$company->businessKey] = (int) $company->id;
                }
            }

            // Set-up ones first, in the list's order; then the ones still to set up.
            $order = array_flip(array_keys($businesses));
            $companies = $companies->sortBy(function ($c) use ($order) {
                return isset($order[$c->businessKey]) ? $order[$c->businessKey] : 1000 + (int) $c->id;
            });

            return response()->json(['success' => true, 'data' => [
                'companies' => $companies->map(function ($c) use ($userId) {
                    return self::present($c, $userId);
                })->values(),
                'businesses' => array_values(array_map(function ($b) use ($setUp) {
                    return $b + ['companyId' => $setUp[$b['key']] ?? null];
                }, $businesses)),
            ]]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Companies list failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The companies could not be loaded.'], 500);
        }
    }

    public function save(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $max = OutreachSetting::MAX_DAILY_SEND_CAP;

            $validator = Validator::make($request->all(), [
                'id' => 'nullable|integer',
                'businessKey' => ['required', 'string', Rule::in(Businesses::keys())],
                'autoTag' => 'required|in:all,words,off',
                'autoTagWords' => 'nullable|string|max:2000',
                'mailboxMode' => 'required|in:own,main',
                'fromName' => 'nullable|string|max:255',
                'fromEmail' => 'nullable|email|max:255',
                'smtpHost' => 'nullable|string|max:255',
                'smtpPort' => 'nullable|integer|min:1|max:65535',
                'smtpUsername' => 'nullable|string|max:255',
                'smtpPassword' => 'nullable|string|max:400',
                'smtpEncryption' => 'nullable|in:tls,ssl,none',
                'imapHost' => 'nullable|string|max:255',
                'imapPort' => 'nullable|integer|min:1|max:65535',
                'imapUsername' => 'nullable|string|max:255',
                'imapPassword' => 'nullable|string|max:400',
                'imapEncryption' => 'nullable|in:ssl,tls,none',
                'imapFolder' => 'nullable|string|max:120',
                'imapSameLogin' => 'nullable|boolean',
                'dailySendCap' => 'required|integer|min:1|max:' . $max,
                'warmupEnabled' => 'nullable|boolean',
                'warmupStartCap' => 'required|integer|min:1|max:' . $max,
                'warmupIncrementPerDay' => 'required|integer|min:0|max:50',
                'warmupStartedOn' => 'nullable|date',
                'signature' => 'nullable|string|max:2000',
                'applyToPast' => 'nullable|boolean',
            ], [
                'businessKey.required' => 'Choose which of our businesses this is.',
                'businessKey.in' => 'That is not one of our businesses.',
                'autoTag.in' => 'Choose how searches are tagged.',
                'mailboxMode.in' => 'Choose its own mailbox or the main one.',
                'fromEmail.email' => 'The From address must be a valid email address.',
                'dailySendCap.max' => 'The daily limit cannot be over ' . $max . ' a mailbox: more than that gets an address marked as a spam source.',
                'dailySendCap.min' => 'The daily limit must be at least 1.',
                'warmupStartCap.min' => 'The slow start must begin at 1 email a day or more.',
            ]);

            $validator->after(function ($v) use ($request, $userId) {
                // Each business is set up once: one mailbox, one daily limit, one Inbox.
                $twin = OutreachCompany::query()->active()->forUser($userId)
                    ->where('businessKey', (string) $request->input('businessKey'))
                    ->when($request->filled('id'), function ($q) use ($request) {
                        $q->where('id', '!=', (int) $request->input('id'));
                    })->exists();

                if ($twin) {
                    $business = Businesses::get((string) $request->input('businessKey'));
                    $v->errors()->add('businessKey', ($business['name'] ?? 'That business') . ' is already set up. Edit it instead.');
                }

                if ($request->input('autoTag') === OutreachCompany::TAG_WORDS && trim((string) $request->input('autoTagWords')) === '') {
                    $v->errors()->add('autoTagWords', 'Type the words that tag a search (like resort, hotel), or choose another way.');
                }

                if ($request->input('mailboxMode') !== OutreachCompany::MAILBOX_OWN) {
                    return;
                }

                // Two mailboxes on one address would each get their own daily limit and
                // slow start, and the address would send twice what it should.
                $email = mb_strtolower(trim((string) $request->input('fromEmail')));
                if ($email === '') {
                    return;
                }

                $main = mb_strtolower(trim((string) $this->resolver->forUser($userId)->smtpFromEmail));
                if ($main !== '' && $main === $email) {
                    $v->errors()->add('fromEmail', $email . ' is the main mailbox. Choose "Use the main mailbox" instead, so its daily limit is not counted twice.');

                    return;
                }

                $taken = OutreachCompany::query()->active()->forUser($userId)
                    ->where('mailboxMode', OutreachCompany::MAILBOX_OWN)
                    ->whereRaw('LOWER(fromEmail) = ?', [$email])
                    ->when($request->filled('id'), function ($q) use ($request) {
                        $q->where('id', '!=', (int) $request->input('id'));
                    })->value('name');

                if ($taken) {
                    $v->errors()->add('fromEmail', $taken . ' already sends from ' . $email . '. One mailbox per address keeps the daily limit honest.');
                }
            });

            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
            }

            $company = $request->filled('id')
                ? OutreachCompany::query()->active()->forUser($userId)->where('id', (int) $request->input('id'))->first()
                : new OutreachCompany(['usersId' => $userId, 'delete_status' => 'active']);

            if (!$company) {
                return response()->json(['success' => false, 'message' => 'That company was not found.'], 404);
            }

            $str = function ($key, $limit = 255) use ($request) {
                $v = trim((string) $request->input($key, ''));

                return $v === '' ? null : mb_substr($v, 0, $limit);
            };

            $company->usersId = $userId;
            $company->businessKey = (string) $request->input('businessKey');
            $company->followBusiness();
            $company->autoTag = $request->input('autoTag');
            $company->autoTagWords = $str('autoTagWords', 2000);
            $company->mailboxMode = $request->input('mailboxMode');
            $company->fromName = $str('fromName');
            $company->fromEmail = $str('fromEmail') ? mb_strtolower($str('fromEmail')) : null;
            $company->smtpHost = $str('smtpHost');
            $company->smtpPort = $request->filled('smtpPort') ? (int) $request->input('smtpPort') : null;
            $company->smtpUsername = $str('smtpUsername');
            $company->smtpEncryption = $request->input('smtpEncryption') ?: 'tls';
            $company->imapHost = $str('imapHost');
            $company->imapPort = $request->filled('imapPort') ? (int) $request->input('imapPort') : null;
            $company->imapEncryption = $request->input('imapEncryption') ?: 'ssl';
            $company->imapFolder = $str('imapFolder', 120) ?: 'INBOX';
            $company->dailySendCap = (int) $request->input('dailySendCap');
            $company->warmupEnabled = $request->boolean('warmupEnabled');
            $company->warmupStartCap = (int) $request->input('warmupStartCap');
            $company->warmupIncrementPerDay = (int) $request->input('warmupIncrementPerDay');
            $company->signature = $str('signature', 2000);

            // The slow start begins with the first email that really goes out of this
            // mailbox; a date typed in by hand still wins.
            if ($request->filled('warmupStartedOn')) {
                $company->warmupStartedOn = Carbon::parse($request->input('warmupStartedOn'))->toDateString();
            }

            // Blank = keep the stored password.
            if (trim((string) $request->input('smtpPassword', '')) !== '') {
                $company->smtpPassword = trim((string) $request->input('smtpPassword'));
            }

            if ($request->boolean('imapSameLogin')) {
                $company->imapUsername = $company->smtpUsername;
                if (!empty($company->smtpPassword)) {
                    $company->imapPassword = $company->smtpPassword;
                }
            } else {
                $company->imapUsername = $str('imapUsername');
                if (trim((string) $request->input('imapPassword', '')) !== '') {
                    $company->imapPassword = trim((string) $request->input('imapPassword'));
                }
            }

            if ($company->exists && $company->isDirty(self::SMTP_FIELDS)) {
                $company->smtpTestStatus = null;
                $company->smtpTestError = null;
            }

            if ($company->exists && $company->isDirty(self::IMAP_FIELDS)) {
                $company->imapTestStatus = null;
                $company->imapTestError = null;
            }

            $isNew = !$company->exists;
            $company->save();

            $tagged = 0;
            if ($request->boolean('applyToPast') && $company->autoTag !== OutreachCompany::TAG_OFF) {
                $tagged = CompanyTagger::applyToPast($company);
            }

            Log::info('[OutreachEngine] Company ' . ($isNew ? 'added' : 'saved') . ': ' . $company->id . ' for user ' . $userId);

            $message = ($isNew ? 'Set up ' : 'Saved ') . $company->name . '.';
            if ($request->boolean('applyToPast')) {
                $message .= ' ' . ($tagged === 1 ? '1 past search' : $tagged . ' past searches') . ' tagged.';
            }

            return response()->json(['success' => true, 'message' => $message, 'data' => self::present($company->fresh(), $userId)]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Saving a company failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The company could not be saved.'], 500);
        }
    }

    public function destroy(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $company = $this->find($request, $userId);

            if (!$company) {
                return response()->json(['success' => false, 'message' => 'That company was not found.'], 404);
            }

            $flows = OutreachFlow::query()->active()->forUser($userId)->where('companyId', $company->id)->pluck('name')->all();

            if (!empty($flows)) {
                return response()->json(['success' => false, 'message' => 'These flows email for ' . $company->name . ': '
                    . implode(', ', array_slice($flows, 0, 5)) . (count($flows) > 5 ? ', ...' : '')
                    . '. Give them another company (or delete them) first.'], 422);
            }

            $company->update(['delete_status' => 'deleted']);
            OutreachBatchCompany::query()->forUser($userId)->where('companyId', $company->id)->delete();

            return response()->json(['success' => true, 'message' => $company->name . ' is no longer set up here. Its conversations stay in the Inbox under All.']);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Deleting a company failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The company could not be deleted.'], 500);
        }
    }

    /** Tag the past searches its rule matches. */
    public function applyTags(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $company = $this->find($request, $userId);

            if (!$company) {
                return response()->json(['success' => false, 'message' => 'That company was not found.'], 404);
            }

            if ($company->autoTag === OutreachCompany::TAG_OFF) {
                return response()->json(['success' => false, 'message' => $company->name . ' tags searches only by hand. Set its rule first.'], 422);
            }

            $tagged = CompanyTagger::applyToPast($company);

            return response()->json(['success' => true, 'message' => ($tagged === 0 ? 'No more past searches match.' : ($tagged === 1 ? '1 past search' : $tagged . ' past searches') . ' tagged with ' . $company->name . '.'),
                'data' => self::present($company, $userId)]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Tagging past searches failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The past searches could not be tagged.'], 500);
        }
    }

    /** Connect and sign in to the company's SMTP; with testEmail, send one test email. */
    public function testSmtp(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $company = $this->find($request, $userId);

            if (!$company) {
                return response()->json(['success' => false, 'message' => 'That company was not found.'], 404);
            }

            if ($company->usesMainMailbox()) {
                return response()->json(['success' => false, 'message' => $company->name . ' sends from the main mailbox. Test it in Mailbox > Settings > Sending.']);
            }

            if (!$company->smtpConfigured()) {
                return response()->json(['success' => false, 'message' => 'Fill in the From address, SMTP host, port, username and password, then save.']);
            }

            $view = MailboxSettings::over($this->resolver->forUser($userId), $company);
            $mailer = app()->makeWith(SmtpMailerService::class, ['settings' => $view]);
            $testEmail = trim((string) $request->input('testEmail', ''));

            if ($testEmail !== '') {
                if (!filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                    return response()->json(['success' => false, 'message' => 'That test address is not a valid email address.']);
                }

                $sent = $mailer->send($testEmail, (string) $view->smtpFromName, $company->name . ' mailbox test',
                    '<p>This is a test from Lead Finder, sent from ' . e((string) $company->fromEmail) . ' through ' . e((string) $company->smtpHost) . '.</p>'
                    . '<p style="color:#6c757d;font-size:12px;">Sent ' . Carbon::now('Asia/Manila')->format('M j, Y g:i A') . ' (Asia/Manila)</p>');
                $ok = (bool) ($sent['success'] ?? false);
                $this->stamp($company, 'smtp', $ok, $sent['error'] ?? null);

                return response()->json(['success' => $ok, 'message' => $ok
                    ? 'Test email sent to ' . $testEmail . '. Check the inbox and the spam folder.'
                    : (($sent['error'] ?? '') ?: 'The test email could not be sent.'), 'data' => self::present($company, $userId)]);
            }

            $result = $mailer->testConnection();
            $ok = (bool) ($result['success'] ?? false);
            $this->stamp($company, 'smtp', $ok, $result['error'] ?? null);

            return response()->json(['success' => $ok, 'message' => $ok
                ? 'Signed in to ' . $company->smtpHost . ':' . $company->smtpPort . ' as ' . $company->smtpUsername . '.'
                : (($result['error'] ?? '') ?: 'The SMTP server refused the connection.'), 'data' => self::present($company, $userId)]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Company SMTP test failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The SMTP test could not be completed: ' . $e->getMessage()]);
        }
    }

    /** Sign in to the company's IMAP and open its folder. */
    public function testImap(Request $request)
    {
        try {
            $userId = (int) Auth::id();
            $company = $this->find($request, $userId);

            if (!$company) {
                return response()->json(['success' => false, 'message' => 'That company was not found.'], 404);
            }

            if ($company->usesMainMailbox()) {
                return response()->json(['success' => false, 'message' => $company->name . ' reads the main mailbox. Test it in Mailbox > Settings > Reading.']);
            }

            if (!$company->imapConfigured()) {
                return response()->json(['success' => false, 'message' => 'Fill in the IMAP host, port, username and password, then save.']);
            }

            $view = MailboxSettings::over($this->resolver->forUser($userId), $company);
            $result = app()->makeWith(ImapClientService::class, ['settings' => $view])->testConnection();
            $ok = (bool) ($result['success'] ?? false);
            $this->stamp($company, 'imap', $ok, $result['error'] ?? null);

            return response()->json(['success' => $ok, 'message' => $ok
                ? 'Signed in and opened ' . ($company->imapFolder ?: 'INBOX') . ' on ' . $company->imapHost . '.'
                : (($result['error'] ?? '') ?: 'The IMAP server refused the connection.'), 'data' => self::present($company, $userId)]);
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Company IMAP test failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The IMAP test could not be completed: ' . $e->getMessage()]);
        }
    }

    /** A company for the pages: never a password, only whether one is set. */
    public static function present(OutreachCompany $c, int $userId): array
    {
        $flows = OutreachFlow::query()->active()->forUser($userId)->where('companyId', $c->id)->get(['id', 'name', 'status']);
        $business = $c->business();

        return [
            'id' => (int) $c->id,
            'businessKey' => $business ? (string) $c->businessKey : null,
            'name' => (string) $c->name,
            'website' => (string) $c->website,
            'color' => $c->badgeColor(),
            'icon' => $business['icon'] ?? null,
            'autoTag' => (string) $c->autoTag,
            'autoTagWords' => (string) $c->autoTagWords,
            'tagRule' => $c->tagRuleText(),
            'mailboxMode' => (string) $c->mailboxMode,
            'mailboxKey' => $c->mailboxKey(),
            'fromName' => (string) $c->fromName,
            'fromEmail' => (string) $c->fromEmail,
            'smtpHost' => (string) $c->smtpHost,
            'smtpPort' => $c->smtpPort,
            'smtpUsername' => (string) $c->smtpUsername,
            'smtpPasswordSet' => !empty($c->rawSecret('smtpPassword')),
            'smtpEncryption' => (string) ($c->smtpEncryption ?: 'tls'),
            'imapHost' => (string) $c->imapHost,
            'imapPort' => $c->imapPort,
            'imapUsername' => (string) $c->imapUsername,
            'imapPasswordSet' => !empty($c->rawSecret('imapPassword')),
            'imapEncryption' => (string) ($c->imapEncryption ?: 'ssl'),
            'imapFolder' => (string) ($c->imapFolder ?: 'INBOX'),
            'dailySendCap' => (int) $c->dailySendCap,
            'warmupEnabled' => (bool) $c->warmupEnabled,
            'warmupStartCap' => (int) $c->warmupStartCap,
            'warmupIncrementPerDay' => (int) $c->warmupIncrementPerDay,
            'warmupStartedOn' => $c->warmupStartedOn ? Carbon::parse($c->warmupStartedOn)->toDateString() : null,
            'signature' => (string) $c->signature,
            'smtpReady' => $c->smtpConfigured(),
            'imapReady' => $c->imapConfigured(),
            'smtpTestStatus' => $c->smtpTestStatus,
            'smtpTestError' => $c->smtpTestError,
            'smtpTestedAt' => $c->smtpTestedAt ? $c->smtpTestedAt->format('M j, g:i A') : null,
            'imapTestStatus' => $c->imapTestStatus,
            'imapTestError' => $c->imapTestError,
            'imapTestedAt' => $c->imapTestedAt ? $c->imapTestedAt->format('M j, g:i A') : null,
            'lastFetchAt' => $c->lastFetchAt ? $c->lastFetchAt->format('M j, g:i A') : null,
            'lastFetchError' => $c->lastFetchError,
            'capToday' => $c->effectiveDailyCap(),
            'slowStartDay' => $c->slowStartDay(),
            'slowStartFullDay' => $c->slowStartFullDay(),
            'searches' => OutreachBatchCompany::query()->forUser($userId)->where('companyId', $c->id)->count(),
            'flows' => $flows->map(function ($f) {
                return ['id' => (int) $f->id, 'name' => (string) $f->name, 'on' => $f->status === OutreachFlow::STATUS_ON];
            })->values(),
            // DMARC of the domain it sends from, as last checked (Mailbox > Settings > DNS & DMARC)
            'dmarc' => self::dmarcOf($c, $userId),
        ];
    }

    protected static function dmarcOf(OutreachCompany $c, int $userId): ?array
    {
        try {
            $address = $c->usesMainMailbox()
                ? (string) app(SettingsResolver::class)->forUser($userId)->smtpFromEmail
                : (string) $c->fromEmail;

            return app(SenderDns::class)->summaryFor($userId, $address);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function find(Request $request, int $userId): ?OutreachCompany
    {
        $id = (int) $request->input('id');

        return $id > 0 && OutreachCompany::tableExists()
            ? OutreachCompany::query()->active()->forUser($userId)->where('id', $id)->first()
            : null;
    }

    protected function stamp(OutreachCompany $company, string $which, bool $ok, ?string $error): void
    {
        try {
            $company->forceFill([
                $which . 'TestStatus' => $ok ? OutreachSetting::STATUS_SUCCESS : OutreachSetting::STATUS_FAILED,
                $which . 'TestError' => $ok ? null : mb_substr((string) $error, 0, 250),
                $which . 'TestedAt' => Carbon::now('Asia/Manila'),
            ])->save();
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Could not record the company mailbox test: ' . $e->getMessage());
        }
    }
}
