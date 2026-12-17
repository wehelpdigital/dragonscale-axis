<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoExtJob;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoUbCapture;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\KeywordImport;
use App\Modules\SeoManager\Services\Ubersuggest;
use Illuminate\Http\Request;

/** Ubersuggest research: what the SEO Helper extension brought in, and look-ups to queue for it. */
class ResearchController extends SeoController
{
    const TABS = ['keyword' => 'Keyword ideas', 'competitor' => 'Competitors', 'opportunity' => 'Link-building opportunities', 'backlink' => 'Backlinks', 'top_page' => 'Top pages'];

    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }

        return view('seo::research', [
            'sites' => $this->sites()->map->toBrief()->values()->all(),
            'siteId' => (int) $request->siteId ?: null,
            'tabs' => self::TABS,
            'kinds' => array_intersect_key(Ubersuggest::KINDS, array_flip(Ubersuggest::QUEUEABLE)),
            'ext' => SeoSetting::for($this->uid())->extStatus(),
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
            'ext' => SeoSetting::for($uid)->extStatus(),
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
        $job = Ubersuggest::queue($this->uid(), $site, $kind, $query);
        $ext = SeoSetting::for($this->uid())->extStatus();

        return $this->ok($job->wasRecentlyCreated
            ? ($ext['online'] ? 'Queued. The SEO Helper opens it in a background tab in a minute or two.' : 'Queued. It runs when the SEO Helper extension is on (Chrome open, signed in to Ubersuggest).')
            : 'That look-up is already waiting.', ['id' => $job->id]);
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

    /** Ticked keyword ideas -> the site's tracked keywords. */
    public function track(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick the site to track them for.', 404);
        }
        $ids = array_slice(array_filter(array_map('intval', (array) $request->input('ids', []))), 0, 2000);
        if (!$ids) {
            return $this->fail('Tick the keywords to track.');
        }
        $items = SeoUbItem::forUser($this->uid())->whereIn('id', $ids)->whereNotNull('keyword')->get();
        $rows = $items->map(fn ($i) => ['keyword' => $i->keyword, 'volume' => $i->volume, 'difficulty' => $i->difficulty, 'cpc' => $i->cpc])->all();
        $r = KeywordImport::save($site, $rows, 'ubersuggest');

        return $this->ok($r['added'] . ' added to ' . $site->name . '\'s tracked keywords, ' . $r['updated'] . ' already there.', $r);
    }
}
