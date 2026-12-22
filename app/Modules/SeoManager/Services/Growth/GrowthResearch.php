<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbConnect;
use App\Modules\SeoManager\Support\UbError;
use Carbon\Carbon;

/**
 * The keyword loop (the user: "ai need to think about these keywords via ubersuggest control (keyword
 * ideas) and check traffic volume if good or not with low competition, looping on the process until you
 * collect a good amount of keywords"). One round a minute: Claude thinks of seed keywords from what the
 * site is and what was found so far, Ubersuggest's keyword ideas (match_keywords) give the real searches
 * and difficulty for each, Claude says which fit the site, and the numbers decide: good = it fits, has
 * at least minVolume searches a month and an SEO difficulty of at most maxSd. Rounds go on until there
 * are enough good ones, the rounds or Ubersuggest searches of the week are used, or Claude has no new
 * idea. Every keyword judged is kept (seo_growth_keywords), so none is looked up or judged twice.
 */
final class GrowthResearch
{
    const SEEDS = 4;          // seeds Claude gives in a round
    const JUDGE = 80;         // keywords judged in one go
    const WORLD = 0.6;        // a keyword measured only worldwide counts for less

    private int $loc;
    private string $lang;

    public function __construct(private SeoGrowthRun $run, private SeoSite $site, private array $set, private SeoAi $ai, private UbConnect $ub)
    {
        $this->loc = (int) config('seo.ubersuggest.location', 2608);
        $this->lang = (string) config('seo.ubersuggest.language', 'en');
    }

    /** One round. True = the research is finished (with why in the run's log). */
    public function round(): bool
    {
        $log = $this->run->log ?: [];
        if ($why = $this->enough()) {
            $this->finish($log, $why);

            return true;
        }
        $n = (int) $this->run->rounds + 1;
        $ideas = $this->seeds($log, $n);
        $seeds = array_values(array_diff($ideas['seeds'], $log['seeds'] ?? []));
        if (!$seeds || ($ideas['enough'] && $n > 2)) {
            $this->finish($log, $seeds ? 'Claude found the list complete: ' . $ideas['note'] : 'No new seed keyword is left to look up.');

            return true;
        }
        $found = [];
        $stopped = null;
        foreach (array_slice($seeds, 0, self::SEEDS) as $seed) {
            if ((int) $this->run->lookups >= $this->set['lookups']) {
                break;
            }
            try {
                [$rows, $place] = $this->ideas($seed);
            } catch (UbError $e) {
                if (in_array($e->kind, [UbError::PREPARING, UbError::OFFLINE], true) && (int) ($log['waits'] ?? 0) < 5) {
                    $log['waits'] = (int) ($log['waits'] ?? 0) + 1;
                    if (!$found) {   // a passing fault: this round again in a minute
                        $this->run->forceFill(['log' => $log])->save();
                        $this->run->mark('research', 'running', 'Ubersuggest is busy (' . $e->getMessage() . '). Trying again in a minute.');

                        return false;
                    }
                    break;
                }
                $stopped = $e;
                break;
            }
            $log['seeds'][] = $seed;
            foreach ($rows as $r) {
                $found[mb_strtolower($r['keyword'])] ??= $r + ['seed' => $seed, 'place' => $place];
            }
        }
        $judged = $this->judge($found, $n);
        $this->run->forceFill([
            'rounds' => $n, 'log' => $log, 'found' => SeoGrowthKeyword::where('runId', $this->run->id)->count(),
            'picked' => SeoGrowthKeyword::where('runId', $this->run->id)->where('status', SeoGrowthKeyword::GOOD)->count(),
        ])->save();
        $this->run->mark('research', 'running', 'Round ' . $n . ': ' . count($found) . ' keyword ideas from ' . count(array_intersect($seeds, $log['seeds'] ?? [])) . ' seeds, '
            . $judged . ' new good ones. ' . $this->run->picked . ' good so far.');
        if ($stopped) {
            $this->finish($log, 'Ubersuggest stopped answering: ' . $stopped->getMessage(), $stopped);

            return true;
        }
        if ($why = $this->enough()) {
            $this->finish($log, $why);

            return true;
        }

        return false;
    }

