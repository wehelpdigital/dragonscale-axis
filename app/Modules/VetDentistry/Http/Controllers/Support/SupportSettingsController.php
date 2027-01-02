<?php

namespace App\Modules\VetDentistry\Http\Controllers\Support;

use App\Models\User;
use App\Modules\VetDentistry\Models\VdSupportSetting;
use App\Modules\VetDentistry\Models\VdWpSite;
use App\Modules\VetDentistry\Services\Keap\KeapClient;
use App\Modules\VetDentistry\Services\Keap\KeapError;
use App\Modules\VetDentistry\Services\Support\ImapSupportReader;
use App\Modules\VetDentistry\Services\Support\SmtpSupportSender;
use App\Modules\VetDentistry\Services\Support\SupportAi;
use App\Modules\VetDentistry\Services\Support\SupportCourse;
use App\Modules\VetDentistry\Services\Support\SupportMail;
use App\Modules\VetDentistry\Services\Support\SupportMailReader;
use App\Modules\VetDentistry\Services\Support\SupportMailSender;
use App\Modules\VetDentistry\Services\Support\SupportSettings;
use App\Modules\VetDentistry\Services\Support\SupportWorker;
use App\Modules\VetDentistry\Services\WordPress\WpClient;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Email support > Settings: the support mailbox, Keap's key, the course site, the AI, tickets. Secrets are never sent back to the page. */
class SupportSettingsController extends SupportBaseController
{
    public function index()
    {
        $installed = $this->installed();
        $g = fn ($k, $d = null) => $installed ? SupportSettings::get($k, $d) : $d;

        return view('vd::support.settings', $this->top('settings') + [
            's' => [
                'imapHost' => $g('mail.imap.host', ''), 'imapPort' => $g('mail.imap.port', 993), 'imapEncryption' => $g('mail.imap.encryption', 'ssl'),
                'imapUsername' => $g('mail.imap.username', ''), 'imapPassword' => $installed && VdSupportSetting::has('mail.imap.password'), 'imapFolder' => $g('mail.imap.folder', 'INBOX'),
                'smtpHost' => $g('mail.smtp.host', ''), 'smtpPort' => $g('mail.smtp.port', 587), 'smtpEncryption' => $g('mail.smtp.encryption', 'tls'),
                'smtpUsername' => $g('mail.smtp.username', ''), 'smtpPassword' => $installed && VdSupportSetting::has('mail.smtp.password'),
                'fromEmail' => $g('mail.from.email', ''), 'fromName' => $g('mail.from.name', ''), 'signature' => $g('mail.signature', ''),
                'mailOn' => (bool) $g('mail.on', false), 'firstDays' => (int) $g('mail.firstDays', 2),
                'lastReadAt' => $g('mail.lastReadAt'), 'lastTriedAt' => $g('mail.lastTriedAt'), 'lastError' => $g('mail.lastError'),
                'keapMasked' => $installed ? VdSupportSetting::masked('keap.key') : null, 'keapApp' => $g('keap.app', ''), 'keapTested' => $g('keap.testedAt'),
                'courseSiteId' => (int) $g('course.siteId', 0),
                'autoDraft' => (bool) $g('ai.autoDraft', false), 'perMinute' => (int) $g('ai.perMinute', 3), 'maxLookups' => (int) $g('ai.maxLookups', 6),
                'defaultAssignee' => (int) $g('tickets.defaultAssignee', 0), 'threadDays' => (int) $g('tickets.threadDays', 7),
            ],
            'courseSites' => $installed && Schema::hasTable('vd_wp_sites') ? VdWpSite::active()->role('course')->orderByDesc('id')->get(['id', 'name', 'url', 'status']) : collect(),
            'users' => User::query()->orderBy('name')->get(['id', 'name']),
            'aiReady' => $installed && SupportAi::available(),
            'studioSettings' => Route::has('studio-settings.index') ? route('studio-settings.index') : null,
            'urls' => ['save' => route('vd-support.settings-save'), 'test' => route('vd-support.settings-test')],
        ]);
    }

