<?php

namespace App\Modules\SeoManager\Services\Desktop;

use App\Modules\SeoManager\Models\SeoAppRun;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Accounts\AccountWork;
use App\Modules\SeoManager\Services\Growth\Growth;
use App\Modules\SeoManager\Services\Desktop\Content\ContentStore;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use App\Modules\SeoManager\Services\Fixes;
use App\Modules\SeoManager\Services\Plans\PlanOwn;
use App\Modules\SeoManager\Services\Plans\PlanResults;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Support\SeoExport;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The "DS AXIS Desktop" app (2026-12-21; the user: "twice a week ... it fixes the problems as long as
 * the batch is already switched to be ready to be fixed using the local Claude but taking note of
 * course the ai comment for the tasks ... each company sites being fixed has GitHub links locally in
 * the pc ... push it once done ... also update the sitemap always and resubmit automatically").
 *
 * The app asks (hello) every few minutes whether a run is due: a planned day and time passed since
 * its last run (a day the computer was off runs when it is on again), "Fix now" was pressed, or
 * (2026-12-31, readyNow) a batch became "Ready to be fixed" since its last run with work in it. A run
 * (start) gets, per website, what is to do in the batches switched "ready to be fixed":
 *   texts  a page title or description DS AXIS changes itself (TouristGuide.ph, anee.io website
 *          pages): the local Claude writes it, approve() changes the page as Approve does (read back,
 *          logged, Undo);
 *   content (2026-12-22, app 1.1.0) what is in a page's text, on a website whose page texts are in a
 *          database DS AXIS writes to (Content\ContentStore: anee.io): the app has every live page as
 *          a file, the local Claude looks up what it needs online and edits the files, savePage()
 *          checks and writes each changed page (with Undo);
 *   code   the rest the site's own code can fix: the local Claude changes the site's git folder on the
 *          computer, the app commits and pushes, result() marks it done, pushed() sends the sitemap
 *          to Google again once the site has had time to go live (SitemapPing);
 *   person what needs a person (an account to connect, another website to ask for a link) is marked
 *          so, and left.
 * Every AI step gets the admin's note for the AI on the thing (aiNote) and must follow it.
 */
final class DesktopApp
{
    const MAX_TRIES = 3;            // a thing that failed this often waits for "Try again"
    const CODE_PER_SITE = 40;       // things for the site's code per run (the app gives Claude 8 at a time)
    const CONTENT_PER_SITE = 40;    // things in the page texts per run (3 at a time: they take research)
    const CONTENT_APP = '1.1.0';    // the first app that writes page texts
    const TEXTS_PER_SITE = 60;
    const STALE_MINUTES = 30;       // a run the app stopped telling about is over
    const DEPLOY_MINUTES = 10;      // after a push, the sitemap is sent when the site has had time to go live
    const SETTLE_MINUTES = 5;       // a batch just made ready waits this long: the batches of one analysis go in one run
    const ANALYSIS_HOURS = 3;       // an analysis still writing batches is waited for, this long at most
    const WHO = 'DS AXIS desktop app';

    /** Things that need a person: a connection to make, another website to ask. */
    const PERSON_CHECKS = ['link_from', 'gsc_connected', 'ga_connected', 'ub_connected', 'has_keywords', 'psi_key'];
    const PERSON_CODES = ['ub_link_target', 'link_opportunities'];

    private static ?bool $ready = null;

    private static ?bool $whenReady = null;

    /** The tables and columns are there (the code can be live a moment before its migration). */
    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('seo_app_runs') && Schema::hasColumn('seo_plan_batches', 'readyToFix')
            && Schema::hasColumn('seo_plan_items', 'agentState') && Schema::hasColumn('seo_settings', 'appTokenHash') && Schema::hasColumn('seo_sites', 'sitemapDueAt');
    }

    /** Settings > Desktop app > "Also as soon as a batch is ready" is there (2026-12-31). */
    public static function whenReadyInstalled(): bool
    {
        return self::$whenReady ??= Schema::hasColumn('seo_settings', 'fixWhenReady');
    }

    /** Look at the tables again (a migration ran since). */
    public static function forget(): void
    {
        self::$ready = null;
        self::$whenReady = null;
    }

    // ------------------------------------------------------------------ is a run due?

    public static function lastRun(int $userId): ?SeoAppRun
    {
        return SeoAppRun::active()->forUser($userId)->orderByDesc('id')->first();
    }

    public static function running(int $userId): ?SeoAppRun
    {
        self::expire($userId);

        return SeoAppRun::active()->forUser($userId)->where('status', SeoAppRun::RUNNING)->orderByDesc('id')->first();
    }

    /** Runs the app stopped telling about (the computer slept or was turned off) are over. */
    public static function expire(?int $userId = null): int
    {
        $q = SeoAppRun::active()->where('status', SeoAppRun::RUNNING)
            ->where(fn ($w) => $w->where('beatAt', '<', Carbon::now()->subMinutes(self::STALE_MINUTES))->orWhere(fn ($x) => $x->whereNull('beatAt')->where('startedAt', '<', Carbon::now()->subMinutes(self::STALE_MINUTES))));
        if ($userId) {
            $q->forUser($userId);
        }
        $n = 0;
        foreach ($q->get() as $run) {
            $run->update(['status' => SeoAppRun::STOPPED, 'finishedAt' => $run->beatAt ?: $run->startedAt, 'error' => 'The desktop app stopped telling how it went (the computer slept, was turned off or lost the internet). What it finished is kept.']);
            $n++;
        }

        return $n;
    }

    /** What the schedule says now: due, the next time, the last run. */
    public static function schedule(SeoSetting $s): array
    {
        $last = self::lastRun((int) $s->usersId);
        $since = collect([$last ? $last->startedAt : null, $s->appPairedAt])->filter()->max();
        $days = $s->fixDays();
        $time = $s->fixTime();
        $asked = $s->fixRequestedAt && (!$last || !$last->startedAt || $s->fixRequestedAt->gt($last->startedAt));
        $whenReady = (bool) $s->autoFix && self::whenReadyInstalled() && (bool) $s->fixWhenReady;
        $ready = $whenReady && $since ? self::readyNow((int) $s->usersId, $since) : null;

        return [
            'on' => (bool) $s->autoFix,
            'days' => $days,
            'time' => $time,
            'label' => Schedule::label($days, $time),
            'due' => (bool) $s->autoFix && Schedule::due($days, $time, $since),
            'now' => (bool) $asked || $ready === 'go',
            'asked' => (bool) $asked,
            'whenReady' => $whenReady,
            'readyBatch' => $ready,   // null | wait | go: a batch ready since the last run, with work for the app
            'next' => $s->autoFix ? Schedule::when(Schedule::next($days, $time)) : null,
            'last' => $last ? $last->toBrief() : null,
        ];
    }

    /**
     * (2026-12-31; the user: "when an action plan is created can we do the .exe fix automatically be
     * triggered to run?") A batch that became "Ready to be fixed" after $since (the last run, or the
     * pairing): a new one, or one switched on. null: none with something in it for the app; wait: one,
     * but it was made ready less than SETTLE_MINUTES ago or an analysis is still writing batches (one
     * analysis, one run); go: the app starts at its next look. What a run leaves waits for its days.
     */
    public static function readyNow(int $userId, Carbon $since): ?string
    {
        $fresh = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::OPEN)->where('readyToFix', true)->where('readyAt', '>', $since)->get(['id', 'readyAt']);
        if ($fresh->isEmpty()) {
            return null;
        }
        $items = self::todo($fresh->pluck('id'));
        $issues = SeoIssue::whereIn('id', $items->pluck('issueIds')->flatten()->unique()->values()->all() ?: [0])->get()->keyBy('id');
        if (!$items->contains(fn (SeoPlanItem $i) => !in_array(self::kind($i, $issues->only($i->issueIds ?: [])), ['person', 'none'], true))) {
            return null;   // only what needs the admin, or what DS AXIS does itself
        }
        $now = Carbon::now();
        if ($fresh->max('readyAt')->gt($now->copy()->subMinutes(self::SETTLE_MINUTES))
            || SeoPlan::active()->forUser($userId)->whereIn('status', [SeoPlan::COLLECTING, SeoPlan::ANALYZING])->where('created_at', '>', $now->copy()->subHours(self::ANALYSIS_HOURS))->exists()) {
            return 'wait';
        }

        return 'go';
    }

    /** What the app reads each time it asks. $folders: the admin's sites it has a git folder for. */
    public static function hello(SeoSetting $s, array $folders): array
    {
        $uid = (int) $s->usersId;
        $sites = SeoSite::active()->forUser($uid)->orderBy('businessKey')->orderBy('name')->get();
        $mine = array_values(array_intersect(array_map('intval', $folders), $sites->pluck('id')->map(fn ($v) => (int) $v)->all()));
        if ($mine !== array_values(array_map('intval', (array) ($s->appSites ?: [])))) {
            $s->forceFill(['appSites' => $mine])->save();
        }
        self::expire($uid);

        return [
            'account' => optional(\App\Models\User::find($uid))->name,
            'latest' => \App\Modules\SeoManager\Support\SeoDesktop::version(),
            'download' => route('seo.app.download'),
            'settings' => route('seo.settings') . '#app',
            'fix' => self::schedule($s),
            'running' => optional(self::running($uid))->toBrief(),
            'ready' => self::readyCount($uid),
            'sites' => $sites->map(fn (SeoSite $x) => ['id' => $x->id, 'name' => $x->name, 'url' => $x->url, 'business' => $x->business()['name'] ?? $x->businessKey])->values()->all(),
        ];
    }

    /** Things still to do in the batches switched ready (what a run would look at). */
    public static function readyCount(int $userId): int
    {
        $ids = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::OPEN)->where('readyToFix', true)->pluck('id');

        return $ids->isEmpty() ? 0 : SeoPlanItem::active()->whereIn('batchId', $ids)->where('status', SeoPlanItem::TODO)->count();
    }

    // ------------------------------------------------------------------ a run

    /** A run begins: the work, per website. Throws when one is going on already. */
    public static function start(SeoSetting $s, string $trigger, ?string $machine, ?string $version): array
    {
        $uid = (int) $s->usersId;
        $busy = self::running($uid);
        if ($busy && $machine && $busy->machine === $machine) {
            // the app runs once per computer: its old run ended when it was closed
            $busy->update(['status' => SeoAppRun::STOPPED, 'finishedAt' => $busy->beatAt ?: $busy->startedAt, 'error' => 'The desktop app was closed during this run. What it finished is kept.']);
            $busy = null;
        }
        if ($busy) {
            throw new RuntimeException('A run is going on already (begun ' . Schedule::when($busy->startedAt) . ($busy->machine ? ' on ' . $busy->machine : '') . ').');
        }
        $trigger = in_array($trigger, ['schedule', 'now'], true) ? $trigger : 'now';
        if ($trigger === 'now') {
            // (2026-12-31) not "Fix now": a batch that became ready started it
            $f = self::schedule($s);
            $trigger = !$f['asked'] && $f['readyBatch'] === 'go' ? 'ready' : 'now';
        }
        $now = Carbon::now();
        $run = SeoAppRun::create([
            'usersId' => $uid, 'trigger' => $trigger, 'status' => SeoAppRun::RUNNING,
            'machine' => $machine ? mb_substr($machine, 0, 80) : null, 'appVersion' => $version ? mb_substr($version, 0, 20) : null,
            'startedAt' => $now, 'beatAt' => $now, 'stats' => SeoAppRun::STATS, 'delete_status' => 'active',
        ]);
        $work = self::work($uid, $run);
        if (!$work) {
            $why = self::whyNothing($uid);
            $run->addLines([$why]);
            $run->forceFill(['status' => SeoAppRun::DONE, 'finishedAt' => Carbon::now()])->save();
        }

        return ['runId' => $run->id, 'status' => $run->status, 'sites' => $work, 'person' => (int) ($run->fresh()->stats['person'] ?? 0), 'why' => $why ?? null];
    }

    /** Why a run has nothing to do, and what to press. */
    public static function whyNothing(int $userId): string
    {
        $open = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::OPEN)->get(['id', 'readyToFix']);
        if ($open->isEmpty()) {
            return 'There is no open batch. In DS AXIS > SEO Manager > Action plan press "Analyze everything": it makes one.';
        }
        $ready = $open->where('readyToFix', true);
        if ($ready->isEmpty()) {
            return 'No batch is switched on yet. In DS AXIS > SEO Manager > Action plan each open batch has a switch "Ready to be fixed", at the right end of its line: switch one on.';
        }
        $left = SeoPlanItem::active()->whereIn('batchId', $ready->pluck('id'))->where('status', SeoPlanItem::TODO)->get(['agentState', 'agentTries']);
        if ($left->isEmpty()) {
            return 'Everything in the batches that are switched on is done. Switch on another batch in the Action plan.';
        }

        return 'What is left in the batches that are switched on (' . $left->count() . ') needs you, or could not be done: each says why in the Action plan. "Try again" there lets the app try once more.';
    }

    /** What to do, per website: texts, content, code. What needs a person is marked so and left out. */
    public static function work(int $userId, ?SeoAppRun $run = null): array
    {
        $batches = SeoPlanBatch::active()->forUser($userId)->where('status', SeoPlanBatch::OPEN)->where('readyToFix', true)->orderBy('number')->get()->keyBy('id');
        if ($batches->isEmpty()) {
            return [];
        }
        $items = self::todo($batches->keys());
        if ($items->isEmpty()) {
            return [];
        }
        $issues = SeoIssue::whereIn('id', $items->pluck('issueIds')->flatten()->unique()->values()->all() ?: [0])->get()->keyBy('id');
        $sites = SeoSite::active()->whereIn('id', $items->pluck('siteId')->unique())->get()->keyBy('id');
        $pages = SeoExport::planPages($items);
        $writes = !$run || version_compare((string) $run->appVersion, self::CONTENT_APP, '>=');
        $out = [];
        foreach ($items as $i) {
            $site = $sites[$i->siteId] ?? null;
            if (!$site) {
                continue;
            }
            $mine = $issues->only($i->issueIds ?: []);
            $kind = self::kind($i, $mine);
            if ($kind === 'none') {
                continue;   // its problems are closed: Plans::sync marks it
            }
            if ($kind === 'person') {
                $i->update(['agentState' => 'person', 'agentNote' => self::personWhy($i, $mine), 'agentAt' => Carbon::now()]);
                if ($run) {
                    $run->count('person');
                }
                continue;
            }
            $out[$site->id] ??= [
                'id' => $site->id, 'name' => $site->name, 'url' => $site->url, 'sitemap' => $site->sitemap(),
                'business' => $site->business()['name'] ?? $site->businessKey, 'texts' => [], 'content' => [], 'code' => [],
            ];
            $store = $writes ? ContentStore::for($site) : null;
            if ($store) {
                $out[$site->id]['store'] ??= ['key' => $store->key(), 'folder' => $store->repoFolder()];
            }
            $batch = $batches[$i->batchId];
            if ($kind === 'texts') {
                if (count($out[$site->id]['texts']) < self::TEXTS_PER_SITE) {
                    $out[$site->id]['texts'][] = self::textJob($i, $batch, $mine->filter(fn (SeoIssue $x) => $x->isOpenish())->values());
                }
            } else {
                $page = $i->url ? ($pages[$i->siteId . '|' . sha1($i->url)] ?? null) : null;
                $files = $store ? self::files($store, $i, $mine) : [];
                $to = $store && self::inTheText($i, $files) ? 'content' : 'code';
                if (count($out[$site->id][$to]) < ($to === 'content' ? self::CONTENT_PER_SITE : self::CODE_PER_SITE)) {
                    $out[$site->id][$to][] = self::codeJob($i, $batch, $mine, $site, $page) + ($files ? ['files' => $files] : []);
                }
            }
        }

        return array_values(array_filter($out, fn ($x) => $x['texts'] || $x['content'] || $x['code']));
    }

    /** The things still to do in these batches that the app may take (read only; work() marks what needs a person). */
    private static function todo(Collection $batchIds): Collection
    {
        $items = SeoPlanItem::active()->whereIn('batchId', $batchIds->all())->where('status', SeoPlanItem::TODO)->orderBy('batchId')->orderBy('itemOrder')->orderBy('id')->get()
            ->filter(fn (SeoPlanItem $i) => self::wanted($i) && !AccountWork::holds($i))->values();   // settings in the admin's accounts: DS AXIS does them itself
        // articles the content growth wrote for anee.io and TouristGuide.ph: DS AXIS publishes them itself
        $held = array_flip(Growth::held($items));

        return $items->filter(fn (SeoPlanItem $i) => !isset($held[$i->id]))->values();
    }

    /** The files of the live pages a thing is about: its own page, its problems' pages, and the addresses its words name. */
    private static function files(ContentStore $store, SeoPlanItem $i, Collection $issues): array
    {
        preg_match_all('#(?<![\w/])/[a-z0-9-]+/[a-z0-9-]+#', $i->title . ' ' . $i->what . ' ' . $i->why . ' ' . $i->aiNote, $m);
        $urls = collect([$i->url])->merge($issues->pluck('url'))->merge($m[0])->filter()->unique()->take(40);

        return $urls->map(fn ($u) => ($id = $store->find((string) $u)) ? $store->file($id) : null)->filter()->unique()->values()->all();
    }

    /**
     * Is a thing about what a page says (its text is in the database), or about the website's code? A
     * first guess: the Claude that gets it hands it over when it is the other one.
     */
    private static function inTheText(SeoPlanItem $i, array $files): bool
    {
        $group = $i->group();
        if ($group === 'technical') {
            return false;
        }

        return $files || $group === 'new' || !$i->url;
    }

    /** Not looked at again: what cannot be done here, or failed too often (until "Try again"). */
    public static function wanted(SeoPlanItem $i): bool
    {
        return !in_array($i->agentState, ['not_possible', 'person'], true) && !($i->agentState === 'failed' && (int) $i->agentTries >= self::MAX_TRIES);
    }

    /** texts | code | person | none (its problems are closed already). */
    public static function kind(SeoPlanItem $i, Collection $issues): string
    {
        if ($i->group() === 'setup' || in_array($i->checkRule['type'] ?? '', self::PERSON_CHECKS, true)) {
            return 'person';
        }
        $open = $issues->filter(fn (SeoIssue $x) => $x->isOpenish());
        if ($i->issueIds && $open->isEmpty()) {
            return 'none';
        }
        if ($open->isNotEmpty() && $open->every(fn (SeoIssue $x) => in_array($x->code, self::PERSON_CODES, true))) {
            return 'person';
        }
        if ($open->isNotEmpty() && $open->every(fn (SeoIssue $x) => $x->fixType === 'auto' && in_array($x->fixField, ['title', 'description'], true))) {
            return 'texts';
        }

        return 'code';
    }

    private static function personWhy(SeoPlanItem $i, Collection $issues): string
    {
        $type = $i->checkRule['type'] ?? '';
        if ($i->group() === 'setup' || in_array($type, ['gsc_connected', 'ga_connected', 'ub_connected', 'has_keywords', 'psi_key'], true)) {
            return 'This needs you: something to connect or set up once. The desktop app does not do it.';
        }

        return 'This needs you: another website has to link to yours. The desktop app does not ask other websites.';
    }

    private static function textJob(SeoPlanItem $i, SeoPlanBatch $b, Collection $open): array
    {
        $pages = SeoPage::whereIn('siteId', [$i->siteId])->whereIn('urlHash', $open->pluck('url')->filter()->map(fn ($u) => sha1($u))->values()->all() ?: ['-'])->get()->keyBy('urlHash');

        return [
            'itemId' => $i->id, 'batch' => $b->name(), 'title' => $i->title, 'ownerNote' => $i->aiNote,
            'issues' => $open->map(function (SeoIssue $x) use ($pages) {
                $p = $x->url ? ($pages[sha1($x->url)] ?? null) : null;
                $fixer = $x->fixer ? Fixer::byKey($x->fixer) : null;

                return array_filter([
                    'id' => $x->id, 'field' => $x->fixField, 'page' => $x->url, 'problem' => $x->title, 'detail' => $x->detail,
                    'now' => $x->currentValue, 'suggested' => $x->proposedValue, 'search' => $x->subject,
                    'pageTitle' => $p->title ?? null, 'pageH1' => $p->h1 ?? null, 'pageDescription' => $p->metaDescription ?? null,
                    'aim' => SeoExport::AIM[$x->fixField] ?? null, 'max' => $fixer ? $fixer->maxLength($x->fixField) : ($x->fixField === 'title' ? 60 : 155),
                    'rule' => Analyzer::HOW[$x->code] ?? null,
                ], fn ($v) => $v !== null && $v !== '');
            })->values()->all(),
        ];
    }

    private static function codeJob(SeoPlanItem $i, SeoPlanBatch $b, Collection $issues, SeoSite $site, ?SeoPage $page): array
    {
        // what the admin wrote themselves is an instruction, like their note (the app treats everything else as information)
        $note = PlanOwn::isOwn($i) ? trim('The owner wrote this thing to do: ' . $i->title . ($i->what !== $i->title ? "\n" . $i->what : '') . ($i->aiNote ? "\n" . $i->aiNote : '')) : $i->aiNote;
        // 2026-12-24: website work DS AXIS found while doing a setting in the owner's accounts (AccountWork::handOver)
        if ($i->writtenBy === AccountWork::BY) {
            $note = trim('DS AXIS found this work on the website and gives it to you to do in the code: ' . $i->title . ($i->what !== $i->title ? "\n" . $i->what : '') . ($i->aiNote ? "\n" . $i->aiNote : ''));
        }

        return array_filter([
            'itemId' => $i->id, 'batch' => $b->name(), 'group' => $i->group(), 'title' => $i->title, 'what' => $i->what, 'why' => $i->why,
            'page' => $i->url, 'keyword' => $i->keyword, 'ownerNote' => $note,
            'check' => ($i->checkRule['type'] ?? 'none') !== 'none' ? $i->checkRule : null,
            'problems' => $issues->map(fn (SeoIssue $x) => array_filter([
                'id' => $x->id, 'code' => $x->code, 'problem' => $x->title, 'detail' => $x->detail, 'page' => $x->url, 'search' => $x->subject,
                'field' => $x->fixField, 'now' => $x->fixField ? $x->currentValue : null, 'suggested' => $x->proposedValue, 'open' => $x->isOpenish(),
                'rule' => Analyzer::HOW[$x->code] ?? null,
            ], fn ($v) => $v !== null && $v !== ''))->values()->all(),
            'brief' => SeoExport::planBrief($i, $site, $issues, $page),
            // a new article the content growth wrote: the whole of it, to put in the site's code as it is
            'article' => Growth::package($i),
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    // ------------------------------------------------------------------ what the app tells

    public static function run(int $userId, $runId): SeoAppRun
    {
        $run = SeoAppRun::active()->forUser($userId)->find((int) $runId);
        if (!$run) {
            throw new RuntimeException('That run is not known. Start a new one.');
        }

        return $run;
    }

    /** One of the admin's things, in a batch that is open. */
    public static function item(int $userId, $itemId): SeoPlanItem
    {
        $i = SeoPlanItem::active()->forUser($userId)->find((int) $itemId);
        if (!$i || !SeoPlanBatch::active()->where('id', $i->batchId)->exists()) {
            throw new RuntimeException('That thing to do is not in the plan any more.');
        }

        return $i;
    }

    /** A title or description the local Claude wrote: DS AXIS changes the page, as Approve does. */
    public static function approve(SeoAppRun $run, SeoIssue $issue, string $value): array
    {
        $r = Fixes::approve($issue, $value, (int) $run->usersId, mb_substr(self::WHO . ($run->machine ? ' (' . $run->machine . ')' : ''), 0, 80));
        if (!$r['applied']) {
            return $r;
        }
        $run->count('texts');
        SeoSite::where('id', $issue->siteId)->update(['sitemapDueAt' => Carbon::now()->addMinutes(3), 'sitemapTries' => 0]);
        // a thing whose problems are all changed now is done
        $items = SeoPlanItem::active()->where('siteId', $issue->siteId)->where('status', SeoPlanItem::TODO)->get()
            ->filter(fn (SeoPlanItem $i) => in_array($issue->id, $i->issueIds ?: [], true));
        foreach ($items as $i) {
            if (!SeoIssue::whereIn('id', $i->issueIds)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->exists()) {
                Plans::done($i, self::WHO, null, 'Written by Claude on ' . ($run->machine ?: 'the computer') . ' and changed on the page by DS AXIS.');
                $i->update(['agentState' => 'fixed', 'agentNote' => null, 'agentAt' => Carbon::now()]);
                $run->count('fixed');
            }
        }

        return $r;
    }

    // ------------------------------------------------------------------ page texts

    /** The website of a run whose page texts the app writes, with its store. */
    public static function store(int $userId, $siteId): array
    {
        $site = SeoSite::active()->forUser($userId)->find((int) $siteId);
        $store = ContentStore::for($site);
        if (!$store) {
            throw new RuntimeException('DS AXIS does not keep the page texts of this website.');
        }

        return [$site, $store];
    }

    /**
     * A page the local Claude changed or made ($dry: only checked). $things: the things to do it is for.
     *
     * @throws Content\ContentError
     */
    public static function savePage(SeoAppRun $run, SeoSite $site, ContentStore $store, array $in, bool $dry): array
    {
        $things = SeoPlanItem::active()->forUser((int) $run->usersId)->where('siteId', $site->id)->whereIn('id', array_map('intval', (array) ($in['items'] ?? [])))->pluck('id')->map(fn ($x) => (int) $x)->all();
        if (!$things) {
            throw new RuntimeException('Say which things to do this page is for.');
        }
        $who = mb_substr(self::WHO . ($run->machine ? ' (' . $run->machine . ')' : ''), 0, 80);
        $r = $store->save((string) ($in['file'] ?? ''), (string) ($in['json'] ?? ''), !empty($in['id']) ? (int) $in['id'] : null, isset($in['v']) ? (string) $in['v'] : null, $who, $dry);
        if ($dry) {
            return ['ok' => true, 'url' => $r['url']];
        }
        $sources = array_values(array_unique(array_filter(array_map(fn ($u) => is_string($u) && preg_match('#^https?://#i', $u) ? mb_substr($u, 0, 500) : null, (array) ($in['sources'] ?? [])))));
        $c = SeoPageChange::create([
            'usersId' => $run->usersId, 'siteId' => $site->id, 'runId' => $run->id, 'itemIds' => $things, 'store' => $store->key(), 'pageId' => $r['id'],
            'url' => mb_substr($r['url'], 0, 500), 'title' => mb_substr($r['title'], 0, 255), 'isNew' => $r['isNew'], 'before' => $r['before'], 'after' => $r['after'],
            'sources' => array_slice($sources, 0, 30), 'appliedBy' => $who, 'appliedAt' => Carbon::now(), 'delete_status' => 'active',
        ]);
        $site->update(['sitemapDueAt' => Carbon::now()->addMinutes(3), 'sitemapTries' => 0]);
        $run->count('pages');

        return ['ok' => true, 'changeId' => $c->id, 'id' => $r['id'], 'url' => $r['url'], 'v' => $r['v'], 'isNew' => $r['isNew']];
    }

    /** Undo, in the action plan: the page is as it was, and its things wait for the admin (the app does not do them again by itself). */
    public static function undoPage(SeoPageChange $c, string $who): void
    {
        if ($c->undoneAt) {
            throw new RuntimeException('This change was already undone.');
        }
        $store = ContentStore::byKey((string) $c->store);
        if (!$store) {
            throw new RuntimeException('DS AXIS cannot change this page any more.');
        }
        $store->undo($c, $who);
        $c->update(['undoneAt' => Carbon::now(), 'undoneBy' => mb_substr($who, 0, 80)]);
        Growth::undone($c);
        \App\Modules\SeoManager\Services\PictureMend::undone($c);
        \App\Modules\SeoManager\Services\Growth\AneeRefit::undone($c);
        SeoSite::where('id', $c->siteId)->update(['sitemapDueAt' => Carbon::now()->addMinutes(3), 'sitemapTries' => 0]);
        foreach (SeoPlanItem::active()->whereIn('id', $c->itemIds ?: [0])->get() as $i) {
            $b = SeoPlanBatch::active()->find($i->batchId);
            if ($i->status === SeoPlanItem::DONE && $b && ($b->status === SeoPlanBatch::OPEN || PlanResults::closedByItself($b))) {
                Plans::reopen($i);   // (a batch DS AXIS archived by itself comes back to Batches with it)
                $i->update(['note' => null]);
            }
            if ($i->status === SeoPlanItem::TODO) {
                $i->update(['agentState' => 'not_possible', 'agentNote' => 'You undid the change to ' . $c->url . '. Write in the note for the AI what should be different and press Try again, or skip this one.', 'agentAt' => Carbon::now()]);
            }
        }
    }

    /** What the app did with a thing: fixed (pushed, or $changes: the pages saved), not_possible, failed, held. */
    public static function result(SeoAppRun $run, SeoPlanItem $i, string $state, ?string $note, ?string $commit, array $changes = []): string
    {
        $note = $note !== null ? mb_substr(trim($note), 0, 2000) : null;
        $now = Carbon::now();
        switch ($state) {
            case 'already':   // nothing had to change: done, and looked at on the live website like the rest
            case 'fixed':
                $pages = $changes ? SeoPageChange::active()->where('runId', $run->id)->whereIn('id', array_map('intval', $changes))->get()->filter(fn ($c) => in_array($i->id, $c->itemIds ?: [], true)) : collect();
                if ($state === 'fixed' && $pages->isEmpty() && (!$commit || !preg_match('/^[0-9a-f]{7,64}$/i', $commit))) {
                    throw new RuntimeException('A fixed thing needs the commit that was pushed, or the pages that were saved.');
                }
                if ($i->status === SeoPlanItem::TODO) {
                    Plans::done($i, self::WHO, optional($pages->firstWhere('isNew', true))->url, mb_substr($state === 'already' ? 'It was so already. ' . $note : ($note ? 'Fixed by the desktop app: ' . $note : 'Fixed by the desktop app.'), 0, 1000));
                }
                // the site goes live in a few minutes: the first look waits for it
                $i->update(['agentState' => 'fixed', 'agentNote' => $note, 'agentAt' => $now, 'agentCommit' => $commit ? strtolower($commit) : null, 'nextCheckAt' => $now->copy()->addMinutes($pages->isEmpty() ? self::DEPLOY_MINUTES + 5 : 12)]);
                Growth::placed($i->fresh());
                $run->count('fixed');

                return 'Marked done. DS AXIS looks at the live website in about ' . (self::DEPLOY_MINUTES + 5) . ' minutes.';
            case 'not_possible':
                $i->update(['agentState' => 'not_possible', 'agentNote' => $note ?: 'It cannot be done in the site\'s code.', 'agentAt' => $now]);
                $run->count('notPossible');

                return 'Kept as not possible here. "Try again" on it in the action plan asks again.';
            case 'failed':
                if ($i->status === SeoPlanItem::DONE && $i->agentState === 'fixed') {
                    Plans::reopen($i);   // the site did not open after the push: the app took its change back
                    $i->update(['note' => null, 'agentCommit' => null]);
                }
                $i->update(['agentState' => 'failed', 'agentNote' => $note ?: 'It did not work.', 'agentAt' => $now, 'agentTries' => (int) $i->agentTries + 1]);
                $run->count('failed');

                return (int) $i->agentTries >= self::MAX_TRIES ? 'Failed ' . self::MAX_TRIES . ' times: it waits for "Try again".' : 'Tried again next run.';
            case 'held':
                $i->update(['agentState' => 'held', 'agentNote' => $note ?: 'Waiting.', 'agentAt' => $now]);
                $run->count('held');

                return 'Waiting. It is looked at again next run.';
        }
        throw new RuntimeException('Unknown state.');
    }

    /** A site's code went to its git host: its sitemap goes to Google once it is live. */
    public static function pushed(SeoAppRun $run, SeoSite $site): void
    {
        $site->update(['sitemapDueAt' => Carbon::now()->addMinutes(self::DEPLOY_MINUTES), 'sitemapTries' => 0]);
        $run->count('pushed');
    }

    /**
     * seo:work: a batch switched ready in which nothing is left to do is done, as if the admin marked
     * it so, and Reports > Batches records what changes after it. At once since 2026-12-29 (it waited a
     * day): a change taken back or undone later brings the batch back to Batches (Plans::reopen). The
     * done things are still looked at on the live website from Archived. One with things that need a
     * person stays open for them.
     */
    public static function closeFinished(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $n = 0;
        foreach (SeoPlanBatch::active()->where('status', SeoPlanBatch::OPEN)->where('readyToFix', true)->orderBy('id')->get() as $b) {
            $items = SeoPlanItem::active()->where('batchId', $b->id)->get(['id', 'status', 'doneAt']);
            // done as soon as all is done (2026-12-29): a fix taken back or undone later brings it back (Plans::reopen)
            if (!$items->contains('status', SeoPlanItem::DONE) || $items->contains('status', SeoPlanItem::TODO)) {
                continue;
            }
            PlanResults::close($b, self::WHO);
            Plans::forget((int) $b->usersId);
            $n++;
        }

        return $n;
    }

    /** "Try again": the app looks at it again next run. */
    public static function retry(SeoPlanItem $i): void
    {
        $i->update(['agentState' => null, 'agentNote' => null, 'agentAt' => null, 'agentTries' => 0]);
    }
}
