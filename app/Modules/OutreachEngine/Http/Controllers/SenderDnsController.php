<?php

namespace App\Modules\OutreachEngine\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\OutreachEngine\Models\OutreachSenderDomain;
use App\Modules\OutreachEngine\Services\Mailbox;
use App\Modules\OutreachEngine\Services\Mailboxes;
use App\Modules\OutreachEngine\Services\SenderDns;
use App\Modules\OutreachEngine\Services\SettingsResolver;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Settings > "DNS & DMARC" (2026-12-17): for the main mailbox or a company's, the domain it
 * sends from, its DMARC settings (policy, percentage, reports address), the mail provider and
 * DNS host (guessed, can be changed), and the records to add with the steps. See SenderDns.
 *
 * The window is asked for by mailbox ("main" or "c{companyId}"); a company on the main
 * mailbox gets the main mailbox's domain. The settings are kept per domain, so two mailboxes
 * on one domain share them.
 */
class SenderDnsController extends Controller
{
    protected SettingsResolver $resolver;

    public function __construct(SettingsResolver $resolver)
    {
        $this->resolver = $resolver;
    }

    /** Read again when opened, unless read in the last few minutes: records added since must show as there. */
    const FRESH_MINUTES = 5;

    public function show(Request $request)
    {
        return $this->respond($request, function (OutreachSenderDomain $row, SenderDns $dns, Mailbox $box, array $shared) {
            // (2026-12-17, the user: "No DMARC record found ... even if i already set it up": the
            // window showed the first read until "Check again" was pressed.)
            if (!$row->checkedAt || Carbon::parse($row->checkedAt)->lt(Carbon::now('Asia/Manila')->subMinutes(self::FRESH_MINUTES))) {
                $dns->check($row, (string) $box->settings->imapHost);
            }

            return $this->payload($row, $dns, $box, $shared);
        });
    }

    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'mailProvider' => ['required', Rule::in(array_keys(SenderDns::PROVIDERS))],
            'dnsHost' => ['required', Rule::in(array_keys(SenderDns::DNS_HOSTS))],
            'dkimSelector' => ['nullable', 'string', 'max:63', 'regex:/^[A-Za-z0-9][A-Za-z0-9_\-.]*$/'],
            'dmarcPolicy' => ['required', Rule::in(OutreachSenderDomain::POLICIES)],
            'dmarcPct' => ['required', 'integer', 'between:1,100'],
            'dmarcReportEmail' => ['nullable', 'email', 'max:190'],
        ], [
            'dkimSelector.regex' => 'A DKIM selector is one word of letters, numbers, - or _ (like google or s1).',
            'dmarcReportEmail.email' => 'The reports address must be an email address.',
            'dmarcPct.between' => 'The percentage is between 1 and 100.',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        return $this->respond($request, function (OutreachSenderDomain $row, SenderDns $dns, Mailbox $box, array $shared) use ($request) {
            $selector = trim((string) $request->input('dkimSelector', ''));
            $report = trim((string) $request->input('dmarcReportEmail', ''));

            $row->fill([
                'mailProvider' => (string) $request->input('mailProvider'),
                'dnsHost' => (string) $request->input('dnsHost'),
                'dkimSelector' => $selector !== '' ? strtolower($selector) : null,
                'dmarcPolicy' => (string) $request->input('dmarcPolicy'),
                'dmarcPct' => (int) $request->input('dmarcPct'),
                'dmarcReportEmail' => $report !== '' ? mb_strtolower($report) : null,
            ])->save();

            // Read again: the records may have been added meanwhile, and a new selector or
            // provider changes what DKIM is looked for under.
            $dns->check($row, (string) $box->settings->imapHost);

            return $this->payload($row, $dns, $box, $shared, 'Saved. Now add or change the records below where ' . $row->domain . '\'s DNS is kept.');
        });
    }

    public function check(Request $request)
    {
        return $this->respond($request, function (OutreachSenderDomain $row, SenderDns $dns, Mailbox $box, array $shared) {
            $dns->check($row, (string) $box->settings->imapHost);
            $summary = $dns->summary($row);

            return $this->payload($row, $dns, $box, $shared, 'Read ' . $row->domain . '\'s records: ' . $summary['label'] . '.');
        });
    }

    // ==================== helpers ====================

    /** Finds the mailbox and its domain's row, then runs $then (or answers why it cannot). */
    protected function respond(Request $request, callable $then)
    {
        try {
            $userId = (int) Auth::id();

            if (!OutreachSenderDomain::tableExists()) {
                return response()->json(['success' => false, 'message' => 'The DNS settings are not set up yet (a database update is waiting).'], 503);
            }

            $boxes = new Mailboxes($this->resolver->forUser($userId));
            $box = $this->mailbox($boxes, (string) $request->input('mailbox', 'main'));

            if (!$box) {
                return response()->json(['success' => false, 'message' => 'That mailbox was not found.'], 404);
            }

            $dns = app(SenderDns::class);
            $address = $box->address();
            $domain = $dns->domainOf($address);

            if ($domain === '') {
                return response()->json(['success' => false, 'message' => ($box->company ? $box->company->name . ' has' : 'The main mailbox has')
                    . ' no From address yet. Save one first: its domain is the one these records are for.'], 422);
            }

            $row = $dns->row($userId, $domain, $address);

            // The other mailboxes on this domain: the records cover them too.
            $shared = [];
            foreach ($boxes->all() as $other) {
                if ($other->key !== $box->key && $dns->domainOf($other->address()) === $domain) {
                    $shared[] = $other->label();
                }
            }

            return response()->json(['success' => true] + $then($row, $dns, $box, $shared));
        } catch (\Throwable $e) {
            Log::error('[OutreachEngine] Sender DNS failed: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => 'The DNS settings could not be loaded. Try again in a moment.'], 500);
        }
    }

    /** "main", "c{id}" (a company with its own mailbox, or on the main one). */
    protected function mailbox(Mailboxes $boxes, string $key): ?Mailbox
    {
        if ($key === 'main') {
            return $boxes->main();
        }

        if (!preg_match('/^c(\d+)$/', $key, $m)) {
            return null;
        }

        $company = $boxes->company((int) $m[1]);
        if (!$company || $company->delete_status !== 'active' || (int) $company->usersId !== (int) Auth::id()) {
            return null;
        }

        return $boxes->forCompanyId((int) $company->id);
    }

    protected function payload(OutreachSenderDomain $row, SenderDns $dns, Mailbox $box, array $shared, string $message = ''): array
    {
        return [
            'message' => $message,
            'data' => $dns->present($row, $box->address()) + [
                'mailbox' => $box->key,
                'mailboxLabel' => $box->label(),
                'onMain' => $box->isMain(),
                'sharedWith' => $shared,
            ],
        ];
    }
}