    public function save(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('Email support is not installed yet (php artisan migrate).', 503);
        }
        $section = (string) $request->input('section');
        $by = (int) Auth::id();
        switch ($section) {
            case 'mailbox':
                $v = Validator::make($request->all(), $this->mailRules(), $this->mailMessages());
                if ($v->fails()) {
                    return $this->fail($v->errors()->first());
                }
                foreach ($this->mailMap() as $field => $key) {
                    if (in_array($field, ['imapPassword', 'smtpPassword'], true)) {
                        if ((string) $request->input($field, '') !== '') {
                            SupportSettings::put($key, (string) $request->input($field), $by);
                        }
                        continue;
                    }
                    SupportSettings::put($key, trim((string) $request->input($field, '')), $by);
                }
                SupportSettings::put('mail.signature', (string) $request->input('signature', ''), $by);
                SupportSettings::put('mail.firstDays', max(1, min(14, (int) $request->input('firstDays', 2))), $by);
                $on = $request->boolean('mailOn');
                if ($on && ! SupportSettings::imapReady()) {
                    SupportSettings::put('mail.on', false, $by);

                    return $this->fail('Saved, but reading stays off: fill in the IMAP host, port, username and password first.');
                }
                SupportSettings::put('mail.on', $on, $by);

                return $this->ok($on ? 'Saved. The mailbox is read every minute.' : 'Saved. Reading the mailbox is off.');
            case 'keap':
                $v = Validator::make($request->all(), ['keapKey' => 'nullable|string|max:300', 'keapApp' => ['nullable', 'regex:/^[A-Za-z0-9]{2,20}$/']],
                    ['keapKey.max' => 'That key is too long.', 'keapApp.regex' => 'The Keap app name is the letters and digits before .infusionsoft.com (e.g. ab123).']);
                if ($v->fails()) {
                    return $this->fail($v->errors()->first());
                }
                if ($request->boolean('removeKey')) {
                    VdSupportSetting::forget('keap.key');
                } elseif (trim((string) $request->input('keapKey', '')) !== '') {
                    SupportSettings::put('keap.key', trim((string) $request->input('keapKey')), $by);
                }
                SupportSettings::put('keap.app', strtolower(trim((string) $request->input('keapApp', ''))), $by);

                return $this->ok($request->boolean('removeKey') ? 'The Keap key was removed.' : 'Saved.', ['masked' => VdSupportSetting::masked('keap.key')]);
            case 'course':
                $id = (int) $request->input('courseSiteId', 0);
                if ($id && ! VdWpSite::active()->role('course')->whereKey($id)->exists()) {
                    return $this->fail('That course site was not found.');
                }
                SupportSettings::put('course.siteId', $id ?: null, $by);

                return $this->ok('Saved.');
            case 'ai':
                SupportSettings::put('ai.autoDraft', $request->boolean('autoDraft'), $by);
                SupportSettings::put('ai.perMinute', max(1, min(10, (int) $request->input('perMinute', 3))), $by);
                SupportSettings::put('ai.maxLookups', max(1, min(10, (int) $request->input('maxLookups', 6))), $by);

                return $this->ok($request->boolean('autoDraft') ? 'Saved. The AI drafts replies to new emails by itself; they wait for your approval.' : 'Saved. The AI writes only when you press Write with AI.');
            case 'tickets':
                $assignee = (int) $request->input('defaultAssignee', 0);
                if ($assignee && ! User::whereKey($assignee)->exists()) {
                    return $this->fail('That person was not found.');
                }
                SupportSettings::put('tickets.defaultAssignee', $assignee ?: null, $by);
                SupportSettings::put('tickets.threadDays', max(1, min(30, (int) $request->input('threadDays', 7))), $by);

                return $this->ok('Saved.');
        }

