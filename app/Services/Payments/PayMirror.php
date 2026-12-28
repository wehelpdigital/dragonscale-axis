<?php

namespace App\Services\Payments;

use App\Http\Controllers\aniSensoAdmin\AnisystemOrdersController;
use App\Models\AsSiteSetting;
use App\Models\PayAccount;
use App\Support\RgDb;
use Illuminate\Support\Facades\Schema;

/**
 * The other businesses' web checkouts, kept on Settings > Payments' main accounts
 * (each switched on in Settings > Payments, "Who uses these"). Their checkouts live
 * in their own apps and show one account of each kind, so the main one (the first
 * ready account of its kind) is copied into the settings they read:
 *
 *   anee.io           as_site_settings "pay.manual" (the shared database): the GCash
 *                     number, the name as receipts print it and the QR; the bank's
 *                     name, account name, number, branch and note. anee.io's own fee,
 *                     review hours and approve-by-itself switch are left as they are.
 *   TouristGuide.ph   rg_settings gcash_payee_name / gcash_payee_number (the Gold
 *                     Points top-up page; it has no QR and no bank). The site reads
 *                     them again within five minutes (its settings cache).
 *
 * Copied whenever an account or the switches are saved. Never throws: what could
 * not be copied is said, and nothing else changes.
 */
final class PayMirror
{
    /** @return array<string, array{ok: bool, message: string}> by business key (anee, touristguide) */
    public static function apply(): array
    {
        $s = PaySettings::settings();
        $done = [];
        if ($s['useOnAnee']) {
            $done['anee'] = self::guard(fn () => self::anee());
        }
        if ($s['useOnTouristGuide']) {
            $done['touristguide'] = self::guard(fn () => self::touristGuide());
        }

        return $done;
    }

    /** What each business would get, for the page: [field => value]. */
    public static function preview(): array
    {
        $gcash = PaySettings::main(PayAccount::GCASH);
        $bank = PaySettings::main(PayAccount::BANK);

        return [
            'anee' => array_filter([
                'GCash' => $gcash ? $gcash->shortLabel().' · '.$gcash->receiptName() : null,
                'Bank' => $bank ? $bank->shortLabel().' · '.trim((string) $bank->accountName) : null,
            ]),
            'touristguide' => array_filter([
                'GCash' => $gcash ? $gcash->shortLabel().' · '.trim((string) $gcash->accountName) : null,
            ]),
        ];
    }

    private static function anee(): array
    {
        if (! Schema::hasTable('as_site_settings')) {
            return ['ok' => false, 'message' => 'anee.io\'s settings are not in this database.'];
        }
        $gcash = PaySettings::main(PayAccount::GCASH);
        $bank = PaySettings::main(PayAccount::BANK);
        if (! $gcash && ! $bank) {
            return ['ok' => false, 'message' => 'No GCash or bank account is ready: anee.io keeps its own.'];
        }

        $defaults = AnisystemOrdersController::PAY_DEFAULTS;
        $stored = json_decode((string) AsSiteSetting::get(AnisystemOrdersController::PAY_KEY, ''), true);
        $pay = array_replace($defaults, is_array($stored) ? array_intersect_key($stored, $defaults) : []);
        if ($gcash) {
            $pay['gcashNumber'] = $gcash->digits();
            $pay['gcashName'] = $gcash->receiptName();
            $pay['gcashQr'] = trim((string) $gcash->qrPath);
        }
        if ($bank) {
            $pay['bankName'] = trim((string) $bank->bankName);
            $pay['bankAccountName'] = trim((string) $bank->accountName);
            $pay['bankAccountNumber'] = trim((string) $bank->accountNumber);
            $pay['bankBranch'] = trim((string) $bank->branch);
            $pay['bankNote'] = mb_substr(trim((string) $bank->note), 0, 300);
        }
        AsSiteSetting::put(AnisystemOrdersController::PAY_KEY, json_encode($pay, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return ['ok' => true, 'message' => 'anee.io now shows '.implode(' and ', array_filter([
            $gcash ? $gcash->shortLabel() : null,
            $bank ? $bank->shortLabel() : null,
        ])).'.'];
    }

    private static function touristGuide(): array
    {
        if (! RgDb::schema()->hasTable('rg_settings')) {
            return ['ok' => false, 'message' => 'TouristGuide.ph\'s settings could not be reached.'];
        }
        $gcash = PaySettings::main(PayAccount::GCASH);
        if (! $gcash) {
            return ['ok' => false, 'message' => 'No GCash account is ready: TouristGuide.ph keeps its own.'];
        }
        $now = now('UTC')->format('Y-m-d H:i:s');
        foreach ([
            'gcash_payee_name' => ['GCash payee name', trim((string) $gcash->accountName)],
            'gcash_payee_number' => ['GCash payee number', $gcash->digits()],
        ] as $key => [$label, $value]) {
            $updated = RgDb::table('rg_settings')->where('key', $key)->update(['value' => $value, 'updated_at' => $now]);
            if (! $updated && ! RgDb::table('rg_settings')->where('key', $key)->exists()) {
                RgDb::table('rg_settings')->insert([
                    'key' => $key, 'value' => $value, 'type' => 'string', 'label' => $label, 'group' => 'gold_points',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        return ['ok' => true, 'message' => 'TouristGuide.ph\'s Gold Points page now shows '.$gcash->shortLabel().' (within five minutes).'];
    }

    private static function guard(callable $step): array
    {
        try {
            return $step();
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => 'It could not be copied just now ('.mb_substr($e->getMessage(), 0, 120).').'];
        }
    }
}
