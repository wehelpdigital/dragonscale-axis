<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthQuestion;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\SeoAi;

/**
 * What people ask, answered (2026-12-23; the user: "are we creating contents for What people ask? ... its not
 * added in the batches being created"). Each week, after the article ideas, the questions no article took are
 * sorted by Claude into: a short answer page of their own (an idea of kind "answer": on anee.io a page of its
 * Farmers' questions, /question/...; else a blog post), a section of answers added to a page the site has
 * (a thing in the week's batch, for the desktop app; not on TouristGuide.ph, whose pages it cannot change), an
 * article idea that answers them too, or nothing (not worth answering). Then the best answer pages are written
 * this week (Settings: answer pages a week); the others wait, like article ideas. GrowthPlacer puts what was
 * written, and the page sections, in the batch.
 */
final class GrowthAnswers
{
    const QUESTIONS = 120;
    const PAGES = 3;          // pages of the site given a section of answers a week
    const PER_PAGE = 6;
    const PER_ANSWER = 5;     // questions one answer page answers
    const PER_IDEA = 10;

    public function __construct(private SeoGrowthRun $run, private SeoSite $site, private array $set, private SeoAi $ai, private string $format)
    {
    }

    /** Sorts the open questions and picks the week's answer pages. Returns what happened, in words. */
    public function sort(): string
    {
        $questions = SeoGrowthQuestion::active()->where('siteId', $this->site->id)->whereNull('contentId')->whereNull('useAs')->orderByDesc('id')->limit(self::QUESTIONS)->get();
        $n = ['answers' => 0, 'pages' => 0, 'article' => 0, 'skip' => 0];
        if ($questions->isNotEmpty()) {
            $n = $this->place($questions);
        }
        $picked = $this->pick();
        $left = SeoGrowthQuestion::active()->where('siteId', $this->site->id)->whereNull('contentId')->whereNull('useAs')->count();

        return $questions->isEmpty() && !$picked ? 'No new questions to answer.'
            : $n['answers'] . ' new answer page' . ($n['answers'] === 1 ? '' : 's') . ' (' . $picked . ' written this week); '
                . $n['pages'] . ' page' . ($n['pages'] === 1 ? ' of the site gets' : 's of the site get') . ' a section of answers; ' . $n['article'] . ' question' . ($n['article'] === 1 ? ' goes' : 's go') . ' with article ideas; '
                . $n['skip'] . ' left out' . ($left ? '; ' . $left . ' for next week' : '') . '.';
    }

