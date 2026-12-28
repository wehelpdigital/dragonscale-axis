<?php

namespace App\Services\Payments;

use App\Models\PayAccount;
use App\Models\PaySetting;
use App\Services\Games\GamesSiteSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Settings > Payments (2026-12-29): how buyers pay, shared by every business that
 * sells on the web (LemonJuice reads it all; anee.io's and TouristGuide.ph's
 * checkouts get the main accounts copied to them when switched on, PayMirror;
 * Salpakan Generals sells through Google Play).
 *
 *   accounts   several GCash accounts and several bank accounts (pay_accounts),
 *              each with its QR code; the buyer picks one, sends the money and
 *              uploads a screenshot of the receipt, which the AI reads against
 *              that account; the first ready one of each kind is the main one
 *   settings   the AI receipt check, PayPal on/off and its Sandbox test, and the
 *              businesses the main accounts are copied to (pay_settings "main")
 *
 * PayPal's client ID and secret are never stored here: MEETLY_PAYPAL_CLIENT_ID /
 * _SECRET / _MODE in the environment (the company PayPal app, named before this
 * page was shared; MEETLY_PAYPAL_*_SANDBOX for the Sandbox test), else the company
 * account saved in Games > Website > Payments.
 */
final class PaySettings
{
    public const METHODS = ['gcash' => 'GCash', 'bank' => 'Bank transfer', 'paypal' => 'PayPal'];

    public const DEFAULTS = [
        'aiCheck' => true,
        'aiAutoApprove' => true,
        'reviewHours' => 24,
        'receiptGuide' => '',
        'paypalEnabled' => false,
        // Test with PayPal's Sandbox (fake money): MEETLY_PAYPAL_CLIENT_ID_SANDBOX / _SECRET_SANDBOX.
        'paypalSandbox' => false,
        // Copy the main GCash and bank account to anee.io's checkout (its pay.manual).
        'useOnAnee' => false,
        // Copy the main GCash account to TouristGuide.ph's Gold Points top-up page (rg_settings).
        'useOnTouristGuide' => false,
    ];

    /** At most this many accounts of each kind. */
    public const MAX_ACCOUNTS = 12;

    public const QR_DIR = 'payments/qr';

    // ------------------------------------------------------------------
    // Settings

    public static function settings(): array
    {
        $s = array_replace(self::DEFAULTS, array_intersect_key(self::json(), self::DEFAULTS));
        foreach (self::DEFAULTS as $key => $default) {
            if (is_bool($default)) {
                $s[$key] = filter_var($s[$key], FILTER_VALIDATE_BOOLEAN);
            } elseif (is_string($default)) {
                $s[$key] = trim((string) $s[$key]);
            }
        }
        $s['reviewHours'] = max(1, min(168, (int) $s['reviewHours']));

        return $s;
    }

    public static function save(array $values, ?int $by = null): void
    {
        PaySetting::setJson('main', array_intersect_key(array_replace(self::settings(), $values), self::DEFAULTS), $by);
    }

    // ------------------------------------------------------------------
    // Accounts

    /** Every account (of one kind), in the order buyers see them; with $readyOnly, only those a buyer can pay into. */
    public static function accounts(?string $method = null, bool $readyOnly = false): Collection
    {
        if (! self::installed()) {
            return collect();
        }
        $accounts = PayAccount::active()->when($method, fn ($q) => $q->ofMethod($method))->ordered()->get();

        return $readyOnly ? $accounts->filter(fn (PayAccount $a) => $a->isReady())->values() : $accounts;
    }

    /** The main account of a kind: the first ready one. */
    public static function main(string $method): ?PayAccount
    {
        return self::accounts($method, true)->first();
    }

    public static function hasReady(string $method): bool
    {
        return self::main($method) !== null;
    }

    /** A ready account by its id (of the kind given). */
    public static function readyAccount(int $id, ?string $method = null): ?PayAccount
    {
        if (! self::installed() || $id <= 0) {
            return null;
        }
        $account = PayAccount::active()->whereKey($id)->when($method, fn ($q) => $q->ofMethod($method))->first();

        return $account && $account->isReady() ? $account : null;
    }

