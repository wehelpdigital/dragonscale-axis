<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthQuestion;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Desktop\Content\AneePages;
use App\Modules\SeoManager\Services\Desktop\Content\ContentError;
use App\Modules\SeoManager\Services\Desktop\Content\TgBlogPosts;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use App\Modules\SeoManager\Services\Plans\PlanOwn;
use App\Modules\SeoManager\Services\Plans\Plans;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The week's articles go into the action plan as one batch of their own ("Content growth, week of ..."),
 * a "New page" thing each (answer pages too: "New answer"), checked on the live website like every other
 * thing once it is done; with them, for each page of the site that gets a section of answers to what people
 * ask (GrowthAnswers), an "Answer what people ask on ..." thing for the desktop app (check: answers). anee.io's
 * and TouristGuide.ph's articles DS AXIS publishes itself (when the batch is switched "Ready to be fixed",
 * or with Publish in the Action plan), with Undo; every other site's go to the desktop app,
 * which adds them in the site's code (DesktopApp::codeJob hands it the whole article).
 *
 * 2026-12-23 (the user: "all tasks should go into the action plan to write and part of the automation"): an
 * article is a thing in the action plan from the moment it is chosen, before it is written: the week's picks
 * (toPlan, when the run has sorted what to write) and the ideas the admin adds from Content growth (a
 * selector, "Add to the action plan"). DS AXIS writes it there: the week's run, else Growth::writePlanned.
 * The desktop app leaves it until it is written (Growth::held).
 */
final class GrowthPlacer
{
    const TG_FAQ = 'Send FAQ data (FAQPage) with TouristGuide.ph blog posts';

    /** The batch and its things. Returns how many things. */
    public static function place(SeoGrowthRun $run, SeoSite $site): int
    {
        $contents = SeoContent::active()->where('runId', $run->id)->where('status', SeoContent::WRITTEN)->whereNull('itemId')->orderByDesc('priority')->get();
        $onPages = self::pageQuestions($site);
        if (($contents->isEmpty() && $onPages->isEmpty()) || !PlanOwn::ready()) {
            return 0;
        }
        DB::transaction(function () use ($run, $site, $contents, $onPages) {
            $batch = self::batchFor($site, $run);
            $order = (int) SeoPlanItem::where('batchId', $batch->id)->max('itemOrder');
            foreach ($contents as $c) {
                $i = self::item($c, $site, $batch, ++$order);
                $c->update(['itemId' => $i->id, 'batchId' => $batch->id]);
            }
            // the pages of the site that answer what people ask, a section each
            foreach ($onPages as $url => $qs) {
                $texts = $qs->pluck('text')->map(fn ($t) => (string) $t)->values()->all();
                $i = SeoPlanItem::create([
                    'usersId' => $run->usersId, 'planId' => 0, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => ++$order, 'taskGroup' => 'pages', 'area' => 'content',
                    'title' => mb_substr('Answer what people ask on ' . Analyzer::pathOf($url), 0, 255), 'what' => self::onPageWhat($url, $texts),
                    'why' => 'People ask these on Google and AI assistants, and this page is where the answer belongs. A page that answers them in a few direct sentences is the one Google\'s answers and AI assistants quote.',
                    'url' => mb_substr($url, 0, 500), 'keyword' => null, 'impact' => 'medium', 'effort' => 'low', 'issueIds' => [], 'sources' => ['claude'], 'writtenBy' => Growth::BY,
                    'checkRule' => ['type' => 'answers', 'value' => count($texts) . ' question' . (count($texts) === 1 ? '' : 's'), 'questions' => $texts],
                    'status' => SeoPlanItem::TODO, 'delete_status' => 'active',
                ]);
                SeoGrowthQuestion::whereIn('id', $qs->pluck('id'))->update(['itemId' => $i->id]);
            }
            // TouristGuide.ph's blog page does not send FAQ data yet: once, a thing for the desktop app
            $tg = $contents->contains('format', 'tg') || SeoContent::where('runId', $run->id)->where('format', 'tg')->whereNotNull('itemId')->exists();
            if ($tg && !SeoPlanItem::where('siteId', $site->id)->where('title', self::TG_FAQ)->where('delete_status', 'active')->exists()) {
                SeoPlanItem::create([
                    'usersId' => $run->usersId, 'planId' => 0, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => ++$order, 'taskGroup' => 'looks', 'area' => 'schema',
                    'title' => self::TG_FAQ, 'what' => 'The blog post page (resources/views/blog/show.blade.php, BlogController::show) shows the questions under "Frequently asked questions" '
                        . '(an H2 with id "faq", then each question as an H3 and its answer below it) but sends no FAQPage data. Read those questions and answers from the post\'s content_html '
                        . 'and add them as FAQPage JSON-LD next to the BlogPosting data, only when the post has that section. Posts without it stay as they are.',
                    'why' => 'Google and AI answers read FAQ data to quote a page\'s answers. The content growth writes every article with such a section.',
                    'url' => null, 'keyword' => null, 'impact' => 'medium', 'effort' => 'low', 'issueIds' => [], 'sources' => [], 'writtenBy' => Growth::BY,
                    'checkRule' => ['type' => 'none', 'value' => null], 'status' => SeoPlanItem::TODO, 'delete_status' => 'active',
                ]);
            }
        });
        self::track($site, $contents);
        Plans::forget((int) $run->usersId);

        return $contents->count() + $onPages->count();
    }

