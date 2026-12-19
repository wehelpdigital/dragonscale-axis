<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\KeywordImport;
use App\Modules\SeoManager\Services\SeoAi;
use App\Modules\SeoManager\Services\UbResearch;
use App\Modules\SeoManager\Services\Ubersuggest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Ubersuggest research: the automatic research of every site (UbResearch: the look-ups, then the
 * AI's analysis of all of it together), everything Ubersuggest answered, and look-ups by hand.
 * Asking Ubersuggest needs its connection (Settings > Ubersuggest).
 */
class ResearchController extends SeoController
{
    const TABS = ['keyword' => 'Keywords', 'competitor' => 'Competitors', 'opportunity' => 'Link-building opportunities', 'backlink' => 'Backlinks', 'top_page' => 'Top pages'];

    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }

        return view('seo::research', [
            'sites' => $this->sites()->map->toBrief()->values()->all(),
            'siteId' => (int) $request->siteId ?: null,
            'reportId' => (int) $request->report ?: null,
            'tabs' => self::TABS,
            'kinds' => array_intersect_key(Ubersuggest::KINDS, array_flip(Ubersuggest::QUEUEABLE)),
            'ub' => SeoSetting::for($this->uid())->ubStatus(),
            'ubBase' => rtrim((string) config('seo.ubersuggest.base'), '/'),
        ]);
    }

    public function data(Request $request)
    {
        $uid = $this->uid();
        $siteIds = $this->sites()->pluck('id');
        $tab = array_key_exists((string) $request->tab, self::TABS) ? $request->tab : 'keyword';
        $q = SeoUbItem::forUser($uid)->where('kind', $tab);
        if ($request->filled('siteId')) {
            $site = $this->site($request->siteId);
            if (!$site) {
                return $this->fail('Site not found.', 404);
            }
            $q->where('siteId', $site->id);
        }
        if ($request->filled('query')) {
            $q->where('query', (string) $request->query('query'));
        }
        if ($request->filled('q')) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr((string) $request->q, 0, 100)) . '%';
            $q->where(fn ($w) => $w->where('keyword', 'like', $term)->orWhere('domain', 'like', $term)->orWhere('url', 'like', $term));
        }
        $order = ['keyword' => 'volume', 'competitor' => 'traffic', 'opportunity' => 'authority', 'backlink' => 'authority', 'top_page' => 'traffic'][$tab];
        $total = (clone $q)->count();
        $page = max(1, (int) $request->page);
        $rows = $q->orderByRaw($order . ' IS NULL')->orderByDesc($order)->orderByDesc('id')->skip(($page - 1) * 100)->take(100)->get();

        $counts = SeoUbItem::forUser($uid)->when($request->filled('siteId'), fn ($w) => $w->where('siteId', (int) $request->siteId))
            ->selectRaw('kind, count(*) n')->groupBy('kind')->pluck('n', 'kind');
        $queries = SeoUbItem::forUser($uid)->where('kind', $tab)->when($request->filled('siteId'), fn ($w) => $w->where('siteId', (int) $request->siteId))
            ->whereNotNull('query')->selectRaw('query, count(*) n')->groupBy('query')->orderByDesc('n')->limit(50)->pluck('n', 'query');
        $jobs = SeoExtJob::forUser($uid)->orderByDesc('id')->limit(30)->get();
        $sites = $this->sites()->keyBy('id');

        return $this->ok('OK', [
            'rows' => $rows->map(fn (SeoUbItem $i) => [
                'id' => $i->id, 'keyword' => $i->keyword, 'domain' => $i->domain, 'url' => $i->url, 'volume' => $i->volume,
                'difficulty' => $i->difficulty, 'cpc' => $i->cpc, 'traffic' => $i->traffic, 'authority' => $i->authority,
                'query' => $i->query, 'site' => optional($sites[$i->siteId] ?? null)->name, 'extra' => $i->extra ?: [],
            ])->all(),
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / 100),
            'counts' => $counts,
            'queries' => $queries,
            'jobs' => $jobs->map(fn (SeoExtJob $j) => [
                'id' => $j->id, 'kind' => $j->kind, 'kindLabel' => Ubersuggest::KINDS[$j->kind] ?? $j->kind, 'query' => $j->query, 'status' => $j->status,
                'site' => optional($sites[$j->siteId] ?? null)->name, 'captured' => $j->captured, 'error' => $j->error, 'url' => $j->url,
                'at' => $j->created_at ? $j->created_at->format('Y-m-d H:i') : null,
            ])->all(),
            'captures' => SeoUbCapture::forUser($uid)->count(),
            'lastCapture' => optional(SeoUbCapture::forUser($uid)->orderByDesc('id')->first(['created_at']))->created_at?->format('Y-m-d H:i'),
            'ub' => SeoSetting::for($uid)->ubStatus(),
        ]);
    }

    public function queue(Request $request)
    {
        $kind = (string) $request->kind;
        if (!in_array($kind, Ubersuggest::QUEUEABLE, true)) {
            return $this->fail('Pick what to look up.');
        }
        $site = $request->filled('siteId') ? $this->site($request->siteId) : null;
        if ($request->filled('siteId') && !$site) {
            return $this->fail('Site not found.', 404);
        }
        $query = trim((string) $request->input('query'));
        if ($kind !== 'keyword_ideas') {
            $query = $query !== '' ? \App\Modules\SeoManager\Models\SeoSite::hostOf($query) : ($site ? $site->host : '');
            if ($query === '' || !str_contains($query, '.')) {
                return $this->fail('Type a domain, like touristguide.ph.');
            }
        } elseif ($query === '' || mb_strlen($query) > 120) {
            return $this->fail('Type a keyword (up to 120 characters).');
        }
        if ($no = $this->notConnected()) {
            return $no;
        }
        $job = Ubersuggest::queue($this->uid(), $site, $kind, $query);
        $this->runSoon();

        return $this->ok($job->wasRecentlyCreated ? 'Asking Ubersuggest. The answer is here in a moment.' : 'That look-up is already on its way.', ['id' => $job->id]);
    }

    /** The answer when Ubersuggest has to be connected first; null when it is. */
    private function notConnected()
    {
        $ub = SeoSetting::for($this->uid())->ubStatus();

        return $ub['connected'] ? null : $this->fail($ub['problem'] ?: 'Connect Ubersuggest first: SEO Manager > Settings > Ubersuggest.', 422, ['connect' => route('seo.ubersuggest.connect')]);
    }

    public function cancel(Request $request)
    {
        $job = SeoExtJob::forUser($this->uid())->whereIn('status', [SeoExtJob::QUEUED, SeoExtJob::SENT])->find((int) $request->id);
        if (!$job) {
            return $this->fail('That look-up is not waiting any more.', 404);
        }
        $job->update(['status' => SeoExtJob::FAILED, 'error' => 'Cancelled.']);

        return $this->ok('Cancelled.');
    }

    /** Ticked keyword ideas (ids) or a report's keywords (keywords) -> the site's tracked keywords. */
    public function track(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick the site to track them for.', 404);
        }
        $ids = array_slice(array_filter(array_map('intval', (array) $request->input('ids', []))), 0, 2000);
        $words = array_slice(array_values(array_filter(array_map(fn ($k) => mb_strtolower(trim(mb_substr((string) $k, 0, 190))), (array) $request->input('keywords', [])))), 0, 200);
        if (!$ids && !$words) {
            return $this->fail('Tick the keywords to track.');
        }
        if ($words) {
            // with Ubersuggest's numbers when it has them
            $known = SeoUbItem::forUser($this->uid())->where('kind', 'keyword')->whereIn('keyword', $words)->orderByDesc('id')->get()->keyBy(fn ($i) => mb_strtolower($i->keyword));
            $rows = array_map(fn ($k) => ['keyword' => $k, 'volume' => $known[$k]->volume ?? null, 'difficulty' => $known[$k]->difficulty ?? null, 'cpc' => $known[$k]->cpc ?? null], $words);
        } else {
            $items = SeoUbItem::forUser($this->uid())->whereIn('id', $ids)->whereNotNull('keyword')->get();
            $rows = $items->map(fn ($i) => ['keyword' => $i->keyword, 'volume' => $i->volume, 'difficulty' => $i->difficulty, 'cpc' => $i->cpc])->all();
        }
        $r = KeywordImport::save($site, $rows, 'ubersuggest');

        return $this->ok($r['added'] . ' added to ' . $site->name . '\'s tracked keywords, ' . $r['updated'] . ' already there.', $r);
    }

    // ------------------------------------------------------------------ automatic research

    /** Every site with its latest research (moved on first), the settings, and whether Ubersuggest is connected. */
    public function auto(Request $request)
    {
        if (!Schema::hasTable('seo_research')) {
            return $this->fail('Run the database update first (php artisan migrate).', 503);
        }
        $uid = $this->uid();
        foreach (SeoResearch::active()->forUser($uid)->where('status', SeoResearch::COLLECTING)->get() as $r) {
            $this->analyzeSoon(UbResearch::tick($r));
        }
        $s = SeoSetting::for($uid);
        $every = $s->researchEvery();
        $rows = $this->sites()->map(function ($site) use ($s, $every) {
            $last = SeoResearch::active()->where('siteId', $site->id)->orderByDesc('id')->first();
            $lastDone = $last && $last->status === SeoResearch::DONE ? $last : SeoResearch::active()->where('siteId', $site->id)->where('status', SeoResearch::DONE)->orderByDesc('id')->first();
            $next = null;
            if ($s->autoResearch && (!$last || !in_array($last->status, [SeoResearch::COLLECTING, SeoResearch::ANALYZING], true))) {
                $at = !$last || ($last->status === SeoResearch::FAILED && $s->ubConnectedAt && $last->created_at->lte($s->ubConnectedAt)) ? Carbon::now()
                    : $last->created_at->copy()->addDays($last->status === SeoResearch::FAILED ? 1 : $every);
                $next = !$s->ub() ? 'once connected' : ($at->lte(Carbon::now()) ? 'due now' : $at->timezone('Asia/Manila')->format('Y-m-d'));
            }

            return [
                'site' => $site->toBrief(),
                'research' => $last ? $last->toBrief(false) : null,
                'lastDone' => $lastDone && $lastDone->id !== optional($last)->id ? ['id' => $lastDone->id, 'analyzedAt' => optional($lastDone->analyzedAt)->timezone('Asia/Manila')?->format('Y-m-d H:i')] : null,
                'next' => $next,
            ];
        })->values()->all();

        return $this->ok('OK', [
            'sites' => $rows,
            'auto' => (bool) $s->autoResearch,
            'every' => $every,
            'ub' => $s->ubStatus(),
            'ai' => (new SeoAi($s))->ready(),
        ]);
    }

    /** One research with its report, and which of its keywords are tracked now. */
    public function report(Request $request)
    {
        $r = SeoResearch::active()->forUser($this->uid())->find((int) $request->id);
        $site = $r ? $this->site($r->siteId) : null;
        if (!$r || !$site) {
            return $this->fail('That research is not there any more.', 404);
        }
        $brief = $r->toBrief();
        $tracked = SeoKeyword::active()->where('siteId', $site->id)->pluck('keyword')->map(fn ($k) => mb_strtolower($k))->flip();
        if (!empty($brief['report']['keywordGaps'])) {
            foreach ($brief['report']['keywordGaps'] as &$g) {
                $g['tracked'] = isset($tracked[mb_strtolower($g['keyword'])]);
            }
            unset($g);
        }
        $brief['openTodos'] = SeoIssue::active()->where('siteId', $site->id)->whereIn('code', UbResearch::CODES)
            ->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->count();

        return $this->ok('OK', ['site' => $site->toBrief(), 'research' => $brief]);
    }

    /** Research one site now, or every site (all=1). */
    public function start(Request $request)
    {
        if (!Schema::hasTable('seo_research')) {
            return $this->fail('Run the database update first (php artisan migrate).', 503);
        }
        $sites = $request->boolean('all') ? $this->sites() : collect([$this->site($request->siteId)])->filter();
        if ($sites->isEmpty()) {
            return $this->fail($request->boolean('all') ? 'Add a website first.' : 'Site not found.', 404);
        }
        if ($no = $this->notConnected()) {
            return $no;
        }
        $new = 0;
        $last = null;
        foreach ($sites as $site) {
            $r = UbResearch::start($site, 'manual');
            $new += $r->wasRecentlyCreated ? 1 : 0;
            $last = $r;
        }
        $this->runSoon();
        $msg = $new ? ($request->boolean('all') ? 'Research started for ' . $new . ' site(s).' : 'Research started.') . ' Ubersuggest is being asked now (a few minutes a site); then the AI reads it all and writes the plan.'
            : 'A research of ' . ($sites->count() > 1 ? 'every site' : 'this site') . ' is already on its way.';

        return $this->ok($msg, ['id' => optional($last)->id, 'research' => $last ? $last->toBrief(false) : null]);
    }

    /** Stop waiting for the look-ups still out, and analyze what came in. */
    public function finish(Request $request)
    {
        $r = SeoResearch::active()->forUser($this->uid())->find((int) $request->id);
        if (!$r || $r->status !== SeoResearch::COLLECTING) {
            return $this->fail('That research is not waiting for look-ups any more.', 404);
        }
        $r = UbResearch::finishNow($r);
        $this->analyzeSoon($r);

        return $this->ok($r->status === SeoResearch::FAILED ? 'Nothing had come in yet, so there is nothing to analyze.' : 'Analyzing what came in. The report is ready in a minute or two.', $r->toBrief(false));
    }

    /** The waiting look-ups are asked after this answer is sent, and what is ready is analyzed (seo:work goes on with the rest). */
    private function runSoon(): void
    {
        if (!config('seo.run_after_response', true)) {
            return;
        }
        $uid = $this->uid();
        dispatch(function () use ($uid) {
            @set_time_limit(0);
            @ignore_user_abort(true);
            UbResearch::runFor($uid);
        })->afterResponse();
    }

    /** A research whose look-ups are in is analyzed after this answer is sent (seo:work does it too). */
    private function analyzeSoon(SeoResearch $r): void
    {
        if ($r->status !== SeoResearch::ANALYZING || !config('seo.run_after_response', true)) {
            return;
        }
        $id = $r->id;
        dispatch(function () use ($id) {
            @set_time_limit(0);
            @ignore_user_abort(true);
            $x = SeoResearch::find($id);
            if ($x) {
                UbResearch::analyze($x);
            }
        })->afterResponse();
    }
}
