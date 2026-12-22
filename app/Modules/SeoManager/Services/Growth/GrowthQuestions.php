<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthQuestion;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbConnect;
use App\Modules\SeoManager\Support\UbError;
use Carbon\Carbon;

/**
 * What people ask (the user: "research as well to possible inquiries or statements"): Google's
 * autocomplete for the week's best keywords (Ubersuggest's google_suggestions: its questions,
 * comparisons and "how much / is it" phrases), the questions Search Console shows the site is
 * already found with, and what people type into AI assistants (ChatGPT, Gemini, Google's AI
 * overviews) on the topic, which Claude writes. Claude keeps the ones that fit the site. The
 * articles answer them: their headings, their first sentences and their FAQ.
 */
final class GrowthQuestions
{
    const KEYWORDS = 10;      // google_suggestions expands at most 10 keywords per call
    const CANDIDATES = 300;
    const KEEP = 60;
    const PROMPTS = 20;
    const ASK = '/^(what|how|why|when|where|which|who|whom|whose|can|could|is|are|was|does|do|did|should|will|would|ano|paano|bakit|kailan|saan|magkano|alin|sino|ilan|pwede|puwede)\b/i';

    public function __construct(private SeoGrowthRun $run, private SeoSite $site, private SeoAi $ai, private ?UbConnect $ub)
    {
    }

    /** Collects, keeps and counts. Returns how many new ones. */
    public function collect(): int
    {
        $top = SeoGrowthKeyword::active()->where('siteId', $this->site->id)->where('status', SeoGrowthKeyword::GOOD)
            ->orderByRaw('runId = ? desc', [$this->run->id])->orderByDesc('score')->limit(self::KEYWORDS)->pluck('keyword')->all();
        $candidates = [];
        $note = [];
        if ($top && $this->ub) {
            try {
                $this->run->increment('lookups');
                $d = $this->ub->call('google_suggestions', ['keywords' => $top, 'country' => 'ph', 'language' => (string) config('seo.ubersuggest.language', 'en')]);
                foreach (self::suggestions($d) as [$text, $kind, $keyword]) {
                    $candidates[] = ['text' => $text, 'kind' => $kind, 'keyword' => $keyword, 'source' => 'google'];
                }
            } catch (UbError $e) {
                $note[] = 'Google\'s suggestions could not be read (' . $e->getMessage() . ').';
            }
        }
        foreach (GrowthContext::searches($this->site, 200) as $q) {
            $text = trim((string) ($q['query'] ?? ''));
            if ($text !== '' && preg_match(self::ASK, $text)) {
                $candidates[] = ['text' => $text, 'kind' => 'question', 'keyword' => null, 'source' => 'search_console'];
            }
        }
        // a phrase people ask is kept once, whatever its source
        $seen = SeoGrowthQuestion::where('siteId', $this->site->id)->pluck('hash')->flip();
        $unique = [];
        foreach ($candidates as $c) {
            $h = SeoGrowthQuestion::hashOf($c['text']);
            if (!isset($seen[$h]) && !isset($unique[$h])) {
                $unique[$h] = $c;
            }
        }
        $unique = array_slice($unique, 0, self::CANDIDATES, true);
        $a = $this->ai->json(self::SYSTEM, 'Website: ' . json_encode(GrowthContext::site($this->site), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\nIts best keywords this week: " . json_encode($top, JSON_UNESCAPED_UNICODE)
            . "\nPages it has (titles): " . json_encode(array_column(GrowthContext::pages($this->site, 60), 'title'), JSON_UNESCAPED_UNICODE)
            . "\nWhat people type (numbered): " . json_encode(array_values(array_map(fn ($c) => $c['text'], $unique)), JSON_UNESCAPED_UNICODE), [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['keep', 'prompts'],
                'properties' => [
                    'keep' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['n', 'keyword'],
                        'properties' => ['n' => ['type' => 'integer'], 'keyword' => ['type' => 'string']]]],
                    'prompts' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['text', 'kind', 'keyword'],
                        'properties' => ['text' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['prompt', 'statement', 'question', 'comparison']], 'keyword' => ['type' => 'string']]]],
                ],
            ], 8000, 'low', 120);
        $list = array_values($unique);
        $rows = [];
        foreach (array_slice((array) ($a['keep'] ?? []), 0, self::KEEP) as $k) {
            $c = $list[(int) ($k['n'] ?? -1)] ?? null;
            if ($c) {
                $rows[] = $c + ['keyword' => self::kw($k['keyword'] ?? '') ?? $c['keyword']];
            }
        }
        foreach (array_slice((array) ($a['prompts'] ?? []), 0, self::PROMPTS) as $p) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) ($p['text'] ?? '')));
            if ($text !== '' && mb_strlen($text) <= 300) {
                $rows[] = ['text' => $text, 'kind' => in_array($p['kind'] ?? '', ['prompt', 'statement', 'question', 'comparison'], true) ? $p['kind'] : 'prompt', 'keyword' => self::kw($p['keyword'] ?? ''), 'source' => 'ai'];
            }
        }
        $now = Carbon::now();
        $insert = [];
        foreach ($rows as $r) {
            $h = SeoGrowthQuestion::hashOf($r['text']);
            $insert[$h] ??= [
                'usersId' => $this->run->usersId, 'siteId' => $this->site->id, 'runId' => $this->run->id, 'hash' => $h, 'text' => mb_substr($r['text'], 0, 300),
                'kind' => $r['kind'], 'source' => $r['source'], 'keyword' => $r['keyword'] !== null ? mb_substr($r['keyword'], 0, 190) : null,
                'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk(array_values($insert), 100) as $chunk) {
            SeoGrowthQuestion::insertOrIgnore($chunk);
        }
        $n = SeoGrowthQuestion::where('runId', $this->run->id)->count();
        $this->run->forceFill(['questions' => $n])->save();
        $by = SeoGrowthQuestion::where('runId', $this->run->id)->selectRaw('source, count(*) as n')->groupBy('source')->pluck('n', 'source');
        $this->run->mark('questions', 'done', $n . ' things people ask: ' . (int) ($by['google'] ?? 0) . ' from Google\'s suggestions, ' . (int) ($by['search_console'] ?? 0)
            . ' from Search Console, ' . (int) ($by['ai'] ?? 0) . ' that people ask AI assistants.' . ($note ? ' ' . implode(' ', $note) : ''));

        return $n;
    }

    const SYSTEM = <<<'TXT'
