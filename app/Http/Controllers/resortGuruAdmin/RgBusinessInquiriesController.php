<?php

namespace App\Http\Controllers\resortGuruAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\RgDb;

/**
 * Business Inquiries: the "List your business" form on the Tourist Guide PH frontend. While the site is
 * in its SEO launch phase (no sign-up), business owners leave their details there; the frontend sends
 * each inquiry here (intake), and the team follows up from this list.
 *
 * Table rg_business_inquiries is created by the frontend's migration; ensureTable() creates the same
 * table if this admin's database does not have it yet, so an inquiry is never refused for that.
 */
class RgBusinessInquiriesController extends Controller
{
    public const STATUSES = [
        'new' => ['New', 'primary'],
        'contacted' => ['Contacted', 'info'],
        'qualified' => ['Qualified', 'warning'],
        'converted' => ['Listed', 'success'],
        'closed' => ['Closed', 'secondary'],
        'spam' => ['Spam', 'danger'],
    ];

    public const TYPES = [
        'resort' => 'Resort',
        'hotel' => 'Hotel or inn',
        'vacation_rental' => 'Vacation rental or homestay',
        'restaurant' => 'Restaurant or cafe',
        'tour' => 'Tour or activity operator',
        'transport' => 'Transport or travel service',
        'shop' => 'Pasalubong or souvenir shop',
        'other' => 'Something else',
    ];

