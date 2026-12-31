<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoAccountChange;
use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoPageChange;
use App\Modules\SeoManager\Models\SeoPlan;
use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Accounts\AccountWork;
use App\Modules\SeoManager\Services\Accounts\OwnerIp;
use App\Modules\SeoManager\Services\Desktop\Content\ContentStore;
use App\Modules\SeoManager\Services\Desktop\DesktopApp;
use App\Modules\SeoManager\Services\Growth\Growth;
use App\Modules\SeoManager\Services\Plans\PlanChecks;
use App\Modules\SeoManager\Services\Plans\PlanDrafts;
use App\Modules\SeoManager\Services\Plans\PlanMaker;
use App\Modules\SeoManager\Services\Plans\PlanNotes;
use App\Modules\SeoManager\Services\Plans\PlanOwn;
use App\Modules\SeoManager\Services\Plans\PlanResults;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\Plans\TaskGroups;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Support\SeoExport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * SEO Manager > Action plan: per company, the one list of what there is to do (found in all the
 * data together): one batch per analysis, its things in task groups; what a check finds later goes
 * into the newest open batch by itself (PlanIntake). A thing marked done is looked at
 * on the website again and again (PlanChecks); a batch marked done goes to Reports > Batches with what changed after it.
 */
class PlansController extends SeoController
{
    const BATCHES_A_PAGE = 10;

    protected function installed(): bool
    {
        return parent::installed() && Plans::installed();
    }

    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        OwnerIp::seen($request, $this->uid());   // for a step about internal traffic: the admin's own address
        $companies = $this->companies();
        $site = $request->filled('siteId') ? $this->site($request->siteId) : null;
        $key = $site ? $site->businessKey : (string) $request->business;