        return $this->fail('Unknown section.');
    }

    public function test(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('Email support is not installed yet (php artisan migrate).', 503);
        }
        $what = (string) $request->input('what');
        switch ($what) {
            case 'imap':
            case 'smtp':
                $v = Validator::make($request->all(), $this->mailRules(), $this->mailMessages());
                if ($v->fails()) {
                    return $this->fail($v->errors()->first());
                }
                $s = $this->formSettings($request);
                if ($what === 'imap') {
                    $r = app()->bound(SupportMailReader::class) ? app(SupportMailReader::class)->test() : (new ImapSupportReader($s))->test();
                } else {
                    $r = app()->bound(SupportMailSender::class) ? app(SupportMailSender::class)->test() : (new SmtpSupportSender($s))->test();
                }

                return ! empty($r['success']) ? $this->ok($what === 'imap' ? 'Reading works: DS AXIS logged in and opened the folder.' : 'Sending works: DS AXIS logged in to the mail server (nothing was sent).')
                    : $this->fail(($what === 'imap' ? 'Reading did not work: ' : 'Sending did not work: ') . ($r['error'] ?? 'no answer'));
            case 'keap':
                $key = trim((string) $request->input('keapKey', ''));
                try {
                    $client = $key !== '' ? KeapClient::withKey($key) : KeapClient::make();
                    $client->test();
                } catch (KeapError $e) {
                    return $this->fail($e->getMessage());
                }
                if ($key === '') {
                    SupportSettings::put('keap.testedAt', Carbon::now('Asia/Manila')->format('Y-m-d H:i'), (int) Auth::id());
                }

                return $this->ok('Keap answered: the key works.' . ($key !== '' ? ' Press Save to keep it.' : ''));
            case 'course':
                $site = SupportCourse::site();
                if (! $site) {
                    return $this->fail(SupportCourse::missing()['message']);
                }
                $r = WpClient::for($site)->check();

                return ! empty($r['ok']) ? $this->ok('The course site answered (' . ($r['data']['name'] ?? $site->name) . ($r['data']['learndash'] ?? null ? ', LearnDash ' . $r['data']['learndash'] : '') . ', Keap by ' . ($r['data']['keap_bridge'] ?? 'none') . ').')
                    : $this->fail('The course site did not answer: ' . ($r['message'] ?? ''));
            case 'read':
                if (! SupportMail::canRead()) {
                    return $this->fail('Fill in and save the IMAP settings first.');
                }
                @set_time_limit(120);
                $said = SupportWorker::read(Carbon::now('Asia/Manila'), true);
                $error = SupportSettings::get('mail.lastError');

                return $error && str_starts_with($said, 'mailbox:') ? $this->fail('The mailbox could not be read: ' . $error) : $this->ok($said !== '' ? ucfirst($said) . '.' : 'Read: nothing new.');
        }

        return $this->fail('Unknown test.');
    }

    /** The form's mailbox values over the saved ones (a password left empty keeps the saved one). */
    private function formSettings(Request $request)
    {
        $s = SupportSettings::outreach();
        $s->fill([
            'imapHost' => trim((string) $request->input('imapHost', $s->imapHost)), 'imapPort' => (int) $request->input('imapPort', $s->imapPort),
            'imapEncryption' => (string) $request->input('imapEncryption', $s->imapEncryption), 'imapUsername' => trim((string) $request->input('imapUsername', $s->imapUsername)),
            'imapFolder' => trim((string) $request->input('imapFolder', '')) ?: 'INBOX',
            'smtpHost' => trim((string) $request->input('smtpHost', $s->smtpHost)), 'smtpPort' => (int) $request->input('smtpPort', $s->smtpPort),
            'smtpEncryption' => (string) $request->input('smtpEncryption', $s->smtpEncryption), 'smtpUsername' => trim((string) $request->input('smtpUsername', $s->smtpUsername)),
            'smtpFromEmail' => strtolower(trim((string) $request->input('fromEmail', ''))) ?: $s->smtpFromEmail,
        ]);
        if ((string) $request->input('imapPassword', '') !== '') {
            $s->imapPassword = (string) $request->input('imapPassword');
        }
        if ((string) $request->input('smtpPassword', '') !== '') {
            $s->smtpPassword = (string) $request->input('smtpPassword');
        }

        return $s;
    }

    private function mailMap(): array
    {
        return ['imapHost' => 'mail.imap.host', 'imapPort' => 'mail.imap.port', 'imapEncryption' => 'mail.imap.encryption', 'imapUsername' => 'mail.imap.username',
            'imapPassword' => 'mail.imap.password', 'imapFolder' => 'mail.imap.folder', 'smtpHost' => 'mail.smtp.host', 'smtpPort' => 'mail.smtp.port',
            'smtpEncryption' => 'mail.smtp.encryption', 'smtpUsername' => 'mail.smtp.username', 'smtpPassword' => 'mail.smtp.password',
            'fromEmail' => 'mail.from.email', 'fromName' => 'mail.from.name'];
    }

    private function mailRules(): array
    {
        return [
            'imapHost' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.\-]+$/'], 'imapPort' => 'nullable|integer|min:1|max:65535', 'imapEncryption' => 'nullable|in:ssl,tls,none',
            'imapUsername' => 'nullable|string|max:190', 'imapPassword' => 'nullable|string|max:300', 'imapFolder' => 'nullable|string|max:120',
            'smtpHost' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.\-]+$/'], 'smtpPort' => 'nullable|integer|min:1|max:65535', 'smtpEncryption' => 'nullable|in:ssl,tls,none',
            'smtpUsername' => 'nullable|string|max:190', 'smtpPassword' => 'nullable|string|max:300',
            'fromEmail' => 'nullable|email|max:190', 'fromName' => 'nullable|string|max:120', 'signature' => 'nullable|string|max:3000',
        ];
    }

    private function mailMessages(): array
    {
        return [
            'imapHost.regex' => 'The IMAP host is a name like mail.example.com.', 'smtpHost.regex' => 'The SMTP host is a name like mail.example.com.',
            'imapPort.integer' => 'The IMAP port is a number (993 for SSL).', 'smtpPort.integer' => 'The SMTP port is a number (587 for TLS, 465 for SSL).',
            'fromEmail.email' => 'The From address is not an email address.', 'signature.max' => 'The signature is too long (3,000 letters at most).',
            '*.in' => 'Pick SSL, TLS or None.',
        ];
    }
}
