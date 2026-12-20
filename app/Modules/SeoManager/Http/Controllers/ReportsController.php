<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoPlanBatch;
use App\Modules\SeoManager\Services\FixImpact;
use App\Modules\SeoManager\Services\Plans\PlanResults;
use App\Modules\SeoManager\Services\Plans\Plans;
use App\Modules\SeoManager\Services\Reports;
use Illuminate\Http\Request;

class ReportsController extends SeoController
{
    public function index(Request $request)
    {
        if (!$this->installed()) {
            return $this->notInstalled();
        }

        return view('seo::reports', [
            'sites' => $this->sites()->map->toBrief()->values()->all(),
            'siteId' => (int) $request->siteId ?: null,
            'tab' => in_array($request->tab, ['impact', 'batches'], true) ? $request->tab : 'overview',
            'companies' => array_values(array_filter($this->businesses(), fn ($b) => $this->sites()->contains('businessKey', $b['key']))),
            'batchId' => (int) $request->batch ?: null,
        ]);
    }

    public function data(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $siteId = $request->filled('siteId') ? (int) $request->siteId : null;
        if ($siteId && !$this->site($siteId)) {
            return $this->fail('Site not found.', 404);
        }
        [$from, $to] = Reports::range((string) $request->range, $request->from, $request->to);

        return $this->ok('OK', Reports::data($this->uid(), $siteId, $from, $to));
    }

    /** Reports > Fix impact: Google and visitors before and after the fixes (Services\FixImpact). */
    public function impact(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }
        $siteId = $request->filled('siteId') ? (int) $request->siteId : null;
        if ($siteId && !$this->site($siteId)) {
            return $this->fail('Site not found.', 404);
        }
        [$from, $to] = Reports::range((string) $request->range, $request->from, $request->to);

        return $this->ok('OK', FixImpact::data($this->uid(), $siteId, $from, $to));
    }

    // ------------------------------------------------------------------ Reports > Batches (Services\Plans\PlanResults)

    /** The action plan's done batches, of one company or of all, each with what changed since. */
    public function batches(Request $request)
    {
        if (!$this->installed()) {
            return $this->fail('SEO Manager is not installed yet.', 503);
        }

        return $this->ok('OK', ['batches' => Plans::installed() ? PlanResults::list($this->uid(), $request->filled('business') ? (string) $request->business : null) : []]);
    }

    public function batch(Request $request)
    {
        $b = $this->doneBatch($request->id);

        return $b ? $this->ok('OK', PlanResults::detail($b)) : $this->fail('This batch is not marked done.', 404);
    }

    /** Each page the batch changed, on Google before and after (asks Search Console, so it loads by itself). */
    public function batchPages(Request $request)
    {
        $b = $this->doneBatch($request->id);

        return $b ? $this->ok('OK', PlanResults::pages($b)) : $this->fail('This batch is not marked done.', 404);
    }

    private function doneBatch($id): ?SeoPlanBatch
    {
        return $this->installed() && Plans::installed() ? SeoPlanBatch::active()->forUser($this->uid())->where('status', SeoPlanBatch::DONE)->find((int) $id) : null;
    }
}
