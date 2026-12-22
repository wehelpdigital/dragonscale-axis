<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\Content\AneePages;
use App\Modules\SeoManager\Services\Desktop\Content\ContentError;
use App\Modules\SeoManager\Services\Desktop\Content\TgBlogPosts;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use App\Modules\SeoManager\Services\Plans\PlanOwn;
use App\Modules\SeoManager\Services\Plans\Plans;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The week's articles go into the action plan as one batch of their own ("Content growth, week of ..."),
 * a "New page" thing each, checked on the live website like every other thing once it is done. anee.io's
 * and TouristGuide.ph's articles DS AXIS publishes itself (when the batch is switched "Ready to be fixed",
 * or with Publish on the Content growth page), with Undo; every other site's go to the desktop app,
 * which adds them in the site's code (DesktopApp::codeJob hands it the whole article).
 */
final class GrowthPlacer
{
    const TG_FAQ = 'Send FAQ data (FAQPage) with TouristGuide.ph blog posts';

    /** The batch and its things. Returns how many things. */
    public static function place(SeoGrowthRun $run, SeoSite $site): int
    {
        $contents = SeoContent::active()->where('runId', $run->id)->where('status', SeoContent::WRITTEN)->whereNull('itemId')->orderByDesc('priority')->get();
        if ($contents->isEmpty() || !PlanOwn::ready()) {
            return 0;
        }
        $label = mb_substr('Content growth: ' . $site->name . ', week of ' . Carbon::parse($run->week)->format('j M Y'), 0, 120);
        $batch = DB::transaction(function () use ($run, $site, $contents, $label) {
            $batch = $run->batchId ? SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->find($run->batchId) : null;
            if (!$batch) {
                $batch = PlanMaker::newBatch((int) $run->usersId, $site->businessKey, 0);
                $batch->update(['madeBy' => Growth::WHO, 'label' => $label]);
            }
            $order = (int) SeoPlanItem::where('batchId', $batch->id)->max('itemOrder');
            foreach ($contents as $c) {
                $i = SeoPlanItem::create([
                    'usersId' => $run->usersId, 'planId' => 0, 'batchId' => $batch->id, 'siteId' => $site->id, 'itemOrder' => ++$order, 'taskGroup' => 'new', 'area' => 'content',
                    'title' => mb_substr('New article: ' . ($c->title ?: $c->focusKeyword), 0, 255), 'what' => self::what($c, $site), 'why' => $c->angle,
                    'url' => null, 'keyword' => $c->focusKeyword, 'impact' => $c->priority >= 7 ? 'high' : 'medium', 'effort' => 'low',
                    'issueIds' => [], 'sources' => ['ubersuggest', 'claude'], 'writtenBy' => Growth::BY, 'checkRule' => ['type' => 'new_page', 'value' => mb_substr($c->focusKeyword, 0, 190)],
                    'status' => SeoPlanItem::TODO, 'delete_status' => 'active',
                ]);
                $c->update(['itemId' => $i->id, 'batchId' => $batch->id]);
            }
            // TouristGuide.ph's blog page does not send FAQ data yet: once, a thing for the desktop app
            if ($contents->contains('format', 'tg') && !SeoPlanItem::where('siteId', $site->id)->where('title', self::TG_FAQ)->where('delete_status', 'active')->exists()) {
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

            return $batch;
        });
        $run->forceFill(['batchId' => $batch->id])->save();
        // its keywords are tracked, so their positions are seen from now on
        foreach ($contents as $c) {
            if (!SeoKeyword::where('siteId', $site->id)->where('keyword', $c->focusKeyword)->exists()) {
                SeoKeyword::create(['usersId' => $run->usersId, 'siteId' => $site->id, 'keyword' => $c->focusKeyword, 'volume' => $c->volume,
                    'difficulty' => SeoGrowthKeyword::where('siteId', $site->id)->where('keyword', $c->focusKeyword)->value('sd'), 'source' => 'growth', 'delete_status' => 'active']);
            }
        }
        Plans::forget((int) $run->usersId);

        return $contents->count();
    }

    private static function what(SeoContent $c, SeoSite $site): string
    {
        $searches = $c->volume ? ' (' . number_format($c->volume) . ' searches a month)' : '';
        if ($c->format === 'article') {
            return 'Add this new article to ' . $site->name . ' for the search "' . $c->focusKeyword . '"' . $searches . '. Everything is ready in "article": the text as HTML, the title, the description, '
                . 'the address to use (path), the JSON-LD, the meta / Open Graph / Twitter tags, and the pictures to use (with their alt, title and caption; "shows" says what each should show: '
                . 'use a picture the site already has that shows it, or leave that picture out). Put it where the site keeps its articles or guides, in its own layout, with a link to it from the list of articles, '
                . 'and add it to the sitemap. Change no words of the text.';
        }

        return 'DS AXIS wrote this article for the search "' . $c->focusKeyword . '"' . $searches . ' and puts it on ' . GrowthContext::where($c->format)
            . ' when this batch is switched "Ready to be fixed", or at once with Publish in SEO Manager > Content growth. Read it there first; Undo takes it down again.';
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
        try {
            $r = DB::transaction(function () use ($c, $site, $item, $who) {
                if ($c->format === 'anee') {
                    $store = new AneePages();
                    $page = $c->page['anee'] ?? null;
                    $file = 'blog/' . ($page['slug'] ?? '') . '.json';
                } else {
                    $store = new TgBlogPosts();
                    $page = ($c->page['post'] ?? null) ? $c->page['post'] + ['authorId' => (int) $c->usersId] : null;
                    $file = 'blog/' . ($page['slug'] ?? '') . '.json';
                }
                if (!$page) {
                    throw new RuntimeException('The article has nothing to publish. Write it again.');
                }
                $r = $store->save($file, json_encode($page, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), null, null, $who);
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

        return $c->format === 'tg'
            ? 'Published as a TouristGuide.ph blog post. The live site shows it after its next database sync: ' . $r['url']
            : 'Published on anee.io: ' . $r['url'];
    }

    /** seo:grow: the written articles of batches switched "Ready to be fixed". */
    public static function publishReady(): int
    {
        $n = 0;
        $ready = SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->where('readyToFix', true)->where('madeBy', Growth::WHO)->pluck('id');
        if ($ready->isEmpty()) {
            return 0;
        }
        foreach (SeoContent::active()->whereIn('batchId', $ready)->where('status', SeoContent::WRITTEN)->whereIn('format', ['anee', 'tg'])->whereNull('error')->limit(10)->get() as $c) {
            try {
                self::publish($c);
                $n++;
            } catch (\Throwable $e) {
                // kept on the article (shown on Content growth), so it is not tried again every minute: Publish or Write again
                if (!$c->fresh()->error) {
                    $c->update(['error' => mb_substr($e->getMessage(), 0, 2000)]);
                }
                if (!$e instanceof RuntimeException) {
                    report($e);
                }
            }
        }

        return $n;
    }
}
