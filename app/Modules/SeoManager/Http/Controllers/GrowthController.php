<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthQuestion;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Growth\AneeRefit;
use App\Modules\SeoManager\Services\Growth\ContentRules;
use App\Modules\SeoManager\Services\Growth\Growth;
use App\Modules\SeoManager\Services\Growth\GrowthContext;
use App\Modules\SeoManager\Services\Growth\GrowthPlacer;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbConnect;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * SEO Manager > Content growth (/seo-growth): the weekly runs per website (their steps as they go), the
 * keywords found, what people ask, the ideas waiting (ticked and added to the action plan, or skipped),
 * what is in the action plan (a count per batch, with links), and the settings (the day and time, how many
 * keywords and articles, the numbers a good keyword needs, which websites grow).
 * 2026-12-23: the articles themselves are read and acted on in the Action plan (Read the article, Publish,
 * Undo, Write again, Skip, through content / publish / undo / rewrite here); an old link to one article
 * (?content=) opens it there.
 */
class GrowthController extends SeoController
{
    public function index(Request $request)
    {
        if (!$this->installed() || !Growth::ready()) {
            return $this->notInstalled();
        }
        $s = SeoSetting::for($this->uid());
        $open = $request->content ? $this->mine($request->content) : null;
        if ($open && $open->itemId && $open->batchId && ($site = $this->site($open->siteId))) {
            // an article in the action plan is read there
            return redirect()->route('seo.plans', ['business' => $site->businessKey, 'batch' => $open->batchId, 'item' => $open->itemId, 'article' => $open->id]);
        }

        return view('seo::growth', [
            'sites' => $this->sites()->map(fn ($x) => $x->toBrief() + ['growthOn' => (bool) $x->growthOn, 'format' => GrowthContext::format($x)])->values()->all(),
            'siteId' => $open ? (int) $open->siteId : ((int) $request->siteId ?: null),
            'set' => $s->growth(),
            'aiReady' => (new SeoAi($s))->ready(),
            'ubReady' => UbConnect::for($this->uid())->connected(),
            'refit' => AneeRefit::summary($this->uid()),
            'nextAt' => Growth::dueAt($s->growth())->lt(Carbon::now('Asia/Manila')) ? Growth::dueAt($s->growth())->addWeek()->format('D j M, g:i A') : Growth::dueAt($s->growth())->format('D j M, g:i A'),
        ]);
    }

    public function data(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick a website.', 404);
        }
        $runs = SeoGrowthRun::active()->where('siteId', $site->id)->orderByDesc('id')->limit(12)->get();
        $kw = SeoGrowthKeyword::active()->where('siteId', $site->id);
        $contents = SeoContent::active()->where('siteId', $site->id)->orderByRaw("CASE status WHEN 'writing' THEN 0 WHEN 'idea' THEN 1 WHEN 'written' THEN 2 ELSE 3 END")
            ->orderByDesc('priority')->orderByDesc('id')->limit(200)->get();

