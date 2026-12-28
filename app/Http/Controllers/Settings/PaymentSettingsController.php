<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController;
use App\Http\Controllers\Controller;
use App\Models\AsSiteSetting;
use App\Models\PayAccount;
use App\Services\Payments\PayMirror;
use App\Services\Payments\PaySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Settings > Payments (2026-12-29, out of LemonJuice > Settings): how buyers pay,
 * for every business that sells on the web (PaySettings).
 *
 *   accounts   GCash and bank accounts, several of each: add, edit (with a QR
 *              picture), switch off, move up or down (the first ready one is the
 *              main one), remove
 *   settings   the AI receipt check, PayPal on/off and its Sandbox test, and which
 *              other businesses' checkouts get the main accounts (PayMirror)
 *
 * Every save copies the main accounts to the businesses switched on.
 */
class PaymentSettingsController extends Controller
{
    public function index()
    {
        if (! PaySettings::installed()) {
            return view('settings.not-installed', ['title' => 'Payments']);
        }
        $pp = PaySettings::paypalAccount();

        return view('settings.payments', [
            'accounts' => [
                'gcash' => PaySettings::accounts(PayAccount::GCASH),
                'bank' => PaySettings::accounts(PayAccount::BANK),
            ],
            'main' => [
                'gcash' => PaySettings::main(PayAccount::GCASH)?->id,
                'bank' => PaySettings::main(PayAccount::BANK)?->id,
            ],
            'settings' => PaySettings::settings(),
            'paypal' => [
                'source' => $pp['source'], 'mode' => $pp['mode'], 'hasCredentials' => $pp['clientId'] !== '' && $pp['secret'] !== '',
                'ready' => PaySettings::paypalReady(), 'sandboxSet' => PaySettings::paypalSandboxSet(),
            ],
            'mirror' => PayMirror::preview(),
            'max' => PaySettings::MAX_ACCOUNTS,
        ]);
    }

