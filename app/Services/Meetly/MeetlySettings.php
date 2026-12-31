<?php

namespace App\Services\Meetly;

use App\Models\MeetlySetting;
use App\Models\PayAccount;
use App\Services\Payments\PaySettings;

/**
 * The Meetly module's settings (Meetly > Settings), on the meetly_settings shelf:
 *
 *   plans     per plan key, overrides of config('meetly.plans'): name, price, yearlyPrice,
 *             priceUsd, yearlyPriceUsd (US dollars, for buyers outside the Philippines),
 *             maxParticipants, maxMeetingMinutes, monthlyMinutes, storageMb,
 *             transcriptionMinutes, aiClips, watermark, active
 *   hourPack  webinar time: enabled, hours (per pack), price, priceUsd, validDays
 *             (defaults config('meetly.hour_pack'))
 *   aiPack    AI credits for Meetly's AI features (2026-12-30): enabled, credits (per pack), price,
 *             priceUsd, validDays (defaults config('meetly.ai_pack'))
 *   teamPack  team accounts (2026-12-31): enabled, price and priceUsd a month, seats (members an account may have)
 *             (defaults config('meetly.team_pack'))
 *   storage   extra storage: the price of each pack, by its key (storageUsd: in US dollars)
 *             (defaults config('meetly.storage_packs'))
 *   pay       the support email shown in Meetly. How buyers pay (the GCash and bank
 *             accounts, the AI receipt check, PayPal and its Sandbox test) moved to
 *             Settings > Payments on 2026-12-29, shared by every business
 *             (App\Services\Payments\PaySettings); pay() and savePay() still read
 *             and write them under their old keys, for older callers and tests
 *   ai        AI clips in Meetly's video editor (2026-12-26): on/off, the Claude model and
 *             the US dollars it may spend in one cycle of the Claude credits (from the day
 *             they renew to that day a month later), then the Gemini model it falls back to
 *   aiUsage   what Meetly last reported of that spending (POST /ai-usage), shown in Settings
 *
 * Amounts are always computed from these, never from what Meetly sends.
 * PayPal's credentials are never stored here: MEETLY_PAYPAL_* in the
 * environment (MEETLY_PAYPAL_*_SANDBOX for the Sandbox test), else the company
 * account of Games > Website > Payments (PaySettings::paypalAccount).
 * Nor are the AI keys: ANTHROPIC_API_KEY and GEMINI_API_KEY live in Meetly's
 * own environment, and Meetly only reports whether they are set.
 */
final class MeetlySettings
{
    public const PLAN_KEYS = ['free', 'starter', 'pro', 'business'];

    public const PLAN_INTS = ['maxParticipants', 'maxMeetingMinutes', 'monthlyMinutes', 'storageMb', 'transcriptionMinutes'];

    public const PLAN_BOOLS = ['aiClips', 'watermark', 'active'];

    /** What Settings may change about webinar time. */
    private const HOUR_PACK_FIELDS = ['enabled' => 1, 'hours' => 1, 'price' => 1, 'priceUsd' => 1, 'validDays' => 1];

    /** What Settings may change about AI credits. */
    private const AI_PACK_FIELDS = ['enabled' => 1, 'credits' => 1, 'price' => 1, 'priceUsd' => 1, 'validDays' => 1];

    /** What Settings may change about team accounts. */
    private const TEAM_PACK_FIELDS = ['enabled' => 1, 'price' => 1, 'priceUsd' => 1, 'seats' => 1];

    /** The currencies a checkout may be in: pesos, or US dollars (PayPal only) for buyers outside the Philippines. */
    public const CURRENCIES = ['PHP', 'USD'];

    /**
     * LemonJuice's view of Settings > Payments, under the keys it had here: the main
     * GCash account (gcash*), the shared switches, and its own support email.
     */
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
            $plan['priceUsd'] = $key === 'free' ? 0.0 : max(0, round((float) ($p['priceUsd'] ?? 0), 2));
            $plan['yearlyPriceUsd'] = $key === 'free' ? 0.0 : max(0, round((float) ($p['yearlyPriceUsd'] ?? 0), 2));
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

