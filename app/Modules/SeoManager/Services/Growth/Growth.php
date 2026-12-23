<?php

namespace App\Modules\SeoManager\Services\Growth;

use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthKeyword;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbConnect;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Content growth (2026-12-23). Once a week (Settings: the day and time, Manila), for every website whose
 * growth is on, a run goes through its steps a minute at a time (seo:grow): keyword research in rounds
 * (GrowthResearch), what people ask (GrowthQuestions), article ideas (GrowthPlanner), the questions no article
 * took answered (GrowthAnswers: answer pages of their own, sections added to pages the site has), the articles
 * and answers written (AneeWriter for anee.io, ArticleWriter for the others), and one batch of "New article",
 * "New answer" and "Answer what people ask on ..." things in the action plan (GrowthPlacer). Every keyword judged is kept (a good one no
 * idea took this week waits for the next weeks), so each week starts where the last one ended: the site grows week by week.
 * 2026-12-23 (the user: "all tasks should go into the action plan to write and part of the automation"): what is
 * to be written is in the action plan as soon as it is chosen (GrowthPlacer::toPlan, before the writing); DS AXIS
 * writes every article in the action plan by itself (the week's run, else writePlanned), the desktop app taking it
 * once it is written. 2026-12-23 (the user: "all ideas to write in the seo growth does not need my click to add it to
 * the action plan. put it there automatically, and remove the ideas waiting part"): no idea waits; each week makes
 * as many as the settings' articles and answer pages a week, all of them in the week's batch, and an idea from
 * before goes into the plan by itself (planWaiting).
 */
final class Growth
{
    const WHO = 'DS AXIS content growth';
    const BY = 'growth';         // seo_plan_items.writtenBy
    const TRIES = 3;             // a step that fails this often stops the run

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('seo_growth_runs') && Schema::hasTable('seo_contents') && Schema::hasColumn('seo_settings', 'growth');
    }

    public static function forget(): void
    {
        self::$ready = null;
    }

    /** The Monday of this week (Manila). */
    public static function week(?Carbon $at = null): string
    {
        return ($at ?: Carbon::now('Asia/Manila'))->copy()->timezone('Asia/Manila')->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    /** When this week's run is due (Manila), from the settings. */
    public static function dueAt(array $set): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $set['time']));

        return Carbon::parse(self::week(), 'Asia/Manila')->addDays($set['day'] - 1)->setTime($h, $m);
    }

    /** seo:grow: start the runs that are due, take each open run a step further, publish what is ready. */
    public static function work(int $seconds = 50): int
    {
        if (!self::ready()) {
            return 0;
        }
        $start = microtime(true);
        self::schedule();
        $n = 0;
        foreach (SeoGrowthRun::active()->whereIn('status', [SeoGrowthRun::QUEUED, SeoGrowthRun::RUNNING])->orderBy('id')->get() as $run) {
            if (microtime(true) - $start > $seconds) {
                break;
            }
            self::tick($run);
            $n++;
        }
        try {
            $n += self::planWaiting();                      // no idea waits: each goes into the action plan by itself
            $n += self::writePlanned($start + $seconds);   // the articles in the action plan no run writes (ideas from before, written again)
        } catch (\Throwable $e) {
            report($e);
        }
        $n += GrowthPlacer::publishReady();
        try {
            $n += AneeRefit::work();   // anee.io's posts made to lead to anee.io
        } catch (\Throwable $e) {
            report($e);
        }

        return $n;
    }

    /** A run for every site whose week has come and that has none this week. */
    public static function schedule(): int
    {
        $n = 0;
        foreach (SeoSetting::active()->get() as $s) {
            $set = $s->growth();
            if (!$set['on'] || !$set['articles'] || Carbon::now('Asia/Manila')->lt(self::dueAt($set))) {
                continue;
            }
            foreach (SeoSite::active()->forUser($s->usersId)->where('growthOn', true)->get() as $site) {
                if (!SeoGrowthRun::active()->where('siteId', $site->id)->whereDate('week', self::week())->exists()) {
                    self::start($site, 'auto');
                    $n++;
                }
            }
        }

        return $n;
    }

    /** A new run ("Grow now", or the week's). One open run per site. */
    public static function start(SeoSite $site, string $trigger = 'now'): SeoGrowthRun
    {
        $open = SeoGrowthRun::active()->where('siteId', $site->id)->whereIn('status', [SeoGrowthRun::QUEUED, SeoGrowthRun::RUNNING])->first();
        if ($open) {
            return $open;
        }
        $run = SeoGrowthRun::create(['usersId' => $site->usersId, 'siteId' => $site->id, 'week' => self::week(), 'trigger' => $trigger, 'status' => SeoGrowthRun::QUEUED,
            'step' => 'research', 'log' => [], 'delete_status' => 'active']);
        foreach (SeoGrowthRun::STEPS as $k => $label) {
            $steps[$k] = ['label' => $label, 'state' => 'waiting', 'note' => null];
        }
        $run->forceFill(['steps' => $steps])->save();

        return $run;
    }

    /** One step of a run. */
    public static function tick(SeoGrowthRun $run): void
    {
        $site = SeoSite::active()->find($run->siteId);
        if (!$site) {
            $run->update(['status' => SeoGrowthRun::FAILED, 'error' => 'The website is not in SEO Manager any more.', 'finishedAt' => Carbon::now()]);

            return;
        }
        $settings = SeoSetting::for((int) $run->usersId);
        $set = $settings->growth();
        $ai = new SeoAi($settings);
        try {
            if (!$ai->ready()) {
                throw new RuntimeException('Add your Claude API key in SEO Manager > Settings: Claude thinks of the keywords and writes the articles.');
            }
            if ($run->status === SeoGrowthRun::QUEUED) {
                $run->forceFill(['status' => SeoGrowthRun::RUNNING, 'startedAt' => Carbon::now()])->save();
            }
            self::step($run, $site, $set, $ai);
            if (($run->log['fails'] ?? 0) && $run->status !== SeoGrowthRun::FAILED) {
                $log = $run->log;
                unset($log['fails']);
                $run->forceFill(['log' => $log])->save();
            }
        } catch (\Throwable $e) {
            $log = $run->log ?: [];
            $log['fails'] = (int) ($log['fails'] ?? 0) + 1;
            $msg = mb_substr($e->getMessage(), 0, 600);
            // what only the admin can put right stops the run at once; anything else is tried again a few times
            if (str_contains($msg, 'Settings') || $log['fails'] >= self::TRIES) {
                if (!str_contains($msg, 'Settings')) {
                    report($e);
                }
                $run->forceFill(['log' => $log, 'status' => SeoGrowthRun::FAILED, 'error' => $msg, 'finishedAt' => Carbon::now()])->save();
                $run->mark($run->step === 'done' ? 'place' : $run->step, 'failed', $msg);
            } else {
                $run->forceFill(['log' => $log])->save();
                $run->mark($run->step === 'done' ? 'place' : $run->step, 'running', 'Trying again in a minute: ' . $msg);
            }
        }
    }

    private static function step(SeoGrowthRun $run, SeoSite $site, array $set, SeoAi $ai): void
    {
        $format = GrowthContext::format($site);
        switch ($run->step) {
            case 'research':
                $ub = UbConnect::for((int) $run->usersId);
                if (!$ub->connected()) {
                    throw new RuntimeException('Connect Ubersuggest in SEO Manager > Settings: the keyword research asks its keyword ideas.');
                }
                $run->mark('research', 'running');
                if ((new GrowthResearch($run, $site, $set, $ai, $ub))->round()) {
                    $run->forceFill(['step' => 'questions'])->save();
                }

                return;
            case 'questions':
                $run->mark('questions', 'running');
                $ub = UbConnect::for((int) $run->usersId);
                (new GrowthQuestions($run, $site, $ai, $ub->connected() ? $ub : null))->collect();
                $run->forceFill(['step' => 'plan'])->save();

                return;
            case 'plan':
                $run->mark('plan', 'running');
                (new GrowthPlanner($run, $site, $set, $ai, $format))->plan();
                $run->forceFill(['step' => 'answers'])->save();

                return;
            case 'answers':
                $run->mark('answers', 'running');
                try {
                    $run->mark('answers', 'done', (new GrowthAnswers($run, $site, $set, $ai, $format))->sort());
                } catch (\Throwable $e) {
                    // the answers are not worth stopping the week's articles for: tried again twice, then next week
                    $log = $run->log ?: [];
                    $log['answerFails'] = (int) ($log['answerFails'] ?? 0) + 1;
                    $run->forceFill(['log' => $log])->save();
                    if ($log['answerFails'] < self::TRIES) {
                        $run->mark('answers', 'running', 'Trying again in a minute: ' . mb_substr($e->getMessage(), 0, 300));

                        return;
                    }
                    report($e);
                    $run->mark('answers', 'skipped', 'Not sorted this week (' . mb_substr($e->getMessage(), 0, 300) . '). The questions wait for next week.');
                }
                // every idea of this week is in the action plan from now on, being written (none waits)
                GrowthPlacer::toPlan($site, SeoContent::active()->where('runId', $run->id)->whereIn('status', [SeoContent::WRITING, SeoContent::IDEA])->whereNull('itemId')
                    ->orderByDesc('priority')->orderBy('id')->get(), $run);
                $writing = SeoContent::active()->where('runId', $run->id)->where('status', SeoContent::WRITING)->exists();
                $run->forceFill(['step' => $writing ? 'write' : 'place'])->save();
                if (!$writing) {
                    $run->mark('write', 'skipped', 'Nothing to write this week.');
                }

                return;
            case 'write':
                $c = SeoContent::active()->where('runId', $run->id)->where('status', SeoContent::WRITING)->orderBy('id')->first();
                if (!$c) {
                    $written = SeoContent::where('runId', $run->id)->whereIn('status', [SeoContent::WRITTEN, SeoContent::PUBLISHED, SeoContent::PLACED])->count();
                    $run->forceFill(['step' => 'place', 'written' => $written])->save();
                    $run->mark('write', 'done', $written . ' written (articles and answer pages).');

                    return;
                }
                $run->mark('write', 'running', 'Writing "' . ($c->title ?: $c->focusKeyword) . '"' . (($c->job['notes'] ?? null) ? ' (the research is done)' : '') . '.');
                self::write($c, $site, $ai);

                return;
            case 'place':
                if (SeoContent::active()->where('runId', $run->id)->where('status', SeoContent::WRITING)->exists()) {
                    $run->forceFill(['step' => 'write'])->save();   // an idea picked to be written meanwhile

                    return;
                }
                // (with the articles put in when they were picked)
                $picked = $run->batchId ? SeoContent::active()->where('runId', $run->id)->where('batchId', $run->batchId)->count() : 0;
                $n = GrowthPlacer::place($run, $site) + $picked;
                $run->mark('place', $n ? 'done' : 'skipped', $n ? $n . ' new thing' . ($n === 1 ? '' : 's') . ' in the action plan.' : 'Nothing new for the action plan.');
                $run->forceFill(['step' => 'done', 'status' => SeoGrowthRun::DONE, 'finishedAt' => Carbon::now()])->save();

                return;
        }
        $run->forceFill(['status' => SeoGrowthRun::DONE, 'finishedAt' => Carbon::now()])->save();
    }

    /** One writing step of one article; a failure is counted on the article, not on the run. */
    public static function write(SeoContent $c, SeoSite $site, SeoAi $ai): void
    {
        try {
            if ($c->format === 'anee' && ($c->job['writer'] ?? 'anee') === 'anee' && AneeWriter::linked()) {
                (new AneeWriter($site))->step($c);
            } else {
                (new ArticleWriter($site, $ai))->step($c);
            }
            self::retitle($c, $site);
        } catch (\Throwable $e) {
            $tries = (int) $c->tries + 1;
            $c->update(['tries' => $tries, 'error' => mb_substr($e->getMessage(), 0, 1000)] + ($tries >= self::TRIES ? ['status' => SeoContent::FAILED] : []));
            if ($tries < self::TRIES) {
                report($e);
            }
        }
    }

    /**
     * seo:grow: every idea no open week takes (one from before 2026-12-23, of a week that stopped) goes into the
     * action plan by itself, in its site's open content batch (the week's while it is open), where DS AXIS writes it.
     */
    public static function planWaiting(): int
    {
        $open = SeoGrowthRun::active()->whereIn('status', [SeoGrowthRun::QUEUED, SeoGrowthRun::RUNNING])->pluck('id')->all();
        $ideas = SeoContent::active()->where('status', SeoContent::IDEA)->whereNull('itemId')
            ->where(fn ($q) => $q->whereNull('runId')->orWhereNotIn('runId', $open ?: [0]))
            ->orderByDesc('priority')->orderByDesc('volume')->orderBy('id')->limit(100)->get();
        $n = 0;
        foreach ($ideas->groupBy('siteId') as $siteId => $group) {
            $site = SeoSite::active()->find((int) $siteId);
            if ($site) {
                $n += GrowthPlacer::toPlan($site, $group);
            }
        }

        return $n;
    }

    /**
     * seo:grow: the articles in the action plan that no open run writes (ideas from before, ones written again),
     * a step each. One whose thing was skipped or taken out of the plan is not written.
     */
    public static function writePlanned(float $until): int
    {
        $open = SeoGrowthRun::active()->whereIn('status', [SeoGrowthRun::QUEUED, SeoGrowthRun::RUNNING])->pluck('id')->all();
        $list = SeoContent::active()->where('status', SeoContent::WRITING)->whereNotNull('itemId')
            ->where(fn ($q) => $q->whereNull('runId')->orWhereNotIn('runId', $open ?: [0]))->orderBy('id')->limit(6)->get();
        $n = 0;
        foreach ($list as $c) {
            if (microtime(true) > $until) {
                break;
            }
            $item = SeoPlanItem::active()->find($c->itemId);
            if (!$item || $item->status !== SeoPlanItem::TODO) {
                $c->update(['status' => SeoContent::SKIPPED, 'error' => null]);   // skipped in the action plan
                continue;
            }
            $site = SeoSite::active()->find($c->siteId);
            if (!$site) {
                $c->update(['status' => SeoContent::FAILED, 'error' => 'The website is not in SEO Manager any more.']);
                continue;
            }
            $ai = new SeoAi(SeoSetting::for((int) $c->usersId));
            if (!$ai->ready()) {
                $why = 'Add your Claude API key in SEO Manager > Settings: Claude writes the articles.';
                if ($c->error !== $why) {
                    $c->update(['error' => $why]);
                }
                continue;
            }
            $c->format = $c->format ?: GrowthContext::format($site);
            self::write($c, $site, $ai);
            $n++;
        }

        return $n;
    }

    /** Written: its thing in the action plan takes the article's own title (it was put there with the idea's). */
    private static function retitle(SeoContent $c, SeoSite $site): void
    {
        if ($c->status !== SeoContent::WRITTEN || !$c->itemId) {
            return;
        }
        $item = SeoPlanItem::active()->find($c->itemId);
        $title = mb_substr(($c->kind === 'answer' ? 'New answer: ' : 'New article: ') . ($c->title ?: $c->focusKeyword), 0, 255);
        if ($item && $item->status === SeoPlanItem::TODO && $item->title !== $title) {
            $item->update(['title' => $title]);
        }
    }

    /** "Write again": the article from the start, with the admin's note for the writer. */
    public static function rewrite(SeoContent $c, ?string $note = null): void
    {
        if (in_array($c->status, [SeoContent::PUBLISHED, SeoContent::PLACED], true)) {
            throw new RuntimeException('It is on the website. Undo it first.');
        }
        $angle = trim((string) $c->angle);
        if ($note) {
            $angle = trim($angle . "\nThe owner asks: " . mb_substr(trim($note), 0, 800));
        }
        $c->update(['status' => SeoContent::WRITING, 'job' => null, 'page' => null, 'checks' => null, 'score' => null, 'tries' => 0, 'error' => null, 'angle' => mb_substr($angle, 0, 3000)]);
        $run = SeoGrowthRun::active()->find($c->runId);
        if ($run && !$run->open()) {
            $run->forceFill(['status' => SeoGrowthRun::RUNNING, 'step' => 'write', 'finishedAt' => null, 'error' => null])->save();
            $run->mark('write', 'running', 'Writing "' . ($c->title ?: $c->focusKeyword) . '" again.');
        }
    }

    // ------------------------------------------------------------------ the desktop app and the action plan

    /**
     * The things the desktop app leaves: the ones DS AXIS publishes itself (anee.io, TouristGuide.ph), and every
     * article DS AXIS has not written yet (it comes to the app once it is written, the whole of it).
     */
    public static function held(Collection $items): array
    {
        if (!self::ready() || $items->isEmpty()) {
            return [];
        }

        return SeoContent::active()->whereIn('itemId', $items->pluck('id'))
            ->where(fn ($q) => $q->whereIn('format', ['anee', 'tg'])->orWhereNotIn('status', [SeoContent::WRITTEN, SeoContent::PLACED]))
            ->pluck('itemId')->map(fn ($x) => (int) $x)->all();
    }

    /** The article the desktop app puts in a site's code, for its thing. */
    public static function package(SeoPlanItem $i): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $c = SeoContent::active()->where('itemId', $i->id)->where('format', 'article')->whereIn('status', [SeoContent::WRITTEN, SeoContent::PLACED])->first();
        if (!$c || empty($c->page['html'])) {
            return null;
        }
        $a = $c->page['article'] ?? [];

        return [
            'path' => $c->page['path'] ?? null, 'url' => $c->page['url'] ?? null, 'title' => $a['title'] ?? $c->title, 'metaTitle' => $a['metaTitle'] ?? null,
            'metaDescription' => $a['metaDescription'] ?? null, 'focusKeyword' => $c->focusKeyword, 'excerpt' => $a['excerpt'] ?? null, 'html' => $c->page['html'],
            'jsonld' => $c->page['jsonld'] ?? [], 'head' => $c->page['head'] ?? null, 'category' => $a['category'] ?? null, 'tags' => $a['tags'] ?? [],
            'pictures' => array_map(fn ($im) => ['shows' => $im['shows'] ?? '', 'alt' => $im['alt'] ?? '', 'title' => $im['title'] ?? '', 'caption' => $im['caption'] ?? '',
                'afterSection' => ($a['sections'][$im['after'] ?? 0]['heading'] ?? null)], $a['images'] ?? []),
        ];
    }

    /** The desktop app put a thing's article on the website. */
    public static function placed(SeoPlanItem $i): void
    {
        if (self::ready()) {
            SeoContent::active()->where('itemId', $i->id)->where('format', 'article')->where('status', SeoContent::WRITTEN)
                ->update(['status' => SeoContent::PLACED, 'target' => $i->resultUrl ? mb_substr($i->resultUrl, 0, 500) : null, 'publishedAt' => Carbon::now()]);
        }
    }

    /** A published article was taken down (Undo): it stays a draft on the website. */
    public static function undone(SeoPageChange $c): void
    {
        if (self::ready()) {
            SeoContent::active()->where('changeId', $c->id)->update(['status' => SeoContent::UNDONE]);   // not published again by itself: Write again makes a new one
        }
    }

    /**
     * [itemId => {id, status, format, kind, score, error}] for the action plan page, where each article is read
     * and acted on (2026-12-23: Read the article, Publish, Undo, Write again, Skip are there, not on Content growth).
     */
    public static function forItems(Collection $items): array
    {
        if (!self::ready() || $items->isEmpty()) {
            return [];
        }

        return SeoContent::active()->whereIn('itemId', $items->pluck('id'))->get(['id', 'itemId', 'status', 'format', 'kind', 'score', 'error'])
            ->mapWithKeys(fn ($c) => [(int) $c->itemId => ['id' => $c->id, 'status' => $c->status, 'format' => $c->format, 'kind' => $c->kind, 'score' => $c->score,
                'error' => $c->error ? mb_substr($c->error, 0, 300) : null]])->all();
    }

    /** Its thing in the action plan was skipped: the article is not written or published, and its keyword is not suggested again. */
    public static function itemSkipped(SeoPlanItem $i): void
    {
        if (!self::ready() || $i->writtenBy !== self::BY) {
            return;
        }
        foreach (SeoContent::active()->where('itemId', $i->id)->whereIn('status', [SeoContent::IDEA, SeoContent::WRITING, SeoContent::WRITTEN, SeoContent::FAILED, SeoContent::UNDONE])->get() as $c) {
            $c->update(['status' => SeoContent::SKIPPED]);
            SeoGrowthKeyword::where('contentId', $c->id)->update(['status' => SeoGrowthKeyword::OFF, 'why' => 'You skipped its article.']);
        }
    }

    /** Its thing is to do again: a skipped article comes back (written already: to read again; else DS AXIS writes it). */
    public static function itemReopened(SeoPlanItem $i): void
    {
        if (!self::ready() || $i->writtenBy !== self::BY) {
            return;
        }
        foreach (SeoContent::active()->where('itemId', $i->id)->where('status', SeoContent::SKIPPED)->get() as $c) {
            $c->update(['status' => $c->page ? SeoContent::WRITTEN : SeoContent::WRITING, 'error' => null, 'tries' => 0]);
            SeoGrowthKeyword::where('contentId', $c->id)->where('status', SeoGrowthKeyword::OFF)->update(['status' => SeoGrowthKeyword::USED, 'why' => null]);
        }
    }
}