        return view('seo::plans', [
            'companies' => $companies,
            'business' => isset($companies[$key]) ? $key : $this->first($companies),
            'batchId' => (int) $request->batch ?: null,
            'view' => in_array((string) $request->view, ['active', 'archived'], true) ? (string) $request->view : '',   // Batches or Archived; '' = where ?batch= is
            'itemId' => (int) $request->item ?: null,
            'articleId' => (int) $request->article ?: null,   // an article to open (old links to Content growth come here)
            'siteId' => $site && count($companies[$key]['sites'] ?? []) > 1 ? $site->id : null,   // shows that website's things only
            'page' => max(1, (int) $request->page),
            'groups' => TaskGroups::brief(),
            'aiReady' => (new SeoAi(SeoSetting::for($this->uid())))->ready(),
            'app' => $this->app(),
            'own' => PlanOwn::ready() ? ['groups' => PlanOwn::GROUPS, 'ready' => DesktopApp::ready() && (bool) SeoSetting::for($this->uid())->readyNew] : null,
        ]);
    }

    /** The desktop app, for the "Ready to be fixed" switch: is it set up, and when does it run next. */
    private function app(): ?array
    {
        if (!DesktopApp::ready()) {
            return null;
        }
        $s = SeoSetting::for($this->uid());
        $when = DesktopApp::schedule($s);

        return ['paired' => $s->appStatus()['paired'], 'online' => $s->appStatus()['online'], 'on' => $when['on'], 'label' => $when['label'], 'next' => $when['next'], 'whenReady' => $when['whenReady'],
            'settings' => route('seo.settings') . '#app', 'maxTries' => DesktopApp::MAX_TRIES];
    }

    /** The desktop app's run that is going on now, so the page follows it: {since, fixed}. */
    private function fixing(): ?array
    {
        $run = DesktopApp::ready() ? DesktopApp::running($this->uid()) : null;

        return $run ? ['since' => $run->toBrief()['startedAt'], 'fixed' => (int) ($run->stats['fixed'] ?? 0), 'machine' => $run->machine] : null;
    }

    /** The company to open with: one with something not seen, then one with work to do, then the first. */
    private function first(array $companies): ?string
    {
        foreach (['notSeen', 'todo'] as $k) {
            foreach ($companies as $c) {
                if ($c[$k] > 0) {
                    return $c['key'];
                }
            }
        }

        return array_key_first($companies);
    }

    /** The companies that have a website here, each with its numbers. Keyed by business key. */
    private function companies(): array
    {
        $sites = $this->sites()->groupBy('businessKey');
        $open = SeoPlanBatch::active()->forUser($this->uid())->get(['id', 'businessKey', 'status']);
        $items = SeoPlanItem::active()->whereIn('batchId', $open->pluck('id'))->selectRaw('batchId, status, checkState, COUNT(*) as n')->groupBy('batchId', 'status', 'checkState')->get()->groupBy('batchId');
        $busy = SeoPlan::active()->forUser($this->uid())->whereIn('status', [SeoPlan::COLLECTING, SeoPlan::ANALYZING])->pluck('businessKey')->flip();
        $out = [];
        foreach ($this->businesses() as $b) {
            if (!isset($sites[$b['key']])) {
                continue;
            }
            $mine = $open->where('businessKey', $b['key']);
            $rows = $mine->flatMap(fn ($x) => $items[$x->id] ?? []);
            $out[$b['key']] = $b + [
                'sites' => $sites[$b['key']]->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'url' => $s->url, 'host' => $s->host, 'score' => $s->score,
                    'checkedAt' => $s->lastAnalyzedAt ? Carbon::parse($s->lastAnalyzedAt)->timezone('Asia/Manila')->format('Y-m-d H:i') : null])->values()->all(),
                'batches' => $mine->where('status', SeoPlanBatch::OPEN)->count(),
                'doneBatches' => $mine->where('status', SeoPlanBatch::DONE)->count(),
                'todo' => (int) $mine->where('status', SeoPlanBatch::OPEN)->flatMap(fn ($x) => $items[$x->id] ?? [])->where('status', SeoPlanItem::TODO)->sum('n'),
                'notSeen' => (int) $rows->where('status', SeoPlanItem::DONE)->whereIn('checkState', [SeoPlanItem::MISSING, SeoPlanItem::BACK])->sum('n'),
                'busy' => isset($busy[$b['key']]),
            ];
        }

        return $out;
    }

    /**
     * One company: its analysis, a page of its batches (the newest first) and the things of the one
     * that is open. batchId: the open one (its page is shown), 0 = none (then page counts), left
     * out = the newest with work in it. view: 'active' (Batches: the open ones) or 'archived' (Archived:
     * the ones marked done, by the button or by themselves when everything in them was done,
     * PlanResults::archiveFinished); left out = where the asked batch is, else Batches. A batch asked for
     * that is not in the view (archived while the page was open) is not opened.
     */
    public function data(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        if (!$request->boolean('poll')) {
            Plans::sync($this->uid());   // what an Approve button or a check changed since
            OwnerIp::seen($request, $this->uid());
        }
        $companies = $this->companies();
        $key = (string) $request->business;
        if (!isset($companies[$key])) {
            return $this->fail('This company has no website in SEO Manager.', 404);
        }
        $plan = SeoPlan::active()->forUser($this->uid())->where('businessKey', $key)->orderByDesc('id')->first();
        $last = $plan && $plan->status === SeoPlan::DONE ? $plan
            : SeoPlan::active()->forUser($this->uid())->where('businessKey', $key)->where('status', SeoPlan::DONE)->orderByDesc('id')->first();
        $all = SeoPlanBatch::active()->forUser($this->uid())->where('businessKey', $key)->orderByDesc('number')->orderByDesc('id')->get(array_merge(['id', 'planId', 'number', 'status', 'startedAt'], PlanOwn::ready() ? ['label'] : []));
        $none = (string) $request->batchId === '0';
        $asked = $none || !$request->filled('batchId') ? null : $all->firstWhere('id', (int) $request->batchId);
        $view = in_array((string) $request->view, ['active', 'archived'], true) ? (string) $request->view
            : ($asked && $asked->status === SeoPlanBatch::DONE ? 'archived' : 'active');
        $list = $all->filter(fn ($b) => ($b->status === SeoPlanBatch::DONE) === ($view === 'archived'))->values();
        // a batch that is gone (deleted): the usual one; one in the other view (archived while the page was open): none
        $batch = $none ? null : ($asked ? ($list->contains('id', $asked->id) ? $asked : null) : ($view === 'active' ? $list->first() : null));
        $pages = max(1, (int) ceil($list->count() / self::BATCHES_A_PAGE));
        $page = $batch ? intdiv((int) $list->search(fn ($b) => $b->id === $batch->id), self::BATCHES_A_PAGE) + 1 : min($pages, max(1, (int) $request->page));
        $batches = SeoPlanBatch::whereIn('id', $list->forPage($page, self::BATCHES_A_PAGE)->pluck('id')->all() ?: [0])->orderByDesc('number')->orderByDesc('id')->get();
        $items = SeoPlanItem::active()->whereIn('batchId', $batches->pluck('id'))->get(['id', 'batchId', 'status', 'checkState', 'siteId', 'doneAt'])->groupBy('batchId');

        return $this->ok('OK', [
            'companies' => array_values($companies),
            'business' => $key,
            'plan' => $plan ? $this->planBrief($plan) : null,
            'last' => $last ? ['id' => $last->id, 'at' => optional($last->finishedAt)->timezone('Asia/Manila')?->format('Y-m-d H:i'), 'ai' => $last->aiSource,
                'sites' => $last->stats['sites'] ?? [], 'items' => $last->stats['items'] ?? 0, 'groups' => $last->stats['groups'] ?? 0, 'batch' => $last->stats['batch'] ?? null,
                'batchId' => optional($all->firstWhere('planId', $last->id))->id] : null,
            'batches' => $batches->map(fn (SeoPlanBatch $b) => $this->batchBrief($b, collect($items[$b->id] ?? [])))->values()->all(),
            'pager' => ['page' => $page, 'pages' => $pages, 'total' => $list->count(), 'perPage' => self::BATCHES_A_PAGE],
            'view' => $view,
            'views' => ['active' => $all->where('status', SeoPlanBatch::OPEN)->count(), 'archived' => $all->where('status', SeoPlanBatch::DONE)->count()],
            'openBatches' => $all->where('status', SeoPlanBatch::OPEN)->map(fn (SeoPlanBatch $b) => ['id' => $b->id, 'name' => $b->name(), 'started' => (bool) $b->startedAt])->values()->all(),
            'batchId' => $batch ? $batch->id : null,
            'fixing' => $this->fixing(),
            'changes' => SeoFixLog::forUser($this->uid())->whereIn('siteId', array_column($companies[$key]['sites'], 'id'))->count(),
        ] + ($batch ? $this->batchItems($batch) : ['items' => [], 'issues' => new \stdClass()]));
    }

    /**
     * A batch for the list. Archived: whether it moved there by itself. Open with nothing left to do: whether it
     * moves to Archived by itself in a minute ('soon'), or why not (archive: {why}; PlanResults::finished).
     */
    private function batchBrief(SeoPlanBatch $b, $items): array
    {
        $out = $b->toBrief($items) + ['byItself' => PlanResults::closedByItself($b)];
        if ($b->status === SeoPlanBatch::OPEN && $out['done'] && !$out['todo']) {
            $out['archive'] = ['why' => PlanResults::finished($b) ?? 'soon'];
        }

        return $out;
    }

    private function planBrief(SeoPlan $p): array
    {
        return [
            'id' => $p->id, 'status' => $p->status, 'busy' => $p->busy(), 'error' => $p->error,
            'startedAt' => $p->created_at ? $p->created_at->format('Y-m-d H:i') : null,
            'minutes' => $p->created_at ? (int) $p->created_at->diffInMinutes(Carbon::now(), true) : 0,
            'waiting' => $p->status === SeoPlan::COLLECTING ? PlanMaker::waiting($p) : [],
            'sitesDone' => count($p->work ?: []), 'sitesTotal' => count($p->siteIds ?: []),
        ];
    }

    private function batchItems(SeoPlanBatch $batch): array
    {
        $sites = $this->sites()->keyBy('id');
        $items = SeoPlanItem::active()->where('batchId', $batch->id)->orderBy('itemOrder')->orderBy('id')->get();
        $issues = SeoIssue::whereIn('id', $items->pluck('issueIds')->flatten()->filter()->unique()->values())->get()->keyBy('id');
        $logs = SeoFixLog::whereIn('issueId', $issues->keys())->whereNull('undoneAt')->orderByDesc('id')->get()->groupBy('issueId');
        $pages = SeoExport::planPages($items);
        $wrote = $this->wrote($items);
        $changed = $this->changed($items);
        $grown = Growth::forItems($items);

        return [
            'items' => $items->map(fn (SeoPlanItem $i) => $i->toBrief($sites[$i->siteId] ?? null) + [
                'pages' => $wrote[$i->id] ?? [],
                'growth' => $grown[$i->id] ?? null,   // the article the content growth wrote for it
                'acctChanges' => $changed[$i->id] ?? [],
                'sourceNames' => array_values(array_filter(array_map(fn ($s) => PlanDrafts::SOURCE_LABEL[$s] ?? null, $i->sources ?: []))),
                'brief' => SeoExport::planBrief($i, $sites[$i->siteId] ?? null, $issues->only($i->issueIds ?: []), $i->url ? ($pages[$i->siteId . '|' . sha1($i->url)] ?? null) : null),
            ])->all(),
            'issues' => (object) $issues->map(fn (SeoIssue $i) => $i->toBrief($sites[$i->siteId] ?? null) + ['logId' => optional(optional($logs[$i->id] ?? null)->first())->id])->all(),
        ];
    }

    /** The pages the desktop app wrote for the things of a batch: [itemId => [page]]. */
    private function wrote($items): array
    {
        if ($items->isEmpty() || !Schema::hasTable('seo_page_changes')) {
            return [];
        }
        $out = [];
        $mine = $items->pluck('id')->flip();
        $rows = SeoPageChange::active()->forUser($this->uid())->whereIn('siteId', $items->pluck('siteId')->unique())
            ->orderByDesc('id')->limit(2000)->get(['id', 'itemIds', 'url', 'title', 'isNew', 'sources', 'appliedAt', 'undoneAt']);
        foreach ($rows->reverse() as $c) {
            foreach ($c->itemIds ?: [] as $id) {
                if (isset($mine[(int) $id])) {
                    $out[(int) $id][] = $c->toBrief();
                }
            }
        }

        return $out;
    }

    /** What DS AXIS changed in the admin's accounts for the things shown: [itemId => [change]]. */
    private function changed($items): array
    {
        if ($items->isEmpty() || !AccountWork::ready()) {
            return [];
        }

        return SeoAccountChange::active()->forUser($this->uid())->whereIn('itemId', $items->pluck('id'))->orderBy('id')->limit(2000)->get()
            ->groupBy('itemId')->map(fn ($g) => $g->map(fn (SeoAccountChange $c) => $c->toBrief())->values()->all())->all();
    }

    /** Puts a change DS AXIS made in the admin's accounts back (Undo). */
    public function account(Request $request)
    {
        $c = AccountWork::ready() ? SeoAccountChange::active()->forUser($this->uid())->find((int) $request->id) : null;
        if (!$c || !$this->site($c->siteId)) {
            return $this->fail('That change is not known. Reload the page.', 404);
        }
        try {
            $msg = AccountWork::undo($c, $this->who());
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        Plans::forget($this->uid());

        return $this->ok($msg);
    }

    /** What the desktop app changed on a page (GET), or put it back (POST). */
    public function page(Request $request)
    {
        $c = Schema::hasTable('seo_page_changes') ? SeoPageChange::active()->forUser($this->uid())->find((int) $request->id) : null;
        if (!$c) {
            return $this->fail('That change is not known. Reload the page.', 404);
        }
        if ($request->isMethod('post')) {
            try {
                DB::transaction(fn () => DesktopApp::undoPage($c, $this->who()));
            } catch (\RuntimeException $e) {
                return $this->fail($e->getMessage());
            }
            Plans::forget($this->uid());

            return $this->ok($c->store === 'tgblog' ? 'The new post is taken down: it is a draft in TouristGuide.ph > Blog now.'
                : ($c->isNew ? 'The new page is taken down: it is a draft in anee.io > Website pages now.' : 'The page is as it was before.'));
        }
        $store = ContentStore::byKey((string) $c->store);

        return $this->ok('OK', $c->toBrief() + ['changes' => $store ? array_slice($store->diff($c), 0, 200) : [], 'by' => $c->appliedBy]);
    }

    // ------------------------------------------------------------------ the analysis

    public function start(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $key = (string) $request->business;
        if (PlanMaker::sites($this->uid(), $key)->isEmpty()) {
            return $this->fail('Add a website of this company on Sites first.');
        }
        $old = PlanMaker::running($this->uid(), $key);
        $plan = $old ?: PlanMaker::start($this->uid(), $key);
        $id = $plan->id;
        $this->later([Plans::class, 'push'], $id);

        return $this->ok($old ? 'The analysis of this company is already on its way.' : 'Analyzing everything. It takes a few minutes; this page follows it, and you can leave it.', $this->planBrief($plan));
    }

    /** Do not wait for the checks and the research any longer: write it with what is there. */
    public function finish(Request $request)
    {
        $plan = SeoPlan::active()->forUser($this->uid())->find((int) $request->id);
        if (!$plan || !$plan->busy()) {
            return $this->fail('This analysis is finished already.', 404);
        }
        PlanMaker::tick($plan, true);
        $id = $plan->id;
        $this->later([Plans::class, 'push'], $id);

        return $this->ok('Writing the plan with the data that is there.', $this->planBrief($plan->refresh()));
    }

    // ------------------------------------------------------------------ one thing to do

    private function find($id): ?SeoPlanItem
    {
        $i = SeoPlanItem::active()->forUser($this->uid())->find((int) $id);

        return $i && $this->site($i->siteId) ? $i : null;
    }

    private function who(): string
    {
        return (string) (Auth::user()->name ?? 'you');
    }

    public function item(Request $request)
    {
        $i = $this->find($request->id);
        $batch = $i ? SeoPlanBatch::active()->find($i->batchId) : null;
        if (!$i || !$batch) {
            return $this->fail('Not found. Reload the page.', 404);
        }
        if ($request->act === 'note') {   // for the AI, in any batch: the next analysis takes it over
            return $this->note($i, (string) $request->aiNote);
        }
        if ($request->act === 'acct-do') {   // DS AXIS does it in Google Analytics / the tracked keywords, now
            OwnerIp::seen($request, $this->uid());
            if (!AccountWork::ready() || $i->status !== SeoPlanItem::TODO || $batch->status !== SeoPlanBatch::OPEN) {
                return $this->fail('Only something still to do in an open batch can be done.');
            }
            if (!AccountWork::canAsk($this->uid())) {
                return $this->fail('Add your Claude API key in SEO Manager > Settings first: the AI reads what to change.');
            }
            if (in_array($i->acctState, ['asked', 'working'], true)) {
                return $this->ok('DS AXIS is on it already.', ['item' => $i->toBrief()]);
            }
            AccountWork::ask($i);
            $uid = $this->uid();
            $this->later([AccountWork::class, 'work'], 1, 100, $uid);
            Plans::forget($uid);

            return $this->ok('DS AXIS is doing it now. This page shows what it did in a minute or two.', ['item' => $i->fresh()->toBrief()]);
        }
        if ($request->act === 'agent-retry') {   // the desktop app gave up on it: let it try again on its next run
            if (!DesktopApp::ready() || !$i->agentState) {
                return $this->fail('The desktop app has nothing written on this one.');
            }
            DesktopApp::retry($i);
            Plans::forget($this->uid());

            return $this->ok('The desktop app tries this again on its next run.', ['item' => $i->fresh()->toBrief()]);
        }
        if ($request->act === 'remove') {
            if (!PlanOwn::ready() || !PlanOwn::isOwn($i)) {
                return $this->fail('Only a thing you wrote yourself can be removed. Skip this one instead.');
            }
            if ($i->status !== SeoPlanItem::TODO) {
                return $this->fail('Only something still to do can be removed.');
            }
            $gone = DB::transaction(fn () => PlanOwn::remove($i));
            Plans::forget($this->uid());

            return $this->ok($gone ? 'Removed, and the batch with it: nothing was left in it.' : 'Removed.', ['batchGone' => $gone]);
        }
        $note = trim(mb_substr((string) $request->note, 0, 1000)) ?: null;
        // (a batch DS AXIS archived by itself comes back to Batches when a thing in it goes back on the list)
        if ($batch->status === SeoPlanBatch::DONE && $i->status !== SeoPlanItem::DONE && !PlanResults::closedByItself($batch)) {
            return $this->fail('Its batch is marked done. Open the batch again first.');
        }
        switch ((string) $request->act) {
            case 'done':
                $url = trim((string) $request->url);
                if ($url !== '') {
                    $url = self::address($url, $i, $this->site($i->siteId));
                    if (!$url) {
                        return $this->fail('That is not a web address. Copy it from the browser, starting with https://');
                    }
                }
                if ($i->asks() === 'page' && $url === '' && !$i->resultUrl) {
                    return $this->fail('Give the address of the new page, so DS AXIS can look at it.');
                }
                // the address of a link given later: it was done when it was done
                Plans::done($i, $i->doneBy ?: $this->who(), $url ?: null, $note, $i->status === SeoPlanItem::DONE ? $i->doneAt : null);
                $id = $i->id;
                $this->later([PlanChecks::class, 'look'], [$id]);

                return $this->ok('Marked done. DS AXIS looks at the website now, and again and again after that.');
            case 'reopen':
                if ($batch->status === SeoPlanBatch::DONE && !PlanResults::closedByItself($batch)) {
                    return $this->fail('Its batch is marked done. Open the batch again first.');
                }
                $back = PlanResults::closedByItself($batch);
                Plans::reopen($i);
                Growth::itemReopened($i);   // a skipped article comes back with it

                return $this->ok($back ? 'It is on the to-do list again, and its batch is back in Batches.' : 'It is on the to-do list again.');
            case 'skip':
                if ($i->status !== SeoPlanItem::TODO) {
                    return $this->fail('Only something still to do can be skipped.');
                }
                Plans::skip($i, $note);
                Growth::itemSkipped($i);   // an article: not written or published, its keyword not suggested again

                return $this->ok($i->writtenBy === Growth::BY ? 'Skipped. The article is not written or published, and its keyword is not suggested again.' : 'Skipped. Later plans leave it out.');
        }

        return $this->fail('Nothing to do.');
    }

    /**
     * The admin's own thing to do: a new one in an open batch (batchId) or in a new batch (batchId 0,
     * with a name and "ready to be fixed"), or one they wrote before, written differently (id).
     */
    public function own(Request $request)
    {
        if (!$this->installed() || !PlanOwn::ready()) {
            return $this->fail('This needs the newest update of the database. Try again in a minute.', 503);
        }
        $v = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'what' => 'nullable|string|max:' . PlanOwn::MAX_WHAT,
            'siteId' => 'required|integer',
            'url' => 'nullable|string|max:500',
            'keyword' => 'nullable|string|max:255',
            'group' => 'required|in:' . implode(',', PlanOwn::GROUPS),
            'impact' => 'required|in:' . implode(',', array_keys(SeoPlanItem::IMPACT)),
            'label' => 'nullable|string|max:120',
        ], [
            'title.required' => 'Write what has to be done.', 'title.max' => 'Keep the first line under 255 characters. The rest goes in the details.',
            'what.max' => 'The details are too long: ' . number_format(PlanOwn::MAX_WHAT) . ' characters at most.', 'siteId.required' => 'Pick the website.',
            'label.max' => 'The name of the batch is too long: 120 characters at most.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first(), 422, ['field' => array_key_first($v->errors()->toArray())]);
        }
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('That website is not known. Reload the page.', 404);
        }
        $in = $v->validated();
        $in['url'] = null;
        if (trim((string) $request->url) !== '') {
            $in['url'] = self::pageOf(trim((string) $request->url), $site);
            if (!$in['url']) {
                return $this->fail('That is not a page of ' . $site->name . '. Copy its address from the browser, or write it like /page.', 422, ['field' => 'url']);
            }
        }
        if ($request->filled('id')) {
            $i = $this->find($request->id);
            $b = $i ? SeoPlanBatch::active()->find($i->batchId) : null;
            if (!$i || !$b || !PlanOwn::isOwn($i)) {
                return $this->fail('Only a thing you wrote yourself can be edited.', 404);
            }
            if ($i->status !== SeoPlanItem::TODO || $b->status !== SeoPlanBatch::OPEN) {
                return $this->fail('It is not on the to-do list any more. Press "To do again" on it first.');
            }
            if ($site->businessKey !== $b->businessKey) {
                return $this->fail('That website is of another company.');
            }
            PlanOwn::edit($i, $site, $in);

            return $this->ok('Saved.', ['itemId' => $i->id, 'batchId' => $b->id]);
        }
        $batch = null;
        if ((int) $request->batchId) {
            $batch = SeoPlanBatch::active()->forUser($this->uid())->where('status', SeoPlanBatch::OPEN)->find((int) $request->batchId);
            if (!$batch || $batch->businessKey !== $site->businessKey) {
                return $this->fail('That batch is not open any more. Reload the page.', 404);
            }
        }
        try {
            $i = PlanOwn::add($site, $batch, $in, $this->who(), ['label' => $request->label, 'ready' => $request->boolean('ready')]);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        Plans::forget($this->uid());
        $b = $batch ?: SeoPlanBatch::find($i->batchId);

        return $this->ok($batch ? 'Added to ' . $b->name() . '.' : $b->name() . ' is made, with this in it.', ['itemId' => $i->id, 'batchId' => $b->id, 'batch' => $b->name()]);
    }

    /** "/rooms", "site.com/rooms" or a full address -> the address of a page of this website, or null. */
    private static function pageOf(string $v, $site): ?string
    {
        if (str_starts_with($v, '/') && !str_starts_with($v, '//')) {
            $v = (string) PlanDrafts::absolute($site, $v);
        } elseif (!preg_match('#^https?://#i', $v)) {
            $v = 'https://' . $v;
        }

        return mb_strlen($v) <= 500 && filter_var($v, FILTER_VALIDATE_URL) && $site->owns($v) ? $v : null;
    }

    /** The admin's own instruction for the AI on this one thing. Empty takes it away. */
    private function note(SeoPlanItem $i, string $text)
    {
        if (!PlanNotes::ready()) {
            return $this->fail('This needs the newest update of the database. Try again in a minute.', 503);
        }
        if (mb_strlen(trim($text)) > PlanNotes::MAX) {
            return $this->fail('The note is too long: ' . number_format(PlanNotes::MAX) . ' characters at most.');
        }
        $had = $i->aiNote !== null;
        PlanNotes::save($i, $text);

        return $this->ok($i->aiNote !== null ? 'Note saved. The AI follows it from now on.' : ($had ? 'Note removed.' : 'There is no note on it.'), ['aiNote' => $i->aiNote]);
    }

    /** "/rooms", "site.com/rooms" or a full address -> a full address, or null. Of the own site for a new page. */
    private static function address(string $v, SeoPlanItem $i, $site): ?string
    {
        if (str_starts_with($v, '/') && !str_starts_with($v, '//')) {
            $v = $i->asks() === 'link' ? '' : PlanDrafts::absolute($site, $v);
        } elseif (!preg_match('#^https?://#i', $v)) {
            $v = 'https://' . $v;
        }
        $v = mb_substr((string) $v, 0, 500);

        return filter_var($v, FILTER_VALIDATE_URL) && ($site->owns($v) || PlanChecks::isPublic($v)) ? $v : null;
    }

    /** Look at the website now: one thing (id), or every done thing of a batch (batchId). */
    public function check(Request $request)
    {
        $q = SeoPlanItem::active()->forUser($this->uid())->where('status', SeoPlanItem::DONE);
        if ($request->filled('batchId')) {
            $q->where('batchId', (int) $request->batchId);
        } else {
            $q->where('id', (int) $request->id);
        }
        $ids = $q->orderBy('itemOrder')->pluck('id')->all();
        if (!$ids) {
            return $this->fail('Nothing is marked done here yet.', 404);
        }
        SeoPlanItem::whereIn('id', $ids)->update(['nextCheckAt' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $this->later([PlanChecks::class, 'look'], $ids, 240);

        return $this->ok(count($ids) === 1 ? 'Looking at the website now.' : 'Looking at all ' . count($ids) . ' things on the website now.');
    }

    // ------------------------------------------------------------------ a batch

    public function batch(Request $request)
    {
        $b = SeoPlanBatch::active()->forUser($this->uid())->find((int) $request->id);
        if (!$b) {
            return $this->fail('Batch not found. Reload the page.', 404);
        }
        switch ((string) $request->act) {
            case 'done':
                if ($b->status === SeoPlanBatch::DONE) {
                    return $this->fail('This batch is marked done already.');
                }
                if (!SeoPlanItem::active()->where('batchId', $b->id)->where('status', SeoPlanItem::DONE)->exists()) {
                    return $this->fail('Mark at least one thing in it done first.');
                }
                $left = PlanResults::close($b, $this->who());
                Plans::forget($this->uid());

                return $this->ok($b->name() . ' is done and in Archived now. ' . ($left ? $left . ' thing' . ($left === 1 ? ' was' : 's were') . ' not done: the next analysis plans ' . ($left === 1 ? 'it' : 'them') . ' again. ' : '')
                    . 'Reports > Batches records what changes after it.', ['left' => $left]);
            case 'reopen':
                if ($b->status !== SeoPlanBatch::DONE) {
                    return $this->fail('This batch is open already.');
                }
                $gone = DB::transaction(fn () => PlanResults::reopen($b));

                return $this->ok($b->name() . ' is open again, back in Batches. Its results start over when you mark it done.'
                    . ($gone ? ' ' . $gone . ' thing' . ($gone === 1 ? ' it had is' : 's it had are') . ' in a newer batch now, so only that one keeps ' . ($gone === 1 ? 'it' : 'them') . '.' : ''));
            case 'ready':
                if (!DesktopApp::ready()) {
                    return $this->fail('The desktop app is not installed on the server yet.', 503);
                }
                if ($b->status !== SeoPlanBatch::OPEN) {
                    return $this->fail('Only an open batch can be fixed.');
                }
                $on = $request->boolean('on');
                $b->update($on ? ['readyToFix' => true, 'readyAt' => Carbon::now(), 'readyBy' => mb_substr($this->who(), 0, 120)] : ['readyToFix' => false, 'readyAt' => null, 'readyBy' => null]);
                Plans::forget($this->uid());
                $s = SeoSetting::for($this->uid());
                $when = DesktopApp::schedule($s);

                // (2026-12-31) "Also as soon as a batch is ready": the app starts on it at its next look
                $soon = $when['readyBatch'] !== null ? ($s->appStatus()['online'] ? 'The desktop app starts on it within about ' . (DesktopApp::SETTLE_MINUTES + 5) . ' minutes.'
                    : 'The desktop app starts on it as soon as your computer is on and the app is running.') : null;

                return $this->ok($on ? $b->name() . ' is ready to be fixed. ' . (!$s->appStatus()['paired'] ? 'Set up the desktop app in Settings, then it fixes it.'
                        : ($soon ?: ($when['on'] ? 'The desktop app fixes it on its next run (' . $when['next'] . ').' : 'Automatic fixing is off in Settings: press Fix now there, or switch it on.')))
                    : $b->name() . ' is not ready to be fixed any more: the desktop app leaves it alone.', ['batch' => $b->fresh()->toBrief()]);
            case 'delete':
                SeoPlanItem::where('batchId', $b->id)->update(['delete_status' => 'deleted', 'updated_at' => Carbon::now()]);
                $b->update(['delete_status' => 'deleted']);
                Plans::forget($this->uid());

                return $this->ok($b->name() . ' is deleted. The next analysis brings back what still has to be done.');
        }

        return $this->fail('Nothing to do.');
    }

    /** A batch, or everything still to do for a company, as a CSV file with a brief for an AI on each row. */
    public function export(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        // 2026-12-29, the user: "for the download csv have an option to download only those not yet done and if what
        // company". only: todo (what is not done yet) or all (done, skipped and not done); business: a company or "all";
        // batches: open (Batches) or all (Archived too). One batch: everything in it unless only=todo; a company: what is
        // still to do in its open batches unless asked otherwise.
        $companies = $this->companies();
        $q = SeoPlanBatch::active()->forUser($this->uid())->orderBy('businessKey')->orderBy('number');
        $date = Carbon::now('Asia/Manila')->format('Y-m-d');
        $todo = $request->filled('only') ? $request->query('only') === 'todo' : !$request->filled('batchId');
        if ($request->filled('batchId')) {
            $batches = $q->where('id', (int) $request->batchId)->get();
            $items = SeoPlanItem::active()->whereIn('batchId', $batches->pluck('id'))->when($todo, fn ($w) => $w->where('status', SeoPlanItem::TODO));
            $file = $batches->isEmpty() ? '' : 'seo-plan-' . $batches[0]->businessKey . '-batch-' . $batches[0]->number . ($todo ? '-to-do' : '') . '-' . $date . '.csv';
        } else {
            $key = (string) $request->business;
            $every = $key === 'all';
            $archived = $request->query('batches') === 'all';
            $batches = $every || isset($companies[$key])
                ? $q->whereIn('businessKey', $every ? array_keys($companies) : [$key])->when(!$archived, fn ($w) => $w->where('status', SeoPlanBatch::OPEN))->get()
                : collect();
            $items = SeoPlanItem::active()->whereIn('batchId', $batches->pluck('id'))->when($todo, fn ($w) => $w->where('status', SeoPlanItem::TODO));
            $file = 'seo-plan-' . ($every ? 'every-company' : $key) . '-' . ($todo ? 'to-do' : 'everything') . ($archived ? '-with-archived' : '') . '-' . $date . '.csv';
        }
        if ($batches->isEmpty()) {
            return $this->fail('There is no batch to export.', 404);
        }

        return SeoExport::plan($items, $batches->keyBy('id'), $this->sites()->keyBy('id'), $file);
    }

    /** A batch as a .zip: one CSV file per task group. */
    public function zip(Request $request)
    {
        $b = $this->installed() ? SeoPlanBatch::active()->forUser($this->uid())->find((int) $request->batchId) : null;
        if (!$b) {
            return $this->fail('There is no batch to export.', 404);
        }
        try {
            $path = SeoExport::planZip($b, $this->sites()->keyBy('id'));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->download($path, 'seo-plan-' . $b->businessKey . '-batch-' . $b->number . '-' . Carbon::now('Asia/Manila')->format('Y-m-d') . '.zip', ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store, private'])->deleteFileAfterSend(true);
    }
}
