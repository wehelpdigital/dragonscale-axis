<?php

namespace App\Services\Games;

use App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController;
use App\Models\AsSiteSetting;
use App\Models\GameSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * The studio website's settings (Games > Website > Settings), stored in
 * games_settings under gameKey "site":
 *
 *   site  what the website calls itself and how people reach the studio
 *   pay   how the web checkout is paid: the GCash account buyers send money
 *         to, the fee added for the AI that reads every receipt (what its
 *         tokens cost, GamesReceiptFee, or a fixed amount), whether the AI may
 *         approve a payment on its own, more for the AI to know about genuine
 *         receipts, and the PayPal account (client ID, secret kept encrypted,
 *         sandbox or live, and the currency PayPal charges in)
 *
 * The GCash account starts as anee.io's (the same owner's wallet, set in
 * AniSystem > Orders); anything saved here is the website's own.
 */
class GamesSiteSettings
{
    public const GAME = 'site';

    public const SITE_DEFAULTS = [
        'siteName' => 'DragonScaleGames',
        'tagline' => 'Games made to be played together.',
        'contactEmail' => '',
        'announcement' => '',
    ];

    public const PAY_DEFAULTS = [
        'gcashNumber' => '',
        'gcashName' => '',
        // A path on the public disk (uploaded here), or blank: no QR, the number only.
        'gcashQr' => '',
        // Added to a GCash payment, for the AI that reads every receipt: "ai" charges what
        // its tokens cost (GamesReceiptFee, whole pesos rounded up), "fixed" charges gcashFee.
        'gcashFeeMode' => 'ai',
        'gcashFee' => 5,
        // Read receipts with the AI at all (off: every payment waits for a person).
        'aiCheck' => true,
        // May the AI approve a payment on its own when every check passes?
        'aiAutoApprove' => true,
        // Said to the buyer while a payment waits for a person.
        'reviewHours' => 24,
        // More for the AI to know about genuine receipts, added to the built-in guide.
        'receiptGuide' => '',
        // PayPal (Orders API): on, the account (a REST app's client ID and secret, the secret
        // kept encrypted), sandbox or live, and the currency PayPal charges in (USD: the
        // game's own price; PHP: the peso price the web game shows). No AI fee: PayPal
        // confirms the payment itself.
        'paypalEnabled' => false,
        'paypalMode' => 'sandbox',
        'paypalClientId' => '',
        'paypalSecret' => '',
        'paypalCurrency' => 'USD',
    ];

    public const PAYPAL_CURRENCIES = ['USD' => 'US dollars (the price the game sets)', 'PHP' => 'Philippine pesos (the price the web game shows)'];

    public static function site(): array
    {
        $s = array_replace(self::SITE_DEFAULTS, array_intersect_key(GameSetting::getJson(self::GAME, 'site'), self::SITE_DEFAULTS));

        return array_map(fn ($v) => trim((string) $v), $s);
    }

    public static function saveSite(array $values): void
    {
        GameSetting::setJson(self::GAME, 'site', array_intersect_key(array_replace(self::site(), $values), self::SITE_DEFAULTS));
    }

    public static function pay(): array
    {
        $stored = GameSetting::getJson(self::GAME, 'pay');
        $s = array_replace(self::PAY_DEFAULTS, self::aneeAccount(), array_intersect_key($stored, self::PAY_DEFAULTS));
        $s['gcashNumber'] = preg_replace('/\D/', '', (string) $s['gcashNumber']);
        $s['gcashName'] = trim((string) $s['gcashName']);
        $s['gcashFee'] = max(0, round((float) $s['gcashFee'], 2));
        $s['aiCheck'] = filter_var($s['aiCheck'], FILTER_VALIDATE_BOOLEAN);
        $s['aiAutoApprove'] = filter_var($s['aiAutoApprove'], FILTER_VALIDATE_BOOLEAN);
        $s['paypalEnabled'] = filter_var($s['paypalEnabled'], FILTER_VALIDATE_BOOLEAN);
        $s['reviewHours'] = max(1, (int) $s['reviewHours']);
        $s['gcashFeeMode'] = $s['gcashFeeMode'] === 'fixed' ? 'fixed' : 'ai';
        $s['paypalMode'] = $s['paypalMode'] === 'live' ? 'live' : 'sandbox';
        $s['paypalClientId'] = trim((string) $s['paypalClientId']);
        $s['paypalCurrency'] = isset(self::PAYPAL_CURRENCIES[$s['paypalCurrency']]) ? $s['paypalCurrency'] : 'USD';

        return $s;
    }

    /** The PayPal account, its secret readable (for GamesPaypal only: never shown or sent anywhere else). */
    public static function paypal(): array
    {
        $s = self::pay();
        $secret = '';
        if ((string) $s['paypalSecret'] !== '') {
            try {
                $secret = Crypt::decryptString((string) $s['paypalSecret']);
            } catch (\Throwable $e) {
                $secret = '';  // Saved under another APP_KEY: it has to be entered again.
            }
        }

        return [
            'enabled' => $s['paypalEnabled'],
            'mode' => $s['paypalMode'],
            'clientId' => $s['paypalClientId'],
            'secret' => $secret,
            'currency' => $s['paypalCurrency'],
        ];
    }

    /** The PayPal secret as it is saved: encrypted. */
    public static function encryptSecret(string $secret): string
    {
        return Crypt::encryptString($secret);
    }

    /** PayPal can be paid: switched on, with a client ID and a secret that opens. */
    public static function paypalReady(): bool
    {
        $pp = self::paypal();

        return $pp['enabled'] && $pp['clientId'] !== '' && $pp['secret'] !== '';
    }

    /**
     * What a GCash payment adds for the AI's receipt check, in pesos: nothing while the AI
     * doesn't read receipts, the fixed fee in "fixed" mode, else what the reading costs in
     * tokens (GamesReceiptFee).
     */
    public static function gcashFee(): float
    {
        $s = self::pay();
        if (! $s['aiCheck']) {
            return 0.0;
        }

        return $s['gcashFeeMode'] === 'fixed' ? (float) $s['gcashFee'] : (float) GamesReceiptFee::quote()['fee'];
    }

    public static function savePay(array $values): void
    {
        GameSetting::setJson(self::GAME, 'pay', array_intersect_key(array_replace(self::pay(), $values), self::PAY_DEFAULTS));
    }

    /** GCash can be paid: a number and the name as GCash shows it. */
    public static function gcashReady(): bool
    {
        $s = self::pay();

        return strlen($s['gcashNumber']) === 11 && $s['gcashName'] !== '';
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

        return Storage::disk('public')->url($qr);
    }

    /** '09569044144' -> '0956 904 4144'. */
    public static function spacedNumber(?string $n = null): string
    {
        $d = preg_replace('/\D/', '', (string) ($n ?? self::pay()['gcashNumber']));

        return strlen($d) === 11 ? substr($d, 0, 4) . ' ' . substr($d, 4, 3) . ' ' . substr($d, 7) : $d;
    }

    /** anee.io's GCash account (AniSystem > Orders), the starting point for the website's. */
    private static function aneeAccount(): array
    {
        $stored = json_decode((string) AsSiteSetting::get(AnisystemOrdersController::PAY_KEY, ''), true);
        $pay = array_replace(AnisystemOrdersController::PAY_DEFAULTS, is_array($stored) ? $stored : []);

        return ['gcashNumber' => (string) $pay['gcashNumber'], 'gcashName' => (string) $pay['gcashName']];
    }
}
