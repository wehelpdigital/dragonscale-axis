<?php

namespace App\Modules\SeoManager\Services;

use App\Modules\SeoManager\Models\SeoAccountChange;
use App\Modules\SeoManager\Models\SeoContent;
use App\Modules\SeoManager\Models\SeoGrowthRun;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Desktop\Content\AneePages;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Desktop\Schedule;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use App\Modules\SeoManager\Services\Growth\Growth;
use App\Modules\SeoManager\Services\Plans\PlanResults;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Support\GoogleAuth;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * The dashboard's "What DS AXIS does by itself" (2026-12-23, the autopilot): every job SEO Manager runs on its
 * own, when it last ran and runs next, what it did this week, and what stops it (a key not saved, the desktop
 * app not seen), with the button that puts it right. Read-only; never throws (it is on the dashboard).
 */
final class Autopilot
{
    const STALE_APP_DAYS = 4;   // the desktop app not seen this long: its fixing has stopped

    /** @return array{jobs: array, needs: int} */
    public static function status(int $userId): array
    {
        try {
            $jobs = self::jobs($userId);
        } catch (\Throwable $e) {
            report($e);
            $jobs = [];
        }

        return ['jobs' => $jobs, 'needs' => count(array_filter($jobs, fn ($j) => $j['state'] === 'needs'))];
    }

