<?php

namespace App\Modules\SeoManager\Http\Controllers;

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
}
