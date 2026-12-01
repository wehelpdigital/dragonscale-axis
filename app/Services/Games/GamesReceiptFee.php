<?php

namespace App\Services\Games;

use App\Models\AsAiSetting;
use App\Models\GamePayment;
use App\Support\AiPricingModel;
use Illuminate\Support\Facades\Cache;

/**
 * The GCash processing fee when it is "what the AI's tokens cost" (Games >
 * Website > Payments, the default): the receipt check paid at cost, so the
 * buyer covers the AI that reads their receipt and nothing more.
 *
 *   tokens   the 90th percentile of what recent receipt checks really used
 *            (each check keeps its count in aiReport.tokens), or, before there
 *            are MIN_SAMPLES of them, an estimate (EST_IN, EST_OUT: the guide,
 *            the task and a screenshot fitted to 1568 px; a JSON answer)
 *   price    the AI set in AniSystem > AI Settings, at AniSystem's model rates
 *            and peso rate (App\Support\AiPricingModel::runCost, the same
 *            arithmetic anee.io's credits are priced from)
 *   checks   how many readings a payment takes on average (a second upload is
 *            read again), at least one
 *
 * fee = whole pesos, rounded up, at least ₱1. Kept for ten minutes; saving the
 * payment settings forgets it.
 */
class GamesReceiptFee
{
    public const EST_IN = 5000;

    public const EST_OUT = 600;

    public const MIN_SAMPLES = 5;

    private const KEY = 'games.site.receipt_fee';

    public static function quote(): array
    {
        return Cache::remember(self::KEY, 600, fn () => self::work());
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    private static function work(): array
    {
        try {
            $ai = AsAiSetting::current();
            $provider = (string) ($ai->provider ?: 'claude');
            $model = $ai->effectiveModel();
        } catch (\Throwable $e) {
            $provider = 'claude';
            $model = AsAiSetting::DEFAULT_MODELS['claude'];
        }

        $ins = [];
        $outs = [];
        $uploads = [];
        GamePayment::active()->whereNotNull('aiReport')->where('method', '!=', 'paypal')
            ->orderByDesc('id')->limit(200)->get(['id', 'aiReport', 'proofUploads'])
            ->each(function (GamePayment $p) use (&$ins, &$outs, &$uploads) {
                $tokens = is_array($p->aiReport) ? ($p->aiReport['tokens'] ?? null) : null;
                if (is_array($tokens) && (int) ($tokens['in'] ?? 0) > 0) {
                    $ins[] = (int) $tokens['in'];
                    $outs[] = (int) ($tokens['out'] ?? 0);
                    $uploads[] = max(1, (int) $p->proofUploads);
                }
            });

        $measured = count($ins) >= self::MIN_SAMPLES;
        $in = $measured ? self::p90($ins) : self::EST_IN;
        $out = $measured ? self::p90($outs) : self::EST_OUT;
        $checks = $measured ? round(min(GamePayment::MAX_UPLOADS, max(1.0, array_sum($uploads) / count($uploads))), 2) : 1.0;

        [$pin, $pout] = AiPricingModel::modelRates($provider, $model);
        $usd = ($in * $pin + $out * $pout) / 1e6;
        $rate = (float) AiPricingModel::settings()['usdRate'];
        $perCheck = round($usd * $rate, 4);
        $perPayment = round($perCheck * $checks, 4);

        return [
            'fee' => max(1, (int) ceil($perPayment - 1e-9)),
            'provider' => $provider,
            'model' => $model,
            'source' => $measured ? 'measured' : 'estimate',
            'samples' => count($ins),
            'tokensIn' => $in,
            'tokensOut' => $out,
            'ratesUsd' => [$pin, $pout],
            'usdPerCheck' => round($usd, 5),
            'usdRate' => $rate,
            'phpPerCheck' => round($perCheck, 2),
            'checksPerPayment' => $checks,
            'phpPerPayment' => round($perPayment, 2),
        ];
    }

    private static function p90(array $values): int
    {
        sort($values);

        return (int) $values[max(0, (int) ceil(0.9 * count($values)) - 1)];
    }
}
