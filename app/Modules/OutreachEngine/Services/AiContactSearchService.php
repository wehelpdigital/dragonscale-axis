<?php

namespace App\Modules\OutreachEngine\Services;

use App\Modules\OutreachEngine\Models\OutreachApiUsage;
use App\Modules\OutreachEngine\Models\OutreachLead;
use App\Modules\OutreachEngine\Models\OutreachSetting;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Ask Claude to look a business up on the web and report its contact details.
 *
 * Claude runs Anthropic's server-side web search and web fetch tools itself:
 * it searches (Facebook pages, the business's own site, Google listings, booking
 * and travel sites, directories), opens the pages worth reading, and answers with
 * one JSON object. Nothing is scraped from this server.
 *
 * Cost per lead: the tokens (search results and fetched pages count as input, the
 * thinking and answer as output) plus $10 per 1,000 web searches. Both go on the
 * usage meter as research, and the research budget (or, without one, the month's AI
 * limit) is checked before every lead.
 *
 * Never throws. search() always returns the same shape; 'paused' means "not now,
 * try this lead again later" (budget used up, no credits left at Anthropic, or it is busy),
 * 'error' means this lead's search itself failed.
 */
class AiContactSearchService
{
    const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    const DEFAULT_MODEL = 'claude-haiku-5-5';

    /** Searching and reading a few pages takes a while; this runs in cron, not a page load. */
    const TIMEOUT_SECONDS = 180;

    /** Thinking plus the JSON answer. Only tokens actually generated are billed. */
    const MAX_TOKENS = 6000;

    /** The server loop can stop with pause_turn; resend at most this many times. */
    const MAX_CONTINUATIONS = 3;

    /** Rough size of one lead's research, for the estimates on the pages. */
    const EST_INPUT_TOKENS = 45000;
    const EST_OUTPUT_TOKENS = 1800;

    /** Pages the AI may open per lead, on top of its searches. Web fetch has no fee. */
    const MAX_FETCHES = 3;

    /** A fetched page enters the context at most this big: a contact page is short, a homepage is not. */
    const FETCH_MAX_CONTENT_TOKENS = 6000;

    /** Models with the newer web tools (they filter results before they reach the context). */
    const DYNAMIC_FILTER_MODELS = '/^claude-(fable|mythos)-|^claude-opus-(5|4-[6-9])|^claude-sonnet-(5|4-6)/';

    const SYSTEM_PROMPT = <<<'PROMPT'
You research a business in the Philippines for a sales team: what it is, and how to reach it.
Use web search, and web fetch to open a page, to find the business's own official
email address, phone number, Facebook page and website, and the owner's or manager's name
when a page names them.

Good places to look: the business's Facebook page (its About or Intro), its own website
(the contact page), its Google Maps listing, booking and travel sites (Agoda, Booking.com,
Tripadvisor), and local directories.

Rules:
- Report only details you actually saw on a page about THIS business: same name and town.
- Never guess, construct or "fix" an email address.
- Prefer the business's own email over a booking platform's address.
- Anything you could not find is null.

End your reply with one JSON object and nothing after it:
{"email": string|null, "phone": string|null, "facebookUrl": string|null, "website": string|null,
 "contactPerson": string|null, "otherContacts": string|null, "about": string|null,
 "sources": [string], "notes": string}
"contactPerson" is the owner's or manager's name, only when a page names them.
"otherContacts" is for anything else useful (a second email or phone, Instagram, Viber).
"about" is one or two sentences on what the business is and offers, and whether it looks
closed or abandoned.
"notes" is one short sentence on where the details came from.
PROMPT;

    protected OutreachSetting $settings;