    /** Why the research is finished, or null. */
    private function enough(): ?string
    {
        if ((int) $this->run->picked >= $this->set['keywords']) {
            return $this->run->picked . ' good keywords: enough for this week.';
        }
        if ((int) $this->run->rounds >= $this->set['rounds']) {
            return 'All ' . $this->set['rounds'] . ' rounds of the week are done.';
        }
        if ((int) $this->run->lookups >= $this->set['lookups']) {
            return 'The ' . $this->set['lookups'] . ' Ubersuggest searches of the week are used.';
        }

        return null;
    }

    private function finish(array $log, string $why, ?UbError $e = null): void
    {
        $good = SeoGrowthKeyword::where('runId', $this->run->id)->where('status', SeoGrowthKeyword::GOOD)->count();
        $left = SeoGrowthKeyword::active()->where('siteId', $this->site->id)->where('status', SeoGrowthKeyword::GOOD)->count();
        $log['researchEnd'] = $why;
        $this->run->forceFill(['log' => $log, 'picked' => $good])->save();
        if (!$left && $e) {
            throw new \RuntimeException($why . ($e->kind === UbError::SIGNED_OUT ? ' Sign in to Ubersuggest again in SEO Manager > Settings.' : ''));
        }
        $this->run->mark('research', 'done', $good . ' good keywords this week (' . $this->run->found . ' looked at in ' . $this->run->rounds . ' round' . ($this->run->rounds == 1 ? '' : 's')
            . ', ' . $this->run->lookups . ' Ubersuggest searches). ' . $why);
    }

    // ------------------------------------------------------------------ Ubersuggest

    /** Keyword ideas for a seed: in the Philippines, else worldwide. [rows, 'ph'|'world'] */
    private function ideas(string $seed): array
    {
        $ask = function (?int $loc) use ($seed) {
            $this->run->increment('lookups');

            return $this->ub->call('match_keywords', array_filter(['keywords' => [$seed], 'language' => $this->lang, 'locId' => $loc, 'limit' => 100], fn ($v) => $v !== null));
        };
        $d = $ask($this->loc);
        $place = 'ph';
        if (empty($d['suggestions']) && (int) $this->run->lookups < $this->set['lookups']) {
            $d = $ask(null);
            $place = 'world';
        }
        $rows = [];
        foreach (array_merge((array) ($d['searched_keywords'] ?? []), (array) ($d['suggestions'] ?? [])) as $r) {
            $k = is_array($r) ? trim(mb_strtolower((string) ($r['keyword'] ?? ''))) : '';
            if ($k === '' || mb_strlen($k) > 190 || !preg_match('/\p{L}/u', $k)) {
                continue;
            }
            $rows[] = [
                'keyword' => $k, 'volume' => isset($r['volume']) ? (int) $r['volume'] : null, 'sd' => isset($r['sd']) ? max(0, min(100, (int) $r['sd'])) : null,
                'cpc' => isset($r['cpc']) && is_numeric($r['cpc']) ? round((float) $r['cpc'], 2) : null, 'intent' => is_string($r['search_intent'] ?? null) ? mb_substr($r['search_intent'], 0, 30) : null,
            ];
        }

        return [$rows, $place];
    }

    // ------------------------------------------------------------------ Claude

