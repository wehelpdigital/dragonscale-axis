<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\OutreachEngine\Support\Businesses;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoPage;
use App\Modules\SeoManager\Models\SeoPlanItem;
use App\Modules\SeoManager\Models\SeoResearch;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Models\SeoSite;
use App\Modules\SeoManager\Models\SeoUbItem;
use App\Modules\SeoManager\Services\Analyzer;
use App\Modules\SeoManager\Services\Fixers\Fixer;
use App\Modules\SeoManager\Services\Google;
use App\Modules\SeoManager\Services\KeywordImport;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\Reports;
use App\Modules\SeoManager\Services\Ubersuggest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SitesController extends SeoController
{
    public function index()
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $settings = SeoSetting::for($this->uid());

        return view('seo::sites', [
            'sites' => $this->sites()->map->toBrief()->values()->all(),
            'businesses' => $this->businesses(),
            'googleEmail' => ($g = Google::for($settings)) ? $g->email() : null,
        ]);
    }

    public function data()
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $sites = $this->sites();
        $open = SeoIssue::active()->whereIn('siteId', $sites->pluck('id'))->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])
            ->selectRaw('siteId, count(*) n')->groupBy('siteId')->pluck('n', 'siteId');
        $running = SeoRun::whereIn('siteId', $sites->pluck('id'))->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->pluck('status', 'siteId');

        return $this->ok('OK', $sites->map(fn (SeoSite $s) => $s->toBrief() + [
            'open' => (int) ($open[$s->id] ?? 0),
            'running' => $running[$s->id] ?? null,
            'canFix' => Fixer::for($s) !== null,
        ])->values()->all());
    }

    public function save(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'businessKey' => ['required', Rule::in(Businesses::keys())],
            'name' => 'required|string|max:120',
            'url' => 'required|string|max:255',
            'sitemapUrl' => 'nullable|string|max:500',
            'gscProperty' => 'nullable|string|max:255',
            'ga4PropertyId' => ['nullable', 'string', 'max:40', 'regex:/^(properties\/)?\d{5,20}$/'],
            'notes' => 'nullable|string|max:2000',
        ], [
            'businessKey.required' => 'Pick the business this site belongs to.',
            'businessKey.in' => 'Pick one of our businesses.',
            'name.required' => 'Give the site a name.',
            'url.required' => 'Type the site\'s address.',
            'ga4PropertyId.regex' => 'The GA4 property id is a number, like 412345678 (GA4 > Admin > Property details).',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first(), 422, ['errors' => $v->errors()]);
        }
        $url = SeoSite::normalUrl((string) $request->url);
        $host = SeoSite::hostOf($url);
        if ($host === '' || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host) && !preg_match('/^[a-z0-9.-]+(\.test|localhost)$/', $host)) {
            return $this->fail('That address does not look like a website (example: https://touristguide.ph).');
        }
        $sitemap = trim((string) $request->sitemapUrl);
        if ($sitemap !== '' && !preg_match('#^https?://#i', $sitemap)) {
            return $this->fail('The sitemap address starts with https:// (example: https://touristguide.ph/sitemap.xml).');
        }
        $site = $request->filled('id') ? $this->site($request->id) : null;
        if ($request->filled('id') && !$site) {
            return $this->fail('Site not found.', 404);
        }
        $dupe = SeoSite::active()->forUser($this->uid())->where('host', $host)->when($site, fn ($q) => $q->where('id', '!=', $site->id))->first();
        if ($dupe) {
            return $this->fail($host . ' is already in SEO Manager as "' . $dupe->name . '".');
        }
        $ga = trim((string) $request->ga4PropertyId);
        $fields = [
            'businessKey' => $request->businessKey,
            'name' => trim($request->name),
            'url' => $url,
            'host' => $host,
            'sitemapUrl' => $sitemap !== '' ? $sitemap : null,
            'gscProperty' => trim((string) $request->gscProperty) ?: null,
            'ga4PropertyId' => $ga !== '' ? preg_replace('/\D/', '', $ga) : null,
            'notes' => trim((string) $request->notes) ?: null,
        ];
        if ($site) {
            if ($site->gscProperty !== $fields['gscProperty']) {
                $fields += ['gscStatus' => null, 'gscError' => null];
            }
            if ($site->ga4PropertyId !== $fields['ga4PropertyId']) {
                $fields += ['gaStatus' => null, 'gaError' => null];
            }
            $site->update($fields);
            $msg = 'Site saved.';
        } else {
            $site = SeoSite::create($fields + ['usersId' => $this->uid(), 'delete_status' => 'active']);
            $msg = 'Site added. Connect Google on its card, then press Analyze.';
        }

        return $this->ok($msg, $site->refresh()->toBrief());
    }

    public function destroy(Request $request)
    {
        $site = $this->site($request->id);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $site->update(['delete_status' => 'deleted']);
        SeoKeyword::where('siteId', $site->id)->update(['delete_status' => 'deleted']);
        SeoIssue::where('siteId', $site->id)->update(['delete_status' => 'deleted']);
        if (Plans::installed()) {   // what was done stays in its batch, for the reports
            SeoPlanItem::where('siteId', $site->id)->where('status', SeoPlanItem::TODO)->update(['delete_status' => 'deleted']);
        }
        Plans::forget($this->uid());

        return $this->ok('"' . $site->name . '" removed.');
    }

    /** Test Search Console and GA4 for one site; lists the properties the key can read. */
    public function test(Request $request)
    {
        $site = $this->site($request->id);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $google = Google::for(SeoSetting::for($this->uid()));
        if (!$google) {
            return $this->fail('Save a Google service account key in SEO Manager > Settings first.');
        }
        $what = (string) $request->input('what', 'both');
        $out = ['email' => $google->email(), 'gsc' => null, 'ga' => null, 'properties' => []];
        $now = Carbon::now();

        if ($what !== 'ga') {
            try {
                $out['properties'] = array_keys($google->gscSites());
                $property = $google->gscProperty($site);
                if (!$property) {
                    throw new \RuntimeException('No Search Console property for ' . $site->host . ' that ' . $google->email() . ' can read. In Search Console > Settings > Users and permissions, add it as a user.');
                }
                [$from, $to] = Analyzer::gscRange(0);
                $rows = $google->gscQuery($property, $from, $to, [], 1);
                $clicks = (int) ($rows[0]['clicks'] ?? 0);
                $site->update(['gscProperty' => $property, 'gscStatus' => 'ok', 'gscError' => null, 'gscCheckedAt' => $now]);
                $out['gsc'] = ['ok' => true, 'message' => 'Search Console works (' . $property . '): ' . number_format($clicks) . ' clicks in 28 days.'];
            } catch (\Throwable $e) {
                $site->update(['gscStatus' => 'error', 'gscError' => mb_substr($e->getMessage(), 0, 300), 'gscCheckedAt' => $now]);
                $out['gsc'] = ['ok' => false, 'message' => $e->getMessage()];
            }
        }
        if ($what !== 'gsc') {
            if (!$site->ga4PropertyId) {
                $out['ga'] = ['ok' => false, 'message' => 'Type the GA4 property id on the site first (GA4 > Admin > Property details).'];
            } else {
                try {
                    $to = Carbon::now('Asia/Manila')->subDay()->toDateString();
                    $from = Carbon::now('Asia/Manila')->subDays(28)->toDateString();
                    $rows = $google->gaReport((string) $site->ga4PropertyId, $from, $to, [], ['sessions'], 1);
                    $site->update(['gaStatus' => 'ok', 'gaError' => null, 'gaCheckedAt' => $now]);
                    $out['ga'] = ['ok' => true, 'message' => 'Google Analytics works: ' . number_format((int) ($rows[0]['sessions'] ?? 0)) . ' visits in 28 days.'];
                } catch (\Throwable $e) {
                    $site->update(['gaStatus' => 'error', 'gaError' => mb_substr($e->getMessage(), 0, 300), 'gaCheckedAt' => $now]);
                    $out['ga'] = ['ok' => false, 'message' => $e->getMessage()];
                }
            }
        }
        $out['site'] = $site->refresh()->toBrief();
        $good = collect([$out['gsc'], $out['ga']])->filter()->every(fn ($r) => $r['ok']);

        return response()->json(['success' => $good, 'message' => $good ? 'Connected.' : 'Something is not connected yet; see below.', 'data' => $out]);
    }

    /** Queue a check; it starts right after this answer (and the every-minute worker picks it up otherwise). */
    public function analyze(Request $request)
    {
        $site = $this->site($request->id);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $run = Analyzer::queue($site, 'manual');
        if ($run->status === SeoRun::QUEUED && config('seo.run_after_response', true)) {
            $runId = $run->id;
            dispatch(function () use ($runId) {
                @set_time_limit(0);
                @ignore_user_abort(true);
                $r = SeoRun::find($runId);
                if ($r && $r->status === SeoRun::QUEUED) {
                    (new Analyzer($r))->handle();
                }
            })->afterResponse();
        }

        return $this->ok($run->wasRecentlyCreated ? 'Check started. It takes a few minutes; this page follows it.' : 'A check of this site is already on its way.', $run->toBrief());
    }

    public function runStatus(Request $request)
    {
        $run = SeoRun::forUser($this->uid())->find((int) $request->id);
        if (!$run) {
            return $this->fail('Check not found.', 404);
        }

        return $this->ok('OK', $run->toBrief());
    }

    public function show(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $site = $this->site($request->id);
        if (!$site) {
            return redirect()->route('seo.sites')->with('error', 'Site not found.');
        }

        return view('seo::site', [
            'site' => $site->toBrief(),
            'businesses' => $this->businesses(),
            'canFix' => Fixer::for($site) !== null,
            'sources' => KeywordImport::sources($site),
        ]);
    }

    /** Everything the site page shows (its tabs fill from this). */
    public function siteData(Request $request)
    {
        $site = $this->site($request->id);
        if (!$site) {
            return $this->fail('Site not found.', 404);
        }
        $last = SeoRun::where('siteId', $site->id)->where('status', SeoRun::DONE)->orderByDesc('id')->first();
        $current = SeoRun::where('siteId', $site->id)->orderByDesc('id')->first();
        $issues = SeoIssue::active()->where('siteId', $site->id)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->get();
        $pages = SeoPage::where('siteId', $site->id)->orderByRaw('CASE WHEN httpStatus >= 400 OR httpStatus IS NULL THEN 0 ELSE 1 END')->orderBy('url')->limit(300)->get();
        $ub = SeoUbItem::where('siteId', $site->id)->get()->groupBy('kind');

        return $this->ok('OK', [
            'site' => $site->toBrief(),
            'last' => $last ? $last->toBrief() : null,
            'current' => $current && $current->id !== optional($last)->id ? $current->toBrief() : null,
            'issues' => [
                'open' => $issues->count(),
                'auto' => $issues->where('fixType', 'auto')->count(),
                'bySeverity' => $issues->countBy('severity')->all(),
                'byCategory' => $issues->countBy('category')->all(),
            ],
            'todo' => Plans::first([$site->id]),
            'pages' => $pages->map(fn (SeoPage $p) => [
                'url' => $p->url, 'status' => $p->httpStatus, 'title' => $p->title, 'description' => $p->metaDescription, 'h1' => $p->h1,
                'words' => $p->words, 'loadMs' => $p->loadMs, 'noindex' => $p->noindex, 'imagesNoAlt' => $p->imagesNoAlt,
                'broken' => count($p->brokenLinks ?: []), 'codes' => $p->codes ?: [],
                'schema' => $p->facts['schema']['types'] ?? [], 'schemaErrors' => count($p->facts['schema']['errors'] ?? []) + count($p->facts['schema']['invalid'] ?? []),
                'speed' => $p->facts['speed']['score'] ?? null, 'speedVerdict' => $p->facts['speed']['verdict'] ?? null,
                'checkedAt' => $p->checkedAt ? $p->checkedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            ])->all(),
            'behaviour' => Reports::behaviour([$site->id]),
            'keywords' => SeoKeyword::active()->where('siteId', $site->id)->count(),
            'ubersuggest' => [
                // the keywords it ranks for and the competitors' ones apart from the ideas
                'ranking' => $ub->get('keyword', collect())->filter(fn ($i) => $i->query === $site->host)->sortByDesc('volume')->unique(fn ($i) => mb_strtolower((string) $i->keyword))
                    ->take(50)->values()->map(fn ($i) => $i->only(['keyword', 'volume', 'difficulty', 'url', 'extra']))->all(),
                'competitorKeywords' => $ub->get('keyword', collect())->filter(fn ($i) => $i->query !== $site->host && Ubersuggest::isDomain($i->query))->sortByDesc('volume')
                    ->unique(fn ($i) => mb_strtolower((string) $i->keyword))->take(50)->values()->map(fn ($i) => $i->only(['keyword', 'volume', 'difficulty', 'query']))->all(),
                'keywords' => $ub->get('keyword', collect())->reject(fn ($i) => Ubersuggest::isDomain($i->query))->sortByDesc('volume')->unique(fn ($i) => mb_strtolower((string) $i->keyword))->take(100)->values()->map(fn ($i) => $i->only(['keyword', 'volume', 'difficulty', 'cpc', 'query']))->all(),
                'competitors' => $ub->get('competitor', collect())->sortByDesc('traffic')->take(50)->values()->map(fn ($i) => $i->only(['domain', 'traffic', 'authority', 'extra']))->all(),
                'opportunities' => $ub->get('opportunity', collect())->sortByDesc('authority')->take(100)->values()->map(fn ($i) => $i->only(['domain', 'url', 'authority', 'traffic', 'extra']))->all(),
                'backlinks' => $ub->get('backlink', collect())->sortByDesc('authority')->take(100)->values()->map(fn ($i) => $i->only(['domain', 'url', 'authority', 'extra']))->all(),
                // the site's own best pages; the competitors' ones (looked up by the research) apart
                'topPages' => $ub->get('top_page', collect())->filter(fn ($i) => SeoSite::hostOf((string) ($i->query ?: $i->url)) === $site->host)
                    ->sortByDesc('traffic')->take(50)->values()->map(fn ($i) => $i->only(['url', 'traffic', 'extra']))->all(),
                'competitorPages' => $ub->get('top_page', collect())->reject(fn ($i) => SeoSite::hostOf((string) ($i->query ?: $i->url)) === $site->host)
                    ->sortByDesc('traffic')->take(50)->values()->map(fn ($i) => $i->only(['url', 'traffic', 'query']))->all(),
            ],
            'research' => \Illuminate\Support\Facades\Schema::hasTable('seo_research')
                ? optional(SeoResearch::active()->where('siteId', $site->id)->orderByDesc('id')->first())->toBrief(false) : null,
        ]);
    }
}