    private static function jobs(int $userId): array
    {
        $s = SeoSetting::for($userId);
        $sites = SeoSite::active()->forUser($userId)->get();
        $ids = $sites->pluck('id')->all();
        $week = Carbon::now()->subDays(7);
        $when = fn ($d) => $d ? Carbon::parse($d)->timezone('Asia/Manila')->format('D j M, H:i') : null;
        $settings = route('seo.settings');
        $google = (bool) GoogleAuth::credentials($s)[0];
        $ai = (new SeoAi($s))->ready();
        $ub = $s->ub() !== null;
        $out = [];
        $job = function (string $key, string $icon, string $name, string $what, string $state, ?string $last, ?string $next, ?string $note = null, ?array $fix = null) use (&$out) {
            $out[] = compact('key', 'icon', 'name', 'what', 'state', 'last', 'next', 'note', 'fix');
        };

        if (!$ai) {
            $job('ai', 'bx-bot', 'Claude', 'Thinks for every job below: the plans, the articles, the titles.', 'needs', null, null,
                'No Claude key: the plans, articles and new titles wait.', ['label' => 'Add the key', 'url' => $settings . '#ai']);
        }

        // the morning check of every site
        $lastRun = $ids ? SeoRun::whereIn('siteId', $ids)->where('status', SeoRun::DONE)->max('finishedAt') : null;
        $job('check', 'bx-search-alt', 'Checks every website', 'Reads the pages, Search Console and Analytics, and finds the problems.',
            !$s->dailyAnalyze ? 'off' : (!$google ? 'needs' : 'on'), $when($lastRun), $s->dailyAnalyze ? $when(self::nextAt('05:30')) : null,
            !$google ? 'No Google key: only the pages are read, not Search Console or Analytics.' : null, !$google ? ['label' => 'Add the Google key', 'url' => $settings] : null);

        // Ubersuggest research
        if (Schema::hasTable('seo_research')) {
            $last = $ids ? SeoResearch::active()->whereIn('siteId', $ids)->where('status', SeoResearch::DONE)->max('created_at') : null;
            $job('research', 'bx-bulb', 'Ubersuggest research', 'Competitors, missing keywords and ideas, read by the AI.',
                !$s->autoResearch ? 'off' : (!$ub ? 'needs' : 'on'), $when($last),
                $s->autoResearch && $ub ? ($last ? $when(Carbon::parse($last)->addDays($s->researchEvery())->max(Carbon::now())) : 'now') : null,
                !$ub ? 'Ubersuggest is not connected.' : 'Every ' . $s->researchEvery() . ' days.', !$ub ? ['label' => 'Connect Ubersuggest', 'url' => $settings] : null);
        }

        // the action plan, written by itself
        if (Plans::installed()) {
            $days = $s->analyzeDays();
            $time = $s->analyzeTime();
            $job('plan', 'bx-task', 'Action plan', 'All of it read together and written as one batch of things to do, task group by task group.',
                $s->autoAnalyze ? 'on' : 'off', $when($s->lastAutoAnalyzeAt), $s->autoAnalyze ? Schedule::when(Schedule::next($days, $time)) : null,
                Schedule::label($days, $time) . ($s->readyNew ? '; each new batch is ready for the desktop app at once.' : '; new batches wait for you to switch them "Ready to be fixed".'),
                $s->readyNew ? null : ['label' => 'Let them be ready by themselves', 'url' => $settings . '#app']);
        }

        // titles and descriptions on the pages DS AXIS keeps
        if (AutoApprove::ready() && $sites->contains(fn ($x) => Fixer::for($x) !== null)) {
            $n = AutoApprove::since($ids, $week);
            $job('titles', 'bx-text', 'Titles and descriptions', 'The AI\'s new titles and descriptions put on the pages DS AXIS keeps (TouristGuide.ph, anee.io), with Undo.',
                $s->autoApprove ? 'on' : 'off', $n ? $n . ' page' . ($n === 1 ? '' : 's') . ' this week' : 'none this week', $s->autoApprove ? 'every minute, at most 10 a site a day' : null);
        }

        // pictures and files that do not load: asked for in every check; mended by DS AXIS on anee.io's pages
        if (PictureMend::ready() && $sites->contains(fn ($x) => AneePages::owns($x))) {
            $n = PictureMend::since($ids, $week);
            $job('pictures', 'bx-image-alt', 'Pictures that do not load', 'Every check asks for each picture, style file, script and font of the pages. On anee.io\'s pages DS AXIS mends a broken picture by itself (where the same picture loads, or off the page when it is gone), with Undo; the rest go into the action plan.',
                $s->autoApprove ? 'on' : 'off', $n ? $n . ' page change' . ($n === 1 ? '' : 's') . ' this week' : 'none this week', $s->autoApprove ? 'every minute, after a check finds one' : null);
        }

        // anee.io's posts made to lead to anee.io (Growth\AneeRefit)
        if ($r = \App\Modules\SeoManager\Services\Growth\AneeRefit::summary($userId)) {
            $per = $s->growth()['refits'];
            $job('refit', 'bx-rocket', 'anee.io\'s posts lead to anee.io', 'Each post of the blog and the Farmers\' questions read by Claude; one that gives a ready amount, rate, product or schedule, or does not name the anee.io tool with a call to action, is rewritten by anee.io\'s writer, with Undo.',
                !$per ? 'off' : (!$ai ? 'needs' : 'on'), $r['week'] ? $r['week'] . ' post' . ($r['week'] === 1 ? '' : 's') . ' rewritten this week' : ($r['lastAt'] ? 'read ' . $when($r['lastAt']) : 'none yet'),
                $per ? ($r['read'] < $r['posts'] || $r['waiting'] ? 'every minute, up to ' . $per . ' a day' : 'as new posts go up') : null,
                $r['read'] . ' of ' . $r['posts'] . ' posts read: ' . $r['ok'] . ' led there already, ' . $r['done'] . ' rewritten' . ($r['waiting'] ? ', ' . $r['waiting'] . ' waiting' : '') . '.',
                ['label' => 'Content growth', 'url' => route('seo.growth')]);
        }

        // Google Analytics settings and tracked keywords
        if (Schema::hasTable('seo_account_changes')) {
            $n = SeoAccountChange::whereIn('siteId', $ids ?: [0])->whereNull('undoneAt')->where('appliedAt', '>=', $week)->count();
            $job('accounts', 'bx-cog', 'Google Analytics and tracked keywords', 'Key events, data retention, tracked keywords, robot visits left out: done in the accounts, with Undo.',
                'on', $n ? $n . ' change' . ($n === 1 ? '' : 's') . ' this week' : 'none this week', 'as the action plan asks');
        }

        // the desktop app
        if (DesktopApp::ready()) {
            $app = $s->appStatus();
            $sched = DesktopApp::schedule($s);
            $seen = $s->appSeenAt;
            $stale = $app['paired'] && (!$seen || $seen->lt(Carbon::now()->subDays(self::STALE_APP_DAYS)));
            $job('app', 'bx-desktop', 'Desktop app', 'Fixes the batches that are ready in each website\'s code (and anee.io\'s page texts) with Claude Code, and pushes.',
                !$s->autoFix ? 'off' : (!$app['paired'] || $stale ? 'needs' : 'on'),
                $sched['last']['startedAt'] ?? null, $s->autoFix ? $sched['next'] : null,
                !$app['paired'] ? 'Not set up on a computer yet.' : ($stale ? 'Not seen since ' . ($app['seenAt'] ?: 'it was set up') . ': is the computer on and the app running?' : DesktopApp::readyCount($userId) . ' batch(es) ready.'
                    . ($sched['whenReady'] ? ' A batch is also fixed within about 10 minutes of being ready.' : '')),
                !$app['paired'] || $stale ? ['label' => 'Desktop app', 'url' => $settings . '#app'] : null);
        }

        // content growth
        if (Growth::ready()) {
            $g = $s->growth();
            $last = $ids ? SeoGrowthRun::active()->whereIn('siteId', $ids)->where('status', SeoGrowthRun::DONE)->max('finishedAt') : null;
            $month = $ids ? SeoContent::active()->whereIn('siteId', $ids)->whereIn('status', [SeoContent::PUBLISHED, SeoContent::PLACED])->where('updated_at', '>=', Carbon::now()->subDays(30))->count() : 0;
            $on = $g['on'] && $g['articles'] > 0 && $sites->contains(fn ($x) => (bool) $x->growthOn);
            $due = Growth::dueAt($g);
            $job('growth', 'bx-trending-up', 'New articles every week', 'Keyword research in rounds, what people ask, then ' . $g['articles'] . ' article(s) and ' . $g['answers'] . ' answer page(s) a website, each a thing in the action plan from the start and written there by DS AXIS, to Yoast\'s rules and for AI answers; questions that belong on a page the site has get a section of answers there.',
                !$on ? 'off' : (!$ub ? 'needs' : 'on'), $when($last), $on ? $when($due->lt(Carbon::now('Asia/Manila')) ? $due->copy()->addWeek() : $due) : null,
                !$ub ? 'Ubersuggest is not connected: the keyword research waits.' : $month . ' article(s) went up in the last 30 days.', !$ub ? ['label' => 'Connect Ubersuggest', 'url' => $settings] : ['label' => 'Content growth', 'url' => route('seo.growth')]);
        }

        // is it on Google?
        if (IndexWatch::ready()) {
            $c = IndexWatch::counts($ids);
            $job('index', 'bx-check-shield', 'On Google?', 'Asks Google about every page DS AXIS put up and the busiest pages; one Google does not have becomes a thing in the action plan.',
                !$google ? 'needs' : 'on', $when($c['last']), $google ? 'every few days' : null,
                $c['watched'] ? $c['indexed'] . ' of ' . $c['watched'] . ' on Google' . ($c['not'] ? ', ' . $c['not'] . ' not yet' : '') . '.' : 'Nothing to ask about yet.',
                !$google ? ['label' => 'Add the Google key', 'url' => $settings] : null);
        }

        // what was marked done, looked at again on the live website
        if (Plans::installed()) {
            $n = SeoPlanItem::active()->whereIn('siteId', $ids ?: [0])->where('checkedAt', '>=', $week)->count();
            $job('looks', 'bx-revision', 'Done things looked at again', 'Everything marked done is looked at on the live website, again and again; what is not there goes back to the plan.',
                'on', $n ? $n . ' look' . ($n === 1 ? '' : 's') . ' this week' : 'none this week', 'every minute, when one is due');
        }

        // a finished batch moves to Archived by itself (2026-12-24)
        if (Plans::installed()) {
            $mine = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::DONE)->whereIn('doneBy', [PlanResults::ARCHIVER, \App\Modules\SeoManager\Services\Desktop\DesktopApp::WHO]);
            $n = (clone $mine)->where('doneAt', '>=', $week)->count();
            $job('archive', 'bx-archive-in', 'Finished batches archived', 'A batch whose things are all done (or skipped) is marked done and moves to Archived in the action plan by itself within a minute, also one the desktop app fixes; a thing put back on the list brings it back. Reports > Batches records what changed after it.',
                'on', $when((clone $mine)->max('doneAt')), 'every minute, when one is finished', $n ? $n . ' archived this week.' : 'None this week.', ['label' => 'Action plan', 'url' => route('seo.plans')]);
        }

        return $out;
    }

    /** The next time a daily job at HH:MM (Manila) runs. */
    private static function nextAt(string $time): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', $time));
        $t = Carbon::now('Asia/Manila')->setTime($h, $m);

        return $t->lt(Carbon::now('Asia/Manila')) ? $t->addDay() : $t;
    }
}
