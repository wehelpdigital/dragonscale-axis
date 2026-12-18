<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\RgDb;

class ResortGuruDashboardController extends Controller
{
    public function index(Request $request)
    {
        $kpis = [
            'owners' => 0,
            'resorts_published' => 0,
            'pages_published' => 0,
            'gp_minted_today' => 0,
            'topups_pending' => 0,
        ];

        if (RgDb::schema()->hasTable('rg_owners')) {
            $kpis['owners'] = RgDb::table('rg_owners')->count();
        }
        if (RgDb::schema()->hasTable('rg_resorts')) {
            $kpis['resorts_published'] = RgDb::table('rg_resorts')->where('status', 'published')->count();
        }
        if (RgDb::schema()->hasTable('rg_seo_pages')) {
            $kpis['pages_published'] = RgDb::table('rg_seo_pages')->where('is_published', 1)->count();
        }
        if (RgDb::schema()->hasTable('rg_gp_ledger')) {
            $kpis['gp_minted_today'] = (int) RgDb::table('rg_gp_ledger')
                ->where('reason', 'topup')
                ->where('status', 'posted')
                ->whereDate('created_at', now()->toDateString())
                ->sum('amount');
        }
        if (RgDb::schema()->hasTable('rg_gp_topups')) {
            $kpis['topups_pending'] = RgDb::table('rg_gp_topups')->where('status', 'pending')->count();
        }

        // trip planner (travelers and trips live in the same rg_* tables; the site has its own admin too)
        $planner = ['travelers' => 0, 'trips' => 0, 'saved' => 0, 'ai30' => 0];
        if (RgDb::schema()->hasColumn('rg_owners', 'account_type')) {
            $planner['travelers'] = RgDb::table('rg_owners')->where('account_type', 'traveler')->count();
        }
        if (RgDb::schema()->hasTable('rg_trips')) {
            $planner['trips'] = RgDb::table('rg_trips')->count();
            $planner['saved'] = RgDb::table('rg_trip_items')->where('kind', '!=', 'note')->count();
        }
        if (RgDb::schema()->hasTable('rg_ai_runs')) {
            $planner['ai30'] = RgDb::table('rg_ai_runs')->where('created_at', '>=', now()->subDays(30))->count();
        }

        $recent = collect();
        if (RgDb::schema()->hasTable('rg_audit_logs')) {
            $recent = RgDb::table('rg_audit_logs')->orderByDesc('id')->limit(20)->get();
        }

        return view('resortGuruAdmin.dashboard', compact('kpis', 'recent', 'planner'));
    }
}
