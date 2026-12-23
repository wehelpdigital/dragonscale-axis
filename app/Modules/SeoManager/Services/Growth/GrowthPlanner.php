<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthQuestion;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Plans\Learned;
use App\Modules\SeoManager\Services\SeoAi;
use Illuminate\Support\Facades\DB;

/**
 * Article ideas from the keywords and the questions: one focus keyword each (never one a page of the site
 * or another idea has already: two pages on one keyword compete with each other), the keywords and
 * questions that belong with it, an angle, a kind and a priority. As many a week as the settings' articles a
 * week (the best of the few more Claude gives), each written and in the action plan: no idea waits (2026-12-23);
 * the good keywords no idea took wait for the next weeks.
 */
final class GrowthPlanner
{
    const KEYWORDS = 60;
    const QUESTIONS = 120;
    const KINDS = ['guide', 'howto', 'list', 'comparison', 'answer', 'local'];

    public function __construct(private SeoGrowthRun $run, private SeoSite $site, private array $set, private SeoAi $ai, private string $format)
    {
    }

    /** New ideas, then the week's articles picked. Returns [new ideas, picked]. */
    public function plan(): array
    {
        $keywords = SeoGrowthKeyword::active()->where('siteId', $this->site->id)->where('status', SeoGrowthKeyword::GOOD)->orderByDesc('score')->limit(self::KEYWORDS)->get();
        $questions = SeoGrowthQuestion::active()->where('siteId', $this->site->id)->whereNull('contentId')->whereNull('useAs')->orderByDesc('id')->limit(self::QUESTIONS)->get();
        $ideas = SeoContent::active()->where('siteId', $this->site->id)->get(['focusKeyword', 'title', 'status']);
        $made = 0;
        if ($keywords->isNotEmpty()) {
            $made = $this->ideas($keywords, $questions, $ideas);
        }
        $picked = $this->pick();
        $this->run->forceFill(['ideas' => SeoContent::where('runId', $this->run->id)->count()])->save();
        $this->run->mark('plan', 'done', $made . ' new article idea' . ($made === 1 ? '' : 's') . '; ' . $picked . ' to write this week, in the action plan.');

        return [$made, $picked];
    }

