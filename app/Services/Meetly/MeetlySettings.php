<?php

namespace App\Services\Meetly;

use App\Models\MeetlySetting;
use App\Services\Games\GamesSiteSettings;
use Illuminate\Support\Facades\Storage;

/**
 * The Meetly module's settings (Meetly > Settings), on the meetly_settings shelf:
 *
 *   plans     per plan key, overrides of config('meetly.plans'): name, price, yearlyPrice,
 *             maxParticipants, maxMeetingMinutes, monthlyMinutes, storageMb,
 *             transcriptionMinutes, aiClips, watermark, active
 *   hourPack  webinar time: enabled, hours (per pack), price, validDays
 *             (defaults config('meetly.hour_pack'))
 *   storage   extra storage: the price of each pack, by its key
 *             (defaults config('meetly.storage_packs'))
 *   pay       the GCash account buyers send money to (name, number, the name as
 *             receipts print it, QR on the public disk, a note for the buyer),
 *             the AI receipt check (on, may approve on its own, review hours,
 *             more for the AI to know), PayPal on/off, testing it with PayPal's
 *             Sandbox (fake money), the support email
 *   ai        AI clips in Meetly's video editor (2026-12-26): on/off, the Claude model and
 *             the US dollars it may spend in one cycle of the Claude credits (from the day
 *             they renew to that day a month later), then the Gemini model it falls back to
 *   aiUsage   what Meetly last reported of that spending (POST /ai-usage), shown in Settings
 *
 * Amounts are always computed from these, never from what Meetly sends.
 * PayPal's credentials are never stored here: MEETLY_PAYPAL_* in the
 * environment (MEETLY_PAYPAL_*_SANDBOX for the Sandbox test), else the company
 * account of Games > Website > Payments.
 * Nor are the AI keys: ANTHROPIC_API_KEY and GEMINI_API_KEY live in Meetly's
 * own environment, and Meetly only reports whether they are set.
 */
final class MeetlySettings
{
    public const PLAN_KEYS = ['free', 'starter', 'pro', 'business'];

    public const PLAN_INTS = ['maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes', 'storageMb', 'transcriptionMinutes'];

    public const PLAN_BOOLS = ['aiClips', 'watermark', 'active'];

    /** What Settings may change about webinar time. */
    private const HOUR_PACK_FIELDS = ['enabled' => 1, 'hours' => 1, 'price' => 1, 'validDays' => 1];

    public const PAY_DEFAULTS = [
        'gcashEnabled' => true,
        'gcashName' => '',
        'gcashNumber' => '',
        // As GCash prints it on receipts (e.g. "JU•••N D."); blank: the account name.
        'gcashNameOnReceipt' => '',
        // A path on the public disk (uploaded here), or blank.
        'gcashQr' => '',
        'gcashNote' => '',
        'aiCheck' => true,
        'aiAutoApprove' => true,
        'reviewHours' => 24,
        'receiptGuide' => '',
        'paypalEnabled' => false,
        // Test with PayPal's Sandbox (fake money): MEETLY_PAYPAL_CLIENT_ID_SANDBOX / _SECRET_SANDBOX.
        'paypalSandbox' => false,
        'supportEmail' => '',
    ];

    /**
     * AI clips in Meetly's video editor. Claude goes first while it has budget left in
     * the cycle of its credits; then (or when Claude is out of credit or does not answer)
     * Gemini, which costs less. claudeBudgetUsd null: no budget of its own (Claude until
     * its credits run out); 0: Gemini only.
     */
    public const AI_DEFAULTS = [
        'enabled' => true,
        'claudeModel' => 'claude-opus-5-6',
        'claudeBudgetUsd' => null,
        'renewDay' => 15,
        'geminiModel' => 'gemini-flash-latest',
    ];

    /** A model name as the providers spell them: claude-… or gemini-…, letters, digits, dots and dashes. */
    public const AI_MODEL = '/^(claude|gemini)-[a-z0-9.\-]{1,60}$/';

