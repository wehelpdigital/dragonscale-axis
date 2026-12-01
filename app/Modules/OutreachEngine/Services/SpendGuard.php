<?php

namespace App\Modules\OutreachEngine\Services;

use App\Models\AiCurrencySetting;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The two monthly spending limits from Lead Finder > Settings > Spending.
 *
 * Google (Places and Custom Search) and the AI (tokens and web searches) each have
 * a limit in pesos for the calendar month. Every billable call asks this guard
 * first; once a month's spend reaches the limit that side pauses: sweeps leave
 * their cells pending, AI work leaves its leads waiting. It all picks up again by
 * itself when the limit is raised or the month turns over.
 *
 * The check runs before a call, so the call that crosses the line still completes.
 * A month can end a few pesos over its limit, never a sweep's worth.
 *
 * Spend is the usage meter's list-price figure (ApiUsageService::monthSpend), so
 * the limit, the dashboard and the live meter always agree with each other. They
 * can differ a little from the providers' own bills (tax, credits, time zones).
 */
class SpendGuard
{
    const GOOGLE = 'google';
    const AI = 'ai';

    /** The token a paused call's error starts with, so callers can tell it from a fault. */
    const STATUS_TOKEN = 'SPEND_CAP';

    protected OutreachSetting $settings;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Pesos per US dollar: the app's shared exchange rate (open.er-api.com, refreshed
     * daily by AiCurrencySetting), read at most every six hours. Falls back to a fixed
     * rate when the rate cannot be read, so a currency outage never stops the meter.
     */
    public static function usdToPhp(): float
    {
        try {
            return (float) Cache::remember('outreach.usd_to_php', 6 * 3600, function () {
                $rate = (float) AiCurrencySetting::getOrCreate()->getRate();

                return $rate > 1 ? $rate : ApiPricing::FALLBACK_USD_TO_PHP;
            });
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] USD to PHP rate unavailable, using ' . ApiPricing::FALLBACK_USD_TO_PHP . ': ' . $e->getMessage());

            return ApiPricing::FALLBACK_USD_TO_PHP;
        }
    }

    /**
     * Everything the live meter and the limits need, in one read.
     *
     * @return array{rate: float, google: array, ai: array, tokens: array}
     */
    public function status(): array
    {
        $spend = ApiUsageService::monthSpend((int) $this->settings->usersId);
        $rate = self::usdToPhp();

        return [
            'rate' => round($rate, 4),
            'google' => $this->side($spend['googleUsd'], $rate, $this->limit(self::GOOGLE)) + [
                'placesCalls' => $spend['placesCalls'],
                'customSearchCalls' => $spend['customSearchCalls'],
            ],
            'ai' => $this->side($spend['aiUsd'], $rate, $this->limit(self::AI)) + [
                'calls' => $spend['aiCalls'],
                'webSearches' => $spend['aiWebSearches'],
            ],
            'tokens' => [
                'input' => $spend['aiInputTokens'],
                'output' => $spend['aiOutputTokens'],
            ],
        ];
    }

    public function googleBlocked(): bool
    {
        return $this->blocked(self::GOOGLE);
    }

    public function aiBlocked(): bool
    {
        return $this->blocked(self::AI);
    }

    /**
     * Has this side spent its limit for the month?
     */
    public function blocked(string $side): bool
    {
        $limit = $this->limit($side);

        if ($limit === null) {
            return false;
        }

        try {
            $spend = ApiUsageService::monthSpend((int) $this->settings->usersId);
        } catch (\Throwable $e) {
            // A meter that cannot be read must not stop the work; the limit is a
            // safety net, and a broken net is logged rather than turned into an outage.
            Log::warning('[OutreachEngine] Spend check failed, carrying on: ' . $e->getMessage());

            return false;
        }

        $usd = $side === self::GOOGLE ? $spend['googleUsd'] : $spend['aiUsd'];

        return $usd * self::usdToPhp() >= $limit;
    }

    /**
     * The sentence a paused call reports, prefixed with the SPEND_CAP token.
     */
    public function reason(string $side): string
    {
        $limit = (float) $this->limit($side);
        $label = $side === self::GOOGLE ? 'Google API' : 'AI';

        return self::STATUS_TOKEN . ': Paused - ' . $label . ' spending this month reached its limit of PHP '
            . number_format($limit, 2) . '. Raise the limit under Lead Finder > Settings > Spending, '
            . 'or it carries on by itself next month.';
    }

    /**
     * Is this message one of ours?
     */
    public static function isSpendCap(?string $message): bool
    {
        return str_starts_with(trim((string) $message), self::STATUS_TOKEN);
    }

    /**
     * The limit in pesos, or null when there is none.
     */
    public function limit(string $side): ?float
    {
        $value = $side === self::GOOGLE
            ? $this->settings->googleMonthlyLimitPhp
            : $this->settings->aiMonthlyLimitPhp;

        if ($value === null || $value === '') {
            return null;
        }

        $value = (float) $value;

        return $value > 0 ? $value : null;
    }

    private function side(float $usd, float $rate, ?float $limitPhp): array
    {
        $php = $usd * $rate;

        return [
            'usd' => round($usd, 6),
            'php' => round($php, 4),
            'limitPhp' => $limitPhp,
            'percent' => $limitPhp ? min(100, round($php / $limitPhp * 100, 1)) : null,
            'blocked' => $limitPhp !== null && $php >= $limitPhp,
        ];
    }
}