    /** @return array{answers: int, pages: int, article: int, skip: int} */
    private function place($questions): array
    {
        $pages = GrowthContext::pages($this->site, 150);
        // the article ideas not written yet: this week's (picked to be written) and any from before
        $ideas = SeoContent::active()->where('siteId', $this->site->id)->where('kind', '!=', 'answer')->whereNull('itemId')
            ->where(fn ($q) => $q->where('status', SeoContent::IDEA)->orWhere(fn ($q) => $q->where('status', SeoContent::WRITING)->where('runId', $this->run->id)))
            ->orderByDesc('priority')->orderByDesc('id')->limit(40)->get();
        $taken = array_values(array_unique(array_merge(array_filter(array_map(fn ($p) => mb_strtolower((string) $p['keyword']), $pages)),
            SeoContent::active()->where('siteId', $this->site->id)->pluck('focusKeyword')->map(fn ($k) => mb_strtolower((string) $k))->all())));
        $canPages = $this->format !== 'tg';
        $want = $this->set['answers'] + 1;   // one more than the week writes: the best that pass are kept, none waits
        $a = $this->ai->json(self::SYSTEM, json_encode([
            'site' => GrowthContext::site($this->site),
            'answerPagesGoTo' => $this->format === 'anee' ? 'anee.io\'s Farmers\' questions (/question/...), which DS AXIS publishes' : GrowthContext::where($this->format),
            'answerPagesWanted' => $this->set['answers'] > 0 ? $want : 0,
            'pagesWanted' => $canPages ? self::PAGES : 0,
            'questions' => $questions->map(fn ($q) => [$q->id, $q->text, $q->kind, $q->source])->values()->all(),
            'pagesItHas' => array_map(fn ($p) => array_values(array_filter([$p['url'], $p['title']])), $pages),
            'articleIdeas' => $ideas->map(fn ($i) => [$i->id, $i->title ?: $i->focusKeyword])->values()->all(),
            'keywordsTaken' => $taken,
            // 2026-12-23: what every answer leads the reader to (Promote)
            'leadsTo' => Promote::leadsTo($this->site, $this->format),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['answers', 'pages', 'ideas', 'skip'],
            'properties' => [
                'answers' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['questionIds', 'focusKeyword', 'title', 'angle', 'priority'],
                    'properties' => ['questionIds' => ['type' => 'array', 'items' => ['type' => 'integer']], 'focusKeyword' => ['type' => 'string'], 'title' => ['type' => 'string'],
                        'angle' => ['type' => 'string'], 'priority' => ['type' => 'integer']]]],
                'pages' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['path', 'questionIds'],
                    'properties' => ['path' => ['type' => 'string'], 'questionIds' => ['type' => 'array', 'items' => ['type' => 'integer']]]]],
                'ideas' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['id', 'questionIds'],
                    'properties' => ['id' => ['type' => 'integer'], 'questionIds' => ['type' => 'array', 'items' => ['type' => 'integer']]]]],
                'skip' => ['type' => 'array', 'items' => ['type' => 'integer']],
            ],
        ], 8000, 'medium', 150);

        $byQ = $questions->keyBy('id');
        $used = [];
        $take = function ($ids, int $max) use ($byQ, &$used): array {
            $out = [];
            foreach ((array) $ids as $id) {
                $id = (int) $id;
                if (isset($byQ[$id]) && !isset($used[$id]) && count($out) < $max) {
                    $out[$id] = $byQ[$id];
                    $used[$id] = true;
                }
            }

            return $out;
        };
        $n = ['answers' => 0, 'pages' => 0, 'article' => 0, 'skip' => 0];

        // with an article idea that answers them too
        $byIdea = $ideas->keyBy('id');
        foreach ((array) ($a['ideas'] ?? []) as $x) {
            $idea = $byIdea[(int) ($x['id'] ?? 0)] ?? null;
            if (!$idea) {
                continue;
            }
            $have = (array) $idea->questions;
            $qs = $take($x['questionIds'] ?? [], max(0, self::PER_IDEA - count($have)));
            if ($qs) {
                $idea->update(['questions' => array_values(array_unique(array_merge($have, array_map(fn ($q) => $q->text, array_values($qs)))))]);
                SeoGrowthQuestion::whereIn('id', array_keys($qs))->update(['useAs' => SeoGrowthQuestion::ARTICLE, 'contentId' => $idea->id]);
                $n['article'] += count($qs);
            }
        }

        // a short answer page of their own
        $takenSet = array_flip($taken);
        foreach (array_slice((array) ($a['answers'] ?? []), 0, $this->set['answers'] > 0 ? $want : 0) as $x) {
            $focus = trim(mb_strtolower(preg_replace('/[\s?!.]+$/u', '', (string) ($x['focusKeyword'] ?? ''))));
            if ($n['answers'] >= $this->set['answers']) {
                break;
            }
            if ($focus === '' || mb_strlen($focus) > 120 || isset($takenSet[$focus])) {
                continue;   // one page per search: never one the site or an idea has already
            }
            $qs = $take($x['questionIds'] ?? [], self::PER_ANSWER);
            if (!$qs) {
                continue;
            }
            $takenSet[$focus] = true;
            $title = mb_substr(trim((string) ($x['title'] ?? '')), 0, 255) ?: reset($qs)->text;
            $c = SeoContent::create([
                'usersId' => $this->run->usersId, 'siteId' => $this->site->id, 'runId' => $this->run->id, 'status' => SeoContent::IDEA, 'format' => $this->format, 'kind' => 'answer',
                'focusKeyword' => $focus, 'keywords' => [], 'questions' => array_values(array_map(fn ($q) => $q->text, $qs)), 'title' => $title,
                'angle' => mb_substr(trim((string) ($x['angle'] ?? '')), 0, 1500) ?: null, 'priority' => max(1, min(10, (int) ($x['priority'] ?? 5))), 'delete_status' => 'active',
            ]);
            SeoGrowthQuestion::whereIn('id', array_keys($qs))->update(['useAs' => SeoGrowthQuestion::ANSWER, 'contentId' => $c->id]);
            $n['answers']++;
        }

        // a section of answers on a page the site has
        if ($canPages) {
            $paths = [];
            foreach ($pages as $p) {
                $paths[rtrim($p['url'], '/') ?: '/'] = $p['url'];
            }
            foreach (array_slice((array) ($a['pages'] ?? []), 0, self::PAGES) as $x) {
                $path = '/' . ltrim((string) (parse_url(trim((string) ($x['path'] ?? '')), PHP_URL_PATH) ?: ''), '/');
                $path = rtrim($path, '/') ?: '/';
                if (!isset($paths[$path])) {
                    continue;   // only a page the site really has
                }
                $qs = $take($x['questionIds'] ?? [], self::PER_PAGE);
                if (!$qs) {
                    continue;
                }
                $url = rtrim($this->site->url, '/') . $paths[$path];
                SeoGrowthQuestion::whereIn('id', array_keys($qs))->update(['useAs' => SeoGrowthQuestion::PAGE, 'pageUrl' => mb_substr($url, 0, 500)]);
                $n['pages']++;
            }
        }

        // not worth answering
        $skip = $take($a['skip'] ?? [], self::QUESTIONS);
        if ($skip) {
            SeoGrowthQuestion::whereIn('id', array_keys($skip))->update(['useAs' => SeoGrowthQuestion::SKIP]);
            $n['skip'] = count($skip);
        }

        return $n;
    }

    /** The week's answer pages: the best waiting (older ones too), so many a week as the settings say. */
    private function pick(): int
    {
        $n = $this->set['answers'] - SeoContent::where('runId', $this->run->id)->where('kind', 'answer')->whereIn('status', [SeoContent::WRITING, SeoContent::WRITTEN])->count();
        if ($n <= 0) {
            return 0;
        }
        $ideas = SeoContent::active()->where('siteId', $this->site->id)->where('status', SeoContent::IDEA)->where('kind', 'answer')
            ->orderByDesc('priority')->orderByDesc('volume')->orderBy('id')->limit($n)->get();
        foreach ($ideas as $c) {
            $c->update(['status' => SeoContent::WRITING, 'runId' => $this->run->id, 'format' => $this->format, 'tries' => 0, 'error' => null]);
        }

        return $ideas->count();
    }

    const SYSTEM = <<<'TXT'
