<?php

namespace App\Modules\OutreachEngine\Services;

/**
 * List prices for the paid APIs Lead Finder calls, in US dollars before tax.
 *
 * Sources, read on PRICES_AS_OF:
 *  - Google Maps Platform pricing page: Text Search Enterprise (the SKU our field
 *    mask lands on: phone, website and rating are Enterprise fields), 1,000 free
 *    events a month, then $35 per 1,000 with cheaper volume bands above 100,000.
 *  - Custom Search JSON API overview: 100 queries a day free, then $5 per 1,000.
 *    Closed to new customers and shut down on 2027-01-01.
 *  - Anthropic's model list: per-million-token input and output prices.
 *
 * What this leaves out, so the page can say so instead of being quietly wrong:
 *  - Google free allowances run on Pacific-time months and days; usage here is
 *    bucketed on Manila days, so a call near midnight can land in the other bucket.
 *  - Claude Haiku 5.5's higher rate above 100K prompt tokens (Lead Finder prompts
 *    are a few thousand tokens) and prompt-cache rates (Lead Finder does not cache).
 *  - OpenAI and Gemini, and Claude models without a price on file: usage is still
 *    shown, cost is shown as unknown.
 *  - Reoon: credits come from whatever plan was bought, so only the count is shown.
 */
class ApiPricing
{
    const PRICES_AS_OF = '2026-12-01';

    const PLACES_FREE_PER_MONTH = 1000;

    /** [highest monthly event this band covers, USD per 1,000 events] - each band starts where the last ended. */
    const PLACES_BANDS = [
        [100000, 35.00],
        [500000, 28.00],
        [1000000, 21.00],
        [5000000, 10.50],
        [PHP_INT_MAX, 2.63],
    ];

    const CUSTOM_SEARCH_FREE_PER_DAY = 100;

    const CUSTOM_SEARCH_PER_1000 = 5.00;

    /** Claude's web search tool: per search, on top of the tokens the results add. Web fetch has no fee. */
    const AI_WEB_SEARCH_PER_1000 = 10.00;

    /** Pesos per US dollar when no live rate can be read. */
    const FALLBACK_USD_TO_PHP = 58.00;

    /** USD per million tokens: [input, output]. Thinking tokens bill as output. */
    const LLM_PER_MTOK = [
        'claude-fable-5-2' => [8.00, 40.00],
        'claude-mythos-5-2' => [8.00, 40.00],
        'claude-fable-5-1' => [10.00, 50.00],
        'claude-mythos-5-1' => [10.00, 50.00],
        'claude-fable-5' => [10.00, 50.00],
        'claude-mythos-5' => [10.00, 50.00],
        'claude-opus-5-5' => [4.00, 20.00],
        'claude-opus-5' => [5.00, 25.00],
        'claude-opus-4-8' => [5.00, 25.00],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-sonnet-5' => [2.00, 10.00],
        'claude-haiku-5-5' => [0.10, 0.50],
    ];

    /**
     * What one month's Places Text Search events cost after the free allowance.
     */
    public static function placesMonthCost(int $events): float
    {
        $cost = 0.0;
        $floor = self::PLACES_FREE_PER_MONTH;

        foreach (self::PLACES_BANDS as [$ceiling, $per1000]) {
            if ($events <= $floor) {
                break;
            }

            $cost += (min($events, $ceiling) - $floor) * $per1000 / 1000;
            $floor = $ceiling;
        }

        return $cost;
    }

    /**
     * What one day's Custom Search queries cost after the daily free queries.
     */
    public static function customSearchDayCost(int $queries): float
    {
        return max(0, $queries - self::CUSTOM_SEARCH_FREE_PER_DAY) * self::CUSTOM_SEARCH_PER_1000 / 1000;
    }

    /**
     * [input, output] USD per million tokens for a model id, or null when there is
     * no price on file. A dated snapshot id (claude-x-20261101) prices as its alias.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function llmRates(string $model): ?array
    {
        $model = strtolower(trim($model));
        $alias = (string) preg_replace('/-\d{8}$/', '', $model);

        return self::LLM_PER_MTOK[$model] ?? self::LLM_PER_MTOK[$alias] ?? null;
    }

    /**
     * Cost of these tokens on this model, or null when the model has no price on file.
     */
    public static function llmCost(string $model, int $inputTokens, int $outputTokens): ?float
    {
        $rates = self::llmRates($model);

        if ($rates === null) {
            return null;
        }

        return ($inputTokens * $rates[0] + $outputTokens * $rates[1]) / 1000000;
    }
}