You help a small Philippine business's website answer what people ask, on Google and in AI assistants (ChatGPT, Gemini, Google's AI overviews, Perplexity).

keep: from "What people type", the numbers (0 = the first) of the phrases this website should answer: real questions, comparisons ("x vs y", "x or y"), "how much / is it / can I" searches its readers have. Leave out other countries (unless the site is about them), games, brands it does not sell, jokes, and near-duplicates (keep the clearest). keyword: the website keyword it belongs to (one of its best keywords), or "".

prompts: up to 20 things people type into an AI assistant about this site's topics, in their own words: full questions with their situation ("I have 1 hectare of rice in Nueva Ecija, when should I...") or requests ("give me a 3-day itinerary for Siargao on a budget"), and statements AI answers should be able to back up ("the best time to visit ... is ..."). kind: prompt, statement, question or comparison. keyword: the website keyword it belongs to, or "".
TXT;

    /** [text, kind, keyword] from google_suggestions: {keywords: {kw: {questions, comparisons, prepositions, suggestions}}}. */
    public static function suggestions(array $d): array
    {
        $out = [];
        foreach ((array) ($d['keywords'] ?? []) as $keyword => $groups) {
            foreach ((array) $groups as $group => $phrases) {
                foreach ((array) $phrases as $p) {
                    $p = is_string($p) ? trim(preg_replace('/\s+/u', ' ', $p)) : '';
                    if ($p === '' || mb_strlen($p) > 300) {
                        continue;
                    }
                    $kind = match (true) {
                        $group === 'comparisons' || preg_match('/\b(vs\.?|versus|or|compared)\b/i', $p) => 'comparison',
                        $group === 'questions' || (bool) preg_match(self::ASK, $p) => 'question',
                        default => null,
                    };
                    if ($kind) {
                        $out[] = [$p, $kind, is_string($keyword) ? mb_strtolower($keyword) : null];
                    }
                }
            }
        }

        return $out;
    }

    private static function kw($k): ?string
    {
        $k = trim(mb_strtolower((string) $k));

        return $k === '' ? null : $k;
    }
}