You decide where a small Philippine business's website answers what people ask on Google and in AI assistants. You get the questions ([id, text, kind, source]), the pages the site has ([path, title]), its article ideas waiting to be written ([id, title]) and the searches its pages and ideas are about already (keywordsTaken).

Put each question in at most one place:
- ideas: the article idea that answers it as part of its topic ([{id, questionIds}], at most 10 questions an idea).
- pages: a page the site has where its answer belongs, as a short section of questions and answers ([{path, questionIds}]): only a path from pagesItHas, only when the page is about exactly that topic; at most pagesWanted pages, 2 to 6 questions each. pagesWanted 0 = none.
- answers: a short page of its own that answers one question fully (and 0 to 4 close ones), when no page or idea covers it and people really ask it: at most answerPagesWanted. focusKeyword: the search it is for, 2 to 6 words as people type it, never one in keywordsTaken. title: the question as people ask it, natural. angle: in 2 sentences, who asks it and what the answer has to give them, and what it leads them to (leadsTo, the rule every answer follows): for anee.io what the answer depends on and how it is worked out (never a ready amount, rate, product or schedule) and the one anee.io tool from leadsTo.tools that works it out for their own lot, by its exact name; for other sites the answer itself (a number, a date, steps, a price) and the page of the business that offers what they need. priority: 1 to 10, 10 = write first (asked most, closest to what the business offers).
- skip: the ids not worth answering on this site (another country, a brand it does not sell, near-duplicates of one placed, unclear).
Questions you leave out of every list wait for next week.
TXT;
}