        return $this->ok('OK', [
            'format' => GrowthContext::format($site), 'where' => GrowthContext::where(GrowthContext::format($site)), 'growthOn' => (bool) $site->growthOn,
            'runs' => $runs->map(fn (SeoGrowthRun $r) => [
                'id' => $r->id, 'week' => optional($r->week)->format('j M Y'), 'trigger' => $r->trigger, 'status' => $r->status, 'step' => $r->step, 'steps' => $r->steps ?: [],
                'rounds' => $r->rounds, 'lookups' => $r->lookups, 'found' => $r->found, 'picked' => $r->picked, 'questions' => $r->questions, 'ideas' => $r->ideas, 'written' => $r->written,
                'batchId' => $r->batchId, 'error' => $r->error, 'startedAt' => optional($r->startedAt)->timezone('Asia/Manila')?->format('j M, g:i A'),
                'finishedAt' => optional($r->finishedAt)->timezone('Asia/Manila')?->format('j M, g:i A'), 'end' => $r->log['researchEnd'] ?? null,
            ])->values()->all(),
            'counts' => [
                'good' => (clone $kw)->where('status', SeoGrowthKeyword::GOOD)->count(), 'used' => (clone $kw)->where('status', SeoGrowthKeyword::USED)->count(),
                'weak' => (clone $kw)->where('status', SeoGrowthKeyword::WEAK)->count(), 'off' => (clone $kw)->where('status', SeoGrowthKeyword::OFF)->count(),
                'questions' => SeoGrowthQuestion::active()->where('siteId', $site->id)->count(),
                'published' => SeoContent::active()->where('siteId', $site->id)->whereIn('status', [SeoContent::PUBLISHED, SeoContent::PLACED])->count(),
            ],
            'keywords' => (clone $kw)->orderByRaw("CASE status WHEN 'good' THEN 0 WHEN 'used' THEN 1 WHEN 'weak' THEN 2 ELSE 3 END")->orderByDesc('score')->limit(300)
                ->get(['keyword', 'volume', 'sd', 'cpc', 'intent', 'place', 'status', 'why', 'seed', 'round', 'contentId'])->all(),
            'questions' => $this->questions($site, $contents),
            'contents' => $contents->map(fn (SeoContent $c) => $this->brief($c))->values()->all(),
            'inPlan' => $this->inPlan($site),
            'open' => (bool) $runs->first(fn ($r) => $r->open()),
        ]);
    }

    /**
     * The website's articles in the action plan, where they are read and acted on: how many are being
     * written, written, on the website, could not be written; and the batches they are in (newest first).
     */
    private function inPlan(SeoSite $site): array
    {
        $list = SeoContent::active()->where('siteId', $site->id)->whereNotNull('itemId')->whereNotNull('batchId')
            ->whereNotIn('status', [SeoContent::SKIPPED, SeoContent::IDEA])->get(['id', 'status', 'batchId']);
        $group = fn (string $status) => match ($status) {
            SeoContent::WRITING => 'writing', SeoContent::WRITTEN => 'written', SeoContent::PUBLISHED, SeoContent::PLACED => 'live', default => 'failed',
        };
        $count = fn ($rows) => array_merge(['writing' => 0, 'written' => 0, 'live' => 0, 'failed' => 0], $rows->countBy(fn ($c) => $group($c->status))->all());
        $batches = SeoPlanBatch::active()->forUser($this->uid())->whereIn('id', $list->pluck('batchId')->unique())->orderByDesc('id')->limit(8)->get(['id', 'number', 'label', 'status']);
        $by = $list->groupBy('batchId');

        return [
            'total' => $list->count(), 'counts' => $count($list), 'business' => $site->businessKey,
            'batches' => $batches->map(fn (SeoPlanBatch $b) => ['id' => $b->id, 'name' => $b->name(), 'open' => $b->status === SeoPlanBatch::OPEN, 'counts' => $count($by[$b->id] ?? collect())])->values()->all(),
        ];
    }

    /** What people ask, each with where it is answered: an article or answer page (and how far it is), a page of the site, or left out. */
    private function questions(SeoSite $site, $contents): array
    {
        $cols = ['id', 'text', 'kind', 'source', 'keyword', 'contentId'];
        $more = \Illuminate\Support\Facades\Schema::hasColumn('seo_growth_questions', 'useAs');
        $list = SeoGrowthQuestion::active()->where('siteId', $site->id)->orderByDesc('id')->limit(200)->get($more ? array_merge($cols, ['useAs', 'pageUrl', 'itemId']) : $cols);
        $byId = $contents->keyBy('id');
        $missing = $list->pluck('contentId')->filter()->unique()->reject(fn ($id) => isset($byId[$id]));
        if ($missing->isNotEmpty()) {
            $byId = $byId->union(SeoContent::whereIn('id', $missing)->get(['id', 'status', 'kind', 'title', 'focusKeyword'])->keyBy('id'));
        }

        return $list->map(function ($q) use ($byId) {
            $c = $q->contentId ? ($byId[$q->contentId] ?? null) : null;

            return [
                'id' => $q->id, 'text' => $q->text, 'kind' => $q->kind, 'source' => $q->source, 'keyword' => $q->keyword, 'contentId' => $q->contentId,
                'useAs' => $q->useAs ?? ($q->contentId ? 'article' : null), 'page' => $q->pageUrl ? Analyzer::pathOf($q->pageUrl) : null, 'itemId' => $q->itemId ?? null,
                'content' => $c ? ['status' => $c->status, 'kind' => $c->kind, 'title' => $c->title ?: $c->focusKeyword] : null,
            ];
        })->values()->all();
    }

    private function brief(SeoContent $c): array
    {
        return [
            'id' => $c->id, 'status' => $c->status, 'format' => $c->format, 'kind' => $c->kind, 'focusKeyword' => $c->focusKeyword, 'volume' => $c->volume,
            'title' => $c->title, 'angle' => $c->angle, 'priority' => $c->priority, 'score' => $c->score, 'target' => $c->target, 'error' => $c->error, 'itemId' => $c->itemId, 'batchId' => $c->batchId,
            'keywords' => array_column((array) $c->keywords, 'keyword'), 'questions' => (array) $c->questions, 'tries' => $c->tries, 'writer' => $c->job['writer'] ?? null,
            'fails' => $c->checks ? ContentRules::failures($c->checks) : null, 'writtenAt' => optional($c->writtenAt)->timezone('Asia/Manila')?->format('j M Y'),
            'publishedAt' => optional($c->publishedAt)->timezone('Asia/Manila')?->format('j M Y'),
        ];
    }

    /** One article to read: the text as it will show, its checks, its meta, its structured data. */
    public function content(Request $request)
    {
        $c = $this->mine($request->id);
        if (!$c) {
            return $this->fail('That article is not known. Reload the page.', 404);
        }
        $page = $c->page ?: [];
        $a = $page['article'] ?? null;
        $anee = $page['anee'] ?? null;

        return $this->ok('OK', $this->brief($c) + [
            'checks' => $c->checks ?: [], 'groups' => ContentRules::GROUPS, 'sources' => $c->sources ?: [],
            'meta' => [
                'title' => $anee['metaTitle'] ?? ($a['metaTitle'] ?? null), 'description' => $anee['metaDescription'] ?? ($a['metaDescription'] ?? null),
                'url' => $c->target ?: ($page['url'] ?? ($anee ? GrowthContext::aneeUrl('blog', (string) $anee['slug']) : null)), 'slug' => $anee['slug'] ?? ($a['slug'] ?? $c->slug),
            ],
            'html' => $page['html'] ?? null,
            'anee' => $anee ? ['excerpt' => $anee['excerpt'] ?? '', 'blocks' => $anee['blocks'] ?? [], 'heroImage' => $anee['heroImage'] ?? null, 'title' => $anee['title'] ?? ''] : null,
            'jsonld' => $page['jsonld'] ?? [], 'head' => $page['head'] ?? null,
            'images' => array_map(fn ($im) => ['src' => $im['src'] ?? '', 'alt' => $im['alt'] ?? '', 'title' => $im['title'] ?? '', 'caption' => $im['caption'] ?? '', 'shows' => $im['shows'] ?? ''], $a['images'] ?? []),
            'post' => isset($page['post']) ? array_intersect_key($page['post'], array_flip(['tldr', 'tags', 'cover_path', 'wwww_json', 'subtitle'])) : null,
        ]);
    }

    public function now(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick a website.', 404);
        }
        $s = SeoSetting::for($this->uid());
        if (!(new SeoAi($s))->ready()) {
            return $this->fail('Add your Claude API key in SEO Manager > Settings first: Claude thinks of the keywords and writes the articles.');
        }
        if (!UbConnect::for($this->uid())->connected()) {
            return $this->fail('Connect Ubersuggest in SEO Manager > Settings first: the keyword research asks its keyword ideas.', 422, ['connect' => route('seo.settings') . '#ubersuggest']);
        }
        $run = Growth::start($site, 'now');

        return $this->ok($run->wasRecentlyCreated ? 'Started. It goes a step a minute: the keywords first, then the articles.' : 'It is growing already.', ['id' => $run->id]);
    }

    public function settings(Request $request)
    {
        $v = Validator::make($request->all(), [
            'on' => 'required|boolean', 'day' => 'required|integer|between:1,7', 'time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'keywords' => 'required|integer|between:5,100', 'articles' => 'required|integer|between:0,10', 'answers' => 'nullable|integer|between:0,10', 'minVolume' => 'required|integer|between:0,100000',
            'maxSd' => 'required|integer|between:1,100', 'lookups' => 'required|integer|between:1,60', 'rounds' => 'required|integer|between:1,8',
            'refits' => 'nullable|integer|between:0,50',
            'sites' => 'nullable|array', 'sites.*' => 'integer',
        ], [
            'time.regex' => 'Give the time as HH:MM, for example 07:00.',
            'articles.between' => 'From 0 to 10 articles a week per website.',
            'answers.between' => 'From 0 to 10 answer pages a week per website.',
            'refits.between' => 'From 0 to 50 anee.io posts a day.',
            'keywords.between' => 'From 5 to 100 good keywords a week.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $d = $v->validated();
        $s = SeoSetting::for($this->uid());
        $d['answers'] ??= $s->growth()['answers'];
        $d['refits'] ??= $s->growth()['refits'];
        $s->forceFill(['growth' => ['on' => (bool) $d['on']] + array_map('intval', array_intersect_key($d, array_flip(['day', 'keywords', 'articles', 'answers', 'minVolume', 'maxSd', 'lookups', 'rounds', 'refits']))) + ['time' => $d['time']]])->save();
        $on = array_map('intval', $d['sites'] ?? []);
        foreach ($this->sites() as $site) {
            $site->update(['growthOn' => in_array((int) $site->id, $on, true)]);
        }

        return $this->ok('Saved.', ['set' => $s->growth()]);
    }

    public function publish(Request $request)
    {
        $c = $this->mine($request->id);
        if (!$c) {
            return $this->fail('That article is not known. Reload the page.', 404);
        }
        try {
            $msg = GrowthPlacer::publish($c, mb_substr('DS AXIS content growth (' . (Auth::user()->name ?? 'admin') . ')', 0, 80));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        Plans::forget($this->uid());

        return $this->ok($msg, ['content' => $this->brief($c->fresh())]);
    }

    public function undo(Request $request)
    {
        $c = $this->mine($request->id);
        $change = $c && $c->changeId ? SeoPageChange::active()->forUser($this->uid())->find($c->changeId) : null;
        if (!$change) {
            return $this->fail('DS AXIS did not publish this article, so there is nothing to undo here.');
        }
        try {
            DB::transaction(fn () => DesktopApp::undoPage($change, mb_substr('DS AXIS content growth (' . (Auth::user()->name ?? 'admin') . ')', 0, 80)));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        Plans::forget($this->uid());

        return $this->ok($c->format === 'tg' ? 'Taken down: it is a draft in TouristGuide.ph > Blog now.' : 'Taken down: it is a draft in anee.io > Website pages now.', ['content' => $this->brief($c->fresh())]);
    }

    public function skip(Request $request)
    {
        $c = $this->mine($request->id);
        if (!$c || !in_array($c->status, [SeoContent::IDEA, SeoContent::WRITTEN, SeoContent::FAILED, SeoContent::UNDONE], true)) {
            return $this->fail('Only an idea or an article that is not on the website can be skipped.');
        }
        $c->update(['status' => SeoContent::SKIPPED]);
        SeoGrowthKeyword::where('contentId', $c->id)->update(['status' => SeoGrowthKeyword::OFF, 'why' => 'You skipped its article.']);
        // its thing in the action plan is skipped with it
        $item = $c->itemId ? SeoPlanItem::active()->find($c->itemId) : null;
        if ($item && $item->status === SeoPlanItem::TODO) {
            Plans::skip($item, 'Skipped in Content growth.');
        }

        return $this->ok('Skipped. Its keyword is not suggested again.', ['content' => $this->brief($c->fresh())]);
    }

    public function rewrite(Request $request)
    {
        $c = $this->mine($request->id);
        if (!$c) {
            return $this->fail('That article is not known. Reload the page.', 404);
        }
        $note = mb_substr(trim((string) $request->note), 0, 800) ?: null;
        try {
            Growth::rewrite($c, $note);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok('It is written again in the next minutes.', ['content' => $this->brief($c->fresh())]);
    }

    /**
     * Ideas into the action plan (2026-12-23, the user: "for ideas to write, have selector then one click to add it
     * to action plan"): each becomes a "New article" thing there, and DS AXIS writes it by itself.
     */
    public function plan(Request $request)
    {
        $ids = array_slice(array_values(array_unique(array_map('intval', (array) ($request->ids ?? ($request->id ? [$request->id] : []))))), 0, 100);
        $contents = SeoContent::active()->forUser($this->uid())->whereIn('id', $ids ?: [0])->where('status', SeoContent::IDEA)->get()
            ->filter(fn (SeoContent $c) => $this->site($c->siteId) !== null)->values();
        if ($contents->isEmpty()) {
            return $this->fail('Pick an idea that is not in the action plan yet.');
        }
        $n = 0;
        $batches = [];
        foreach ($contents->groupBy(fn ($c) => $c->siteId . '|' . $c->runId) as $group) {
            $first = $group->first();
            $site = $this->site($first->siteId);
            // an idea of a week still running joins that week's batch
            $run = $first->runId ? SeoGrowthRun::active()->find($first->runId) : null;
            $n += GrowthPlacer::toPlan($site, $group, $run && $run->open() ? $run : null);
            foreach ($group as $c) {
                $c->refresh();
                if ($c->batchId) {
                    $batches[$c->batchId] = ['id' => (int) $c->batchId, 'business' => $site->businessKey];
                }
            }
        }

        return $this->ok($n . ' idea' . ($n === 1 ? ' is' : 's are') . ' in the action plan. DS AXIS writes ' . ($n === 1 ? 'it' : 'them') . ' there by itself, a step a minute.', [
            'added' => $n, 'batches' => array_values($batches), 'contents' => $contents->map(fn ($c) => $this->brief($c->fresh()))->values()->all(),
        ]);
    }

    /** The old "Write it now": the idea goes into the action plan, where DS AXIS writes it. */
    public function write(Request $request)
    {
        return $this->plan($request);
    }

    private function mine($id): ?SeoContent
    {
        $c = SeoContent::active()->forUser($this->uid())->find((int) $id);

        return $c && $this->site($c->siteId) ? $c : null;
    }
}