    // ------------------------------------------------------------------
    // Plans

    /** Every plan, defaults merged with the saved overrides, keyed by plan key. */
    public static function plans(): array
    {
        $stored = self::json('plans');
        $out = [];
        foreach (self::PLAN_KEYS as $key) {
            $default = (array) config('meetly.plans.'.$key, []);
            $over = is_array($stored[$key] ?? null) ? $stored[$key] : [];
            $p = array_replace($default, array_intersect_key($over, $default));

            $plan = ['key' => $key, 'name' => trim((string) ($p['name'] ?? '')) ?: ucfirst($key)];
            $plan['price'] = $key === 'free' ? 0.0 : max(0, round((float) ($p['price'] ?? 0), 2));
            $plan['yearlyPrice'] = $key === 'free' ? 0.0 : max(0, round((float) ($p['yearlyPrice'] ?? 0), 2));
            foreach (self::PLAN_INTS as $field) {
                $plan[$field] = max(0, (int) ($p[$field] ?? 0));
            }
            foreach (self::PLAN_BOOLS as $field) {
                $plan[$field] = filter_var($p[$field] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
            if ($key === 'free') {
                $plan['active'] = true;  // Everyone falls back to Free: it cannot be switched off.
            }
            if (self::isRetired($key)) {
                $plan['active'] = false; // Retired for good (config meetly.retired_plans): Settings can't switch it back on.
            }
            $out[$key] = $plan;
        }

        return $out;
    }

    /** Plans no longer sold (config meetly.retired_plans): an audience of more than 10 people uses webinar time. */
    public static function isRetired(string $key): bool
    {
        return in_array($key, (array) config('meetly.retired_plans', []), true);
    }

    /** The plans staff can still set or edit: every plan except the retired ones. */
    public static function livePlanKeys(): array
    {
        return array_values(array_filter(self::PLAN_KEYS, fn (string $key) => ! self::isRetired($key)));
    }

    public static function plan(?string $key): ?array
    {
        return self::plans()[(string) $key] ?? null;
    }

    /** What a plan costs for 1 or 12 months: the yearly price for 12 (12 × monthly when no yearly price is set). */
    public static function planAmount(array $plan, int $months): float
    {
        if ($months === 12) {
            return (float) $plan['yearlyPrice'] > 0 ? (float) $plan['yearlyPrice'] : round((float) $plan['price'] * 12, 2);
        }

        return round((float) $plan['price'] * max(1, $months), 2);
    }

    public static function savePlans(array $plans, ?int $by = null): void
    {
        $clean = [];
        foreach (self::livePlanKeys() as $key) {
            if (! is_array($plans[$key] ?? null)) {
                continue;
            }
            $clean[$key] = array_intersect_key($plans[$key], (array) config('meetly.plans.'.$key, []));
        }
        MeetlySetting::setJson('plans', array_replace(self::json('plans'), $clean), $by);
    }

    // ------------------------------------------------------------------
    // Webinar time

    /**
     * Webinar time as it is sold: packs of hours an audience may watch inside Meetly.
     *
     * @return array{enabled: bool, hours: int, price: float, validDays: int, maxPacks: int}
     */
    public static function hourPack(): array
    {
        $default = (array) config('meetly.hour_pack', []);
        $p = array_replace($default, array_intersect_key(self::json('hourPack'), self::HOUR_PACK_FIELDS));

        return [
            'enabled' => filter_var($p['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'hours' => max(1, (int) ($p['hours'] ?? 2)),
            'price' => max(0, round((float) ($p['price'] ?? 0), 2)),
            'validDays' => max(1, (int) ($p['validDays'] ?? 365)),
            'maxPacks' => self::maxPacks(),
        ];
    }

    public static function saveHourPack(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('hourPack', array_intersect_key(array_replace(self::hourPack(), $values), self::HOUR_PACK_FIELDS), $by);
    }

    public static function maxPacks(): int
    {
        return max(1, (int) config('meetly.hour_pack.maxPacks', 50));
    }

    // ------------------------------------------------------------------
    // Extra storage

    /**
     * The storage packs on sale. One without a price is not sold; a gcashOnly one is not paid with PayPal.
     *
     * @return list<array{key: string, label: string, mb: int, price: float, validDays: int, gcashOnly: bool}>
     */
    public static function storagePacks(): array
    {
        $saved = self::json('storage');
        $days = max(1, (int) config('meetly.storage_packs.validDays', 30));
        $packs = [];
        foreach ((array) config('meetly.storage_packs.packs', []) as $key => $pack) {
            $packs[] = [
                'key' => (string) $key,
                'label' => (string) $pack['label'],
                'mb' => (int) $pack['mb'],
                'price' => max(0, round((float) ($saved[$key] ?? $pack['price']), 2)),
                'validDays' => $days,
                'gcashOnly' => (bool) ($pack['gcashOnly'] ?? false),
            ];
        }

        return $packs;
    }

    /** @return array{key: string, label: string, mb: int, price: float, validDays: int, gcashOnly: bool}|null */
    public static function storagePack(string $key): ?array
    {
        return collect(self::storagePacks())->firstWhere('key', $key);
    }

    /** @param  array<string, float>  $prices  by pack key */
    public static function saveStoragePrices(array $prices, ?int $by = null): void
    {
        $known = (array) config('meetly.storage_packs.packs', []);
        MeetlySetting::setJson('storage', array_replace(self::json('storage'), array_intersect_key($prices, $known)), $by);
    }

    // ------------------------------------------------------------------
    // Payments

    public static function pay(): array
    {
        $s = array_replace(self::PAY_DEFAULTS, array_intersect_key(self::json('pay'), self::PAY_DEFAULTS));
        foreach (self::PAY_DEFAULTS as $key => $default) {
            if (is_string($default)) {
                $s[$key] = trim((string) $s[$key]);
            } elseif (is_bool($default)) {
                $s[$key] = filter_var($s[$key], FILTER_VALIDATE_BOOLEAN);
            }
        }
        $s['gcashNumber'] = (string) preg_replace('/\D/', '', $s['gcashNumber']);
        $s['reviewHours'] = max(1, min(168, (int) $s['reviewHours']));

        return $s;
    }

    public static function savePay(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('pay', array_intersect_key(array_replace(self::pay(), $values), self::PAY_DEFAULTS), $by);
    }

    // ------------------------------------------------------------------
    // AI clips

    /** @return array{enabled: bool, claudeModel: string, claudeBudgetUsd: float|null, renewDay: int, geminiModel: string} */
    public static function ai(): array
    {
        $s = array_replace(self::AI_DEFAULTS, array_intersect_key(self::json('ai'), self::AI_DEFAULTS));
        $s['enabled'] = filter_var($s['enabled'], FILTER_VALIDATE_BOOLEAN);
        foreach (['claudeModel' => 'claude-', 'geminiModel' => 'gemini-'] as $key => $prefix) {
            $name = strtolower(trim((string) $s[$key]));
            $s[$key] = str_starts_with($name, $prefix) && preg_match(self::AI_MODEL, $name) ? $name : self::AI_DEFAULTS[$key];
        }
        $budget = $s['claudeBudgetUsd'];
        $s['claudeBudgetUsd'] = $budget === null || $budget === '' || ! is_numeric($budget) ? null : round(max(0, (float) $budget), 2);
        $s['renewDay'] = max(1, min(28, (int) $s['renewDay']));

        return $s;
    }

    public static function saveAi(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('ai', array_intersect_key(array_replace(self::ai(), $values), self::AI_DEFAULTS), $by);
    }

    /** What Meetly last reported of its AI spending (POST /ai-usage), with when it came; null before the first report. */
    public static function aiUsage(): ?array
    {
        $usage = self::json('aiUsage');

        return $usage ?: null;
    }

    public static function saveAiUsage(array $usage): void
    {
        MeetlySetting::setJson('aiUsage', $usage + ['receivedAt' => now()->toIso8601String()]);
    }

    // ------------------------------------------------------------------

    /** GCash can be paid: switched on, an 11-digit number and the account name. */
    public static function gcashReady(): bool
    {
        $s = self::pay();

        return $s['gcashEnabled'] && strlen($s['gcashNumber']) === 11 && $s['gcashName'] !== '';
    }

    /** The GCash block of a Payment / of GET /site: null while GCash is not ready. */
    public static function gcash(): ?array
    {
        if (! self::gcashReady()) {
            return null;
        }
        $s = self::pay();

        return [
            'accountName' => $s['gcashName'],
            'accountNumber' => $s['gcashNumber'],
            'qrUrl' => self::qrUrl(),
            'note' => $s['gcashNote'] !== '' ? $s['gcashNote'] : null,
        ];
    }

    /** The name the receipt should show for our account (masked as GCash prints it, else the account name). */
    public static function receiptName(): string
    {
        $s = self::pay();

        return $s['gcashNameOnReceipt'] !== '' ? $s['gcashNameOnReceipt'] : $s['gcashName'];
    }

    public static function qrUrl(): ?string
    {
        $qr = trim((string) self::pay()['gcashQr']);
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

    /** '09569044144' -> '0956 904 4144'. */
    public static function spacedNumber(?string $n = null): string
    {
        $d = (string) preg_replace('/\D/', '', (string) ($n ?? self::pay()['gcashNumber']));

        return strlen($d) === 11 ? substr($d, 0, 4).' '.substr($d, 4, 3).' '.substr($d, 7) : $d;
    }

    /**
     * The PayPal account checkouts use now (for MeetlyPaypal only; the secret is
     * never shown or sent anywhere else):
     *
     *   Sandbox test on   MEETLY_PAYPAL_CLIENT_ID_SANDBOX / _SECRET_SANDBOX (else
     *                     a sandbox account below); none: PayPal stays off, never
     *                     the live account
     *   otherwise         MEETLY_PAYPAL_CLIENT_ID / _SECRET / _MODE when both are
     *                     set, else the company account of Games > Website > Payments
     *
     * Given a mode ($payment->paypalMode), the account of that mode, so an order
     * is looked up and captured where it was made after the switch is flipped.
     * Source: env-sandbox, env, games or none.
     */
    public static function paypalAccount(?string $mode = null): array
    {
        $accounts = self::paypalAccounts();
        $sandbox = self::pay()['paypalSandbox'];
        $current = $sandbox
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

    /** PayPal can be paid: switched on here, with a client ID and a secret. */
    public static function paypalReady(): bool
    {
        if (! self::pay()['paypalEnabled']) {
            return false;
        }
        $pp = self::paypalAccount();

        return $pp['clientId'] !== '' && $pp['secret'] !== '';
    }

    /** GET /api/meetly/v1/site. */
    public static function site(): array
    {
        $s = self::pay();
        $gcash = self::gcash();
        $email = $s['supportEmail'];

        return [
            'currency' => (string) config('meetly.currency', 'PHP'),
            'plans' => self::plans(),
            'hourPack' => self::hourPack(),
            'storagePacks' => self::storagePacks(),
            'gcash' => [
                'enabled' => $gcash !== null,
                'accountName' => $gcash['accountName'] ?? ($s['gcashName'] !== '' ? $s['gcashName'] : null),
                'accountNumber' => $gcash['accountNumber'] ?? ($s['gcashNumber'] !== '' ? $s['gcashNumber'] : null),
                'qrUrl' => $gcash['qrUrl'] ?? null,
                'note' => $gcash['note'] ?? null,
            ],
            'paypal' => ['enabled' => self::paypalReady(), 'mode' => self::paypalAccount()['mode']],
            'supportEmail' => $email !== '' ? $email : null,
            'ai' => self::ai(),
        ];
    }

    private static function json(string $key): array
    {
        try {
            return MeetlySetting::getJson($key);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
