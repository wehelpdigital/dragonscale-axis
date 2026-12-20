<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoFixLog;
use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoSetting;
use App\Modules\SeoManager\Services\Fixes;
use App\Modules\SeoManager\Services\Plans\PlanIntake;
use App\Modules\SeoManager\Services\Plans\Plans;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Modules\SeoManager\Support\SeoExport;

/**
 * The problems the checks found: what the things to do in the action plan are about. A site's page
 * lists them, the action plan has their buttons (Approve, Write with AI, Mark done, Dismiss) and the
 * changes DS AXIS made, with Undo.
 */
class IssuesController extends SeoController
{
    const VIEWS = [
        'open' => [SeoIssue::OPEN, SeoIssue::MANUAL],
        'fixed' => [SeoIssue::APPLIED, SeoIssue::DONE, SeoIssue::GONE],
        'dismissed' => [SeoIssue::DISMISSED],
    ];

    /** The Problems page is the action plan now (2026-12-21): old links go there. */
    public function index(Request $request)
    {
        return redirect()->route('seo.plans', array_filter(['siteId' => (int) $request->siteId]));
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
        $places = Plans::places($rows->pluck('siteId')->unique()->all())['issues'];

        return $this->ok('OK', [
            'rows' => $rows->map(fn (SeoIssue $i) => $i->toBrief($sites[$i->siteId] ?? null) + [
                'logId' => optional(optional($logs[$i->id] ?? null)->first())->id, 'plan' => $places[$i->id] ?? null,
                'soon' => $i->isOpenish() && !isset($places[$i->id]) && PlanIntake::ready() && !$i->plannedAt,   // seo:work puts it in the plan
            ])->all(),
            'total' => $total,
            'page' => $page,
            'pages' => (int) ceil($total / 50),
            'counts' => $counts,
        ]);
    }

    /**
     * Problems as a CSV file, each on its own row: its evidence, the change to make, how to fix it,
     * the page as last read and a brief for an AI. Of one company (business) or one site, or all.
     */
    public function export(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $sites = $this->sites()->keyBy('id');
        $view = array_key_exists((string) $request->view, self::VIEWS) ? (string) $request->view : 'open';
        $q = $this->narrow($this->listQuery($request, $sites)->whereIn('status', self::VIEWS[$view]), $request);
        $site = $request->filled('siteId') ? ($sites[(int) $request->siteId] ?? null) : null;
        $of = $site ? $site->host : (in_array($request->business, $sites->pluck('businessKey')->all(), true) ? $request->business : 'all-sites');
        $file = 'seo-problems-' . $of . '-' . ['open' => 'still-to-fix', 'fixed' => 'fixed', 'dismissed' => 'dismissed'][$view] . '-' . Carbon::now('Asia/Manila')->format('Y-m-d') . '.csv';

        return SeoExport::issues(self::ordered($q), $sites, $file);
    }

    /** The admin's problems on their sites, on one company's, or on the one site picked. */
    private function listQuery(Request $request, $sites)
    {
        $q = SeoIssue::active()->forUser($this->uid())->whereIn('siteId', $this->siteIds($request, $sites));
        if ($request->filled('siteId')) {
            $q->where('siteId', (int) $request->siteId);
        }

        return $q;
    }

    private function siteIds(Request $request, $sites): array
    {
        return $sites->when($request->filled('business'), fn ($s) => $s->where('businessKey', (string) $request->business))->pluck('id')->all();
    }

    /** Filters: how serious, kind, who fixes it, and words to search. */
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
        Plans::sync($this->uid());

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
        Plans::sync($this->uid());

        return $this->ok('Marked done. The next check makes sure.', $issue->toBrief());
    }

    public function dismiss(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        $issue->update(['status' => SeoIssue::DISMISSED]);
        Plans::sync($this->uid());

        return $this->ok('Dismissed. Checks will not bring it back.', $issue->toBrief());
    }

    /** Open again, and to do again in the action plan. An open one that is in no batch goes into the plan. */
    public function reopen(Request $request)
    {
        $issue = $this->issue($request->id);
        if (!$issue) {
            return $this->fail('Problem not found.', 404);
        }
        if ($issue->status === SeoIssue::APPLIED) {
            return $this->fail('This one was changed on the page: use Undo to put the old text back.');
        }
        $was = $issue->isOpenish();
        if (!$was) {
            $issue->update(['status' => SeoIssue::OPEN, 'doneAt' => null]);
        }
        $batch = Plans::bringBack(collect([$issue]));
        Plans::forget($this->uid());

        return $this->ok(($was ? '' : 'Open again. ') . ($batch ? 'It is in ' . $batch->name() . ' of the action plan.' : 'It goes into the action plan when the analysis that is running is finished.'), $issue->toBrief());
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
        $q = SeoFixLog::forUser($this->uid())->whereIn('siteId', $this->siteIds($request, $sites));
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
        Plans::bringBack($r['issues']);
        Plans::forget($this->uid());

        return $this->ok($r['message']);
    }
}