    public function __construct(OutreachSetting $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Can this account run the AI web search at all?
     */
    public function isAvailable(): bool
    {
        return $this->unavailableReason() === null;
    }

    /**
     * Why not, in words for the page, or null when it can run.
     */
    public function unavailableReason(): ?string
    {
        if (!$this->settings->aiWebSearchEnabled) {
            return 'AI research is switched off under Lead Finder > Settings > Spending.';
        }

        if ((string) $this->settings->llmProvider !== OutreachSetting::PROVIDER_CLAUDE) {
            return 'AI research needs Claude as the AI provider (Lead Finder > Settings > Google & AI).';
        }

        if (!$this->settings->hasLlm() || trim((string) $this->settings->llmApiKey) === '') {
            return 'No Claude API key is saved under Lead Finder > Settings > Google & AI.';
        }

        return null;
    }

    /**
     * The model the search runs on: Settings > Spending > AI search model, else Haiku 5.5.
     *
     * Measured on real Pangasinan leads (2026-12-01): Haiku 5.5 found the same email,
     * phone and Facebook page as Sonnet 5.5 and Opus 5.5 for about $0.03 a lead, against
     * about $0.16 and $0.30. Search results and fetched pages are input tokens, so the
     * input price decides the bill.
     */
    public function model(): string
    {
        $model = trim((string) $this->settings->aiSearchModel);

        return $model !== '' ? $model : self::DEFAULT_MODEL;
    }

    /**
     * Rough US dollars for researching one lead on the current model, or null when the
     * model has no price on file. Measured on real leads: 30-60K input tokens (search
     * results and pages) and 1-2K output; the searches are added on top.
     */
    public function perLeadUsd(): ?float
    {
        $searches = max(1, min(5, (int) ($this->settings->aiSearchesPerLead ?: 3)));
        $tokens = ApiPricing::llmCost($this->model(), self::EST_INPUT_TOKENS, self::EST_OUTPUT_TOKENS);

        return $tokens === null ? null : $tokens + $searches * ApiPricing::AI_WEB_SEARCH_PER_1000 / 1000;
    }

    /**
     * Look this lead up on the web.
     *
     * @return array{email: ?string, phone: ?string, facebookUrl: ?string, website: ?string,
     *               contactPerson: ?string, otherContacts: ?string, about: ?string,
     *               sources: array<int, string>, notes: ?string, error: ?string, paused: bool}
     */
    public function search(OutreachLead $lead): array
    {
        $result = [
            'email' => null,
            'phone' => null,
            'facebookUrl' => null,
            'website' => null,
            'contactPerson' => null,
            'otherContacts' => null,
            'about' => null,
            'sources' => [],
            'notes' => null,
            'error' => null,
            'paused' => false,
        ];

        $reason = $this->unavailableReason();
        if ($reason !== null) {
            $result['error'] = $reason;

            return $result;
        }

        $guard = new SpendGuard($this->settings);
        if ($guard->researchBlocked()) {
            $result['paused'] = true;
            $result['error'] = $guard->reason(SpendGuard::RESEARCH);

            return $result;
        }

        $model = $this->model();
        $userMessage = ['role' => 'user', 'content' => $this->describe($lead)];
        $assistantSoFar = [];

        try {
            for ($round = 0; $round <= self::MAX_CONTINUATIONS; $round++) {
                $messages = [$userMessage];
                if (!empty($assistantSoFar)) {
                    // Resuming after pause_turn: the same question plus everything the
                    // server loop has done so far. No extra "continue" message.
                    $messages[] = ['role' => 'assistant', 'content' => $assistantSoFar];
                }

                $response = Http::withHeaders([
                    'x-api-key' => trim((string) $this->settings->llmApiKey),
                    'anthropic-version' => '2023-06-01',
                    'content-type' => 'application/json',
                ])
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->post(self::ENDPOINT, $this->body($model, $messages));

                if (!$response->successful()) {
                    return $this->failed($result, $response);
                }

                $json = (array) $response->json();
                $this->meter($json, $model);

                $assistantSoFar = array_merge($assistantSoFar, (array) ($json['content'] ?? []));
                $stop = (string) ($json['stop_reason'] ?? '');

                if ($stop === 'pause_turn') {
                    continue;
                }

                if ($stop === 'refusal') {
                    $result['error'] = 'Claude declined to search for this business.';

                    return $result;
                }

                return $this->read($result, $assistantSoFar, $stop);
            }
        } catch (\Throwable $e) {
            Log::warning('[OutreachEngine] AI contact search failed for lead ' . $lead->id . ': ' . $e->getMessage());

            // A timeout or dropped connection: worth another go later, not a verdict.
            $result['paused'] = true;
            $result['error'] = 'Could not reach Claude (' . mb_substr($e->getMessage(), 0, 200) . '). This lead is tried again shortly.';

            return $result;
        }

        $result['error'] = 'The AI web search did not finish after ' . (self::MAX_CONTINUATIONS + 1) . ' rounds.';

        return $result;
    }

    /**
     * The request: the lead, the two web tools, low effort.
     */
    protected function body(string $model, array $messages): array
    {
        $dynamic = (bool) preg_match(self::DYNAMIC_FILTER_MODELS, $model);
        $searches = max(1, min(5, (int) ($this->settings->aiSearchesPerLead ?: 3)));

        $body = [
            'model' => $model,
            'max_tokens' => self::MAX_TOKENS,
            'system' => self::SYSTEM_PROMPT,
            'messages' => $messages,
            'tools' => [
                [
                    'type' => $dynamic ? 'web_search_20260209' : 'web_search_20250305',
                    'name' => 'web_search',
                    'max_uses' => $searches,
                ],
                [
                    'type' => $dynamic ? 'web_fetch_20260209' : 'web_fetch_20250910',
                    'name' => 'web_fetch',
                    'max_uses' => self::MAX_FETCHES,
                    'max_content_tokens' => self::FETCH_MAX_CONTENT_TOKENS,
                ],
            ],
        ];

        // Same rule as LlmService: models that take effort get 'low' - a lookup, not research.
        if (preg_match('/^claude-(fable|mythos)-|^claude-(opus|sonnet|haiku)-([5-9]|[1-9]\d)(\D|$)|^claude-opus-4-[5-9]|^claude-sonnet-4-6/', $model)) {
            $body['output_config'] = ['effort' => 'low'];
        }

        return $body;
    }

    /**
     * What Claude is told about the lead.
     */
    protected function describe(OutreachLead $lead): string
    {
        $lines = ['Business: ' . trim((string) $lead->businessName)];

        foreach ([
            'Google type' => $lead->category,
            'Address' => $lead->address,
            'Town' => trim(implode(', ', array_filter([(string) $lead->city, (string) $lead->province]))),
            'Known phone' => $lead->phone,
            'Known website' => $lead->website,
            'Known Facebook page' => $lead->facebookUrl,
        ] as $label => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $lines[] = $label . ': ' . $value;
            }
        }

        $lines[] = '';
        $lines[] = 'Research this business, then find its official contact email first, '
            . 'then its phone number, Facebook page, website and contact person.';

        return implode("\n", $lines);
    }