    /** The shared switches: the AI receipt check, PayPal, and the businesses the main accounts are copied to. */
    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'reviewHours' => ['required', 'integer', 'min:1', 'max:168'],
            'receiptGuide' => ['nullable', 'string', 'max:4000'],
        ], [
            'reviewHours.required' => 'Say within how many hours a person checks a payment.',
        ]);
        if ($validator->fails()) {
            return redirect()->route('settings-payments.index')->withErrors($validator)->withInput()->with('error', $validator->errors()->first());
        }

        $values = [
            'aiCheck' => $request->boolean('aiCheck'),
            'aiAutoApprove' => $request->boolean('aiAutoApprove'),
            'reviewHours' => (int) $request->input('reviewHours'),
            'receiptGuide' => trim((string) $request->input('receiptGuide', '')),
            'paypalEnabled' => $request->boolean('paypalEnabled'),
            'paypalSandbox' => $request->boolean('paypalSandbox'),
            'useOnAnee' => $request->boolean('useOnAnee'),
            'useOnTouristGuide' => $request->boolean('useOnTouristGuide'),
        ];
        PaySettings::save($values, (int) Auth::id());

        $note = match (true) {
            ! $values['paypalEnabled'] => '',
            $values['paypalSandbox'] && ! PaySettings::paypalReady() => ' PayPal stays off for buyers: the Sandbox test is on, but MEETLY_PAYPAL_CLIENT_ID_SANDBOX / MEETLY_PAYPAL_SECRET_SANDBOX are not set (the live account is never used for it).',
            ! PaySettings::paypalReady() => ' PayPal stays off for buyers until a PayPal account is set (MEETLY_PAYPAL_* or Games › Website › Payments).',
            $values['paypalSandbox'] => ' PayPal now takes fake money from PayPal\'s Sandbox only: real buyers cannot pay with PayPal until you switch the test off.',
            default => '',
        };

        return $this->back('Payment settings saved.'.$note);
    }

    /** Add or edit one GCash or bank account (with its QR picture). */
    public function saveAccount(Request $request)
    {
        $id = (int) $request->input('id');
        $account = $id ? PayAccount::active()->find($id) : null;
        if ($id && ! $account) {
            return redirect()->route('settings-payments.index')->with('error', 'That account is not there any more.');
        }
        $method = $account ? $account->method : (string) $request->input('method');
        $request->merge(['accountNumber' => trim((string) $request->input('accountNumber'))]);
        if ($method === PayAccount::GCASH) {
            $request->merge(['accountNumber' => (string) preg_replace('/^\+63/', '0', (string) preg_replace('/[\s\-]+/', '', (string) $request->input('accountNumber')))]);
        }

        $validator = Validator::make($request->all() + ['method' => $method], [
            'method' => ['required', 'in:gcash,bank'],
            'label' => ['nullable', 'string', 'max:80'],
            'bankName' => [$method === PayAccount::BANK ? 'required' : 'nullable', 'string', 'max:80'],
            'accountName' => ['required', 'string', 'max:80'],
            'accountNumber' => $method === PayAccount::GCASH
                ? ['required', 'regex:/^09\d{9}$/']
                : ['required', 'string', 'max:40', 'regex:/^[0-9][0-9 \-]{3,39}$/'],
            'nameOnReceipt' => ['nullable', 'string', 'max:80'],
            'branch' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
            'qrFile' => ['nullable', 'image', 'max:4096'],
        ], [
            'accountNumber.regex' => $method === PayAccount::GCASH ? 'A GCash number looks like 09XXXXXXXXX.' : 'An account number is digits (spaces and dashes are fine).',
            'accountNumber.required' => 'Type the account number.',
            'accountName.required' => 'Type the name on the account.',
            'bankName.required' => 'Type the bank (e.g. BDO, BPI, UnionBank).',
            'qrFile.image' => 'The QR code must be a picture (JPG, PNG or WebP).',
            'qrFile.max' => 'That picture is too big (4 MB at most).',
        ]);
        if ($validator->fails()) {
            return redirect()->route('settings-payments.index')->withErrors($validator)->withInput()
                ->with('error', $validator->errors()->first())->with('openAccount', $account ? $account->id : 'new-'.$method);
        }
        if (! $account && PaySettings::accounts($method)->count() >= PaySettings::MAX_ACCOUNTS) {
            return redirect()->route('settings-payments.index')->with('error', 'There are '.PaySettings::MAX_ACCOUNTS.' '.PayAccount::METHODS[$method].' accounts already: remove one first.');
        }

        $values = [
            'label' => trim((string) $request->input('label')) ?: null,
            'bankName' => $method === PayAccount::BANK ? trim((string) $request->input('bankName')) : null,
            'accountName' => trim((string) $request->input('accountName')),
            'accountNumber' => $method === PayAccount::GCASH ? (string) $request->input('accountNumber') : (string) preg_replace('/\s{2,}/', ' ', (string) $request->input('accountNumber')),
            'nameOnReceipt' => trim((string) $request->input('nameOnReceipt')) ?: null,
            'branch' => $method === PayAccount::BANK ? (trim((string) $request->input('branch')) ?: null) : null,
            'note' => trim((string) $request->input('note')) ?: null,
            'isEnabled' => $request->boolean('isEnabled'),
            'updatedBy' => (int) Auth::id(),
        ];

        $oldQr = $account?->qrPath;
        if ($request->hasFile('qrFile')) {
            $values['qrPath'] = (string) $request->file('qrFile')->store(PaySettings::QR_DIR, 'public');
        } elseif ($request->boolean('qrRemove')) {
            $values['qrPath'] = null;
        }

        if ($account) {
            $account->update($values);
        } else {
            $account = PayAccount::create($values + [
                'method' => $method,
                'sortOrder' => (int) PayAccount::active()->ofMethod($method)->max('sortOrder') + 1,
                'delete_status' => 'active',
            ]);
        }
        if (array_key_exists('qrPath', $values) && $oldQr && $oldQr !== $values['qrPath']) {
            $this->forgetQr($oldQr, $account->id);
        }

        $said = ($id ? 'Saved ' : 'Added ').$account->shortLabel().'.';
        if (! $account->isComplete()) {
            $said .= ' Buyers do not see it until it is complete.';
        } elseif (! $account->isEnabled) {
            $said .= ' It is switched off: buyers do not see it.';
        }

        return $this->back($said);
    }

    /** Switch an account on or off (JSON). */
    public function toggleAccount(Request $request)
    {
        $account = PayAccount::active()->find((int) $request->input('id'));
        if (! $account) {
            return response()->json(['success' => false, 'message' => 'That account is not there any more.'], 404);
        }
        $account->update(['isEnabled' => $request->boolean('on'), 'updatedBy' => (int) Auth::id()]);
        $copied = PayMirror::apply();

        return response()->json([
            'success' => true,
            'message' => $account->shortLabel().($account->isEnabled ? ' is on: buyers can pay into it.' : ' is off: buyers no longer see it.'),
            'data' => ['ready' => $account->isReady(), 'main' => [
                'gcash' => PaySettings::main(PayAccount::GCASH)?->id,
                'bank' => PaySettings::main(PayAccount::BANK)?->id,
            ], 'copied' => $copied],
        ]);
    }

    /** One place up or down in its list (the first ready one is the main one). */
    public function moveAccount(Request $request)
    {
        $account = PayAccount::active()->find((int) $request->input('id'));
        if (! $account) {
            return redirect()->route('settings-payments.index')->with('error', 'That account is not there any more.');
        }
        $list = PaySettings::accounts($account->method)->values();
        $at = $list->search(fn (PayAccount $a) => $a->id === $account->id);
        $to = $request->input('dir') === 'up' ? $at - 1 : $at + 1;
        if ($at === false || $to < 0 || $to >= $list->count()) {
            return redirect()->route('settings-payments.index');
        }
        $ids = $list->pluck('id')->all();
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        DB::transaction(function () use ($ids) {
            foreach ($ids as $i => $accountId) {
                PayAccount::whereKey($accountId)->update(['sortOrder' => $i + 1]);
            }
        });

        return $this->back('Moved '.$account->shortLabel().' '.($request->input('dir') === 'up' ? 'up' : 'down').'.');
    }

    /** Remove an account (kept with delete_status, so the payments made into it still show it). */
    public function deleteAccount(Request $request)
    {
        $account = PayAccount::active()->find((int) $request->input('id'));
        if (! $account) {
            return response()->json(['success' => false, 'message' => 'That account is not there any more.'], 404);
        }
        $account->update(['delete_status' => 'deleted', 'isEnabled' => false, 'updatedBy' => (int) Auth::id()]);
        $copied = PayMirror::apply();

        return response()->json(['success' => true, 'message' => 'Removed '.$account->shortLabel().'. Buyers no longer see it.', 'data' => ['copied' => $copied]]);
    }

    /** Back to the page, after copying the main accounts to the businesses switched on. */
    private function back(string $said)
    {
        $copied = PayMirror::apply();
        $failed = array_filter($copied, fn ($c) => ! $c['ok']);
        $redirect = redirect()->route('settings-payments.index')->with('success', $said.($copied && ! $failed ? ' '.implode(' ', array_column($copied, 'message')) : ''));

        return $failed ? $redirect->with('warning', implode(' ', array_column($failed, 'message'))) : $redirect;
    }

    /** A QR picture no account uses any more (only those uploaded to Settings > Payments or to LemonJuice). */
    private function forgetQr(string $path, int $exceptId): void
    {
        if (! str_starts_with($path, PaySettings::QR_DIR.'/') && ! str_starts_with($path, 'meetly/pay/')) {
            return;
        }
        if (PayAccount::where('qrPath', $path)->where('id', '!=', $exceptId)->exists()) {
            return;
        }
        try {
            // Copied to anee.io's checkout (PayMirror): it still shows it.
            if (Schema::hasTable('as_site_settings') && str_contains((string) AsSiteSetting::get(AnisystemOrdersController::PAY_KEY, ''), $path)) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }
        try {
            Storage::disk('public')->delete($path);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