    /**
     * Articles into the action plan before they are written (2026-12-23): the week's picks ($run), or ideas
     * the admin added from Content growth. An idea becomes one DS AXIS writes now. Returns how many.
     */
    public static function toPlan(SeoSite $site, Collection $contents, ?SeoGrowthRun $run = null): int
    {
        $contents = $contents->filter(fn (SeoContent $c) => !$c->itemId && (int) $c->siteId === (int) $site->id
            && in_array($c->status, [SeoContent::IDEA, SeoContent::WRITING, SeoContent::WRITTEN], true))->values();
        if ($contents->isEmpty() || !PlanOwn::ready()) {
            return 0;
        }
        $format = GrowthContext::format($site);
        DB::transaction(function () use ($site, $contents, $run, $format) {
            $batch = self::batchFor($site, $run);
            $order = (int) SeoPlanItem::where('batchId', $batch->id)->max('itemOrder');
            foreach ($contents as $c) {
                if ($c->status === SeoContent::IDEA) {
                    $c->forceFill(['status' => SeoContent::WRITING, 'format' => $format, 'tries' => 0, 'error' => null]);
                }
                $i = self::item($c, $site, $batch, ++$order);
                $c->forceFill(['itemId' => $i->id, 'batchId' => $batch->id])->save();
            }
        });
        self::track($site, $contents);
        Plans::forget((int) $site->usersId);

        return $contents->count();
    }

    /**
     * The batch the articles go into: the week's run's own; for an idea no week's run takes (Growth::planWaiting),
     * the site's open content batch (the week's, while it is open), else a new one.
     */
    private static function batchFor(SeoSite $site, ?SeoGrowthRun $run): SeoPlanBatch
    {
        if ($run && $run->batchId && ($b = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->find($run->batchId))) {
            return $b;
        }
        $name = 'Content growth: ' . $site->name;
        if (!$run) {
            $b = SeoPlanBatch::active()->forUser((int) $site->usersId)->where('status', SeoPlanBatch::OPEN)->where('madeBy', Growth::WHO)
                ->where('businessKey', $site->businessKey)->where('label', 'like', str_replace(['%', '_'], ['\%', '\_'], $name) . ',%')->orderByDesc('id')->first();
            if ($b) {
                return $b;
            }
        }
        $b = PlanMaker::newBatch((int) $site->usersId, $site->businessKey, 0, in_array(GrowthContext::format($site), ['anee', 'tg'], true));
        $b->update(['madeBy' => Growth::WHO, 'label' => mb_substr($name . ($run
            ? ', week of ' . Carbon::parse($run->week)->format('j M Y')
            : ', more articles ' . Carbon::now('Asia/Manila')->format('j M Y')), 0, 120)]);
        if ($run) {
            $run->forceFill(['batchId' => $b->id])->save();
        }

        return $b;
    }