    /** POST /api/resort-guru/inquiries (from the frontend, X-RG-Inquiry-Key header). */
    public function intake(Request $request)
    {
        $key = (string) config('services.resort_guru.inquiry_key');
        if ($key === '' || !hash_equals($key, (string) $request->header('X-RG-Inquiry-Key'))) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'uuid' => 'required|uuid',
            'business_name' => 'required|string|max:160',
            'business_type' => 'required|string|max:40',
            'town' => 'nullable|string|max:120',
            'province' => 'nullable|string|max:80',
            'contact_name' => 'required|string|max:120',
            'email' => 'required|email|max:160',
            'phone' => 'nullable|string|max:40',
            'website' => 'nullable|string|max:255',
            'message' => 'nullable|string|max:2000',
            'source_url' => 'nullable|string|max:255',
            'consent' => 'nullable|boolean',
            'origin' => 'nullable|string|max:120',
            'submitted_at' => 'nullable|date',
        ]);
        self::ensureTable();

        $existing = RgDb::table('rg_business_inquiries')->where('uuid', $data['uuid'])->first();
        if ($existing) {
            // same database as the frontend (local setup), or a repeat send: just note that it arrived
            if (!$existing->received_at) {
                RgDb::table('rg_business_inquiries')->where('id', $existing->id)->update(['received_at' => now()]);
            }
            self::startFlows($data, (int) $existing->id);
            return response()->json(['ok' => true, 'id' => $existing->id]);
        }
        $submitted = !empty($data['submitted_at']) ? \Carbon\Carbon::parse($data['submitted_at']) : now();
        $id = RgDb::table('rg_business_inquiries')->insertGetId([
            'uuid' => $data['uuid'],
            'business_name' => $data['business_name'],
            'business_type' => $data['business_type'],
            'town' => $data['town'] ?? null,
            'province' => $data['province'] ?? null,
            'contact_name' => $data['contact_name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'website' => $data['website'] ?? null,
            'message' => $data['message'] ?? null,
            'source_url' => $data['source_url'] ?? null,
            'consent' => !empty($data['consent']),
            'origin' => $data['origin'] ?? null,
            'status' => 'new',
            'received_at' => now(),
            'forwarded_at' => now(),
            'created_at' => $submitted,
            'updated_at' => now(),
        ]);
        self::startFlows($data, (int) $id);
        return response()->json(['ok' => true, 'id' => $id]);
    }

    /**
     * TouristGuide.ph > Email flows (2026-12-23): an inquiry starts the switched-on flows whose
     * trigger is "A business sends an inquiry" (once per inquiry; a repeat send starts nothing).
     */
    private static function startFlows(array $data, int $id): void
    {
        try {
            \App\Services\MailFlows\MailFlows::event('touristguide', 'inquiry', (string) $data['email'], (string) $data['contact_name'],
                \App\Services\MailFlows\MailFlowTriggers::inquiryData((object) $data) + ['inquiry_id' => (string) $id],
                'inquiry-' . $data['uuid'], !empty($data['submitted_at']) ? \Carbon\Carbon::parse($data['submitted_at']) : now());
        } catch (\Throwable $e) {
            report($e); // the inquiry is kept either way; the site must get its {"ok": true}
        }
    }

    public function index(Request $request)
    {
        if (!RgDb::schema()->hasTable('rg_business_inquiries')) {
            return view('resortGuruAdmin.pending', ['title' => 'Business Inquiries']);
        }
        $status = $request->get('status', 'new');
        if ($status !== 'all' && !isset(self::STATUSES[$status])) $status = 'new';
        $q = trim((string) $request->get('q', ''));

        $rows = RgDb::table('rg_business_inquiries')
            ->when($status !== 'all', fn ($w) => $w->where('status', $status))
            ->when($q !== '', fn ($w) => $w->where(function ($s) use ($q) {
                foreach (['business_name', 'contact_name', 'email', 'phone', 'town', 'province'] as $col) {
                    $s->orWhere($col, 'like', '%' . $q . '%');
                }
            }))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        $counts = RgDb::table('rg_business_inquiries')->select('status', DB::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status')->all();
        $counts['all'] = array_sum($counts);

        return view('resortGuruAdmin.inquiries', [
            'rows' => $rows,
            'counts' => $counts,
            'status' => $status,
            'q' => $q,
            'statuses' => self::STATUSES,
            'types' => self::TYPES,
        ]);
    }

    public function show(Request $request)
    {
        if (!RgDb::schema()->hasTable('rg_business_inquiries')) abort(404);
        $row = RgDb::table('rg_business_inquiries')->where('id', (int) $request->input('id'))->first();
        if (!$row) abort(404);
        $handler = $row->handled_by ? DB::table('users')->where('id', $row->handled_by)->value('name') : null;
        return view('resortGuruAdmin.inquiries-show', [
            'row' => $row,
            'handler' => $handler,
            'statuses' => self::STATUSES,
            'types' => self::TYPES,
            // every email with them so far (RgInquiryEmailController writes the new ones)
            'emails' => \App\Services\TouristGuide\InquiryMail::history((int) Auth::id(), (string) $row->email),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer',
            'status' => 'required|in:' . implode(',', array_keys(self::STATUSES)),
            'admin_notes' => 'nullable|string|max:5000',
        ]);
        $n = RgDb::table('rg_business_inquiries')->where('id', $data['id'])->update([
            'status' => $data['status'],
            'admin_notes' => $data['admin_notes'] ?? null,
            'handled_by' => Auth::id(),
            'handled_at' => now(),
            'updated_at' => now(),
        ]);
        if (!$n) return response()->json(['ok' => false, 'message' => 'Inquiry not found.'], 404);
        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request)
    {
        $id = (int) $request->input('id');
        $n = RgDb::table('rg_business_inquiries')->where('id', $id)->delete();
        if (!$n) return response()->json(['ok' => false, 'message' => 'Inquiry not found.'], 404);
        return response()->json(['ok' => true]);
    }

    /** Same table as the frontend migration 2026_12_06_000000_create_rg_business_inquiries_table. */
    public static function ensureTable(): void
    {
        if (RgDb::schema()->hasTable('rg_business_inquiries')) return;
        RgDb::schema()->create('rg_business_inquiries', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('business_name', 160);
            $t->string('business_type', 40);
            $t->string('town', 120)->nullable();
            $t->string('province', 80)->nullable();
            $t->string('contact_name', 120);
            $t->string('email', 160);
            $t->string('phone', 40)->nullable();
            $t->string('website', 255)->nullable();
            $t->text('message')->nullable();
            $t->string('source_url', 255)->nullable();
            $t->boolean('consent')->default(false);
            $t->string('origin', 120)->nullable();
            $t->string('ip_hash', 64)->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->string('status', 20)->default('new');
            $t->text('admin_notes')->nullable();
            $t->unsignedBigInteger('handled_by')->nullable();
            $t->timestamp('handled_at')->nullable();
            $t->timestamp('received_at')->nullable();
            $t->timestamp('forwarded_at')->nullable();
            $t->unsignedSmallInteger('forward_attempts')->default(0);
            $t->string('forward_error', 255)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
            $t->index('forwarded_at');
        });
    }
}
