<?php

namespace App\Http\Controllers\Linkedin;

use App\Services\Linkedin\LinkedinPlanner;
use App\Services\Linkedin\LinkedinReports;
use Illuminate\Http\Request;

/** LinkedIn > Dashboard: today's limits, the extension's state, and the reports. */
class LinkedinDashboardController extends LinkedinController
{
    public function index()
    {
        if (! $this->installed()) {
            return $this->notInstalled('Dashboard');
        }
        $settings = $this->settings();

        return view('linkedin.dashboard', [
            'settings' => $settings,
            'usage' => LinkedinPlanner::usage($settings),
            'plan' => \App\Services\Linkedin\LinkedinDailyPlan::summary($settings),
            'status' => LinkedinPlanner::status($settings),
            // what runs: the flows that are on (people flows, and the comment flow)
            'flowsOn' => \App\Services\Linkedin\Flows\LinkedinFlows::installed()
                ? \App\Models\LinkedinFlow::active()->forUser($settings->usersId)->people()->on()->count() : 0,
            'postsOn' => \App\Services\Linkedin\Flows\LinkedinFlows::installed()
                && \App\Models\LinkedinFlow::active()->forUser($settings->usersId)->posts()->on()->exists(),
        ]);
    }

    public function data(Request $request)
    {
        if (! $this->installed()) {
            return $this->fail('The LinkedIn tables are not installed yet.', 503);
        }
        [$start, $end] = LinkedinReports::range($request->query('dateFrom'), $request->query('dateTo'));

        return $this->json((new LinkedinReports())->summary($this->userId(), $start, $end, (string) $request->query('group', 'day')));
    }
}
