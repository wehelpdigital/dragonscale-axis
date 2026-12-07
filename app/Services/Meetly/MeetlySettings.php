<?php

namespace App\Services\Meetly;

use App\Models\MeetlySetting;
use App\Services\Games\GamesSiteSettings;
use Illuminate\Support\Facades\Storage;

/**
 * The Meetly module's settings (Meetly > Settings), on the meetly_settings shelf:
 *
 *   plans     per plan key, overrides of config('meetly.plans'): name, price, yearlyPrice,
 *             maxParticipants, maxMeetingMinutes, largeRoomMinutes, storageMb,
 *             transcriptionMinutes, aiClips, watermark, active
 *   hourPack  hours, price, validDays (defaults config('meetly.hour_pack'))
 *   pay       the GCash account buyers send money to (name, number, the name as
 *             receipts print it, QR on the public disk, a note for the buyer),
 *             the AI receipt check (on, may approve on its own, review hours,
 *             more for the AI to know), PayPal on/off, the support email
 *
 * Amounts are always computed from these, never from what Meetly sends.
 * PayPal's credentials are never stored here: MEETLY_PAYPAL_* in the
 * environment, else the company account of Games > Website > Payments.
 */
final class MeetlySettings
{
    public const PLAN_KEYS = ['free', 'starter', 'pro', 'business'];

    public const PLAN_INTS = ['maxParticipants', 'maxMeetingMinutes', 'largeRoomMinutes', 'storageMb', 'transcriptionMinutes'];

    public const PLAN_BOOLS = ['aiClips', 'watermark', 'active'];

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
        'supportEmail' => '',
    ];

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
            $out[$key] = $plan;
        }

        return $out;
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
        foreach (self::PLAN_KEYS as $key) {
            if (! is_array($plans[$key] ?? null)) {
                continue;
            }
            $clean[$key] = array_intersect_key($plans[$key], (array) config('meetly.plans.'.$key, []));
        }
        MeetlySetting::setJson('plans', array_replace(self::json('plans'), $clean), $by);
    }

    // ------------------------------------------------------------------
    // Hour pack

    public static function hourPack(): array
    {
        $default = (array) config('meetly.hour_pack', []);
        $p = array_replace($default, array_intersect_key(self::json('hourPack'), ['hours' => 1, 'price' => 1, 'validDays' => 1]));

        return [
            'hours' => max(1, (int) ($p['hours'] ?? 50)),
            'price' => max(0, round((float) ($p['price'] ?? 0), 2)),
            'validDays' => max(1, (int) ($p['validDays'] ?? 90)),
        ];
    }

    public static function saveHourPack(array $values, ?int $by = null): void
    {
        MeetlySetting::setJson('hourPack', array_intersect_key(array_replace(self::hourPack(), $values), ['hours' => 1, 'price' => 1, 'validDays' => 1]), $by);
    }

    /** The plans whose clients may buy hour packs. */
    public static function hourPlans(): array
    {
        return array_values(array_map('strval', (array) config('meetly.hour_pack.plans', ['pro', 'business'])));
    }

    public static function maxPacks(): int
    {
        return max(1, (int) config('meetly.hour_pack.maxPacks', 10));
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
     * The PayPal account (for MeetlyPaypal only; the secret is never shown or
     * sent anywhere else): MEETLY_PAYPAL_CLIENT_ID / _SECRET / _MODE when both
     * are set, else the company account saved in Games > Website > Payments.
     */
    public static function paypalAccount(): array
    {
        $id = trim((string) config('meetly.paypal.client_id', ''));
        $secret = trim((string) config('meetly.paypal.secret', ''));
        if ($id !== '' && $secret !== '') {
            return ['clientId' => $id, 'secret' => $secret, 'mode' => config('meetly.paypal.mode') === 'live' ? 'live' : 'sandbox', 'source' => 'env'];
        }

        try {
            $pp = GamesSiteSettings::paypal();

            return ['clientId' => (string) $pp['clientId'], 'secret' => (string) $pp['secret'], 'mode' => $pp['mode'] === 'live' ? 'live' : 'sandbox', 'source' => 'games'];
        } catch (\Throwable $e) {
            return ['clientId' => '', 'secret' => '', 'mode' => 'sandbox', 'source' => 'none'];
        }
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
            'gcash' => [
                'enabled' => $gcash !== null,
                'accountName' => $gcash['accountName'] ?? ($s['gcashName'] !== '' ? $s['gcashName'] : null),
                'accountNumber' => $gcash['accountNumber'] ?? ($s['gcashNumber'] !== '' ? $s['gcashNumber'] : null),
                'qrUrl' => $gcash['qrUrl'] ?? null,
                'note' => $gcash['note'] ?? null,
            ],
            'paypal' => ['enabled' => self::paypalReady(), 'mode' => self::paypalAccount()['mode']],
            'supportEmail' => $email !== '' ? $email : null,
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
