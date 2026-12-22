<?php

namespace App\Modules\SeoManager\Services\Plans;

use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\PageSpeed;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbResearch;
use App\Modules\SeoManager\Support\SeoExport;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The action plan of a company: everything SEO Manager knows about its websites, read together
 * and written as things to do. One analysis is one batch, its things in task groups (TaskGroups).
 *
 * start() first freshens what is old (a full check of a site not checked for a day, an
 * Ubersuggest research when one is due); tick() waits for those; analyze() then takes the
 * company site by site: PlanDrafts lists every thing to do by rules, Claude reads that list with
 * all the numbers (page checks, Search Console, Analytics, goals, visitor behaviour, tracked
 * keywords, Ubersuggest, speed) and merges, rewords, orders and adds to it. Anything Claude does
 * not mention stays in as the rules wrote it, and serious problems cannot be dropped. finalize()
 * makes the batch of it: group after group, the best first in each. A batch the admin has started
 * stays, and the new one holds only what is not in it; one nobody started is replaced. What is
 * found between two analyses goes into the newest open batch by itself (PlanIntake).
 */
final class PlanMaker
{
    const FRESH_HOURS = 24;       // a site checked longer ago is checked again first
    const WAIT_MINUTES = 90;      // then the plan is written with what is there
    const MAX_DRAFTS = 70;        // sent to Claude per site (the best ones; the rest stay as written)
    const MAX_ITEMS = 35;         // Claude may write this many per site
    const AI_TOKENS = 24000;
    const AI_TIMEOUT = 280;
    const PASS_SECONDS = 400;     // no new site is begun after this long; the next pass goes on
    const REMEMBER_DAYS = 60;     // something done and not seen missing is not planned again for this long

    /** The checks Claude may ask for on a thing it writes ('' = what the drafts say). */
    const AI_CHECKS = ['', 'title_has', 'h1_has', 'text_has', 'page_changed', 'new_page', 'none'];

    // ------------------------------------------------------------------ start / move on

