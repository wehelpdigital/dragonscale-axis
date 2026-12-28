<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Services\TouristGuide\GoldPointTopups;
use App\Support\RgDb;

class RgGcashApprovalsController extends Controller
{
    public function index(Request $request)
    {
        if (!RgDb::schema()->hasTable('rg_gp_topups')) {
            return view('resortGuruAdmin.pending', ['title' => 'GCash Approvals']);
        }
        $status = $request->get('status', 'pending');
        $topups = RgDb::table('rg_gp_topups as t')
            ->leftJoin('rg_owners as o', 'o.id', '=', 't.owner_id')
            ->select('t.*', 'o.name as owner_name', 'o.email as owner_email')
            ->where('t.status', $status)
            ->orderByDesc('t.id')
            ->paginate(20)
            ->withQueryString();
        $counts = [
            'pending' => RgDb::table('rg_gp_topups')->where('status', 'pending')->count(),
            'approved' => RgDb::table('rg_gp_topups')->where('status', 'approved')->count(),
            'rejected' => RgDb::table('rg_gp_topups')->where('status', 'rejected')->count(),
        ];
        return view('resortGuruAdmin.gcash', compact('topups', 'counts', 'status'));
    }

    public function show(Request $request)
    {
        $id = (int) $request->input('id');
        $topup = RgDb::table('rg_gp_topups')->where('id', $id)->first();
        if (!$topup) abort(404);
        $owner = RgDb::table('rg_owners')->where('id', $topup->owner_id)->first();
        return view('resortGuruAdmin.gcash-show', compact('topup', 'owner'));
    }

    public function approve(Request $request)
    {
        $done = GoldPointTopups::approve((int) $request->input('id'), Auth::id());
        if (! $done['ok'] && $done['status'] === 404) {
            abort(404);
        }

        return $done['ok']
            ? response()->json(['ok' => true])
            : response()->json(['ok' => false, 'message' => $done['message']], $done['status']);
    }

    public function reject(Request $request)
    {
        $data = $request->validate(['rejection_reason' => 'required|string|max:500']);
        $done = GoldPointTopups::reject((int) $request->input('id'), Auth::id(), $data['rejection_reason']);

        return $done['ok']
            ? response()->json(['ok' => true])
            : response()->json(['ok' => false, 'message' => $done['message']], $done['status']);
    }
}
