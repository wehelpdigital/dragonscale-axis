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

        $recent = collect();
        if (RgDb::schema()->hasTable('rg_audit_logs')) {
            $recent = RgDb::table('rg_audit_logs')->orderByDesc('id')->limit(20)->get();
        }

        return view('resortGuruAdmin.dashboard', compact('kpis', 'recent'));
    }
}