    private function ideas($keywords, $questions, $ideas): int
    {
        $pages = GrowthContext::pages($this->site, 150);
        $taken = array_merge(array_filter(array_map(fn ($p) => mb_strtolower($p['keyword']), $pages)), $ideas->pluck('focusKeyword')->map(fn ($k) => mb_strtolower($k))->all());
        $want = (int) $this->set['articles'];
        if ($want <= 0) {
            return 0;
        }
        $a = $this->ai->json(self::SYSTEM, json_encode([
            'site' => GrowthContext::site($this->site),
            'goesTo' => GrowthContext::where($this->format),
            'ideasWanted' => $want + 2,   // a few more than the week writes: the best that pass are kept
            'keywords' => $keywords->map(fn ($k) => [$k->keyword, $k->volume, $k->sd, $k->intent])->values()->all(),
            'questions' => $questions->map(fn ($q) => [$q->id, $q->text, $q->kind])->values()->all(),
            'pagesItHas' => array_map(fn ($p) => array_filter([$p['url'], $p['title'], $p['keyword']]), $pages),
            'ideasAlready' => $ideas->map(fn ($i) => $i->title ?: $i->focusKeyword)->values()->all(),
            'howOurArticlesDo' => Learned::articles($this->site),
            'keywordsTaken' => array_values(array_unique($taken)),
            // 2026-12-23: what every article leads the reader to (Promote)
            'leadsTo' => Promote::leadsTo($this->site, $this->format),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['ideas'],
            'properties' => ['ideas' => ['type' => 'array', 'items' => [
                'type' => 'object', 'additionalProperties' => false,
                'required' => ['focusKeyword', 'keywords', 'questionIds', 'title', 'angle', 'kind', 'priority'],
                'properties' => [
                    'focusKeyword' => ['type' => 'string'], 'keywords' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'questionIds' => ['type' => 'array', 'items' => ['type' => 'integer']], 'title' => ['type' => 'string'], 'angle' => ['type' => 'string'],
                    'kind' => ['type' => 'string', 'enum' => self::KINDS], 'priority' => ['type' => 'integer'],
                ],
            ]]],
        ], 12000, 'medium', 150);

        $byKw = $keywords->keyBy(fn ($k) => mb_strtolower($k->keyword));
        $byQ = $questions->keyBy('id');
        // (2026-12-24) never a search an anee.io page has as its own, not only the latest pages' (a second page on one search is refused when published)
        if ($this->format === 'anee') {
            try {
                $taken = array_merge($taken, DB::table('as_site_pages')->where('deleteStatus', 1)->where('status', 'published')->whereNotNull('focusKeyword')
                    ->pluck('focusKeyword')->map(fn ($k) => mb_strtolower(trim((string) $k)))->filter()->all());
            } catch (\Throwable) {
                // anee.io's pages are not reachable: the latest ones above
            }
        }
        $taken = array_flip($taken);
        $made = 0;
        $list = array_values(array_filter((array) ($a['ideas'] ?? []), 'is_array'));
        usort($list, fn ($x, $y) => (int) ($y['priority'] ?? 0) <=> (int) ($x['priority'] ?? 0));
        foreach ($list as $x) {
            if ($made >= $want) {
                break;   // the rest of the keywords wait for the next weeks
            }
            $focus = trim(mb_strtolower((string) ($x['focusKeyword'] ?? '')));
            $k = $byKw[$focus] ?? null;
            if (!$k || isset($taken[$focus])) {
                continue;   // only a keyword researched this way, and never twice
            }
            $taken[$focus] = true;
            $more = [];
            foreach ((array) ($x['keywords'] ?? []) as $o) {
                $o = trim(mb_strtolower((string) $o));
                if ($o !== $focus && isset($byKw[$o]) && !isset($taken[$o]) && count($more) < 8) {
                    $more[$o] = ['keyword' => $o, 'volume' => $byKw[$o]->volume, 'sd' => $byKw[$o]->sd];
                    $taken[$o] = true;
                }
            }
            $qs = [];
            foreach ((array) ($x['questionIds'] ?? []) as $id) {
                if (isset($byQ[(int) $id]) && count($qs) < 10) {
                    $qs[(int) $id] = $byQ[(int) $id]->text;
                }
            }
            $c = SeoContent::create([
                'usersId' => $this->run->usersId, 'siteId' => $this->site->id, 'runId' => $this->run->id, 'status' => SeoContent::IDEA, 'format' => $this->format,
                'kind' => in_array($x['kind'] ?? '', self::KINDS, true) ? $x['kind'] : 'guide', 'focusKeyword' => $focus, 'volume' => $k->volume,
                'keywords' => array_values($more), 'questions' => array_values($qs), 'angle' => mb_substr(trim((string) ($x['angle'] ?? '')), 0, 1500),
                'priority' => max(1, min(10, (int) ($x['priority'] ?? 5))), 'title' => mb_substr(trim((string) ($x['title'] ?? '')), 0, 255) ?: null, 'delete_status' => 'active',
            ]);
            SeoGrowthQuestion::whereIn('id', array_keys($qs))->update(['contentId' => $c->id, 'useAs' => $c->kind === 'answer' ? SeoGrowthQuestion::ANSWER : SeoGrowthQuestion::ARTICLE]);
            SeoGrowthKeyword::where('siteId', $this->site->id)->whereIn('keyword', array_merge([$focus], array_keys($more)))->update(['status' => SeoGrowthKeyword::USED, 'contentId' => $c->id]);
            $made++;
        }

        return $made;
    }

    const SYSTEM = <<<'TXT'
You plan new articles for one website of a small Philippine business, to bring it more visitors from Google and to be the page AI assistants quote, and to lead those readers to what the business offers (leadsTo is the rule every article follows). You get its good keywords this week ([keyword, searches a month, difficulty 0-100, intent]), what people ask ([id, text, kind]), the pages it has, the ideas it already has, and the keywords taken already.

Make up to ideasWanted article ideas:
- focusKeyword: exactly one keyword from "keywords", never one in keywordsTaken, never one a page in pagesItHas is about already (two pages on one search compete with each other). Prefer more searches and lower difficulty, and what brings readers who need what the business offers.
- keywords: 2 to 8 other keywords from "keywords" that the same article answers (the same search intent: Google shows the same pages for them). A keyword goes in one idea only.
- questionIds: the ids of 3 to 10 questions the article answers.
- title: the article's headline, natural, with the focus keyword.
- angle: in 2 or 3 sentences, who it is for, what it answers that the pages on Google today do not, and what it leads the reader to (leadsTo): for anee.io the one anee.io tool from leadsTo.tools that works the answer out for the farmer's own lot, by its exact name, and why it matters here; for other sites the page of the business that offers what the reader needs.
- kind: guide, howto (steps), list, comparison, answer (one question answered fully) or local (a place).
- priority: 1 to 10, 10 = write first (most reachable searches, closest to what the business sells).
Never an idea that repeats a page the site has or an idea already there.
howOurArticlesDo are the articles written before and what Google does with them (the last 28 days: times seen, clicks, place; onGoogle). Next to the topics whose articles are seen and clicked, give more ideas (the questions they leave open, the next step a reader takes) and a higher priority. A topic whose article Google does not show after weeks needs another angle or an easier keyword, never the same article again.
TXT;

    /** The week's articles: the best ideas waiting (older ones too), so many a week as the settings say. Answer pages are GrowthAnswers' (their own number a week). */
    private function pick(): int
    {
        $n = $this->set['articles'] - SeoContent::where('runId', $this->run->id)->where('kind', '!=', 'answer')->whereIn('status', [SeoContent::WRITING, SeoContent::WRITTEN])->count();
        if ($n <= 0) {
            return 0;
        }
        $ideas = SeoContent::active()->where('siteId', $this->site->id)->where('status', SeoContent::IDEA)->where('kind', '!=', 'answer')
            ->orderByDesc('priority')->orderByDesc('volume')->orderBy('id')->limit($n)->get();
        foreach ($ideas as $c) {
            $c->update(['status' => SeoContent::WRITING, 'runId' => $this->run->id, 'format' => $this->format, 'tries' => 0, 'error' => null]);
        }

        return $ideas->count();
    }
}
