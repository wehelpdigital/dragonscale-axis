<?php

namespace App\Modules\OutreachEngine\Services;

use App\Models\AiCurrencySetting;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The spending limits from Lead Finder > Settings > Spending: two in pesos for the
 * calendar month, and a budget in US dollars for the AI research of leads.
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
 * The research budget (2026-12-20) follows the Claude credits instead of the calendar:
 * it counts from the day they renew (the 15th unless changed) to that day a month later.
 * While one is set, the research answers only to it, and the AI limit is left for the
 * other AI work. Without one the research counts in the AI limit like everything else.
 *
 * Spend is the usage meter's list-price figure (ApiUsageService::monthSpend), so
 * the limit, the dashboard and the live meter always agree with each other. They
 * can differ a little from the providers' own bills (tax, credits, time zones).
 */
class SpendGuard
{
    const GOOGLE = 'google';
    const AI = 'ai';
    const RESEARCH = 'research';

    const DEFAULT_RESET_DAY = 15;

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
     * 'ai' is what counts in the AI limit: all of it, or all but the research while the
     * research has its own budget.
     *
     * @return array{rate: float, google: array, ai: array, research: array, tokens: array}
     */
    public function status(): array
    {
        $spend = ApiUsageService::monthSpend((int) $this->settings->usersId);
        $rate = self::usdToPhp();
        $apart = $this->researchBudgetUsd() !== null;

        return [
            'rate' => round($rate, 4),
            'google' => $this->side($spend['googleUsd'], $rate, $this->limit(self::GOOGLE)) + [
                'placesCalls' => $spend['placesCalls'],
                'customSearchCalls' => $spend['customSearchCalls'],
            ],
            'ai' => $this->side($this->aiCounted($spend), $rate, $this->limit(self::AI)) + [
                'calls' => $spend['aiCalls'] - ($apart ? $spend['researchCalls'] : 0),
                'webSearches' => $spend['aiWebSearches'] - ($apart ? $spend['researchWebSearches'] : 0),
                'withoutResearch' => $apart,
            ],
            'research' => $this->researchStatus($rate),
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
     * May the AI research of leads not start another one? Its own budget when it has one,
     * else the AI limit.
     */
    public function researchBlocked(): bool
    {
        $budget = $this->researchBudgetUsd();

        if ($budget === null) {
            return $this->blocked(self::AI);
        }

        try {
            [$from, $until] = $this->researchCycle();

            return ApiUsageService::researchSpend((int) $this->settings->usersId, $from, $until)['usd'] >= $budget;
        } catch (\Throwable $e) {
            // Unlike the peso limits, this is money the admin said may be used and no more:
            // when it cannot be counted, the research waits a minute and asks again.
            Log::warning('[OutreachEngine] Research budget could not be read, waiting: ' . $e->getMessage());

            return true;
        }
    }

    /** The research budget in US dollars for one cycle, or null when it has none of its own. */
    public function researchBudgetUsd(): ?float
    {
        $value = (float) $this->settings->aiResearchBudgetUsd;

        return $value > 0 ? $value : null;
    }

    /**
     * The cycle a moment falls in: from the reset day at midnight in Manila up to (not
     * including) the same day of the next month.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function researchCycle(?Carbon $now = null): array
    {
        $now = $now ? $now->copy()->setTimezone('Asia/Manila') : Carbon::now('Asia/Manila');
        $day = max(1, min(28, (int) ($this->settings->aiResearchResetDay ?: self::DEFAULT_RESET_DAY)));

        $from = $now->copy()->startOfDay()->day($day);
        if ($now->day < $day) {
            $from->subMonthNoOverflow();
        }

        return [$from, $from->copy()->addMonthNoOverflow()];
    }

    /**
     * The research in this cycle: used, what is left, and whether that will be used before
     * the credits renew.
     */
    public function researchStatus(?float $rate = null): array
    {
        $rate = $rate ?? self::usdToPhp();
        $userId = (int) $this->settings->usersId;
        $budget = $this->researchBudgetUsd();
        [$from, $until] = $this->researchCycle();

        $spend = ApiUsageService::researchSpend($userId, $from, $until);
        $search = new AiContactSearchService($this->settings);
        $perLead = $search->perLeadUsd();
        $left = $budget === null ? null : max(0.0, $budget - $spend['usd']);
        $lastDay = $until->copy()->subDay();

        return [
            'usd' => $spend['usd'],
            'php' => round($spend['usd'] * $rate, 4),
            'budgetUsd' => $budget,
            'budgetPhp' => $budget === null ? null : round($budget * $rate, 2),
            'leftUsd' => $left === null ? null : round($left, 2),
            'percent' => $budget === null ? null : min(100, round($spend['usd'] / $budget * 100, 1)),
            'blocked' => $budget !== null && $spend['usd'] >= $budget,
            'calls' => $spend['calls'],
            'webSearches' => $spend['webSearches'],
            'cycle' => $from->format('M j') . ' to ' . $lastDay->format('M j'),
            'resetsOn' => $until->format('M j'),
            'daysLeft' => (int) round(Carbon::now('Asia/Manila')->startOfDay()->diffInDays($until, true)),
            // About how many more leads the rest of the budget pays for, and how many are waiting.
            'leadsLeft' => $left === null || !$perLead ? null : (int) floor($left / $perLead + 0.000001),
            'waiting' => OutreachLead::query()->active()->forUser($userId)
                ->whereIn('aiSearchStatus', [OutreachLead::AI_SEARCH_QUEUED, OutreachLead::AI_SEARCH_PROCESSING])
                ->count(),
            'unpriced' => $perLead === null,
            'on' => $search->isAvailable(),
            'offReason' => $search->unavailableReason(),
        ];
    }

    /**
     * Has this side spent its limit for the month?
     */
    public function blocked(string $side): bool
    {
        if ($side === self::RESEARCH) {
            return $this->researchBlocked();
        }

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

        $usd = $side === self::GOOGLE ? $spend['googleUsd'] : $this->aiCounted($spend);

        return $usd * self::usdToPhp() >= $limit;
    }

    /**
     * The sentence a paused call reports, prefixed with the SPEND_CAP token.
     */
    public function reason(string $side): string
    {
        $budget = $this->researchBudgetUsd();

        if ($side === self::RESEARCH && $budget !== null) {
            [$from, $until] = $this->researchCycle();

            return self::STATUS_TOKEN . ': Paused - the AI research used its budget of US$' . number_format($budget, 2)
                . ' for ' . $from->format('M j') . ' to ' . $until->copy()->subDay()->format('M j')
                . '. It carries on by itself on ' . $until->format('M j')
                . ', or now if you raise the budget under Lead Finder > Settings > Spending.';
        }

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

    /** This month's AI spend that counts in the AI limit: not the research when that has its own budget. */
    private function aiCounted(array $spend): float
    {
        return $this->researchBudgetUsd() === null
            ? $spend['aiUsd']
            : max(0.0, $spend['aiUsd'] - $spend['researchUsd']);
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
