<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The meter on Lead Finder's paid APIs, and the dashboard's reading of it.
 *
 * record() is called right after each request a provider bills for: a Places or
 * Custom Search request that came back 2xx, an AI answer (with the token counts
 * the provider reported), a Reoon verdict. A refused request is not recorded,
 * because none of these providers charge for one.
 *
 * Like the rest of the module's cron paths, recording never throws: a meter that
 * cannot write must not stop a sweep. The failure is logged and the call goes on.
 */
class ApiUsageService
{
    /** How each API is named on the page, and the price line under it. */
    const LABELS = [
        OutreachApiUsage::API_PLACES => ['Google Places search', 'searches'],
        OutreachApiUsage::API_CUSTOM_SEARCH => ['Google Custom Search', 'searches'],
        OutreachApiUsage::API_LLM => ['AI', 'calls'],
        OutreachApiUsage::API_AI_WEB_SEARCH => ['AI web searches', 'searches'],
        OutreachApiUsage::API_EMAIL_VERIFY => ['Reoon email checks', 'checks'],
    ];

    /**
     * Add calls (and tokens) to today's row for this user, API, model and purpose.
     */
    public static function record(?int $userId, string $api, string $model = '', int $calls = 1, int $inputTokens = 0, int $outputTokens = 0, string $purpose = ''): void
    {
        if (!$userId || $userId <= 0) {
            return;
        }

        $calls = max(0, $calls);
        $inputTokens = max(0, $inputTokens);
        $outputTokens = max(0, $outputTokens);
        $model = mb_substr(trim($model), 0, 120);

        try {
            $now = Carbon::now('Asia/Manila');

            DB::table('outreach_api_usage')->upsert(
                [[
                    'usersId' => $userId,
                    'usageDate' => $now->toDateString(),
                    'api' => $api,
                    'model' => $model,
                    'purpose' => $purpose,
                    'isEstimate' => false,
                    'calls' => $calls,
                    'inputTokens' => $inputTokens,
                    'outputTokens' => $outputTokens,
                    'delete_status' => 'active',
                    'created_at' => $now->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]],
                ['usersId', 'usageDate', 'api', 'model', 'purpose', 'isEstimate'],
                [
                    // Integers only, already cast: safe to put in the statement.
                    'calls' => DB::raw('calls + ' . $calls),
                    'inputTokens' => DB::raw('inputTokens + ' . $inputTokens),
                    'outputTokens' => DB::raw('outputTokens + ' . $outputTokens),
                    'updated_at' => $now->toDateTimeString(),
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] Could not record API usage: ' . $e->getMessage(), [
                'usersId' => $userId,
                'api' => $api,
                'model' => $model,
            ]);
        }
    }

    /**
     * This calendar month's spend, split the way the two spending limits are:
     * Google (Places, Custom Search) and AI (tokens and web searches). US dollars
     * at list prices, free allowances applied. One small query, so it is cheap
     * enough to ask before every billable call.
     *
     * aiUsd is all the AI; researchUsd is the part of it the research of leads used.
     *
     * @return array{googleUsd: float, aiUsd: float, researchUsd: float, placesCalls: int, customSearchCalls: int,
     *               aiCalls: int, aiInputTokens: int, aiOutputTokens: int, aiWebSearches: int,
     *               researchCalls: int, researchWebSearches: int}
     */
    public static function monthSpend(int $userId, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy()->setTimezone('Asia/Manila') : Carbon::now('Asia/Manila');

        $rows = DB::table('outreach_api_usage')
            ->where('usersId', $userId)
            ->where('delete_status', 'active')
            ->whereBetween('usageDate', [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()])
            ->get(['usageDate', 'api', 'model', 'purpose', 'calls', 'inputTokens', 'outputTokens']);

        $spend = [
            'googleUsd' => 0.0,
            'aiUsd' => 0.0,
            'researchUsd' => 0.0,
            'placesCalls' => 0,
            'customSearchCalls' => 0,
            'aiCalls' => 0,
            'aiInputTokens' => 0,
            'aiOutputTokens' => 0,
            'aiWebSearches' => 0,
            'researchCalls' => 0,
            'researchWebSearches' => 0,
        ];
        $searchByDay = [];

        foreach ($rows as $row) {
            $calls = (int) $row->calls;
            $research = (string) $row->purpose === OutreachApiUsage::PURPOSE_RESEARCH;

            switch ($row->api) {
                case OutreachApiUsage::API_PLACES:
                    $spend['placesCalls'] += $calls;
                    break;

                case OutreachApiUsage::API_CUSTOM_SEARCH:
                    $day = substr((string) $row->usageDate, 0, 10);
                    $searchByDay[$day] = ($searchByDay[$day] ?? 0) + $calls;
                    $spend['customSearchCalls'] += $calls;
                    break;

                case OutreachApiUsage::API_LLM:
                    $spend['aiCalls'] += $calls;
                    $spend['aiInputTokens'] += (int) $row->inputTokens;
                    $spend['aiOutputTokens'] += (int) $row->outputTokens;
                    $usd = self::aiRowUsd($row);
                    $spend['aiUsd'] += $usd;
                    $spend['researchUsd'] += $research ? $usd : 0.0;
                    $spend['researchCalls'] += $research ? $calls : 0;
                    break;

                case OutreachApiUsage::API_AI_WEB_SEARCH:
                    $spend['aiWebSearches'] += $calls;
                    $usd = self::aiRowUsd($row);
                    $spend['aiUsd'] += $usd;
                    $spend['researchUsd'] += $research ? $usd : 0.0;
                    $spend['researchWebSearches'] += $research ? $calls : 0;
                    break;
            }
        }

        $spend['googleUsd'] = ApiPricing::placesMonthCost($spend['placesCalls'])
            + array_sum(array_map([ApiPricing::class, 'customSearchDayCost'], $searchByDay));

        $spend['googleUsd'] = round($spend['googleUsd'], 6);
        $spend['aiUsd'] = round($spend['aiUsd'], 6);
        $spend['researchUsd'] = round($spend['researchUsd'], 6);

        return $spend;
    }

    /**
     * What the AI research of leads used from one day up to (not including) another,
     * in US dollars at list prices. The research budget runs on its own cycle, from the
     * day the Claude credits renew, so a calendar month cannot answer it.
     *
     * @return array{usd: float, calls: int, webSearches: int}
     */
    public static function researchSpend(int $userId, Carbon $from, Carbon $until): array
    {
        $rows = DB::table('outreach_api_usage')
            ->where('usersId', $userId)
            ->where('delete_status', 'active')
            ->where('purpose', OutreachApiUsage::PURPOSE_RESEARCH)
            ->whereBetween('usageDate', [$from->toDateString(), $until->copy()->subDay()->toDateString()])
            ->get(['api', 'model', 'calls', 'inputTokens', 'outputTokens']);

        $spend = ['usd' => 0.0, 'calls' => 0, 'webSearches' => 0];

        foreach ($rows as $row) {
            $spend['usd'] += self::aiRowUsd($row);
            $spend[$row->api === OutreachApiUsage::API_AI_WEB_SEARCH ? 'webSearches' : 'calls'] += (int) $row->calls;
        }

        $spend['usd'] = round($spend['usd'], 6);

        return $spend;
    }

    /** One AI row in US dollars: its tokens, or its web searches. */
    private static function aiRowUsd(object $row): float
    {
        return $row->api === OutreachApiUsage::API_AI_WEB_SEARCH
            ? (int) $row->calls * ApiPricing::AI_WEB_SEARCH_PER_1000 / 1000
            : (float) ApiPricing::llmCost((string) $row->model, (int) $row->inputTokens, (int) $row->outputTokens);
    }

    /**
     * Calls, tokens and list-price cost for this month and for all time.
     *
     * @return array{
     *   currency: string, pricesAsOf: string, monthLabel: string,
     *   monthTotal: float, allTimeTotal: float, hasUnpriced: bool,
     *   placesFree: array{used: int, allowance: int, events: int},
     *   since: ?string, estimatedBefore: ?string,
     *   lines: array<int, array>
     * }
     */
    public static function summary(int $userId, ?Carbon $now = null): array
    {
        $now = $now ? $now->copy()->setTimezone('Asia/Manila') : Carbon::now('Asia/Manila');
        $thisMonth = $now->format('Y-m');

        $rows = OutreachApiUsage::query()
            ->active()
            ->forUser($userId)
            ->orderBy('usageDate')
            ->get();

        $lines = [];
        $placesByMonth = [];
        $searchByDay = [];
        $since = null;
        $estimatedBefore = null;

        foreach ($rows as $row) {
            $date = $row->usageDate instanceof Carbon ? $row->usageDate->format('Y-m-d') : substr((string) $row->usageDate, 0, 10);
            $month = substr($date, 0, 7);
            $since = $since ?? $date;
            $key = $row->api . '|' . $row->model;

            if (!isset($lines[$key])) {
                $lines[$key] = self::emptyLine((string) $row->api, (string) $row->model);
            }

            foreach ($month === $thisMonth ? ['month', 'allTime'] : ['allTime'] as $period) {
                $lines[$key][$period]['calls'] += (int) $row->calls;
                $lines[$key][$period]['inputTokens'] += (int) $row->inputTokens;
                $lines[$key][$period]['outputTokens'] += (int) $row->outputTokens;
            }

            if ($row->isEstimate) {
                $lines[$key]['estimated'] = true;
                // The backfill stamped its rows when it ran, which is when metering began.
                $stamp = $row->created_at ? $row->created_at->format('Y-m-d H:i') : null;
                if ($stamp !== null && ($estimatedBefore === null || $stamp > $estimatedBefore)) {
                    $estimatedBefore = $stamp;
                }
            }

            if ($row->api === OutreachApiUsage::API_PLACES) {
                $placesByMonth[$month] = ($placesByMonth[$month] ?? 0) + (int) $row->calls;
            } elseif ($row->api === OutreachApiUsage::API_CUSTOM_SEARCH) {
                $searchByDay[$date] = ($searchByDay[$date] ?? 0) + (int) $row->calls;
            }
        }

        $monthTotal = 0.0;
        $allTimeTotal = 0.0;
        $hasUnpriced = false;

        foreach ($lines as &$line) {
            switch ($line['api']) {
                case OutreachApiUsage::API_PLACES:
                    $line['month']['cost'] = ApiPricing::placesMonthCost($placesByMonth[$thisMonth] ?? 0);
                    $line['allTime']['cost'] = array_sum(array_map([ApiPricing::class, 'placesMonthCost'], $placesByMonth));
                    break;

                case OutreachApiUsage::API_CUSTOM_SEARCH:
                    $month = 0.0;
                    $all = 0.0;
                    foreach ($searchByDay as $day => $queries) {
                        $cost = ApiPricing::customSearchDayCost($queries);
                        $all += $cost;
                        if (substr($day, 0, 7) === $thisMonth) {
                            $month += $cost;
                        }
                    }
                    $line['month']['cost'] = $month;
                    $line['allTime']['cost'] = $all;
                    break;

                case OutreachApiUsage::API_LLM:
                    foreach (['month', 'allTime'] as $period) {
                        $line[$period]['cost'] = ApiPricing::llmCost(
                            $line['model'],
                            $line[$period]['inputTokens'],
                            $line[$period]['outputTokens']
                        );
                    }
                    break;

                case OutreachApiUsage::API_AI_WEB_SEARCH:
                    foreach (['month', 'allTime'] as $period) {
                        $line[$period]['cost'] = $line[$period]['calls'] * ApiPricing::AI_WEB_SEARCH_PER_1000 / 1000;
                    }
                    break;

                default:
                    // Reoon credits come from a prepaid plan; there is no list price to apply.
                    $line['month']['cost'] = null;
                    $line['allTime']['cost'] = null;
            }

            foreach (['month', 'allTime'] as $period) {
                if ($line[$period]['cost'] === null) {
                    $hasUnpriced = $hasUnpriced || $line[$period]['calls'] > 0;
                    continue;
                }
                $line[$period]['cost'] = round($line[$period]['cost'], 6);
            }

            $monthTotal += (float) ($line['month']['cost'] ?? 0);
            $allTimeTotal += (float) ($line['allTime']['cost'] ?? 0);
        }
        unset($line);

        $order = array_flip(array_keys(self::LABELS));
        uasort($lines, function (array $a, array $b) use ($order) {
            return [$order[$a['api']] ?? 99, $a['model']] <=> [$order[$b['api']] ?? 99, $b['model']];
        });

        $placesThisMonth = $placesByMonth[$thisMonth] ?? 0;

        return [
            'currency' => 'USD',
            'pricesAsOf' => ApiPricing::PRICES_AS_OF,
            'monthLabel' => $now->format('F Y'),
            'monthTotal' => round($monthTotal, 6),
            'allTimeTotal' => round($allTimeTotal, 6),
            'hasUnpriced' => $hasUnpriced,
            'placesFree' => [
                'used' => min($placesThisMonth, ApiPricing::PLACES_FREE_PER_MONTH),
                'allowance' => ApiPricing::PLACES_FREE_PER_MONTH,
                'events' => $placesThisMonth,
            ],
            'since' => $since,
            'estimatedBefore' => $estimatedBefore,
            'lines' => array_values($lines),
        ];
    }

    private static function emptyLine(string $api, string $model): array
    {
        [$label, $unit] = self::LABELS[$api] ?? [$api, 'calls'];
        $zero = ['calls' => 0, 'inputTokens' => 0, 'outputTokens' => 0, 'cost' => null];

        return [
            'api' => $api,
            'model' => $model,
            'label' => $api === OutreachApiUsage::API_LLM && $model !== '' ? $label . ': ' . $model : $label,
            'unit' => $unit,
            'priceNote' => self::priceNote($api, $model),
            'month' => $zero,
            'allTime' => $zero,
            'estimated' => false,
        ];
    }

    private static function priceNote(string $api, string $model): string
    {
        switch ($api) {
            case OutreachApiUsage::API_PLACES:
                return 'Text Search Enterprise: free for the first ' . number_format(ApiPricing::PLACES_FREE_PER_MONTH)
                    . ' a month, then ' . self::money(ApiPricing::PLACES_BANDS[0][1]) . ' per 1,000';

            case OutreachApiUsage::API_CUSTOM_SEARCH:
                return 'Free for the first ' . ApiPricing::CUSTOM_SEARCH_FREE_PER_DAY . ' a day, then '
                    . self::money(ApiPricing::CUSTOM_SEARCH_PER_1000) . ' per 1,000. Google shuts it down on 1 Jan 2027';

            case OutreachApiUsage::API_LLM:
                $rates = ApiPricing::llmRates($model);

                return $rates === null
                    ? 'No price on file for this model, so its cost is not counted'
                    : self::money($rates[0]) . ' per million tokens in, ' . self::money($rates[1]) . ' out (thinking counts as out)';

            case OutreachApiUsage::API_AI_WEB_SEARCH:
                return self::money(ApiPricing::AI_WEB_SEARCH_PER_1000) . ' per 1,000 searches by ' . ($model !== '' ? $model : 'the AI')
                    . ', plus the tokens the results add (counted under AI)';

            default:
                return 'Uses credits from your Reoon plan';
        }
    }

    private static function money(float $value): string
    {
        return '$' . (floor($value) == $value ? number_format($value, 0) : number_format($value, 2));
    }
}