    /** An article's "New article" / "New answer" thing. */
    private static function item(SeoContent $c, SeoSite $site, SeoPlanBatch $batch, int $order): SeoPlanItem
    {
        return SeoPlanItem::create([
            'usersId' => $site->usersId, 'planId' => 0, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => $order, 'taskGroup' => 'new', 'area' => 'content',
            'title' => mb_substr(($c->kind === 'answer' ? 'New answer: ' : 'New article: ') . ($c->title ?: $c->focusKeyword), 0, 255), 'what' => self::what($c, $site), 'why' => $c->angle,
            'url' => null, 'keyword' => $c->focusKeyword, 'impact' => $c->priority >= 7 ? 'high' : 'medium', 'effort' => 'low',
            'issueIds' => [], 'sources' => ['ubersuggest', 'claude'], 'writtenBy' => Growth::BY, 'checkRule' => ['type' => 'new_page', 'value' => mb_substr($c->focusKeyword, 0, 190)],
            'status' => SeoPlanItem::TODO, 'delete_status' => 'active',
        ]);
    }

    /** Their keywords are tracked, so their positions are seen from now on. */
    private static function track(SeoSite $site, Collection $contents): void
    {
        foreach ($contents as $c) {
            if (!SeoKeyword::where('siteId', $site->id)->where('keyword', $c->focusKeyword)->exists()) {
                SeoKeyword::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'keyword' => $c->focusKeyword, 'volume' => $c->volume,
                    'difficulty' => SeoGrowthKeyword::where('siteId', $site->id)->where('keyword', $c->focusKeyword)->value('sd'), 'source' => 'growth', 'delete_status' => 'active']);
            }
        }
    }

    /** The questions GrowthAnswers gave to pages of the site and no thing has yet: url => questions. */
    private static function pageQuestions(SeoSite $site)
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('seo_growth_questions', 'useAs')) {
            return collect();
        }

        return SeoGrowthQuestion::active()->where('siteId', $site->id)->where('useAs', SeoGrowthQuestion::PAGE)->whereNull('itemId')->whereNotNull('pageUrl')
            ->orderBy('id')->get(['id', 'text', 'pageUrl'])->groupBy('pageUrl')->map(fn ($g) => $g->take(GrowthAnswers::PER_PAGE));
    }

    private static function onPageWhat(string $url, array $questions): string
    {
        return 'Add answers to what people ask to ' . $url . '. Under a heading "Frequently asked questions" near the end of the page (or in the one it has), put each question below as a subheading (H3), '
            . 'written as people ask it (fix only its spelling and grammar), and answer it in its first sentence, in 2 to 4 short sentences in the page\'s own voice. Research what you do not know; numbers, '
            . 'dates and prices only when you found them in a trusted source. Where the page already has a part about a question, answer it there and keep the question as that part\'s subheading. '
            . 'Send the questions and answers as FAQPage structured data too, when the page does not have it. Change nothing else on the page.' . "\nThe questions:\n- " . implode("\n- ", $questions);
    }

    private static function what(SeoContent $c, SeoSite $site): string
    {
        return self::whatPage($c, $site) . ((array) $c->questions ? "\nIt answers what people ask:\n- " . implode("\n- ", array_slice((array) $c->questions, 0, 10)) : '');
    }

    private static function whatPage(SeoContent $c, SeoSite $site): string
    {
        $searches = $c->volume ? ' (' . number_format($c->volume) . ' searches a month)' : '';
        if (GrowthContext::format($site) === 'article') {
            return 'Add this new ' . ($c->kind === 'answer' ? 'answer page' : 'article') . ' to ' . $site->name . ' for the search "' . $c->focusKeyword . '"' . $searches . '. Everything is ready in "article": the text as HTML, the title, the description, '
                . 'the address to use (path), the JSON-LD, the meta / Open Graph / Twitter tags, and the pictures to use (with their alt, title and caption; "shows" says what each should show: '
                . 'use a picture the site already has that shows it, or leave that picture out). Put it where the site keeps its articles or guides, in its own layout, with a link to it from the list of articles, '
                . 'and add it to the sitemap. Change no words of the text.';
        }

        $format = GrowthContext::format($site);

        return 'DS AXIS writes this ' . ($c->kind === 'answer' ? 'answer page' : 'article') . ' for the search "' . $c->focusKeyword . '"' . $searches . ' and puts it on '
            . ($format === 'anee' && $c->kind === 'answer' ? 'anee.io\'s Farmers\' questions' : GrowthContext::where($format))
            . ' once it is written and this batch is switched "Ready to be fixed", or at once with Publish in SEO Manager > Content growth. Read it there first; Undo takes it down again.';
    }

    // ------------------------------------------------------------------ publishing (anee.io, TouristGuide.ph)

    /** Puts a written article on the website. Returns what to tell the admin. */
    public static function publish(SeoContent $c, string $who = Growth::WHO): string
    {
        if (!in_array($c->format, ['anee', 'tg'], true)) {
            throw new RuntimeException('The desktop app adds this article to the website\'s code. Switch its batch to "Ready to be fixed" in the Action plan.');
        }
        if ($c->status !== SeoContent::WRITTEN) {
            throw new RuntimeException($c->status === SeoContent::PUBLISHED ? 'It is on the website already.' : 'It is not written yet.');
        }
        $site = SeoSite::find($c->siteId);
        $item = $c->itemId ? SeoPlanItem::active()->find($c->itemId) : null;
        // 2026-12-24: anee.io has a page for this search already: a second one would compete with it on Google
        if ($c->format === 'anee' && is_array($a = $c->page['anee'] ?? null)
            && ($twin = (new AneePages())->owner((string) ($a['focusKeyword'] ?? ''), (string) ($a['section'] ?? ''), (string) ($a['slug'] ?? ''))) !== null) {
            return self::already($c, $item, $twin);
        }
        $fixed = [];
        try {
            $r = DB::transaction(function () use ($c, $site, $item, $who, &$fixed) {
                // (2026-12-24) made to fit what the website keeps first (fit): what DS AXIS can put right never stops it
                if ($c->format === 'anee') {
                    $store = new AneePages();
                    $page = $c->page['anee'] ?? null;
                    if ($page) {
                        [$page, $fixed] = $store->fit($page);
                    }
                    $file = ($page['section'] ?? 'blog') . '/' . ($page['slug'] ?? '') . '.json';   // an answer page: questions/...
                } else {
                    $store = new TgBlogPosts();
                    $page = $c->page['post'] ?? null;
                    if ($page) {
                        [$page, $fixed] = $store->fit($page);
                    }
                    $file = 'blog/' . ($page['slug'] ?? '') . '.json';
                }
                if (!$page) {
                    throw new RuntimeException('The article has nothing to publish. Write it again.');
                }
                if ($fixed) {
                    $c->update(['page' => array_merge((array) $c->page, [$c->format === 'anee' ? 'anee' : 'post' => $page]), 'slug' => mb_substr((string) ($page['slug'] ?? $c->slug), 0, 190)]);
                }
                $send = $c->format === 'tg' ? $page + ['authorId' => (int) $c->usersId] : $page;
                $r = $store->save($file, json_encode($send, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), null, null, $who);
                $change = SeoPageChange::create([
                    'usersId' => $c->usersId, 'siteId' => $c->siteId, 'runId' => null, 'itemIds' => $item ? [$item->id] : [], 'store' => $store->key(), 'pageId' => $r['id'],
                    'url' => mb_substr($r['url'], 0, 500), 'title' => mb_substr($r['title'], 0, 255), 'isNew' => true, 'before' => null, 'after' => $r['after'],
                    'sources' => array_slice(array_values(array_filter(array_column((array) $c->sources, 'url'))), 0, 30), 'appliedBy' => mb_substr($who, 0, 80), 'appliedAt' => Carbon::now(), 'delete_status' => 'active',
                ]);
                $c->update(['status' => SeoContent::PUBLISHED, 'target' => mb_substr($r['url'], 0, 500), 'pageRef' => (string) $r['id'], 'changeId' => $change->id, 'publishedAt' => Carbon::now(), 'error' => null]);

                return $r;
            });
        } catch (ContentError $e) {
            $c->update(['error' => mb_substr(implode(' ', $e->problems ?? [$e->getMessage()]), 0, 2000)]);
            throw new RuntimeException('It could not be published: ' . $c->error);
        }
        if ($item && $item->status === SeoPlanItem::TODO) {
            Plans::done($item, $who, $r['url'], 'Written and published by DS AXIS content growth.');
            if ($c->format === 'tg') {
                $item->update(['nextCheckAt' => Carbon::now()->addHours(12)]);   // live after the site's next database sync
            }
        }
        if ($site) {
            $site->update(['sitemapDueAt' => Carbon::now()->addMinutes($c->format === 'tg' ? 60 * 12 : 3), 'sitemapTries' => 0]);
        }

        $put = $fixed ? ' (DS AXIS first put right: ' . implode('; ', $fixed) . ')' : '';

        return $c->format === 'tg'
            ? 'Published as a TouristGuide.ph blog post' . $put . '. The live site shows it after its next database sync: ' . $r['url']
            : 'Published on anee.io' . $put . ': ' . $r['url'];
    }

    /**
     * 2026-12-24: the article is not put up, anee.io has a page for its search already (its focusKeyword): its thing
     * in the action plan is skipped with where that page is, and its keyword is not suggested again.
     */
    private static function already(SeoContent $c, ?SeoPlanItem $item, array $twin): string
    {
        $url = rtrim(AneePages::LIVE, '/') . '/' . $twin[0] . '/' . $twin[1];
        $why = 'anee.io has a page for "' . $c->focusKeyword . '" already (' . $url . '). A second page would compete with it on Google, so DS AXIS did not put this one up.';
        $c->update(['status' => SeoContent::SKIPPED, 'error' => null, 'target' => mb_substr($url, 0, 500)]);
        SeoGrowthKeyword::where('contentId', $c->id)->update(['status' => SeoGrowthKeyword::OFF, 'why' => mb_substr('anee.io has a page for it already: /' . $twin[0] . '/' . $twin[1], 0, 255)]);
        if ($item && $item->status === SeoPlanItem::TODO) {
            Plans::skip($item, $why);
        }

        return 'Not put up: ' . $why;
    }

    /**
     * 2026-12-24: an article that still could not be published (after fit) is written again by itself with what
     * the website said, at most twice; after that its reason stays on its thing in the action plan.
     */
    private static function writeAgain(SeoContent $c, string $why): bool
    {
        $key = 'seo:growth:again:' . $c->id;
        $n = (int) Cache::get($key, 0);
        if ($n >= 2) {
            return false;
        }
        Cache::put($key, $n + 1, Carbon::now()->addDays(60));
        Growth::rewrite($c, 'It could not be published as it was: ' . mb_substr($why, 0, 600) . ' Write it so the website takes it.');

        return true;
    }

    /** seo:grow: the written articles of batches switched "Ready to be fixed". */
    public static function publishReady(): int
    {
        $n = 0;
        $ready = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->where('readyToFix', true)->pluck('id');
        if ($ready->isEmpty()) {
            return 0;
        }
        foreach (SeoContent::active()->whereIn('batchId', $ready)->where('status', SeoContent::WRITTEN)->whereIn('format', ['anee', 'tg'])->whereNull('error')->limit(10)->get() as $c) {
            try {
                self::publish($c);
                $n++;
            } catch (\Throwable $e) {
                // kept on the article (shown on its thing in the Action plan), so it is not tried again every minute; (2026-12-24)
                // written again by itself with what the website said, twice at most, then Publish or Write again
                if (!$c->fresh()->error) {
                    $c->update(['error' => mb_substr($e->getMessage(), 0, 2000)]);
                }
                if (!$e instanceof RuntimeException) {
                    report($e);
                } elseif (in_array($c->fresh()->status, [SeoContent::WRITTEN], true)) {
                    try {
                        self::writeAgain($c->fresh(), (string) $c->fresh()->error);
                    } catch (\Throwable $x) {
                        report($x);
                    }
                }
            }
        }

        return $n;
    }
}
