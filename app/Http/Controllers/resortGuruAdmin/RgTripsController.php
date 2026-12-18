<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\RgDb;

/**
 * TouristGuidePh trip planner, collective view: trips, traveler accounts and AI planner usage
 * across the shared rg_* tables. The public site's own /admin handles day-to-day moderation.
 */
class RgTripsController extends Controller
{
    public function index(Request $request)
    {
        if (!RgDb::schema()->hasTable('rg_trips')) {
            return view('resortGuruAdmin.trips', ['missing' => true, 'trips' => collect(), 'stats' => [], 'topPlaces' => collect(), 'travelers' => collect(), 'siteUrl' => '']);
        }
        $q = trim((string) $request->query('q', ''));
        $trips = RgDb::table('rg_trips as t')
            ->leftJoin('rg_owners as o', 'o.id', '=', 't.owner_id')
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('t.title', 'like', "%$q%")->orWhere('o.email', 'like', "%$q%")->orWhere('o.name', 'like', "%$q%")))
            ->select('t.id', 't.title', 't.days', 't.start_date', 't.pace', 't.is_public', 't.share_token', 't.plan_source', 't.updated_at', 'o.name as owner_name', 'o.email as owner_email', 'o.account_type')
            ->selectSub(RgDb::table('rg_trip_items')->selectRaw('COUNT(*)')->whereColumn('trip_id', 't.id'), 'items')
            ->orderByDesc('t.updated_at')
            ->paginate(30)->withQueryString();

        $stats = [
            'trips' => RgDb::table('rg_trips')->count(),
            'shared' => RgDb::table('rg_trips')->where('is_public', 1)->count(),
            'ai_planned' => RgDb::table('rg_trips')->where('plan_source', 'ai')->count(),
            'travelers' => RgDb::schema()->hasColumn('rg_owners', 'account_type') ? RgDb::table('rg_owners')->where('account_type', 'traveler')->count() : 0,
            'ai_runs_30' => RgDb::schema()->hasTable('rg_ai_runs') ? RgDb::table('rg_ai_runs')->where('created_at', '>=', now()->subDays(30))->count() : 0,
            'ai_tokens_30' => RgDb::schema()->hasTable('rg_ai_runs') ? (int) RgDb::table('rg_ai_runs')->where('created_at', '>=', now()->subDays(30))->sum(DB::raw('input_tokens + output_tokens')) : 0,
        ];
        $topPlaces = RgDb::table('rg_trip_items')->where('kind', '!=', 'note')->whereNotNull('place')
            ->select('place', DB::raw('COUNT(*) n'))->groupBy('place')->orderByDesc('n')->limit(10)->get();
        $travelers = RgDb::schema()->hasColumn('rg_owners', 'account_type')
            ? RgDb::table('rg_owners')->where('account_type', 'traveler')->orderByDesc('id')->limit(10)->get(['id', 'name', 'email', 'status', 'created_at'])
            : collect();
        $siteUrl = rtrim((string) (RgDb::table('rg_settings')->where('key', 'site_url')->value('value') ?: 'https://resortguruph-production-vsv3ln.laravel.cloud'), '/');

        return view('resortGuruAdmin.trips', compact('trips', 'stats', 'topPlaces', 'travelers', 'siteUrl') + ['missing' => false, 'q' => $q]);
    }
}
