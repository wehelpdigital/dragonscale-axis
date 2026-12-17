<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoIssue;
use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Services\Reports;
use Illuminate\Http\Request;

class DashboardController extends SeoController
{
    public function index()
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }
        $sites = $this->sites();

        return view('seo::dashboard', [
            'sites' => $sites->map->toBrief()->values()->all(),
            'businesses' => $this->businesses(),
            'pipeline' => Reports::pipeline($this->uid()),
            'actions' => $this->topActions($sites->pluck('id')->all()),
        ]);
    }

    public function pipeline(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $siteId = $request->filled('siteId') ? (int) $request->siteId : null;
        if ($siteId && !$this->site($siteId)) {
            return $this->fail('Site not found.', 404);
        }
        $sites = $this->sites();

        return $this->ok('OK', [
            'pipeline' => Reports::pipeline($this->uid(), $siteId),
            'sites' => $sites->map->toBrief()->values()->all(),
            'runs' => SeoRun::whereIn('siteId', $sites->pluck('id'))->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->get()->map->toBrief()->values()->all(),
        ]);
    }

    /** The AI's "what to do" lists of each site's newest check, best first. */
    private function topActions(array $siteIds): array
    {
        if (!$siteIds) {
            return [];
        }
        $out = [];
        $names = $this->sites()->pluck('name', 'id');
        $lastIds = SeoRun::whereIn('siteId', $siteIds)->where('status', SeoRun::DONE)->selectRaw('MAX(id) as id')->groupBy('siteId')->pluck('id');
        $open = SeoIssue::active()->whereIn('siteId', $siteIds)->whereIn('status', [SeoIssue::OPEN, SeoIssue::MANUAL])->pluck('id')->flip();
        foreach (SeoRun::whereIn('id', $lastIds)->get() as $run) {
            foreach ((array) $run->actions as $i => $a) {
                $ids = array_values(array_filter((array) ($a['issueIds'] ?? []), fn ($id) => isset($open[$id])));
                $out[] = $a + ['siteId' => $run->siteId, 'site' => $names[$run->siteId] ?? '', 'rank' => $i, 'openIssueIds' => $ids];
            }
        }
        $impact = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($out, fn ($a, $b) => [$a['rank'], $impact[$a['impact'] ?? 'medium'] ?? 1] <=> [$b['rank'], $impact[$b['impact'] ?? 'medium'] ?? 1]);

        return array_slice($out, 0, 8);
    }
}