    public static function qrUrl(?string $path): ?string
    {
        $qr = trim((string) $path);
        if ($qr === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $qr)) {
            return $qr;
        }
        try {
            return Storage::disk('public')->url($qr);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * An account as a buyer sees it (GET /site, a checkout): never the admin's label
     * or the masked receipt name.
     *
     * @return array{id: int, method: string, bankName: ?string, accountName: string, accountNumber: string, accountNumberShown: string, branch: ?string, qrUrl: ?string, note: ?string}
     */
    public static function forBuyer(PayAccount $account): array
    {
        $number = $account->isGcash() ? $account->digits() : trim((string) $account->accountNumber);

        return [
            'id' => (int) $account->id,
            'method' => (string) $account->method,
            'bankName' => $account->isGcash() ? null : trim((string) $account->bankName),
            'accountName' => trim((string) $account->accountName),
            'accountNumber' => $number,
            'accountNumberShown' => PayAccount::spaced($number, $account->isGcash()),
            'branch' => $account->isGcash() ? null : (trim((string) $account->branch) ?: null),
            'qrUrl' => self::qrUrl($account->qrPath),
            'note' => trim((string) $account->note) ?: null,
        ];
    }

    /**
     * What a payment keeps of the account it was paid into (and is judged on later),
     * so editing or removing the account does not change it.
     */
    public static function snapshot(PayAccount $account): array
    {
        return self::forBuyer($account) + [
            'label' => trim((string) $account->label) ?: null,
            'nameOnReceipt' => $account->receiptName(),
        ];
    }

    /**
     * The ways to pay, for a checkout: the ready GCash and bank accounts, PayPal.
     *
     * @return array{gcash: list<array>, bank: list<array>, paypal: array{enabled: bool, mode: string}}
     */
    public static function options(bool $paypalAllowed = true): array
    {
        return [
            'gcash' => self::accounts('gcash', true)->map(fn (PayAccount $a) => self::forBuyer($a))->values()->all(),
            'bank' => self::accounts('bank', true)->map(fn (PayAccount $a) => self::forBuyer($a))->values()->all(),
            'paypal' => ['enabled' => $paypalAllowed && self::paypalReady(), 'mode' => self::paypalAccount()['mode']],
        ];
    }

    // ------------------------------------------------------------------
    // PayPal

    /**
     * The PayPal account checkouts use now (the secret never leaves the server):
     *
     *   Sandbox test on   MEETLY_PAYPAL_CLIENT_ID_SANDBOX / _SECRET_SANDBOX (else a
     *                     sandbox account below); none: PayPal stays off, never the
     *                     live account
     *   otherwise         MEETLY_PAYPAL_CLIENT_ID / _SECRET / _MODE when both are set,
     *                     else the company account of Games > Website > Payments
     *
     * Given a mode (a payment's paypalMode), the account of that mode, so an order is
     * looked up and captured where it was made after the switch is flipped.
     * Source: env-sandbox, env, games or none.
     */
    public static function paypalAccount(?string $mode = null): array
    {
        $accounts = self::paypalAccounts();
        $current = self::settings()['paypalSandbox']
            ? self::firstPaypal($accounts, 'sandbox')
            : ($accounts['env'] ?? $accounts['games'] ?? null);

        if ($mode !== 'live' && $mode !== 'sandbox') {
            return $current ?? ['clientId' => '', 'secret' => '', 'mode' => 'sandbox', 'source' => 'none'];
        }
        if ($current !== null && $current['mode'] === $mode) {
            return $current;
        }

        return self::firstPaypal($accounts, $mode) ?? ['clientId' => '', 'secret' => '', 'mode' => $mode, 'source' => 'none'];
    }

    /** MEETLY_PAYPAL_CLIENT_ID_SANDBOX and _SECRET_SANDBOX are both set. */
    public static function paypalSandboxSet(): bool
    {
        return isset(self::paypalAccounts()['env-sandbox']);
    }

    /** PayPal can be paid: switched on, with a client ID and a secret. */
    public static function paypalReady(): bool
    {
        if (! self::settings()['paypalEnabled']) {
            return false;
        }
        $pp = self::paypalAccount();

        return $pp['clientId'] !== '' && $pp['secret'] !== '';
    }

    /** Every PayPal account with a client ID and a secret, the Sandbox test's first. */
    private static function paypalAccounts(): array
    {
        $accounts = [];
        $pair = fn (string $id, string $secret) => [trim((string) config('meetly.paypal.'.$id, '')), trim((string) config('meetly.paypal.'.$secret, ''))];

        [$id, $secret] = $pair('sandbox_client_id', 'sandbox_secret');
        if ($id !== '' && $secret !== '') {
            $accounts['env-sandbox'] = ['clientId' => $id, 'secret' => $secret, 'mode' => 'sandbox', 'source' => 'env-sandbox'];
        }
        [$id, $secret] = $pair('client_id', 'secret');
        if ($id !== '' && $secret !== '') {
            $accounts['env'] = ['clientId' => $id, 'secret' => $secret, 'mode' => config('meetly.paypal.mode') === 'live' ? 'live' : 'sandbox', 'source' => 'env'];
        }
        try {
            $pp = GamesSiteSettings::paypal();
            if ((string) $pp['clientId'] !== '' && (string) $pp['secret'] !== '') {
                $accounts['games'] = ['clientId' => (string) $pp['clientId'], 'secret' => (string) $pp['secret'], 'mode' => $pp['mode'] === 'live' ? 'live' : 'sandbox', 'source' => 'games'];
            }
        } catch (\Throwable $e) {
            // No games settings: no company account.
        }

        return $accounts;
    }

    private static function firstPaypal(array $accounts, string $mode): ?array
    {
        foreach ($accounts as $account) {
            if ($account['mode'] === $mode) {
                return $account;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------

    /** The tables are there (before the migration ran, there are no accounts and the defaults). */
    public static function installed(): bool
    {
        static $installed = [];
        $key = config('database.default');
        if (! isset($installed[$key]) || ! $installed[$key]) {
            try {
                $installed[$key] = Schema::hasTable('pay_accounts') && Schema::hasTable('pay_settings');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return $installed[$key];
    }

    private static function json(): array
    {
        if (! self::installed()) {
            return [];
        }
        try {
            return PaySetting::getJson('main');
        } catch (\Throwable $e) {
            return [];
        }
    }
}
