<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Fixes;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Modules\SeoManager\Support\SeoBadge;
use App\Modules\SeoManager\Support\SeoExport;

class IssuesController extends SeoController
{
    const VIEWS = [
        'open' => [SeoIssue::OPEN],
        'todo' => [SeoIssue::MANUAL],
        'fixed' => [SeoIssue::APPLIED, SeoIssue::DONE, SeoIssue::GONE],
        'dismissed' => [SeoIssue::DISMISSED],
    ];

    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }

        return view('seo::issues', [
            'sites' => $this->sites()->map->toBrief()->values()->all(),
            'siteId' => (int) $request->siteId ?: null,
            'view' => array_key_exists((string) $request->view, self::VIEWS) ? $request->view : 'open',
        ]);
    }

    public function data(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $sites = $this->sites()->keyBy('id');
        $q = $this->listQuery($request, $sites);
        $view = array_key_exists((string) $request->view, self::VIEWS) ? $request->view : 'open';
        $counts = [];
        foreach (self::VIEWS as $k => $statuses) {
            $counts[$k] = (clone $q)->whereIn('status', $statuses)->count();
        }
        $q = $this->narrow($q->whereIn('status', self::VIEWS[$view]), $request);
        $total = (clone $q)->count();
        $page = max(1, (int) $request->page);
        $rows = self::ordered($q)->skip(($page - 1) * 50)->take(50)->get();

        $logs = SeoFixLog::whereIn('issueId', $rows->pluck('id'))->whereNull('undoneAt')->orderByDesc('id')->get()->groupBy('issueId');

        return $this->ok('OK', [
            'rows' => $rows->map(fn (SeoIssue $i) => $i->toBrief($sites[$i->siteId] ?? null) + ['logId' => optional(optional($logs[$i->id] ?? null)->first())->id])->all(),
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / 50),
            'counts' => $counts,
        ]);
    }

    /**
     * The list as a CSV file (every page of it): the problem, its evidence, the change to make,
     * how to fix it, the page as last read and a brief for an AI. Same site, tab and filters as
     * the page; view "tofix" is every problem still to fix (Open and To do by hand together).
     */
    public function export(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $sites = $this->sites()->keyBy('id');
        $views = self::VIEWS + ['tofix' => [SeoIssue::OPEN, SeoIssue::MANUAL]];
        $view = array_key_exists((string) $request->view, $views) ? (string) $request->view : 'open';
        $q = $this->narrow($this->listQuery($request, $sites)->whereIn('status', $views[$view]), $request);
        $site = $request->filled('siteId') ? ($sites[(int) $request->siteId] ?? null) : null;
        $names = ['open' => 'open', 'todo' => 'to-do-by-hand', 'fixed' => 'fixed', 'dismissed' => 'dismissed', 'tofix' => 'still-to-fix'];
        $file = 'seo-problems-' . ($site ? $site->host : 'all-sites') . '-' . $names[$view] . '-' . Carbon::now('Asia/Manila')->format('Y-m-d') . '.csv';

        return SeoExport::issues(self::ordered($q), $sites, $file);
    }

    /** The admin's problems on their sites, or on the one site picked. */
    private function listQuery(Request $request, $sites)
    {
        $q = SeoIssue::active()->forUser($this->uid())->whereIn('siteId', $sites->keys());
        if ($request->filled('siteId')) {
            $q->where('siteId', (int) $request->siteId);
        }

        return $q;
    }

    /** The page's filters: how serious, kind, who fixes it, and the search box. */
    private function narrow($q, Request $request)
    {
        foreach (['severity', 'category', 'fixType'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, (string) $request->input($f));
            }
        }
        if ($request->filled('q')) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], mb_substr((string) $request->q, 0, 100)) . '%';
            $q->where(fn ($w) => $w->where('title', 'like', $term)->orWhere('url', 'like', $term)->orWhere('subject', 'like', $term));
        }

        return $q;
    }

    /** Most serious first, then the ones DS AXIS can change, then the newest. */
    private static function ordered($q)
    {
        return $q->orderByRaw("CASE severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END")
            ->orderByRaw("CASE fixType WHEN 'auto' THEN 0 ELSE 1 END")->orderByDesc('id');
    }

    private function issue($id): ?SeoIssue
    {
        $issue = SeoIssue::active()->forUser($this->uid())->find((int) $id);

        return $issue && $this->site($issue->siteId) ? $issue : null;
    }

    public function approve(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        $value = $request->has('value') ? mb_substr((string) $request->input('value'), 0, 1000) : null;
        try {
            $r = DB::transaction(fn () => Fixes::approve($issue, $value, $this->uid()));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        SeoBadge::forget($this->uid());

        return $this->ok($r['message'], ['applied' => $r['applied'], 'issue' => $issue->refresh()->toBrief(), 'logId' => $r['logId'] ?? null]);
    }

    public function done(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        if (!in_array($issue->status, [SeoIssue::OPEN, SeoIssue::MANUAL], true)) {
            return $this->fail('This problem is not open any more.');
        }
        $issue->update(['status' => SeoIssue::DONE, 'doneAt' => Carbon::now()]);
        SeoBadge::forget($this->uid());

        return $this->ok('Marked done. The next check makes sure.', $issue->toBrief());
    }

    public function dismiss(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        $issue->update(['status' => SeoIssue::DISMISSED]);
        SeoBadge::forget($this->uid());

        return $this->ok('Dismissed. Checks will not bring it back.', $issue->toBrief());
    }

    public function reopen(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        if ($issue->status === SeoIssue::APPLIED) {
            return $this->fail('This one was changed on the page: use Undo in the Changes list to put it back.');
        }
        $issue->update(['status' => SeoIssue::OPEN, 'doneAt' => null]);
        SeoBadge::forget($this->uid());

        return $this->ok('Open again.', $issue->toBrief());
    }

    public function suggest(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        try {
            $issue = Fixes::suggest($issue, SeoSetting::for($this->uid()));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }

        return $this->ok('The AI wrote a suggestion.', $issue->toBrief());
    }

    /** The changes DS AXIS made on pages, newest first. */
    public function fixes(Request $request)
    {
        $sites = $this->sites()->keyBy('id');
        $q = SeoFixLog::forUser($this->uid())->whereIn('siteId', $sites->keys());
        if ($request->filled('siteId')) {
            $q->where('siteId', (int) $request->siteId);
        }
        $rows = $q->orderByDesc('id')->limit(200)->get();
        $issues = SeoIssue::whereIn('id', $rows->pluck('issueId'))->get()->keyBy('id');

        return $this->ok('OK', $rows->map(fn (SeoFixLog $l) => [
            'id' => $l->id, 'site' => optional($sites[$l->siteId] ?? null)->name, 'siteId' => $l->siteId,
            'issue' => optional($issues[$l->issueId] ?? null)->title, 'issueId' => $l->issueId,
            'where' => ($l->target['label'] ?? '') ?: ($l->target['table'] ?? ''), 'url' => $l->target['url'] ?? null,
            'field' => $l->target['field'] ?? null, 'before' => $l->before, 'after' => $l->after, 'by' => $l->appliedBy,
            'at' => $l->appliedAt ? $l->appliedAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
            'undoneAt' => $l->undoneAt ? $l->undoneAt->timezone('Asia/Manila')->format('Y-m-d H:i') : null,
        ])->all());
    }

    public function undo(Request $request)
    {
        $log = SeoFixLog::forUser($this->uid())->find((int) $request->id);
        if (!$log || !$this->site($log->siteId)) {
            return $this->fail('Change not found.', 404);
        }
        try {
            $r = DB::transaction(fn () => Fixes::undo($log, $this->uid()));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }

        SeoBadge::forget($this->uid());

        return $this->ok($r['message']);
    }
}