    /**
     * What a plan costs for 1 or 12 months, in pesos or (USD) US dollars: the yearly price for 12
     * (12 × monthly when no yearly price is set). 0: not sold in that currency.
     */
    public static function planAmount(array $plan, int $months, string $currency = 'PHP'): float
    {
        $usd = $currency === 'USD' ? 'Usd' : '';
        $monthly = (float) ($plan['price'.$usd] ?? 0);
        if ($months === 12) {
            $yearly = (float) ($plan['yearlyPrice'.$usd] ?? 0);

            return $yearly > 0 ? $yearly : round($monthly * 12, 2);
        }

        return round($monthly * max(1, $months), 2);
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
     * @return array{enabled: bool, hours: int, price: float, priceUsd: float, validDays: int, maxPacks: int}
     */
    public static function hourPack(): array
    {
        $default = (array) config('meetly.hour_pack', []);
        $p = array_replace($default, array_intersect_key(self::json('hourPack'), self::HOUR_PACK_FIELDS));

        return [
            'enabled' => filter_var($p['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'hours' => max(1, (int) ($p['hours'] ?? 2)),
            'price' => max(0, round((float) ($p['price'] ?? 0), 2)),
            'priceUsd' => max(0, round((float) ($p['priceUsd'] ?? 0), 2)),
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

    /**
     * AI credits as they are sold: packs of credits for Meetly's AI features, on a paid plan.
     *
     * @return array{enabled: bool, credits: int, price: float, priceUsd: float, validDays: int, maxPacks: int}
     */
    public static function aiPack(): array
    {
        $default = (array) config('meetly.ai_pack', []);
        $p = array_replace($default, array_intersect_key(self::json('aiPack'), self::AI_PACK_FIELDS));

        return [
            'enabled' => filter_var($p['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'credits' => max(1, (int) ($p['credits'] ?? 100)),
            'price' => max(0, round((float) ($p['price'] ?? 0), 2)),
            'priceUsd' => max(0, round((float) ($p['priceUsd'] ?? 0), 2)),
            'validDays' => max(1, (int) ($p['validDays'] ?? 365)),
            'maxPacks' => max(1, (int) ($default['maxPacks'] ?? 20)),
        ];
    }

    public static function saveAiPack(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('aiPack', array_intersect_key(array_replace(self::aiPack(), $values), self::AI_PACK_FIELDS), $by);
    }

    /**
     * Team accounts as they are sold: a monthly price (bought for 1 or 12 months) and how many members an account may
     * have.
     *
     * @return array{enabled: bool, price: float, priceUsd: float, seats: int}
     */
    public static function teamPack(): array
    {
        $p = array_replace((array) config('meetly.team_pack', []), array_intersect_key(self::json('teamPack'), self::TEAM_PACK_FIELDS));

        return [
            'enabled' => filter_var($p['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'price' => max(0, round((float) ($p['price'] ?? 0), 2)),
            'priceUsd' => max(0, round((float) ($p['priceUsd'] ?? 0), 2)),
            'seats' => max(1, (int) ($p['seats'] ?? 10)),
        ];
    }

    public static function saveTeamPack(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('teamPack', array_intersect_key(array_replace(self::teamPack(), $values), self::TEAM_PACK_FIELDS), $by);
    }

    // ------------------------------------------------------------------
    // Extra storage

    /**
     * The storage packs on sale. One without a price is not sold; a gcashOnly one is not paid with PayPal
     * (so never in US dollars, whatever its priceUsd).
     *
     * @return list<array{key: string, label: string, mb: int, price: float, priceUsd: float, validDays: int, gcashOnly: bool}>
     */
    public static function storagePacks(): array
    {
        $saved = self::json('storage');
        $savedUsd = self::json('storageUsd');
        $days = max(1, (int) config('meetly.storage_packs.validDays', 30));
        $packs = [];
        foreach ((array) config('meetly.storage_packs.packs', []) as $key => $pack) {
            $packs[] = [
                'key' => (string) $key,
                'label' => (string) $pack['label'],
                'mb' => (int) $pack['mb'],
                'price' => max(0, round((float) ($saved[$key] ?? $pack['price']), 2)),
                'priceUsd' => ($pack['gcashOnly'] ?? false) ? 0.0 : max(0, round((float) ($savedUsd[$key] ?? $pack['priceUsd'] ?? 0), 2)),
                'validDays' => $days,
                'gcashOnly' => (bool) ($pack['gcashOnly'] ?? false),
            ];
        }

        return $packs;
    }

    /** @return array{key: string, label: string, mb: int, price: float, priceUsd: float, validDays: int, gcashOnly: bool}|null */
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

    /** @param  array<string, float>  $prices  by pack key, in US dollars (0 = not sold in dollars) */
    public static function saveStoragePricesUsd(array $prices, ?int $by = null): void
    {
        $known = (array) config('meetly.storage_packs.packs', []);
        MeetlySetting::setJson('storageUsd', array_replace(self::json('storageUsd'), array_intersect_key($prices, $known)), $by);
    }

    // ------------------------------------------------------------------
    // Payments

    /** The keys of PAY_DEFAULTS that are Settings > Payments' shared switches. */
    private const SHARED_PAY = ['aiCheck', 'aiAutoApprove', 'reviewHours', 'receiptGuide', 'paypalEnabled', 'paypalSandbox'];

    /** The keys of PAY_DEFAULTS that are the main GCash account's (gcashEnabled: it is switched on). */
    private const GCASH_FIELDS = ['gcashName' => 'accountName', 'gcashNumber' => 'accountNumber', 'gcashNameOnReceipt' => 'nameOnReceipt',
        'gcashQr' => 'qrPath', 'gcashNote' => 'note'];

    /** LemonJuice's view of Settings > Payments (PAY_DEFAULTS' keys). */
    public static function pay(): array
    {
        $shared = PaySettings::settings();
        $account = self::gcashAccount();
        $s = self::PAY_DEFAULTS;
        foreach (self::SHARED_PAY as $key) {
            $s[$key] = $shared[$key];
        }
        if ($account) {
            $s['gcashEnabled'] = (bool) $account->isEnabled;
            foreach (self::GCASH_FIELDS as $key => $column) {
                $s[$key] = trim((string) $account->{$column});
            }
        }
        $s['gcashNumber'] = (string) preg_replace('/\D/', '', $s['gcashNumber']);
        $s['supportEmail'] = trim((string) (self::json('pay')['supportEmail'] ?? ''));

        return $s;
    }

    /**
     * Save under the old keys: the support email here, the shared switches in
     * Settings > Payments, the gcash* fields on its main GCash account (made when
     * there is none and a number and name are given).
     */
    public static function savePay(array $values, ?int $by = null): void
    {
        if (array_key_exists('supportEmail', $values)) {
            MeetlySetting::setJson('pay', array_replace(self::json('pay'), ['supportEmail' => trim((string) $values['supportEmail'])]), $by);
        }
        $shared = array_intersect_key($values, array_flip(self::SHARED_PAY));
        if ($shared !== []) {
            PaySettings::save($shared, $by);
        }

        $fields = [];
        foreach (self::GCASH_FIELDS as $key => $column) {
            if (array_key_exists($key, $values)) {
                $fields[$column] = trim((string) $values[$key]);
            }
        }
        if (array_key_exists('gcashEnabled', $values)) {
            $fields['isEnabled'] = filter_var($values['gcashEnabled'], FILTER_VALIDATE_BOOLEAN);
        }
        if ($fields === [] || ! PaySettings::installed()) {
            return;
        }
        if (isset($fields['accountNumber'])) {
            $fields['accountNumber'] = (string) preg_replace('/\D/', '', (string) preg_replace('/^\+63/', '0', $fields['accountNumber']));
        }
        foreach (['nameOnReceipt', 'qrPath', 'note'] as $column) {
            if (array_key_exists($column, $fields) && $fields[$column] === '') {
                $fields[$column] = null;
            }
        }
        $account = self::gcashAccount();
        if ($account) {
            $account->update($fields + ['updatedBy' => $by]);
        } elseif (($fields['accountNumber'] ?? '') !== '' && ($fields['accountName'] ?? '') !== '') {
            PayAccount::create($fields + ['method' => PayAccount::GCASH, 'sortOrder' => 1, 'updatedBy' => $by, 'delete_status' => 'active']);
        }
    }

    /** The GCash account LemonJuice shows first: the main (first ready) one, else the first one listed. */
    private static function gcashAccount(): ?PayAccount
    {
        return PaySettings::main(PayAccount::GCASH) ?? PaySettings::accounts(PayAccount::GCASH)->first();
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

    /** GCash can be paid: a GCash account in Settings > Payments is switched on and complete. */
    public static function gcashReady(): bool
    {
        return PaySettings::hasReady(PayAccount::GCASH);
    }

    /** A bank account in Settings > Payments is switched on and complete. */
    public static function bankReady(): bool
    {
        return PaySettings::hasReady(PayAccount::BANK);
    }

    /**
     * The main GCash account as older Meetly pages read it (a Payment's / GET /site's
     * "gcash" block): null while no GCash account is ready. The full lists are "accounts".
     */
    public static function gcash(): ?array
    {
        $account = PaySettings::main(PayAccount::GCASH);
        if (! $account) {
            return null;
        }

        return [
            'accountName' => trim((string) $account->accountName),
            'accountNumber' => $account->digits(),
            'qrUrl' => PaySettings::qrUrl($account->qrPath),
            'note' => trim((string) $account->note) ?: null,
        ];
    }

    /** The name the receipt should show for the main GCash account (masked as GCash prints it, else the account name). */
    public static function receiptName(): string
    {
        return (string) self::gcashAccount()?->receiptName();
    }

    public static function qrUrl(): ?string
    {
        return PaySettings::qrUrl(self::gcashAccount()?->qrPath);
    }

    /** '09569044144' -> '0956 904 4144'. */
    public static function spacedNumber(?string $n = null): string
    {
        $d = (string) preg_replace('/\D/', '', (string) ($n ?? self::pay()['gcashNumber']));

        return strlen($d) === 11 ? substr($d, 0, 4).' '.substr($d, 4, 3).' '.substr($d, 7) : $d;
    }

    /** The PayPal account checkouts use now, or the one of a payment's mode (Settings > Payments). */
    public static function paypalAccount(?string $mode = null): array
    {
        return PaySettings::paypalAccount($mode);
    }

    /** MEETLY_PAYPAL_CLIENT_ID_SANDBOX and _SECRET_SANDBOX are both set. */
    public static function paypalSandboxSet(): bool
    {
        return PaySettings::paypalSandboxSet();
    }

    /** PayPal can be paid: switched on in Settings > Payments, with a client ID and a secret. */
    public static function paypalReady(): bool
    {
        return PaySettings::paypalReady();
    }

    /** GET /api/meetly/v1/site. */
    public static function site(): array
    {
        $s = self::pay();
        $gcash = self::gcash();
        $options = PaySettings::options();
        $email = $s['supportEmail'];

        return [
            'currency' => (string) config('meetly.currency', 'PHP'),
            // Outside the Philippines: priceUsd / yearlyPriceUsd, paid with PayPal only.
            'currencies' => self::CURRENCIES,
            'plans' => self::plans(),
            'hourPack' => self::hourPack(),
            'aiPack' => self::aiPack(),
            'teamPack' => self::teamPack(),
            'storagePacks' => self::storagePacks(),
            // The main GCash account, as Meetly read it before there were several.
            'gcash' => [
                'enabled' => $gcash !== null,
                'accountName' => $gcash['accountName'] ?? ($s['gcashName'] !== '' ? $s['gcashName'] : null),
                'accountNumber' => $gcash['accountNumber'] ?? ($s['gcashNumber'] !== '' ? $s['gcashNumber'] : null),
                'qrUrl' => $gcash['qrUrl'] ?? null,
                'note' => $gcash['note'] ?? null,
            ],
            'bank' => ['enabled' => $options['bank'] !== []],
            // Every ready account the buyer may pay into (Settings > Payments), GCash and bank.
            'accounts' => ['gcash' => $options['gcash'], 'bank' => $options['bank']],
            'paypal' => $options['paypal'],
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
