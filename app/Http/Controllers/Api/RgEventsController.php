<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MailFlows\MailFlows;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * POST /api/resort-guru/events: what happens on TouristGuide.ph that the email flows start on
 * (2026-12-23). The site sends each event once it is stored (its AxisEvents, retried by its
 * rg:forward-events) with the same shared key as the inquiries (X-RG-Inquiry-Key = this side's
 * RG_INQUIRY_KEY). Types: account.created, account.business_enabled, business.created,
 * business.published, business.hidden. Answers {"ok": true} once it holds the event.
 */
class RgEventsController extends Controller
{
    public const TYPES = ['account.created', 'account.business_enabled', 'business.created', 'business.published', 'business.hidden'];

    public function store(Request $request)
    {
        $key = (string) config('services.resort_guru.inquiry_key');
        if ($key === '' || ! hash_equals($key, (string) $request->header('X-RG-Inquiry-Key'))) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }
        $data = $request->validate([
            'uuid' => 'required|string|max:64',
            'type' => 'required|string|in:' . implode(',', self::TYPES),
            'occurred_at' => 'nullable|date',
            'account' => 'required|array',
            'account.id' => 'nullable',
            'account.name' => 'nullable|string|max:160',
            'account.email' => 'required|email|max:191',
            'account.kind' => 'nullable|string|in:traveler,business',
            'account.business_enabled' => 'nullable|boolean',
            'account.signed_up_with' => 'nullable|string|max:20',
            'business' => 'nullable|array',
            'business.id' => 'nullable',
            'business.name' => 'nullable|string|max:200',
            'business.type' => 'nullable|string|max:60',
            'business.town' => 'nullable|string|max:120',
            'business.province' => 'nullable|string|max:120',
            'business.url' => 'nullable|string|max:500',
            'business.status' => 'nullable|string|max:30',
            'business.products' => 'nullable|integer',
        ]);
        if (! MailFlows::installed()) {
            return response()->json(['ok' => false, 'message' => 'Email flows are not set up on this server yet.'], 503);
        }
        $acc = (array) $data['account'];
        $biz = (array) ($data['business'] ?? []);
        $type = $data['type'];
        if ($type === 'account.created') {
            $type .= (($acc['kind'] ?? 'traveler') === 'business' || ! empty($acc['business_enabled'])) ? '.business' : '.traveler';
        }
        $values = array_filter([
            'account_id' => isset($acc['id']) ? (string) $acc['id'] : null,
            'signed_up_with' => $acc['signed_up_with'] ?? null,
            'business_name' => $biz['name'] ?? null,
            'business_type' => isset($biz['type']) ? str_replace('_', ' ', (string) $biz['type']) : null,
            'town' => $biz['town'] ?? null,
            'province' => $biz['province'] ?? null,
            'business_link' => isset($biz['url']) && preg_match('#^https?://#i', (string) $biz['url']) ? (string) $biz['url'] : null,
            'business_status' => $biz['status'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        $at = ! empty($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();
        $event = MailFlows::event('touristguide', $type, (string) $acc['email'], $acc['name'] ?? null, $values, 'rg:' . $data['uuid'], $at);

        return response()->json(['ok' => true, 'id' => $event?->id]);
    }
}