    /**
     * Record the tokens and the web searches this response billed.
     */
    protected function meter(array $json, string $requested): void
    {
        $usage = (array) ($json['usage'] ?? []);
        $model = trim((string) ($json['model'] ?? '')) ?: $requested;
        $userId = (int) $this->settings->usersId;

        ApiUsageService::record(
            $userId,
            OutreachApiUsage::API_LLM,
            $model,
            1,
            (int) ($usage['input_tokens'] ?? 0)
                + (int) ($usage['cache_creation_input_tokens'] ?? 0)
                + (int) ($usage['cache_read_input_tokens'] ?? 0),
            (int) ($usage['output_tokens'] ?? 0),
            OutreachApiUsage::PURPOSE_RESEARCH
        );

        $searches = (int) data_get($usage, 'server_tool_use.web_search_requests', 0);
        if ($searches > 0) {
            ApiUsageService::record($userId, OutreachApiUsage::API_AI_WEB_SEARCH, $model, $searches, 0, 0, OutreachApiUsage::PURPOSE_RESEARCH);
        }
    }

    /**
     * Pull the JSON answer (and the pages it cited) out of the assistant's content.
     */
    protected function read(array $result, array $content, string $stop): array
    {
        $text = '';
        $cited = [];

        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }

            if (($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');

                foreach ((array) ($block['citations'] ?? []) as $citation) {
                    $url = is_array($citation) ? (string) ($citation['url'] ?? '') : '';
                    if ($url !== '') {
                        $cited[] = $url;
                    }
                }
            }
        }

        $answer = $this->decodeAnswer($text);

        if ($answer === null) {
            $result['error'] = $stop === 'max_tokens'
                ? 'The AI ran out of room before it wrote its answer.'
                : 'The AI did not answer in the expected format.';

            return $result;
        }

        foreach (['email', 'phone', 'facebookUrl', 'website', 'contactPerson', 'otherContacts', 'about', 'notes'] as $key) {
            $value = $answer[$key] ?? null;
            $value = is_string($value) ? trim($value) : '';
            $result[$key] = in_array(strtolower($value), ['', 'null', 'none', 'n/a', 'unknown'], true)
                ? null
                : mb_substr($value, 0, 500);
        }

        $sources = array_merge(
            array_filter((array) ($answer['sources'] ?? []), 'is_string'),
            $cited
        );
        $result['sources'] = array_values(array_slice(array_unique(array_map('trim', $sources)), 0, 8));

        return $result;
    }

    /**
     * The last JSON object in the text that has an "email" key.
     */
    protected function decodeAnswer(string $text): ?array
    {
        if (preg_match_all('/```(?:json)?\s*(\{.*?\})\s*```/is', $text, $fenced) && !empty($fenced[1])) {
            $decoded = json_decode((string) end($fenced[1]), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $key = strrpos($text, '"email"');
        $end = strrpos($text, '}');

        if ($key === false || $end === false || $end < $key) {
            return null;
        }

        $start = strrpos(substr($text, 0, $key), '{');
        if ($start === false) {
            return null;
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * A non-2xx answer: busy or rate-limited waits for later, anything else fails the lead.
     */
    protected function failed(array $result, Response $response): array
    {
        $status = $response->status();
        $message = data_get($response->json(), 'error.message');
        $message = is_string($message) && trim($message) !== '' ? trim($message) : mb_substr(trim($response->body()), 0, 300);

        if ($status === 429 || $status === 529 || $status >= 500) {
            $result['paused'] = true;
            $result['error'] = 'Claude is busy right now (HTTP ' . $status . '). This lead is tried again shortly.';

            return $result;
        }

        // The account, not the lead: no credits left, a spending limit set at Anthropic, or a key
        // that no longer works. Every lead would be refused the same way, so they wait instead.
        if (in_array($status, [401, 402, 403], true) || preg_match('/credit balance|usage limit|billing/i', $message)) {
            $result['paused'] = true;
            $result['error'] = 'Claude refused the key (HTTP ' . $status . '): ' . mb_substr($message, 0, 200)
                . ' The leads wait, and the research carries on by itself once the key works again (its credits renew, or a new key is saved in Settings).';

            return $result;
        }

        $result['error'] = 'Claude refused the search (HTTP ' . $status . '): ' . mb_substr($message, 0, 300);

        return $result;
    }
}
