<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rebuild the API calls Lead Finder made before outreach_api_usage existed.
 *
 * Nothing logged those calls, but the work they did is still in the tables, so the
 * dashboard can show spend "so far" instead of starting at zero. Every row written
 * here has isEstimate = true and the page says so.
 *
 *  - Google Places: one request per page of results. A cell reads ceil(results/20)
 *    pages (at least one, at most three); a failed cell with no results made no
 *    billable request, because Google does not charge a refused call. Close to exact.
 *  - Categorising: one AI call per 25 leads. Input tokens are the rebuilt prompt's
 *    length at about 3.5 characters a token; output is a flat guess for 25 short
 *    JSON answers plus a little thinking at effort low. A rough estimate.
 *  - Email reading: one AI call per lead whose pages were read by the model (an
 *    email it found, or "Read N page(s); no business contact email found."), at a
 *    flat size, since the page text was never stored. A rough estimate.
 *  - Custom Search: only the lookups that visibly succeeded with no result. All of
 *    them fall inside Google's 100 free a day.
 *
 * Self-contained on purpose: a migration must still run years from now, whatever
 * the service classes look like by then. Runs once - it stands down if estimate
 * rows already exist.
 */
return new class extends Migration
{
    const CATEGORIZE_BATCH = 25;

    /** Characters of system prompt, instructions and category list around the leads. */
    const CATEGORIZE_OVERHEAD_CHARS = 932;

    const CHARS_PER_TOKEN = 3.5;

    const CATEGORIZE_OUTPUT_TOKENS = 500;

    const EMAIL_INPUT_TOKENS = 5000;

    const EMAIL_OUTPUT_TOKENS = 150;

    /** LlmService's blank-model defaults when this migration was written. */
    const DEFAULT_MODELS = [
        'claude' => 'claude-opus-5-5',
        'openai' => 'gpt-4o-mini',
        'gemini' => 'gemini-2.0-flash',
    ];

    /** "usersId|date|api|model" => [calls, inputTokens, outputTokens] */
    private array $tally = [];

    public function up(): void
    {
        if (!Schema::hasTable('outreach_api_usage')) {
            return;
        }

        if (DB::table('outreach_api_usage')->where('isEstimate', true)->exists()) {
            return;
        }

        if (Schema::hasTable('outreach_search_grids')) {
            $this->places();
        }

        if (Schema::hasTable('outreach_leads')) {
            $models = $this->modelsByUser();
            $this->categorising($models);
            $this->emailReading($models);
            $this->customSearch();
        }

        $now = Carbon::now('Asia/Manila')->toDateTimeString();
        $rows = [];

        foreach ($this->tally as $key => [$calls, $in, $out]) {
            [$userId, $date, $api, $model] = explode('|', $key, 4);

            if ($calls <= 0) {
                continue;
            }

            $rows[] = [
                'usersId' => (int) $userId,
                'usageDate' => $date,
                'api' => $api,
                'model' => $model,
                'isEstimate' => true,
                'calls' => $calls,
                'inputTokens' => (int) round($in),
                'outputTokens' => (int) round($out),
                'delete_status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('outreach_api_usage')->insert($chunk);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('outreach_api_usage')) {
            DB::table('outreach_api_usage')->where('isEstimate', true)->delete();
        }
    }

    private function places(): void
    {
        DB::table('outreach_search_grids')
            ->whereNotNull('processedAt')
            ->select(['id', 'usersId', 'status', 'resultsCount', 'processedAt'])
            ->orderBy('id')
            ->chunk(1000, function ($cells) {
                foreach ($cells as $cell) {
                    $results = (int) $cell->resultsCount;
                    $pages = min(3, (int) ceil($results / 20));

                    if ($cell->status !== 'failed') {
                        $pages = max(1, $pages);
                    }

                    $this->add($cell->usersId, $cell->processedAt, 'places_text_search', '', $pages);
                }
            });
    }

    /**
     * usersId => the model each user's AI calls went to.
     *
     * @return array<int, string>
     */
    private function modelsByUser(): array
    {
        if (!Schema::hasTable('outreach_settings')) {
            return [];
        }

        $models = [];

        foreach (DB::table('outreach_settings')->where('delete_status', 'active')->get(['usersId', 'llmProvider', 'llmModel']) as $row) {
            $model = trim((string) $row->llmModel);
            $models[(int) $row->usersId] = $model !== ''
                ? $model
                : (self::DEFAULT_MODELS[(string) $row->llmProvider] ?? self::DEFAULT_MODELS['gemini']);
        }

        return $models;
    }

    private function categorising(array $models): void
    {
        // usersId|day => [leads, characters]
        $days = [];

        DB::table('outreach_leads')
            ->where('categoryStatus', 'categorized')
            ->whereNotNull('categorizedAt')
            ->select(['id', 'usersId', 'businessName', 'category', 'address', 'website', 'categorizedAt'])
            ->orderBy('id')
            ->chunk(1000, function ($leads) use (&$days) {
                foreach ($leads as $lead) {
                    $key = $lead->usersId . '|' . substr((string) $lead->categorizedAt, 0, 10);
                    $chars = strlen((string) json_encode([
                        'id' => (int) $lead->id,
                        'name' => (string) $lead->businessName,
                        'googleTypes' => (string) $lead->category,
                        'address' => (string) $lead->address,
                        'website' => (string) $lead->website,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) + 1;

                    $days[$key][0] = ($days[$key][0] ?? 0) + 1;
                    $days[$key][1] = ($days[$key][1] ?? 0) + $chars;
                }
            });

        foreach ($days as $key => [$leads, $chars]) {
            [$userId, $date] = explode('|', $key, 2);
            $calls = (int) ceil($leads / self::CATEGORIZE_BATCH);
            $input = ($chars + $calls * self::CATEGORIZE_OVERHEAD_CHARS) / self::CHARS_PER_TOKEN;

            $this->add($userId, $date, 'llm', $models[(int) $userId] ?? self::DEFAULT_MODELS['gemini'], $calls, $input, $calls * self::CATEGORIZE_OUTPUT_TOKENS);
        }
    }

    private function emailReading(array $models): void
    {
        $leads = DB::table('outreach_leads')
            ->where(function ($query) {
                $query->where('emailSource', 'llm')
                    ->orWhere('enrichmentError', 'like', 'Read % page(s); no business contact email found.%');
            })
            ->get(['usersId', 'enrichedAt', 'updated_at']);

        foreach ($leads as $lead) {
            $this->add(
                $lead->usersId,
                $lead->enrichedAt ?: $lead->updated_at,
                'llm',
                $models[(int) $lead->usersId] ?? self::DEFAULT_MODELS['gemini'],
                1,
                self::EMAIL_INPUT_TOKENS,
                self::EMAIL_OUTPUT_TOKENS
            );
        }
    }

    private function customSearch(): void
    {
        $leads = DB::table('outreach_leads')
            ->where('enrichmentError', 'like', 'Google Custom Search returned no website%')
            ->get(['usersId', 'updated_at']);

        foreach ($leads as $lead) {
            $this->add($lead->usersId, $lead->updated_at, 'custom_search', '', 1);
        }
    }

    private function add($userId, $when, string $api, string $model, int $calls, float $in = 0, float $out = 0): void
    {
        if ($calls <= 0 || $when === null || (int) $userId <= 0) {
            return;
        }

        $key = (int) $userId . '|' . substr((string) $when, 0, 10) . '|' . $api . '|' . $model;
        $this->tally[$key][0] = ($this->tally[$key][0] ?? 0) + $calls;
        $this->tally[$key][1] = ($this->tally[$key][1] ?? 0) + $in;
        $this->tally[$key][2] = ($this->tally[$key][2] ?? 0) + $out;
    }
};