    /** Start the analysis of a company (or return the one already running). */
    public static function start(int $userId, string $businessKey): SeoPlan
    {
        $open = self::running($userId, $businessKey);
        if ($open) {
            return $open;
        }
        $sites = self::sites($userId, $businessKey);
        $s = SeoSetting::for($userId);
        $waits = [];
        foreach ($sites as $site) {
            $w = ['run' => null, 'research' => null];
            $last = SeoRun::where('siteId', $site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
            $pending = SeoRun::where('siteId', $site->id)->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->exists();
            if ($pending || !$last || !$last->finishedAt || $last->finishedAt->lt(Carbon::now()->subHours(self::FRESH_HOURS))) {
                $w['run'] = Analyzer::queue($site, 'plan')->id;
            }
            if (Schema::hasTable('seo_research')) {
                $busy = SeoResearch::active()->where('siteId', $site->id)->whereIn('status', [SeoResearch::COLLECTING, SeoResearch::ANALYZING])->orderByDesc('id')->first();
                $done = SeoResearch::active()->where('siteId', $site->id)->where('status', SeoResearch::DONE)->orderByDesc('id')->first();
                if ($busy) {
                    $w['research'] = $busy->id;
                } elseif ($s->ub() && (!$done || $done->created_at->lt(Carbon::now()->subDays($s->researchEvery())))) {
                    $w['research'] = UbResearch::start($site, 'auto')->id;
                }
            }
            $waits[$site->id] = $w;
        }
        $plan = SeoPlan::create([
            'usersId' => $userId, 'businessKey' => $businessKey, 'status' => SeoPlan::COLLECTING,
            'siteIds' => $sites->pluck('id')->map(fn ($v) => (int) $v)->values()->all(),
            'waits' => $waits, 'work' => [], 'stats' => [], 'delete_status' => 'active',
        ]);

        return self::tick($plan);
    }

    public static function running(int $userId, string $businessKey): ?SeoPlan
    {
        return SeoPlan::active()->forUser($userId)->where('businessKey', $businessKey)->whereIn('status', [SeoPlan::COLLECTING, SeoPlan::ANALYZING])->orderByDesc('id')->first();
    }

    public static function sites(int $userId, string $businessKey): Collection
    {
        return SeoSite::active()->forUser($userId)->where('businessKey', $businessKey)->orderBy('id')->get();
    }

    /** Everything it waited for has come (or has taken too long): on to the writing. */
    public static function tick(SeoPlan $plan, bool $now = false): SeoPlan
    {
        if ($plan->status !== SeoPlan::COLLECTING) {
            return $plan;
        }
        $late = $now || ($plan->created_at && $plan->created_at->lt(Carbon::now()->subMinutes(self::WAIT_MINUTES)));
        if ($late || !array_filter(self::waiting($plan), fn ($w) => $w['busy'])) {
            SeoPlan::where('id', $plan->id)->where('status', SeoPlan::COLLECTING)
                ->update(['status' => SeoPlan::ANALYZING, 'collectedAt' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $plan->refresh();
        }

        return $plan;
    }

    /** What the plan waits for, in words: [siteId, kind (check | research), label, busy, note]. */
    public static function waiting(SeoPlan $plan): array
    {
        $waits = $plan->waits ?: [];
        $runs = SeoRun::whereIn('id', array_filter(array_column($waits, 'run')) ?: [0])->get()->keyBy('id');
        $res = Schema::hasTable('seo_research') ? SeoResearch::whereIn('id', array_filter(array_column($waits, 'research')) ?: [0])->get()->keyBy('id') : collect();
        $names = SeoSite::whereIn('id', array_keys($waits) ?: [0])->pluck('name', 'id');
        $out = [];
        foreach ($waits as $sid => $w) {
            $name = $names[$sid] ?? 'a site';
            if ($r = $runs[$w['run'] ?? 0] ?? null) {
                $busy = in_array($r->status, [SeoRun::QUEUED, SeoRun::RUNNING], true);
                $out[] = ['siteId' => (int) $sid, 'kind' => 'check', 'label' => 'Check of ' . $name, 'busy' => $busy,
                    'note' => $busy ? ($r->status === SeoRun::QUEUED ? 'waiting for its turn' : 'reading the pages and the numbers') : ($r->status === SeoRun::DONE ? 'done' : 'did not finish, the numbers from before are used')];
            }
            if ($r = $res[$w['research'] ?? 0] ?? null) {
                $busy = in_array($r->status, [SeoResearch::COLLECTING, SeoResearch::ANALYZING], true);
                $out[] = ['siteId' => (int) $sid, 'kind' => 'research', 'label' => 'Ubersuggest research of ' . $name, 'busy' => $busy,
                    'note' => $busy ? ($r->status === SeoResearch::COLLECTING ? 'asking Ubersuggest' : 'reading the answers') : ($r->status === SeoResearch::DONE ? 'done' : 'did not answer, the last one is used')];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ the analysis

    /**
     * Write the plan, one site after the other. Only one worker gets it; a site finished earlier is
     * kept (work), so a pass cut off goes on where it stopped. Returns whether it did something.
     */
    public static function analyze(SeoPlan $plan): bool
    {
        $lock = Cache::lock('seo-plan-' . $plan->id, 900);
        if (!$lock->get()) {
            return false;
        }
        $start = microtime(true);
        try {
            $plan->refresh();
            if ($plan->status !== SeoPlan::ANALYZING || $plan->delete_status !== 'active') {
                return false;
            }
            @set_time_limit(0);
            $sites = SeoSite::active()->whereIn('id', $plan->siteIds ?: [0])->orderBy('id')->get();
            if ($sites->isEmpty()) {
                $plan->update(['status' => SeoPlan::FAILED, 'error' => 'This company has no website in SEO Manager any more.', 'finishedAt' => Carbon::now()]);

                return true;
            }
            $work = $plan->work ?: [];
            foreach ($sites as $n => $site) {
                if (isset($work[$site->id])) {
                    continue;
                }
                if ($work && microtime(true) - $start > self::PASS_SECONDS) {
                    return true;   // the next pass goes on
                }
                $work[$site->id] = self::site($plan, $site, $n === 0);
                $plan->update(['work' => $work]);
            }
            self::finalize($plan, $sites, $work);

            return true;
        } catch (\Throwable $e) {
            Log::error('SEO action plan failed', ['plan' => $plan->id, 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            $plan->update(['status' => SeoPlan::FAILED, 'error' => mb_substr('The plan could not be made: ' . $e->getMessage(), 0, 500), 'finishedAt' => Carbon::now()]);

            return true;
        } finally {
            $lock->release();
        }
    }

    /** One site: the data, the rules' list, then Claude's reading of both. */
    private static function site(SeoPlan $plan, SeoSite $site, bool $first): array
    {
        $settings = SeoSetting::for((int) $plan->usersId);
        $data = PlanDrafts::data($site, $settings);
        $known = self::known($plan, $site);
        $drafts = PlanDrafts::drafts($site, $data, $known['skip'], $first);
        $note = PlanNotes::carried([(int) $site->id]);
        $drafts = array_map(fn ($x) => $x + ['ownerNote' => $note((int) $site->id, $x['title'], $x['issueIds'], array_filter([$x['key']]))], $drafts);
        $ai = new SeoAi($settings);
        $out = null;
        $error = null;
        if ($ai->ready() && ($drafts || $data['run'])) {
            try {
                $out = self::merge($site, $drafts, $ai->json(self::system(), self::prompt($site, $data, $drafts, $known), self::schema(), self::AI_TOKENS, null, self::AI_TIMEOUT));
            } catch (\Throwable $e) {
                $error = $e->getMessage();
                Log::warning('SEO action plan AI failed', ['plan' => $plan->id, 'site' => $site->id, 'error' => $error]);
            }
        }

        return ($out ?: ['summary' => self::plainSummary($site, $data, $drafts), 'findings' => [], 'items' => array_map([self::class, 'asItem'], $drafts), 'left' => []]) + [
            'sources' => $data['sources'],
            'ai' => $out ? 'Claude (' . $ai->model() . ')' : null,
            'aiError' => $error,
            'problems' => $data['issues']->count(),
            'seen' => $data['issues']->pluck('id')->all(),
        ];
    }

    /**
     * What is in this site's batches already: [skip => PlanDrafts::drafts()'s $skip, planned => titles
     * of what is under way, done => what was done and what came of it, left => Claude's own ideas that
     * were still to do when their batch was marked done]. Everything else still to do in a done batch
     * is found again by the rules.
     */
    private static function known(SeoPlan $plan, SeoSite $site): array
    {
        $items = SeoPlanItem::where('siteId', $site->id)->where('usersId', $plan->usersId)->orderByDesc('id')->limit(600)->get();
        $batches = SeoPlanBatch::whereIn('id', $items->pluck('batchId')->unique())->get()->keyBy('id');
        $skip = ['issues' => [], 'keys' => []];
        $planned = PlanNotes::ideas((int) $plan->usersId, [(int) $site->id])->pluck('title')->all();   // finalize() keeps these as they are
        $done = [];
        $left = [];
        $keep = function (SeoPlanItem $i) use (&$skip) {
            array_push($skip['issues'], ...array_map('intval', $i->issueIds ?: []));
            array_push($skip['keys'], ...((array) ($i->checkRule['keys'] ?? [])));
        };
        foreach ($items as $i) {
            $b = $batches[$i->batchId] ?? null;
            $live = $i->delete_status === 'active' && $b && $b->delete_status === 'active';
            if ($i->status === SeoPlanItem::SKIPPED) {
                $keep($i);   // the admin said no: also when its batch was replaced since
                continue;
            }
            if (!$live) {
                continue;
            }
            $missing = in_array($i->checkState, [SeoPlanItem::MISSING, SeoPlanItem::BACK], true);
            if ($i->status === SeoPlanItem::DONE) {
                if (count($done) < 25) {
                    $done[] = array_filter(['did' => $i->title, 'page' => $i->url ? Analyzer::pathOf($i->url) : null, 'on' => optional($i->doneAt)->timezone('Asia/Manila')?->format('Y-m-d'),
                        'seenOnTheSite' => [SeoPlanItem::OK => 'yes', SeoPlanItem::CHANGED => 'the page changed', SeoPlanItem::MISSING => 'no, not there', SeoPlanItem::BACK => 'it was, then it came back'][$i->checkState] ?? null]);
                }
                $recent = $i->doneAt && $i->doneAt->gt(Carbon::now()->subDays(self::REMEMBER_DAYS));
                if (($b->status === SeoPlanBatch::OPEN && !self::replaceable($b)) || ($recent && !$missing)) {
                    $keep($i);
                }
                continue;
            }
            if ($b->status === SeoPlanBatch::OPEN && !self::replaceable($b)) {
                $keep($i);
                $planned[] = $i->title;
            } elseif ($b->status === SeoPlanBatch::DONE && !$i->issueIds && empty($i->checkRule['keys']) && $b->doneAt && $b->doneAt->gt(Carbon::now()->subDays(self::REMEMBER_DAYS))) {
                $left[] = $i->title;
            }
        }
        $skip['issues'] = array_values(array_unique($skip['issues']));
        $skip['keys'] = array_values(array_unique($skip['keys']));

        return ['skip' => $skip, 'planned' => array_slice($planned, 0, 40), 'done' => $done,
            'left' => array_slice(array_values(array_diff(array_unique($left), $planned, array_column($done, 'did'))), 0, 15)];
    }

    /** What the open batches of a company hold (but $not): what is in one of them is not put in another. */
    private static function held(int $userId, string $businessKey, int $not = 0): array
    {
        $out = ['issues' => [], 'keys' => [], 'titles' => [], 'pages' => []];
        $open = SeoPlanBatch::active()->forUser($userId)->where('businessKey', $businessKey)->where('status', SeoPlanBatch::OPEN)->where('id', '!=', $not)->pluck('id');
        foreach (SeoPlanItem::active()->whereIn('batchId', $open)->get(['siteId', 'title', 'url', 'issueIds', 'checkRule']) as $i) {
            $out['issues'] += array_fill_keys(array_map('intval', $i->issueIds ?: []), true);
            $out['keys'] += array_fill_keys(array_map(fn ($k) => $i->siteId . '|' . $k, (array) ($i->checkRule['keys'] ?? [])), true);
            $out['titles'][$i->siteId . '|' . mb_strtolower((string) $i->title)] = true;
            $out['pages'][$i->siteId . '|' . mb_strtolower((string) $i->title) . '|' . $i->url] = true;
        }

        return $out;
    }

    private static function isHeld(array $held, int $siteId, string $title, array $issueIds, array $keys): bool
    {
        if ($issueIds) {
            return !array_diff_key(array_flip($issueIds), $held['issues']);
        }
        if ($keys) {
            return !array_diff_key(array_flip(array_map(fn ($k) => $siteId . '|' . $k, $keys)), $held['keys']);
        }

        return isset($held['titles'][$siteId . '|' . mb_strtolower($title)]);
    }

    /** A done batch opened again: what a newer open batch has too leaves it. Returns how many things. */
    public static function dropHeld(SeoPlanBatch $b): int
    {
        $held = self::held((int) $b->usersId, $b->businessKey, (int) $b->id);
        $out = SeoPlanItem::active()->where('batchId', $b->id)->where('status', SeoPlanItem::TODO)->get()
            ->filter(fn (SeoPlanItem $i) => self::isHeld($held, (int) $i->siteId, (string) $i->title, $i->issueIds ?: [], (array) ($i->checkRule['keys'] ?? [])));
        SeoPlanItem::whereIn('id', $out->pluck('id')->all() ?: [0])->update(['delete_status' => 'deleted', 'updated_at' => Carbon::now()]);

        return $out->count();
    }

    /** An open batch nobody began is replaced by the new plan's. */
    public static function replaceable(SeoPlanBatch $b): bool
    {
        // switched ready to be fixed: the desktop app works on it, so it stays; made by the admin (PlanOwn): theirs
        return $b->status === SeoPlanBatch::OPEN && !$b->startedAt && !$b->readyToFix && $b->madeBy === null;
    }

    // ------------------------------------------------------------------ Claude

    const SYSTEM = <<<'TXT'
You are the senior SEO consultant of a small Philippine company. You get everything its SEO tools know about one of its websites: the page checks, Search Console, Google Analytics, its goals (sign-ups, inquiries, sales), how visitors behave, the tracked keywords, the Ubersuggest research and the speed on phones. You also get "drafts": every single thing that needs doing, found by rules. Read all of it together and write the to-do list the owner will work through, best first.

How to write the list:
- Connect the data. The best items come from two or more sources agreeing: a page many people see on Google but few click, a page that gets visits but no sign-ups, a keyword competitors win while the site has a weak page for it. Say the numbers.
- Merge drafts that are one job (the title, description and heading of one page; the same fix on many pages in the template) into one item and put every draft's ref in "refs". Reword the rest so a person who is not an SEO expert knows exactly what to change, where, and with which words. When a title, heading or description has to be written, write it.
- group: the kind of work, so the owner can do one kind in one go. One of:
{groups}
  An item that merges drafts of several groups goes where its main work is. Keep the drafts' group unless another one is clearly right.
- You may add items no draft has (refs empty) when the data clearly shows them. Never repeat what is in "alreadyPlanned" or "alreadyDone". "notDoneYet" are ideas of an earlier plan the owner did not get to: write them again when they still make sense.
- whatEarlierWorkDid: what the changes made before did on Google (each changed page's clicks and place before and after, and the numbers after each earlier batch). Do more of the kinds of change that made pages better. For a page a change did not help, try another way and say so in why; never write the same change for it again.
- Order by what brings the most visitors and goals for the least work. Things that stop the site from being found or used come first.
- A draft you do not mention stays in the plan as it is written, after yours. Drop one (in "drop", with why) only when it would not help this site or another item covers it fully.
- ownerNote on a draft is the owner's own instruction for it: follow it in what you write for it, also where it goes against this guidance, and never drop that draft. Do not repeat the note, the owner sees it beside the item.
- title: what to do, starting with a verb, under 90 characters. what: the exact change, step by step, short. why: one or two sentences with the numbers it is based on.
- page: the page's full address, or a path like /about, when the item is about one page; else empty. keyword: the one search it aims at; else empty.
- check says how a program can see on the website that it was done; only for items without refs, or when it is clearer than the drafts' own check:
  title_has / h1_has / text_has (checkValue = the words that will be in the page title / main heading / text of "page"), new_page (checkValue = the search the new page is for), page_changed (the page will be different), none (nothing on the website shows it). Leave check empty to use the drafts' check.
- findings: 2 to 5 things the data shows when read together that no single report says. Each with its numbers.
- summary: three or four sentences for the owner: how the site stands, what holds it back most, what this plan will do about it.

Rules: plain, easy English, no jargon (explain an SEO word in a few words when it is needed). Use only numbers, pages, keywords and sites that are in the data; never invent any. Nothing that breaks Google's rules (no bought links, hidden text, fake reviews). At most 35 items.
TXT;

    private static function system(): string
    {
        return str_replace('{groups}', implode("\n", array_map(fn ($g) => '  ' . $g['key'] . ': ' . $g['name'] . '. ' . $g['hint'] . '.', TaskGroups::brief())), self::SYSTEM);
    }

    private static function schema(): array
    {
        $s = ['type' => 'string'];
        $obj = fn (array $props) => ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
        $list = fn (array $props) => ['type' => 'array', 'items' => $obj($props)];

        return $obj([
            'summary' => $s,
            'findings' => $list(['title' => $s, 'text' => $s]),
            'items' => $list([
                'refs' => ['type' => 'array', 'items' => $s],
                'title' => $s, 'what' => $s, 'why' => $s,
                'area' => ['type' => 'string', 'enum' => SeoPlanItem::AREAS],
                'group' => ['type' => 'string', 'enum' => array_keys(TaskGroups::ALL)],
                'page' => $s, 'keyword' => $s,
                'impact' => ['type' => 'string', 'enum' => array_keys(SeoPlanItem::IMPACT)],
                'effort' => ['type' => 'string', 'enum' => array_keys(SeoPlanItem::EFFORT)],
                'check' => ['type' => 'string', 'enum' => self::AI_CHECKS], 'checkValue' => $s,
            ]),
            'drop' => $list(['ref' => $s, 'why' => $s]),
        ]);
    }

    /** All the data, in one JSON. */
    private static function prompt(SeoSite $site, array $d, array $drafts, array $known): string
    {
        $cut = fn ($v, int $n = 400) => mb_strlen((string) $v) > $n ? mb_substr((string) $v, 0, $n) . '…' : (string) $v;
        $pct = fn ($v) => $v !== null ? round((float) $v * 100) . '%' : null;
        $run = $d['run'];
        $gsc = $d['gsc'];
        $ga = $d['ga'];
        $goals = $d['goals'] ?: [];
        $g = (array) ($goals['ga'] ?? []);
        $bh = (array) ($goals['behaviour'] ?? []);
        $r = (array) ($d['research']->report ?? []);
        $issues = $d['issues']->keyBy('id');
        $clean = fn (array $a) => array_filter($a, fn ($v) => $v !== null && $v !== [] && $v !== '');

        $in = [
            'site' => ['name' => $site->name, 'url' => $site->url, 'business' => $site->business()['name'] ?? $site->businessKey, 'country' => 'Philippines', 'today' => Carbon::now('Asia/Manila')->toDateString()],
            'dataWeHave' => array_map(fn ($s) => $s['label'] . ': ' . ($s['ok'] ? 'yes, ' : 'NO, ') . $s['note'], $d['sources']),
            'lastCheck' => $run ? $clean([
                'on' => optional($run->finishedAt)->timezone('Asia/Manila')?->format('Y-m-d'), 'score' => $run->score, 'summary' => $cut($run->summary, 1200),
                'openProblems' => $d['stats']['bySeverity'] ?? null,
                'technicalHealth' => array_map(fn ($h) => $h['label'] . ': ' . $h['state'] . ' (' . $h['note'] . ')', array_filter((array) ($d['stats']['health'] ?? []), fn ($h) => ($h['state'] ?? '') !== 'pass')),
            ]) : 'the site was never checked',
            'searchConsole28Days' => $gsc ? $clean([
                'clicks' => $gsc['clicks'] ?? null, 'clicksThe28DaysBefore' => $gsc['clicksBefore'] ?? null, 'timesSeen' => $gsc['impressions'] ?? null, 'timesSeenBefore' => $gsc['impressionsBefore'] ?? null,
                'topSearches' => array_map(fn ($q) => array_intersect_key((array) $q, array_flip(['query', 'clicks', 'impressions', 'position'])), array_slice((array) ($gsc['topQueries'] ?? []), 0, 25)),
                'topPages' => array_map(fn ($q) => array_intersect_key((array) $q, array_flip(['page', 'clicks', 'impressions', 'ctr', 'position'])), array_slice((array) ($gsc['topPages'] ?? []), 0, 20)),
            ]) : 'not connected',
            'analytics28Days' => $ga ? $clean([
                'visits' => $ga['sessions'] ?? null,
                'landingPages' => array_slice((array) ($ga['landing'] ?? []), 0, 20), 'channels' => array_slice((array) ($ga['channels'] ?? []), 0, 8),
            ]) : 'not connected',
            'searchesAndWhatTheirVisitorsDo' => array_map(fn ($x) => $clean(['search' => $x['query'] ?? null, 'page' => isset($x['page']) ? Analyzer::pathOf($x['page']) : null, 'clicks' => $x['clicks'] ?? null,
                'stay' => $pct($x['engagementRate'] ?? null), 'goalsReached' => $x['keyEvents'] ?? null]), array_slice($d['relations'], 0, 25)),
            'goals' => ($g['status'] ?? '') === 'ok' ? $clean([
                'days' => $goals['range']['days'] ?? 28, 'now' => $g['totals'] ?? null, 'before' => $g['previous'] ?? null,
                'goals' => array_slice((array) ($g['goals'] ?? []), 0, 10), 'lookLikeGoalsButAreNotMarked' => array_slice((array) ($g['likelyGoals'] ?? []), 0, 8),
                'pagesLosingMost' => array_slice((array) ($g['landing'] ?? []), 0, 12), 'devices' => $g['devices'] ?? null,
            ]) : ($g['message'] ?? 'not connected'),
            'visitorBehaviour' => !empty($bh['available']) ? self::trim($bh) : null,
            'trackedKeywords' => $d['keywords']->take(50)->map(fn ($k) => $clean(['keyword' => $k->keyword, 'position' => $k->position, 'positionBefore' => $k->previousPosition, 'searchesAMonth' => $k->volume,
                'difficulty' => $k->difficulty, 'clicks' => $k->clicks ?: null, 'page' => $k->targetUrl ? Analyzer::pathOf($k->targetUrl) : null, 'googleShows' => $k->rankingUrl ? Analyzer::pathOf($k->rankingUrl) : null]))->values()->all(),
            'ubersuggest' => $r ? $clean([
                'summary' => $cut($r['summary'] ?? '', 1200), 'strengths' => $r['strengths'] ?? null, 'weaknesses' => $r['weaknesses'] ?? null,
                'competitors' => array_slice((array) ($r['competitors'] ?? []), 0, 8), 'missingKeywords' => array_slice((array) ($r['keywordGaps'] ?? []), 0, 12),
                'contentIdeas' => array_slice((array) ($r['contentPlan'] ?? []), 0, 8),
            ]) : 'no research yet',
            'speedOnPhones' => array_map(fn ($u, $m) => $clean(['page' => Analyzer::pathOf((string) $u), 'verdict' => $m['verdict'] ?? null, 'score' => $m['score'] ?? null, 'now' => PageSpeed::describe($m), 'measuredBy' => PageSpeed::whose($m), 'fixFirst' => array_slice((array) ($m['fixes'] ?? []), 0, 5)]),
                array_keys(array_filter((array) ($d['stats']['speed'] ?? []), 'is_array')), array_values(array_filter((array) ($d['stats']['speed'] ?? []), 'is_array'))),
            'alreadyPlanned' => $known['planned'],
            'alreadyDone' => $known['done'],
            'notDoneYet' => $known['left'],
            'whatEarlierWorkDid' => Learned::forPlan($site),
            'drafts' => array_map(function ($x) use ($cut, $issues, $clean) {
                $facts = [];
                foreach (array_slice($x['issueIds'], 0, 3) as $id) {
                    if (($i = $issues[$id] ?? null) && $i->evidence) {
                        $facts[] = $cut(SeoExport::evidence($i->evidence), 350);
                    }
                }
                $one = count($x['issueIds']) === 1 ? ($issues[$x['issueIds'][0]] ?? null) : null;

                return $clean(['ref' => $x['ref'], 'title' => $x['title'], 'area' => $x['area'], 'group' => $x['taskGroup'], 'page' => $x['url'], 'keyword' => $x['keyword'], 'impact' => $x['impact'], 'effort' => $x['effort'],
                    'what' => $cut($x['what'], 700), 'why' => $cut($x['why'], 400), 'facts' => $facts, 'now' => $one ? $cut($one->currentValue, 200) : null, 'suggested' => $one ? $cut($one->proposedValue, 200) : null,
                    'check' => $x['check']['type'], 'ownerNote' => $x['ownerNote'] ?? null]);
            }, array_slice($drafts, 0, self::MAX_DRAFTS)),
        ];
        if (count($drafts) > self::MAX_DRAFTS) {
            $in['moreDrafts'] = (count($drafts) - self::MAX_DRAFTS) . ' smaller drafts are not shown; they stay in the plan as they are.';
        }

        return json_encode($clean($in), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** Long lists cut to their first rows, so one chatty report does not fill the question. */
    private static function trim($v, int $depth = 0)
    {
        if (!is_array($v)) {
            return is_string($v) && mb_strlen($v) > 200 ? mb_substr($v, 0, 200) . '…' : $v;
        }
        if ($depth > 5) {
            return null;
        }

        return array_map(fn ($x) => self::trim($x, $depth + 1), array_slice($v, 0, array_is_list($v) ? 12 : 40, true));
    }

    /** Claude's answer over the drafts: what it wrote, then every draft it did not mention. */
    private static function merge(SeoSite $site, array $drafts, array $a): array
    {
        $byRef = array_column($drafts, null, 'ref');
        $used = [];
        $items = [];
        foreach (array_slice((array) ($a['items'] ?? []), 0, self::MAX_ITEMS) as $x) {
            $refs = array_values(array_unique(array_filter(array_map('strval', (array) ($x['refs'] ?? [])), fn ($r) => isset($byRef[$r]) && !isset($used[$r]))));
            $title = trim((string) ($x['title'] ?? ''));
            $what = trim((string) ($x['what'] ?? ''));
            if ($title === '' || $what === '' || (!$refs && !empty($x['refs']))) {
                continue;   // only names drafts that are in another item already
            }
            $from = array_map(fn ($r) => $byRef[$r], $refs);
            foreach ($refs as $r) {
                $used[$r] = true;
            }
            $urls = array_values(array_unique(array_filter(array_column($from, 'url'))));
            $url = PlanDrafts::absolute($site, $x['page'] ?? '') ?: (count($urls) === 1 ? $urls[0] : null);
            $keyword = mb_strtolower(trim((string) ($x['keyword'] ?? ''))) ?: (count($from) === 1 ? $from[0]['keyword'] : null);
            $ids = array_values(array_unique(array_merge(...array_column($from, 'issueIds') ?: [[]])));
            $check = self::check($x, $from, $ids, $url, $keyword);
            $items[] = [
                'title' => mb_substr($title, 0, 250),
                'area' => in_array($x['area'] ?? '', SeoPlanItem::AREAS, true) ? $x['area'] : ($from[0]['area'] ?? 'content'),
                'what' => mb_substr($what, 0, 6000),
                'why' => mb_substr(trim((string) ($x['why'] ?? '')) ?: ($from[0]['why'] ?? ''), 0, 3000),
                'url' => $url, 'keyword' => $keyword ? mb_substr($keyword, 0, 190) : null,
                'impact' => isset(SeoPlanItem::IMPACT[$x['impact'] ?? '']) ? $x['impact'] : ($from[0]['impact'] ?? 'medium'),
                'effort' => isset(SeoPlanItem::EFFORT[$x['effort'] ?? '']) ? $x['effort'] : ($from[0]['effort'] ?? 'medium'),
                'issueIds' => $ids,
                'sources' => array_values(array_unique(array_merge(...array_column($from, 'sources') ?: [[]]))),
                // a page to write and a connection to make have their own group, whatever Claude says
                'taskGroup' => TaskGroups::CHECK[$check['type']] ?? (TaskGroups::valid($x['group'] ?? null) ? $x['group'] : ($from[0]['taskGroup'] ?? TaskGroups::of([], $x['area'] ?? null, $check['type']))),
                'check' => $check + ['keys' => array_values(array_filter(array_column($from, 'key')))],
                'writtenBy' => 'ai',
            ];
        }
        $left = [];
        foreach ((array) ($a['drop'] ?? []) as $x) {
            $r = (string) ($x['ref'] ?? '');
            if (!isset($byRef[$r]) || isset($used[$r]) || $byRef[$r]['impact'] === 'high' || !empty($byRef[$r]['ownerNote'])) {
                continue;   // what is serious stays in, and what the admin wrote a note for
            }
            $used[$r] = true;
            $left[] = ['title' => $byRef[$r]['title'], 'why' => mb_substr(trim((string) ($x['why'] ?? '')), 0, 300)];
        }
        foreach ($drafts as $x) {
            if (!isset($used[$x['ref']])) {
                $items[] = self::asItem($x);
            }
        }
        if (!$items && $drafts) {
            throw new \RuntimeException('Claude\'s answer had no usable item.');
        }

        return [
            'summary' => mb_substr(trim((string) ($a['summary'] ?? '')), 0, 3000),
            'findings' => array_values(array_filter(array_map(fn ($f) => ['title' => mb_substr(trim((string) ($f['title'] ?? '')), 0, 200), 'text' => mb_substr(trim((string) ($f['text'] ?? '')), 0, 1000)],
                array_slice((array) ($a['findings'] ?? []), 0, 6)), fn ($f) => $f['title'] !== '' || $f['text'] !== '')),
            'items' => $items,
            'left' => $left,
        ];
    }

    /** How an item is checked: the problems it covers first, then what Claude asked for, then its draft's own check. */
    private static function check(array $x, array $from, array $ids, ?string $url, ?string $keyword): array
    {
        $type = (string) ($x['check'] ?? '');
        $value = trim((string) ($x['checkValue'] ?? ''));
        $own = $from ? $from[0]['check'] : null;
        if ($ids && (!$own || $own['type'] === 'problem' || count($from) > 1)) {
            return ['type' => 'problem', 'value' => null];
        }
        // "put these words in the title / heading / text" needs the page and the words
        if (in_array($type, ['title_has', 'h1_has', 'text_has'], true) && $url && $value !== '' && (!$own || in_array($own['type'], ['page_changed', 'none'], true))) {
            return ['type' => $type, 'value' => mb_substr($value, 0, 190)];
        }
        if ($own) {
            return $own;
        }
        if ($type === 'new_page') {
            return ['type' => 'new_page', 'value' => mb_substr($value ?: (string) $keyword, 0, 190) ?: null];
        }

        return $url ? ['type' => 'page_changed', 'value' => null] : ['type' => 'none', 'value' => null];
    }

    /** A draft as a thing to put in a batch. */
    public static function asItem(array $x): array
    {
        return array_intersect_key($x, array_flip(['title', 'area', 'what', 'why', 'url', 'keyword', 'impact', 'effort', 'issueIds', 'sources', 'taskGroup']))
            + ['check' => $x['check'] + ['keys' => array_values(array_filter([$x['key']]))], 'writtenBy' => 'rule'];
    }

    private static function plainSummary(SeoSite $site, array $d, array $drafts): string
    {
        if (!$drafts) {
            return $site->name . ': nothing new to do. ' . ($d['run'] ? 'The last check found no open problem that is not in a batch already.' : 'It was not checked yet.');
        }
        $high = count(array_filter($drafts, fn ($x) => $x['impact'] === 'high'));

        return $site->name . ': ' . count($drafts) . ' thing' . (count($drafts) === 1 ? '' : 's') . ' to do, ' . $high . ' of them with a high impact. '
            . ($d['run'] && $d['run']->score !== null ? 'Its score is ' . $d['run']->score . ' of 100. ' : '')
            . ($d['gsc'] ? 'Google sent it ' . number_format((int) ($d['gsc']['clicks'] ?? 0)) . ' clicks in 28 days' . (isset($d['gsc']['clicksBefore']) ? ' (' . number_format((int) $d['gsc']['clicksBefore']) . ' the 28 days before)' : '') . '. ' : '')
            . 'First: ' . $drafts[0]['title'] . '.';
    }

    // ------------------------------------------------------------------ the batch

    /** The company's list as one batch: group after group, in each the biggest impact first. Nothing new to do: no batch. */
    private static function finalize(SeoPlan $plan, Collection $sites, array $work): void
    {
        $byId = $sites->keyBy('id');
        $all = [];
        foreach ($work as $sid => $w) {
            if (!isset($byId[$sid])) {
                continue;
            }
            foreach ($w['items'] as $n => $x) {
                $all[] = $x + ['siteId' => (int) $sid, 'order' => $n];
            }
        }
        $all = self::inOrder($all);
        $before = self::before($byId, $all);

        DB::transaction(function () use ($plan, $before, $work, $all, $byId) {
            $old = SeoPlanBatch::active()->forUser($plan->usersId)->where('businessKey', $plan->businessKey)->where('status', SeoPlanBatch::OPEN)->whereNull('startedAt')
                ->when(DesktopApp::ready(), fn ($q) => $q->where('readyToFix', false))->when(PlanOwn::ready(), fn ($q) => $q->whereNull('madeBy'))->lockForUpdate()->get();
            $ideas = PlanNotes::ideas((int) $plan->usersId, $byId->keys()->all());   // read before they are replaced
            SeoPlanItem::whereIn('batchId', $old->pluck('id')->all() ?: [0])->update(['delete_status' => 'deleted', 'updated_at' => Carbon::now()]);
            SeoPlanBatch::whereIn('id', $old->pluck('id')->all() ?: [0])->update(['delete_status' => 'deleted', 'updated_at' => Carbon::now()]);
            // a batch started while this one was being written keeps its things
            $held = self::held((int) $plan->usersId, $plan->businessKey);
            $all = array_values(array_filter($all, fn ($x) => !self::isHeld($held, $x['siteId'], $x['title'], $x['issueIds'], $x['check']['keys'] ?? [])));
            foreach ($ideas as $n => $i) {
                $own = PlanOwn::isOwn($i);   // the admin's: the same title for another page is another thing
                $same = fn ($x) => $x['siteId'] === (int) $i->siteId && mb_strtolower($x['title']) === mb_strtolower((string) $i->title) && (!$own || (string) $x['url'] === (string) $i->url);
                $there = $own ? isset($held['pages'][$i->siteId . '|' . mb_strtolower((string) $i->title) . '|' . $i->url]) : self::isHeld($held, (int) $i->siteId, (string) $i->title, [], []);
                if (!$there && !array_filter($all, $same)) {
                    $x = ['siteId' => (int) $i->siteId, 'order' => 1000 + $n, 'issueIds' => [], 'check' => $i->checkRule ?: ['type' => 'none', 'value' => null]]
                        + $i->only(['title', 'area', 'what', 'why', 'url', 'keyword', 'impact', 'effort', 'sources', 'taskGroup', 'writtenBy']);
                    $all[] = $x;
                    $before[$x['siteId'] . '|' . $x['order']] = $i->before;
                }
            }
            $all = self::inOrder($all);
            $number = null;
            if ($all) {
                $batch = self::newBatch((int) $plan->usersId, $plan->businessKey, (int) $plan->id);
                $number = $batch->number;
                self::write($batch, $all, $before, (int) $plan->id);
            }
            foreach ($work as $w) {
                PlanIntake::known($w['seen'] ?? []);
            }
            $stats = ['items' => count($all), 'groups' => count(array_unique(array_map([self::class, 'group'], $all))), 'batch' => $number, 'sites' => []];
            foreach ($work as $sid => $w) {
                if (isset($byId[$sid])) {
                    $stats['sites'][] = ['siteId' => (int) $sid, 'name' => $byId[$sid]->name, 'summary' => $w['summary'], 'findings' => $w['findings'], 'sources' => $w['sources'], 'left' => $w['left'],
                        'items' => count($w['items']), 'problems' => $w['problems'], 'ai' => $w['ai'], 'aiError' => $w['aiError'] ? mb_substr($w['aiError'], 0, 300) : null];
                }
            }
            $ai = array_values(array_unique(array_filter(array_column($stats['sites'], 'ai'))));
            $plan->update([
                'status' => SeoPlan::DONE, 'stats' => $stats, 'work' => null, 'aiSource' => $ai[0] ?? null, 'error' => null, 'finishedAt' => Carbon::now(),
                'summary' => implode("\n\n", array_filter(array_column($stats['sites'], 'summary'))),
            ]);
        });
    }

    private static function group(array $x): string
    {
        return TaskGroups::valid($x['taskGroup'] ?? null) ? $x['taskGroup'] : TaskGroups::of([], $x['area'], $x['check']['type'] ?? null);
    }

    /** Group after group, in each the biggest impact first; inside that the order each site's list has, the sites taking turns. */
    public static function inOrder(array $all): array
    {
        $place = TaskGroups::order();
        $rank = fn (array $x) => [$place[self::group($x)], SeoPlanItem::IMPACT[$x['impact']], $x['order'], $x['siteId']];
        usort($all, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $all;
    }

    /**
     * The company's next batch, empty. $planId 0 = made by PlanIntake, not by an analysis. $byDsAxis: what is in it
     * DS AXIS does itself (the content growth's anee.io and TouristGuide.ph articles), so it needs no desktop app.
     */
    public static function newBatch(int $userId, string $businessKey, int $planId, bool $byDsAxis = false): SeoPlanBatch
    {
        $number = 1 + (int) SeoPlanBatch::active()->forUser($userId)->where('businessKey', $businessKey)->max('number');
        // Settings > Desktop app: "New batches are ready to be fixed by themselves" (on since the autopilot, 2026-12-23).
        // Only when something takes it: a ready batch is never replaced by the next analysis, so without the app it would only pile up.
        $s = SeoSetting::active()->forUser($userId)->first();
        $ready = DesktopApp::ready() && $s && $s->readyNew && ($byDsAxis || $s->appStatus()['paired']);

        return SeoPlanBatch::create(['usersId' => $userId, 'businessKey' => $businessKey, 'planId' => $planId, 'number' => $number, 'status' => SeoPlanBatch::OPEN, 'delete_status' => 'active']
            + ($ready ? ['readyToFix' => true, 'readyAt' => Carbon::now(), 'readyBy' => 'automatic (Settings)'] : []));
    }

    /** Things at the end of a batch: what is in it keeps its number. Each takes over the admin's note for the AI from the one before it. */
    public static function write(SeoPlanBatch $batch, array $all, array $before, int $planId): void
    {
        $last = (int) SeoPlanItem::where('batchId', $batch->id)->max('itemOrder');
        $note = PlanNotes::carried(array_values(array_unique(array_column($all, 'siteId'))));
        foreach ($all as $n => $x) {
            $own = $note((int) $x['siteId'], $x['title'], $x['issueIds'], $x['check']['keys'] ?? []);
            SeoPlanItem::create([
                'taskGroup' => self::group($x),
                'usersId' => $batch->usersId, 'planId' => $planId, 'batchId' => $batch->id, 'siteId' => $x['siteId'], 'itemOrder' => $last + $n + 1,
                'title' => mb_substr($x['title'], 0, 255), 'area' => $x['area'], 'what' => $x['what'], 'why' => $x['why'], 'url' => $x['url'], 'keyword' => $x['keyword'],
                'impact' => $x['impact'], 'effort' => $x['effort'], 'issueIds' => $x['issueIds'], 'sources' => $x['sources'], 'writtenBy' => $x['writtenBy'],
                'checkRule' => $x['check'], 'before' => $before[$x['siteId'] . '|' . $x['order']] ?? null, 'status' => SeoPlanItem::TODO, 'delete_status' => 'active',
            ] + ($own === null ? [] : ['aiNote' => $own]));
        }
    }

    /** The pages and keywords as they are now. Pages no check has read yet are read once, $live of them at most. */
    public static function before(Collection $sites, array $all, int $live = 8): array
    {
        $out = [];
        $looks = new PlanChecks();
        foreach ($all as $x) {
            $site = $sites[$x['siteId']];
            $urls = array_merge([$x['url']], $x['issueIds'] ? self::issueUrls($x['issueIds']) : []);
            $b = PlanDrafts::before($site, $urls, $x['keyword']);
            if ($x['url'] && !isset($b['pages'][$x['url']]) && $live-- > 0) {
                $p = $looks->page($x['url']);
                if ($p['httpStatus'] !== null) {
                    $b['pages'][$x['url']] = PlanChecks::facts($p) + ['at' => Carbon::now('Asia/Manila')->format('Y-m-d H:i')];
                }
            }
            $out[$x['siteId'] . '|' . $x['order']] = $b;
        }

        return $out;
    }

    /** The pages the problems of an item are about. */
    public static function issueUrls(array $ids): array
    {
        $out = [];
        foreach (\App\Modules\SeoManager\Models\SeoIssue::whereIn('id', $ids)->get(['id', 'url', 'evidence']) as $i) {
            if ($i->url) {
                $out[] = $i->url;
            }
            foreach (array_slice((array) ($i->evidence['affected'] ?? []), 0, 10) as $a) {
                $out[] = (string) ($a['url'] ?? '');
            }
        }

        return array_values(array_unique(array_filter($out)));
    }
}