    /** {seeds, enough, note}: new seeds to look up, from what the site is and what was found so far. */
    private function seeds(array $log, int $n): array
    {
        $have = SeoGrowthKeyword::active()->where('siteId', $this->site->id)->orderByDesc('score')->limit(400)->get(['keyword', 'volume', 'sd', 'status']);
        $input = [
            'site' => GrowthContext::site($this->site),
            'round' => $n, 'roundsAllowed' => $this->set['rounds'],
            'goodNeeded' => max(0, $this->set['keywords'] - (int) $this->run->picked),
            'rules' => ['minSearchesAMonth' => $this->set['minVolume'], 'maxDifficulty' => $this->set['maxSd']],
            'pages' => array_map(fn ($p) => $p['title'] . ($p['keyword'] ? ' [' . $p['keyword'] . ']' : ''), GrowthContext::pages($this->site, 80)),
            'searchConsole' => GrowthContext::searches($this->site, 30),
            'tracked' => GrowthContext::tracked($this->site, 30),
            'lastResearch' => GrowthContext::research($this->site),
            'seedsTried' => $log['seeds'] ?? [],
            'good' => $have->where('status', SeoGrowthKeyword::GOOD)->take(40)->map(fn ($k) => $k->keyword . ' (' . $k->volume . '/' . $k->sd . ')')->values()->all(),
            'used' => $have->where('status', SeoGrowthKeyword::USED)->take(40)->pluck('keyword')->values()->all(),
            'tooHardOrSmall' => $have->where('status', SeoGrowthKeyword::WEAK)->take(30)->map(fn ($k) => $k->keyword . ' (' . $k->volume . '/' . $k->sd . ')')->values()->all(),
            'offTopic' => $have->where('status', SeoGrowthKeyword::OFF)->take(30)->pluck('keyword')->values()->all(),
        ];
        $a = $this->ai->json(self::SEEDS_SYSTEM, "Everything known, as JSON:\n" . json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['seeds', 'enough', 'note'],
            'properties' => ['seeds' => ['type' => 'array', 'items' => ['type' => 'string']], 'enough' => ['type' => 'boolean'], 'note' => ['type' => 'string']],
        ], 4000, 'medium', 120);
        $seeds = [];
        foreach ((array) ($a['seeds'] ?? []) as $s) {
            $s = trim(mb_strtolower(preg_replace('/\s+/u', ' ', (string) $s)));
            if ($s !== '' && mb_strlen($s) <= 80 && !in_array($s, $seeds, true)) {
                $seeds[] = $s;
            }
        }

        return ['seeds' => array_slice($seeds, 0, self::SEEDS + 2), 'enough' => (bool) ($a['enough'] ?? false), 'note' => mb_substr(trim((string) ($a['note'] ?? '')), 0, 300)];
    }

    const SEEDS_SYSTEM = <<<'TXT'
You do keyword research for one website of a small Philippine business. Each round you give a few seed keywords; Ubersuggest then returns, for each seed, up to 100 real searches with their monthly volume and SEO difficulty (0-100), measured in the Philippines.

Give seeds that will bring back keywords this website can rank for and that bring the right visitors: what its readers and customers search before they need it, while they compare, and when they want to act. Think of the topics around what the site offers, the problems its readers have, places, seasons, prices, "how to", "best", "near me", Filipino and Taglish wording when people search that way.

