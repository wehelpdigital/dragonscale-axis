<?php

namespace App\Modules\SeoManager\Http\Controllers;

use App\Modules\SeoManager\Models\SeoRun;
use App\Modules\SeoManager\Services\Autopilot;
use App\Modules\SeoManager\Services\Plans\Plans;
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
            'actions' => Plans::first($sites->pluck('id')->all()),
            'autopilot' => $sites->isNotEmpty() ? Autopilot::status($this->uid()) : null,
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
            'actions' => Plans::first($sites->pluck('id')->all()),
            'runs' => SeoRun::whereIn('siteId', $sites->pluck('id'))->whereIn('status', [SeoRun::QUEUED, SeoRun::RUNNING])->get()->map->toBrief()->values()->all(),
        ]);
    }
}
