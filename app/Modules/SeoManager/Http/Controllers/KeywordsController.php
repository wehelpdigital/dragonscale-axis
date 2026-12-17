<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoKeyword;
use App\Modules\SeoManager\Models\SeoKeywordPosition;
use App\Modules\SeoManager\Services\KeywordImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class KeywordsController extends SeoController
{
    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $sites = $this->sites();
        $sources = [];
        foreach ($sites as $s) {
            $sources[$s->id] = KeywordImport::sources($s);
        }

        return view('seo::keywords', [
            'sites' => $sites->map->toBrief()->values()->all(),
            'siteId' => (int) $request->siteId ?: (int) optional($sites->first())->id,
            'sources' => $sources,
        ]);
    }

    public function data(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick a site.', 404);
        }
        $q = SeoKeyword::active()->where('siteId', $site->id);
        if ($request->filled('q')) {
            $q->where('keyword', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr((string) $request->q, 0, 100)) . '%');
        }
        $show = (string) $request->show;
        if ($show === 'ranked') {
            $q->whereNotNull('position');
        } elseif ($show === 'top10') {
            $q->where('position', '<=', 10);
        } elseif ($show === 'striking') {
            $q->whereBetween('position', [4, 20]);
        } elseif ($show === 'missing') {
            $q->whereNull('position');
        }
        $sorts = ['keyword' => 'keyword', 'volume' => 'volume', 'difficulty' => 'difficulty', 'position' => 'position', 'clicks' => 'clicks', 'impressions' => 'impressions'];
        $sort = $sorts[(string) $request->sort] ?? 'volume';
        $dir = $request->dir === 'asc' ? 'asc' : 'desc';
        $total = (clone $q)->count();
        $page = max(1, (int) $request->page);
        // empty positions last whichever way
        $rows = $q->orderByRaw($sort . ' IS NULL')->orderBy($sort, $dir)->orderBy('keyword')->skip(($page - 1) * 100)->take(100)->get();
        $all = SeoKeyword::active()->where('siteId', $site->id);

        return $this->ok('OK', [
            'rows' => $rows->map(fn (SeoKeyword $k) => [
                'id' => $k->id, 'keyword' => $k->keyword, 'targetUrl' => $k->targetUrl, 'volume' => $k->volume, 'difficulty' => $k->difficulty,
                'cpc' => $k->cpc, 'source' => $k->source, 'position' => $k->position !== null ? round($k->position, 1) : null,
                'previousPosition' => $k->previousPosition !== null ? round($k->previousPosition, 1) : null,
                'clicks' => $k->clicks, 'impressions' => $k->impressions, 'rankingUrl' => $k->rankingUrl,
                'positionAt' => $k->positionAt ? substr((string) $k->positionAt, 0, 10) : null,
            ])->all(),
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / 100),
            'summary' => [
                'all' => (clone $all)->count(),
                'ranked' => (clone $all)->whereNotNull('position')->count(),
                'top10' => (clone $all)->where('position', '<=', 10)->count(),
                'striking' => (clone $all)->whereBetween('position', [4, 20])->count(),
            ],
            'sources' => KeywordImport::sources($site),
        ]);
    }

    public function import(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick a site.', 404);
        }
        $v = Validator::make($request->all(), [
            'text' => 'nullable|string|max:2000000',
            'file' => 'nullable|file|max:5120|mimes:csv,txt,tsv',
        ], [
            'file.mimes' => 'Upload a .csv, .tsv or .txt file.',
            'file.max' => 'The file is too big (5 MB at most).',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $text = $request->hasFile('file') ? (string) file_get_contents($request->file('file')->getRealPath()) : (string) $request->text;
        if (trim($text) === '') {
            return $this->fail('Paste keywords or pick a CSV file.');
        }
        $r = KeywordImport::csv($site, $text, $request->hasFile('file') ? 'csv' : 'paste');

        return $this->ok($this->said($r), $r);
    }

    public function importSource(Request $request)
    {
        $site = $this->site($request->siteId);
        if (!$site) {
            return $this->fail('Pick a site.', 404);
        }
        $source = (string) $request->source;
        if (!array_key_exists($source, KeywordImport::sources($site))) {
            return $this->fail('That list is not available for this site.');
        }
        try {
            $r = KeywordImport::fromSource($site, $source);
        } catch (\Throwable $e) {
            return $this->fail('Could not read that list: ' . mb_substr($e->getMessage(), 0, 200));
        }

        return $this->ok($this->said($r), $r);
    }

    private function said(array $r): string
    {
        return $r['added'] . ' added, ' . $r['updated'] . ' updated' . ($r['skipped'] ? ', ' . $r['skipped'] . ' skipped' : '') . '. Positions come with the next check.';
    }

    public function save(Request $request)
    {
        $kw = SeoKeyword::active()->forUser($this->uid())->find((int) $request->id);
        if (!$kw || !$this->site($kw->siteId)) {
            return $this->fail('Keyword not found.', 404);
        }
        $url = trim((string) $request->targetUrl);
        if ($url !== '' && !preg_match('#^https?://#i', $url)) {
            return $this->fail('The page address starts with https://');
        }
        $kw->update(['targetUrl' => $url !== '' ? mb_substr($url, 0, 500) : null]);

        return $this->ok('Saved.');
    }

    public function destroy(Request $request)
    {
        $ids = array_slice(array_filter(array_map('intval', (array) $request->input('ids', []))), 0, 5000);
        if (!$ids) {
            return $this->fail('Tick the keywords to remove.');
        }
        $siteIds = $this->sites()->pluck('id');
        $n = SeoKeyword::active()->forUser($this->uid())->whereIn('siteId', $siteIds)->whereIn('id', $ids)->update(['delete_status' => 'deleted']);

        return $this->ok($n . ' keyword(s) removed.');
    }

    /** One keyword's position day by day. */
    public function history(Request $request)
    {
        $kw = SeoKeyword::active()->forUser($this->uid())->find((int) $request->id);
        if (!$kw || !$this->site($kw->siteId)) {
            return $this->fail('Keyword not found.', 404);
        }
        $rows = SeoKeywordPosition::where('keywordId', $kw->id)->orderBy('day')->limit(400)->get();

        return $this->ok('OK', [
            'keyword' => $kw->keyword,
            'points' => $rows->map(fn ($r) => ['day' => substr((string) $r->day, 0, 10), 'position' => $r->position !== null ? round($r->position, 1) : null, 'clicks' => (int) $r->clicks, 'impressions' => (int) $r->impressions])->all(),
        ]);
    }
}