Rules:
- A seed is 1 to 4 words, the way people type it into Google. Broad enough to bring back many ideas, close enough to the site.
- Never repeat a seed in seedsTried, and do not ask again for what the good, used, tooHardOrSmall or offTopic lists already cover. Move to topics not covered yet.
- If tooHardOrSmall shows the keywords are too hard, go more specific (long-tail); if they are too small, go broader.
- Use what searchConsole shows people already find the site with, and lastResearch's gaps.
- enough = true only when you see no topic left that would bring new good keywords. note: one sentence on your thinking this round.
TXT;

    /** Claude's verdict on the new keywords, then the numbers. Returns how many new good ones. */
    private function judge(array $found, int $round): int
    {
        if (!$found) {
            return 0;
        }
        $known = SeoGrowthKeyword::where('siteId', $this->site->id)->whereIn('keyword', array_keys($found))->pluck('keyword')->flip();
        $tracked = SeoKeyword::where('siteId', $this->site->id)->whereIn('keyword', array_keys($found))->pluck('keyword')->flip();
        $new = array_filter($found, fn ($r, $k) => !isset($known[$k]), ARRAY_FILTER_USE_BOTH);
        // the biggest first; the rest of a big answer waits for another round's seeds
        uasort($new, fn ($a, $b) => ($b['volume'] ?? 0) <=> ($a['volume'] ?? 0));
        $new = array_slice($new, 0, self::JUDGE, true);
        if (!$new) {
            return 0;
        }
        $a = $this->ai->json(self::JUDGE_SYSTEM, 'Website: ' . json_encode(GrowthContext::site($this->site), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\nPages it has (titles): " . json_encode(array_column(GrowthContext::pages($this->site, 60), 'title'), JSON_UNESCAPED_UNICODE)
            . "\nThe keywords, as JSON [keyword, searches a month, difficulty, intent]:\n"
            . json_encode(array_values(array_map(fn ($r) => [$r['keyword'], $r['volume'], $r['sd'], $r['intent']], $new)), JSON_UNESCAPED_UNICODE), [
                'type' => 'object', 'additionalProperties' => false, 'required' => ['keywords'],
                'properties' => ['keywords' => ['type' => 'array', 'items' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['keyword', 'fit', 'why'],
                    'properties' => ['keyword' => ['type' => 'string'], 'fit' => ['type' => 'string', 'enum' => ['yes', 'maybe', 'no']], 'why' => ['type' => 'string']],
                ]]],
            ], 8000, 'low', 120);
        $verdict = [];
        foreach ((array) ($a['keywords'] ?? []) as $v) {
            if (is_array($v) && isset($new[$k = trim(mb_strtolower((string) ($v['keyword'] ?? '')))])) {
                $verdict[$k] = $v;
            }
        }
        $now = Carbon::now();
        $rows = [];
        $good = 0;
        foreach ($new as $k => $r) {
            $fit = $verdict[$k]['fit'] ?? 'maybe';
            $numbers = ($r['volume'] ?? 0) >= $this->set['minVolume'] && $r['sd'] !== null && $r['sd'] <= $this->set['maxSd'];
            $status = $fit === 'no' ? SeoGrowthKeyword::OFF : ($fit === 'yes' && $numbers && !isset($tracked[$k]) ? SeoGrowthKeyword::GOOD : SeoGrowthKeyword::WEAK);
            $why = $fit === 'no' ? ($verdict[$k]['why'] ?? 'Not about this site.')
                : (isset($tracked[$k]) ? 'Tracked already.' : (!$numbers ? (($r['volume'] ?? 0) < $this->set['minVolume'] ? 'Too few searches (' . (int) $r['volume'] . ').' : 'Too hard (difficulty ' . ($r['sd'] ?? '?') . ').')
                : ($fit === 'maybe' ? 'Only partly about this site: ' . ($verdict[$k]['why'] ?? '') : ($verdict[$k]['why'] ?? ''))));
            $good += $status === SeoGrowthKeyword::GOOD ? 1 : 0;
            $rows[] = [
                'usersId' => $this->run->usersId, 'siteId' => $this->site->id, 'runId' => $this->run->id, 'keyword' => $k, 'volume' => $r['volume'], 'sd' => $r['sd'], 'cpc' => $r['cpc'],
                'intent' => $r['intent'], 'seed' => mb_substr($r['seed'], 0, 190), 'place' => $r['place'], 'round' => $round, 'status' => $status, 'why' => mb_substr(trim((string) $why), 0, 300),
                'score' => self::score($r['volume'], $r['sd'], $r['place']), 'delete_status' => 'active', 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            SeoGrowthKeyword::insertOrIgnore($chunk);
        }

        return $good;
    }

    const JUDGE_SYSTEM = <<<'TXT'
You check keyword ideas for one website of a small Philippine business. For each keyword say:
- yes: the website could have a page that answers this search well, and the people searching it are its readers or customers.
- maybe: related, but only partly its topic, or the searcher most likely wants something else (a brand, a product it does not offer, another country).
- no: not its topic, a famous brand or person, a game, adult, or nonsense.
why: a few plain words. Judge only the fit; the numbers are checked separately. Answer for every keyword, in the same words.
TXT;

    /** Searches that are reachable: volume weighed by how easy it is (worldwide numbers count less). */
    public static function score(?int $volume, ?int $sd, string $place = 'ph'): float
    {
        return round(max(0, (int) $volume) * (100 - min(100, max(0, (int) ($sd ?? 50)))) / 100 * ($place === 'world' ? self::WORLD : 1), 2);
    }
}
