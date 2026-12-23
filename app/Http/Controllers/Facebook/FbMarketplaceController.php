<?php

namespace App\Http\Controllers\Facebook;

use App\Http\Controllers\Controller;
use App\Models\FbmFlow;
use App\Models\FbmListing;
use App\Models\FbmLog;
use App\Models\FbmMessage;
use App\Models\FbmThread;
use App\Models\StudioShareSetting;
use App\Services\FbMarketplace\FbMarketplace;
use App\Services\FbMarketplace\FbmAi;
use App\Services\FbMarketplace\FbmChatLines;
use App\Services\FbMarketplace\FbmEngine;
use App\Services\FbMarketplace\FbmGraph;
use App\Services\FbMarketplace\FbmImport;
use App\Services\FbMarketplace\FbmTemplates;
use App\Services\Studio\StudioStorage;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * Facebook > Marketplace manager (2026-12-23): Overview, Listings (things to sell, listed on
 * Marketplace by the Sharer extension), Inbox (the Marketplace chats, what the flows wrote,
 * what waits for the admin), Reply flows (the shared flow builder: AI replies, AI decisions,
 * follow-ups, hand-overs) and Settings. The extension's side is FbMarketplace (through
 * /api/studio-share/v1/*), the flows' engine FbmEngine (fb:marketplace, every minute). What is
 * on Facebook already (listings, chats) is brought in by FbmImport when the manager is first
 * opened, and again with "Check Facebook again" (import).
 */
class FbMarketplaceController extends Controller
{
    private const MAX_PHOTOS = 10;

    private function uid(): int
    {
        return (int) Auth::id();
    }

    private function ok($data = null, string $message = 'Done'): JsonResponse
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $status = 422, $data = null): JsonResponse
    {
        return response()->json(array_filter(['success' => false, 'message' => $message, 'data' => $data], fn ($v) => $v !== null), $status);
    }

    private function routes(): array
    {
        $out = [];
        foreach (['index', 'data', 'switch', 'import', 'listings', 'listings-data', 'listing-save', 'listing-action', 'listing-write', 'inbox', 'inbox-data',
            'thread', 'thread-action', 'threads-start', 'flows', 'flows-data', 'flow-create', 'flow', 'flow-get', 'flow-check', 'flow-save', 'flow-switch',
            'flow-default', 'flow-copy', 'flow-delete', 'flow-try', 'settings', 'settings-save'] as $r) {
            $out[lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $r))))] = route('fb-marketplace.' . $r);
        }
        $out['studioSettings'] = route('studio-settings.index');
        $out['download'] = route('studio-share.download');

        return $out;
    }

    private function page(string $view, string $tab, array $extra = [])
    {
        if (! FbMarketplace::installed()) {
            return view('facebook.marketplace.' . $view, ['installed' => false, 'tab' => $tab, 'urls' => $this->routes()]);
        }

        return view('facebook.marketplace.' . $view, array_merge(['installed' => true, 'tab' => $tab, 'urls' => $this->routes()], $extra));
    }

    // ==================== pages ====================

    public function index()
    {
        return $this->page('index', 'overview');
    }

    public function listings()
    {
        return $this->page('listings', 'listings', FbMarketplace::installed() ? [
            'categories' => FbmListing::CATEGORIES, 'conditions' => FbmListing::CONDITIONS, 'statuses' => FbmListing::STATUSES,
            'flows' => FbmFlow::active()->forUser($this->uid())->orderBy('name')->get(['id', 'name', 'isOn']),
            'location' => FbMarketplace::settings($this->uid())['location'], 'ai' => FbmAi::available(), 'maxPhotos' => self::MAX_PHOTOS,
        ] : []);
    }

    public function inbox()
    {
        return $this->page('inbox', 'inbox', FbMarketplace::installed() ? [
            'flows' => FbmFlow::active()->forUser($this->uid())->orderBy('name')->get(['id', 'name', 'isOn']),
            'listings' => FbmListing::active()->forUser($this->uid())->whereIn('status', ['listed', 'sold', 'needs_you'])->orderByDesc('id')->limit(300)->get(['id', 'title']),
        ] : []);
    }

    public function flows()
    {
        return $this->page('flows', 'flows', FbMarketplace::installed() ? [
            'templates' => collect(FbmTemplates::all())->map(fn ($t, $k) => ['key' => $k, 'name' => $t['name'], 'about' => $t['about']])->values(),
            'ai' => FbmAi::available(),
        ] : []);
    }

    public function flow(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->page('flows', 'flows');
        }
        $flow = FbmFlow::active()->forUser($this->uid())->find((int) $request->query('id'));
        abort_unless($flow, 404, 'That flow was not found.');

        return $this->page('flow', 'flows', ['flow' => $flow]);
    }

    public function settings()
    {
        return $this->page('settings', 'settings', FbMarketplace::installed() ? ['settings' => FbMarketplace::settings($this->uid()), 'ai' => FbmAi::available()] : []);
    }

    // ==================== overview ====================

    /** The extension, the switch, today's numbers, what needs the admin and the log. */
    private function status(int $uid): array
    {
        $now = FbMarketplace::now();
        $c = FbMarketplace::settings($uid);
        $ss = StudioShareSetting::active()->forUser($uid)->first();
        $row = FbMarketplace::row($uid);
        $day = $now->copy()->startOfDay();
        $version = $ss ? (string) $ss->agentVersion : '';

        return [
            'enabled' => $c['enabled'],
            'hours' => $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00',
            'inHours' => FbMarketplace::inHours($c, $now),
            'paused' => $row->pausedUntil && $row->pausedUntil->gt($now) ? ['until' => $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A'), 'why' => $row->pauseReason] : null,
            'ai' => FbmAi::available(),
            'flowsOn' => FbmFlow::active()->forUser($uid)->where('isOn', true)->count(),
            'extension' => [
                'connected' => (bool) ($ss && $ss->agentTokenHash),
                'version' => $version ?: null,
                'needs' => FbMarketplace::MIN_AGENT,
                'can' => $ss ? FbMarketplace::agentCan($ss) : false,
                'seen' => $ss && $ss->agentSeenAt ? $ss->agentSeenAt->diffForHumans() : null,
                'seenRecently' => $ss && $ss->agentSeenAt && $ss->agentSeenAt->gt($now->copy()->subMinutes(10)),
                'state' => $ss ? $ss->agentState : null,
                'message' => $ss ? $ss->agentMessage : null,
            ],
            'inboxReadAt' => $row->inboxReadAt ? $row->inboxReadAt->diffForHumans() : null,
            // what is on Facebook already, brought in (FbmImport)
            'import' => FbmImport::state($uid, $ss),
            'numbers' => [
                'listed' => FbmListing::active()->forUser($uid)->where('status', 'listed')->count(),
                'waiting' => FbmListing::active()->forUser($uid)->whereIn('status', ['queued', 'posting'])->count(),
                'sold' => FbmListing::active()->forUser($uid)->where('status', 'sold')->count(),
                'chats' => FbmThread::active()->forUser($uid)->count(),
                'needsYou' => FbmThread::active()->forUser($uid)->where('status', 'needs_you')->count(),
                'review' => FbmMessage::active()->forUser($uid)->where('status', 'review')->count(),
                'inFlows' => FbmThread::active()->forUser($uid)->whereIn('runStatus', ['active', 'waiting'])->count(),
                'sentToday' => FbmMessage::active()->forUser($uid)->where('status', 'sent')->whereIn('author', ['flow', 'admin'])->where('sentAt', '>=', $day)->count(),
                'buyersToday' => FbmMessage::active()->forUser($uid)->where('direction', 'in')->where('created_at', '>=', $day)->distinct('threadId')->count('threadId'),
                'repliesPerDay' => $c['repliesPerDay'],
            ],
        ];
    }

    public function data()
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet (php artisan migrate).', 503);
        }
        $uid = $this->uid();
        $needs = FbmThread::active()->forUser($uid)->where('status', 'needs_you')->orderByDesc('lastMessageAt')->limit(8)->get();

        return $this->ok([
            'status' => $this->status($uid),
            'needsYou' => $needs->map(fn ($t) => ['id' => $t->id, 'buyer' => $t->buyerName ?: 'A buyer', 'about' => $t->listingTitle, 'why' => $t->handoffReason,
                'at' => optional($t->lastMessageAt)->diffForHumans()])->values(),
            'review' => FbmMessage::active()->forUser($uid)->where('status', 'review')->orderBy('id')->limit(8)->get()->map(function ($m) {
                $t = FbmThread::find($m->threadId);

                return ['id' => $m->id, 'threadId' => $m->threadId, 'buyer' => $t ? ($t->buyerName ?: 'A buyer') : 'A buyer', 'text' => mb_substr($m->body, 0, 200)];
            })->values(),
            'log' => FbmLog::where('usersId', $uid)->orderByDesc('id')->limit(30)->get()->map(fn ($l) => [
                'kind' => $l->kind, 'message' => $l->message, 'threadId' => $l->threadId, 'listingId' => $l->listingId, 'at' => optional($l->created_at)->format('M j, g:i A'),
            ])->values(),
        ]);
    }

    /** Overview: reading the inbox and answering, on or off. */
    public function switch(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $on = $request->boolean('on');
        $row = FbMarketplace::row($uid);
        if ($request->boolean('resume')) {
            $row->forceFill(['pausedUntil' => null, 'pauseReason' => null])->save();
            FbMarketplace::log($uid, 'settings', 'Started again by you.');

            return $this->ok(['status' => $this->status($uid)], 'Started again.');
        }
        FbMarketplace::saveSettings($uid, ['enabled' => $on]);
        FbMarketplace::log($uid, 'settings', $on ? 'Switched on: the inbox is read and the flows answer.' : 'Switched off.');
        $noFlow = $on && ! FbmFlow::active()->forUser($uid)->where('isOn', true)->exists();

        return $this->ok(['status' => $this->status($uid)], $on
            ? ($noFlow ? 'On: the inbox is read, and the chats show here. No reply flow is on yet, so nothing is answered (Reply flows).' : 'On: the inbox is read and the reply flows answer.')
            : 'Off: the inbox is not read and the flows wait. Listings you press "List it" on still go.');
    }

    /** Overview > "Check Facebook again": the listings and the whole inbox are read again (nothing is answered). */
    public function import()
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $row = FbMarketplace::row($uid);
        $now = FbMarketplace::now();
        if (in_array($row->importState, ['listings', 'inbox'], true) && $row->importStepAt && $row->importStepAt->gt($now->copy()->subMinutes(FbMarketplace::STEP_MINUTES))) {
            return $this->fail('It is reading Facebook right now: wait a few minutes.');
        }
        FbmImport::start($uid, $now, 'you');
        $ss = StudioShareSetting::active()->forUser($uid)->first();

        return $this->ok(['status' => $this->status($uid)], $ss && FbmImport::agentCan($ss)
            ? 'At the extension\'s next step it reads your listings, then your whole inbox, then each chat and listing that is new here. Nothing is answered.'
            : 'It starts once the Sharer extension ' . FbmImport::MIN_AGENT . ' asks for work: download it again in Studio > Settings.');
    }

    // ==================== listings ====================

    private function listingRow(FbmListing $l, array $flows): array
    {
        $photos = [];
        foreach (array_values((array) $l->photos) as $i => $p) {
            $photos[] = ['i' => $i, 'url' => FbMarketplace::photoUrl($l, $i), 'name' => (string) ($p['name'] ?? '')];
        }
        $chats = FbmThread::active()->where('listingId', $l->id)->count();
        $coming = array_values((array) $l->photoUrls);

        return [
            'id' => $l->id, 'title' => $l->title, 'price' => (float) $l->price, 'priceText' => $l->priceText(), 'category' => $l->category,
            'condition' => $l->condition, 'conditionText' => FbmListing::CONDITIONS[$l->condition] ?? '', 'description' => (string) $l->description,
            'location' => (string) $l->location, 'aiNotes' => (string) $l->aiNotes, 'flowId' => $l->flowId, 'flow' => $l->flowId ? ($flows[$l->flowId] ?? null) : null,
            'status' => $l->status, 'statusText' => FbmListing::STATUSES[$l->status] ?? $l->status, 'listingUrl' => $l->listingUrl, 'lastError' => $l->lastError,
            'photos' => $photos, 'chats' => $chats,
            // brought in from Facebook: what Facebook says about it, its cover there until its photos are downloaded
            'imported' => $l->importedAt !== null, 'fbStatus' => $l->fbStatus, 'fbSeen' => optional($l->fbSeenAt)->diffForHumans(),
            'cover' => $photos ? $photos[0]['url'] : ($coming[0] ?? null), 'photosComing' => count($coming), 'reading' => (bool) $l->needsDetails,
            'listedAt' => optional($l->listedAt)->format('M j, Y g:i A'), 'soldAt' => optional($l->soldAt)->format('M j, Y'),
            'queuedAt' => optional($l->queuedAt)->format('M j, g:i A'), 'updated' => optional($l->updated_at)->diffForHumans(),
        ];
    }

    public function listingsData(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $q = FbmListing::active()->forUser($uid);
        $show = (string) $request->query('show', '');
        if ($show === 'selling') {
            $q->whereIn('status', ['draft', 'queued', 'posting', 'listed', 'needs_you', 'failed']);
        } elseif ($show === 'imported') {
            $q->whereNotNull('importedAt');
        } elseif (array_key_exists($show, FbmListing::STATUSES)) {
            $q->where('status', $show);
        }
        if (($s = trim((string) $request->query('q', ''))) !== '') {
            $q->where('title', 'like', '%' . $s . '%');
        }
        $flows = FbmFlow::active()->forUser($uid)->pluck('name', 'id')->all();
        $counts = FbmListing::active()->forUser($uid)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $counts['imported'] = FbmListing::active()->forUser($uid)->whereNotNull('importedAt')->count();

        return $this->ok([
            'listings' => $q->orderByRaw("CASE status WHEN 'needs_you' THEN 0 WHEN 'failed' THEN 1 WHEN 'posting' THEN 2 WHEN 'queued' THEN 3 WHEN 'draft' THEN 4 WHEN 'listed' THEN 5 ELSE 6 END")
                ->orderByDesc('id')->limit(300)->get()->map(fn ($l) => $this->listingRow($l, $flows))->values(),
            'counts' => $counts,
        ]);
    }

    public function listingSave(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer',
            'title' => 'required|string|max:100',
            'price' => 'required|numeric|min:0|max:100000000',
            'category' => 'nullable|string|max:80',
            'condition' => 'nullable|string|max:30',
            'description' => 'nullable|string|max:5000',
            'location' => 'nullable|string|max:120',
            'aiNotes' => 'nullable|string|max:3000',
            'flowId' => 'nullable|integer',
            'photos' => 'nullable|array|max:' . self::MAX_PHOTOS,
            'photos.*' => 'file|mimes:jpg,jpeg,png,webp|max:10240',
            'removePhotos' => 'nullable|array',
            'removePhotos.*' => 'integer|min:0',
        ], [
            'title.required' => 'Type what you are selling (the title).',
            'title.max' => 'Facebook takes titles of up to 100 letters.',
            'price.required' => 'Type the price (0 for free).',
            'photos.*.mimes' => 'Photos must be JPG, PNG or WEBP.',
            'photos.*.max' => 'A photo may be at most 10 MB.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $category = trim((string) $request->input('category', ''));
        if ($category !== '' && ! in_array($category, FbmListing::CATEGORIES, true)) {
            return $this->fail('Pick one of Facebook\'s categories.');
        }
        $condition = (string) $request->input('condition', '');
        if ($condition !== '' && ! array_key_exists($condition, FbmListing::CONDITIONS)) {
            return $this->fail('Pick the condition.');
        }
        $flowId = (int) $request->input('flowId', 0);
        if ($flowId > 0 && ! FbmFlow::active()->forUser($uid)->whereKey($flowId)->exists()) {
            return $this->fail('That reply flow was not found.');
        }
        $l = $request->filled('id') ? FbmListing::active()->forUser($uid)->find((int) $request->input('id')) : new FbmListing(['usersId' => $uid, 'status' => 'draft', 'delete_status' => 'active']);
        if (! $l) {
            return $this->fail('That listing was not found.', 404);
        }
        if ($l->status === 'posting') {
            return $this->fail('The extension is listing it right now: wait a few minutes.');
        }
        $photos = array_values((array) $l->photos);
        $remove = array_map('intval', (array) $request->input('removePhotos', []));
        $kept = [];
        foreach ($photos as $i => $p) {
            if (in_array($i, $remove, true)) {
                StudioStorage::delete($p['path'] ?? null);
            } else {
                $kept[] = $p;
            }
        }
        $new = (array) $request->file('photos', []);
        if (count($kept) + count($new) > self::MAX_PHOTOS) {
            return $this->fail('A listing has at most ' . self::MAX_PHOTOS . ' photos.');
        }
        foreach ($new as $file) {
            try {
                $kept[] = FbMarketplace::storePhoto($uid, $file);
            } catch (\Throwable $e) {
                report($e);

                return $this->fail('A photo could not be saved: ' . $e->getMessage(), 500);
            }
        }
        $l->fill([
            'title' => trim((string) $request->input('title')),
            'price' => round((float) $request->input('price'), 2),
            'category' => $category ?: null,
            'condition' => $condition ?: null,
            'description' => trim((string) $request->input('description', '')),
            'location' => trim((string) $request->input('location', '')) ?: null,
            'aiNotes' => trim((string) $request->input('aiNotes', '')) ?: null,
            'flowId' => $flowId ?: null,
            'photos' => $kept,
        ]);
        $isNew = ! $l->exists;
        $l->save();
        if ($request->boolean('queue')) {
            $r = $this->queue($l);
            if ($r !== null) {
                return $this->ok(['listing' => $this->listingRow($l, FbmFlow::active()->forUser($uid)->pluck('name', 'id')->all())], 'Saved, not sent to Facebook yet: ' . $r);
            }
        }
        $flows = FbmFlow::active()->forUser($uid)->pluck('name', 'id')->all();
        $said = $l->status === 'queued' ? 'Saved: the extension lists it on Marketplace at its next step.'
            : (in_array($l->status, ['listed', 'sold'], true) ? 'Saved. (This changes what DS AXIS and the AI know; change the listing on Facebook too.)' : ($isNew ? 'Saved as a draft.' : 'Saved.'));

        return $this->ok(['listing' => $this->listingRow($l, $flows)], $said);
    }

    /** Puts a listing in line for the extension; the reason when it cannot go, null when it went in. */
    private function queue(FbmListing $l): ?string
    {
        if (! (array) $l->photos) {
            return 'add at least one photo (Facebook needs one).';
        }
        if (! $l->category) {
            return 'pick its category.';
        }
        if (! $l->condition) {
            return 'pick its condition.';
        }
        if (! in_array($l->status, ['draft', 'failed', 'needs_you', 'removed', 'queued'], true)) {
            return 'it is ' . mb_strtolower(FbmListing::STATUSES[$l->status] ?? $l->status) . ' already.';
        }
        $l->forceFill(['status' => 'queued', 'queuedAt' => FbMarketplace::now(), 'tries' => 0, 'lastError' => null, 'stepAt' => null])->save();
        FbMarketplace::log((int) $l->usersId, 'listing', '"' . $l->title . '" waits for the extension to list it.', null, (int) $l->id);

        return null;
    }

    public function listingAction(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $l = FbmListing::active()->forUser($uid)->find((int) $request->input('id'));
        if (! $l) {
            return $this->fail('That listing was not found.', 404);
        }
        $now = FbMarketplace::now();
        $action = (string) $request->input('action');
        switch ($action) {
            case 'queue':
            case 'again':
                $why = $this->queue($l);
                if ($why !== null) {
                    return $this->fail('Not yet: ' . $why);
                }
                $msg = 'The extension lists it on Marketplace at its next step.';
                break;
            case 'draft':
                if ($l->status !== 'queued') {
                    return $this->fail('Only a listing waiting for the extension can be held back.');
                }
                $l->forceFill(['status' => 'draft', 'queuedAt' => null])->save();
                $msg = 'Held back: it stays a draft.';
                break;
            case 'listed':
                $url = trim((string) $request->input('url', ''));
                if ($url !== '' && ! preg_match('#^https://(www\.|web\.|m\.)?facebook\.com/marketplace/item/(\d+)#i', $url, $m)) {
                    return $this->fail('That is not a Marketplace item address (https://www.facebook.com/marketplace/item/...).');
                }
                $l->forceFill(['status' => 'listed', 'listedAt' => $l->listedAt ?? $now, 'lastError' => null, 'stepAt' => null,
                    'listingUrl' => $url !== '' ? mb_substr($url, 0, 500) : $l->listingUrl, 'fbListingId' => $url !== '' ? $m[2] : $l->fbListingId])->save();
                FbMarketplace::log($uid, 'listing', '"' . $l->title . '" marked as listed by you.', null, (int) $l->id);
                $msg = 'Marked as listed.';
                break;
            case 'sold':
                $l->forceFill(['status' => 'sold', 'soldAt' => $now])->save();
                FbMarketplace::log($uid, 'listing', '"' . $l->title . '" marked as sold.', null, (int) $l->id);
                $msg = 'Marked as sold. The AI now tells buyers it is sold. (Mark it as sold on Facebook too.)';
                break;
            case 'unsold':
                $l->forceFill(['status' => $l->listedAt || $l->importedAt ? 'listed' : 'draft', 'soldAt' => null])->save();
                $msg = 'Back on sale.';
                break;
            case 'removed':
                $l->forceFill(['status' => 'removed'])->save();
                $msg = 'Marked as taken down. (Delete it on Facebook too.)';
                break;
            case 'delete':
                if ($l->status === 'posting') {
                    return $this->fail('The extension is listing it right now: wait a few minutes.');
                }
                foreach ((array) $l->photos as $p) {
                    StudioStorage::delete($p['path'] ?? null);
                }
                $l->forceFill(['delete_status' => 'deleted', 'photos' => []])->save();
                FbmThread::active()->where('listingId', $l->id)->update(['listingId' => null]);
                $msg = 'Deleted here. (A listing on Facebook stays there until you delete it on Facebook.)';
                break;
            default:
                return $this->fail('What should happen to it?');
        }
        $flows = FbmFlow::active()->forUser($uid)->pluck('name', 'id')->all();

        return $this->ok($action === 'delete' ? null : ['listing' => $this->listingRow($l->fresh(), $flows)], $msg);
    }

    /** Listings > "Write it with AI": a title and description from what is typed. */
    public function listingWrite(Request $request)
    {
        if (! FbmAi::available()) {
            return $this->fail('No AI key is set yet (Studio > Settings).');
        }
        try {
            $w = FbmAi::writeListing([
                'title' => mb_substr((string) $request->input('title', ''), 0, 200), 'price' => mb_substr((string) $request->input('price', ''), 0, 20),
                'condition' => (string) $request->input('condition', ''), 'category' => mb_substr((string) $request->input('category', ''), 0, 80),
                'location' => mb_substr((string) $request->input('location', ''), 0, 120), 'description' => (string) $request->input('description', ''),
                'notes' => (string) $request->input('aiNotes', ''),
            ]);
        } catch (\Throwable $e) {
            return $this->fail('The AI could not write it: ' . $e->getMessage());
        }

        return $this->ok($w, 'Written. Read it over before you list it.');
    }

    /** A listing's photo, for the extension and this admin's pages (a signed address, no sign-in). */
    public function photo(Request $request)
    {
        abort_unless(FbMarketplace::installed(), 404);
        $l = FbmListing::active()->find((int) $request->query('l'));
        $p = $l ? (array_values((array) $l->photos)[(int) $request->query('i')] ?? null) : null;
        abort_unless($p && ! empty($p['path']), 404);

        return StudioStorage::serve($request, (string) $p['path'], (string) ($p['mime'] ?? 'image/jpeg'));
    }

    // ==================== inbox ====================

    public function inboxData(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $q = FbmThread::active()->forUser($uid);
        $show = (string) $request->query('show', 'open');
        match ($show) {
            'needs_you' => $q->where('status', 'needs_you'),
            'review' => $q->whereIn('id', FbmMessage::active()->forUser($uid)->where('status', 'review')->select('threadId')),
            'in_flow' => $q->whereIn('runStatus', ['active', 'waiting']),
            // chats from before the manager whose last message is the buyer's (FbmImport)
            'unanswered' => $q->where('unanswered', true)->where('status', 'open'),
            'ignored' => $q->where('status', 'ignored'),
            'closed' => $q->where('status', 'closed'),
            'all' => null,
            default => $q->whereIn('status', ['open', 'needs_you']),
        };
        if (($s = trim((string) $request->query('q', ''))) !== '') {
            $q->where(fn ($w) => $w->where('buyerName', 'like', '%' . $s . '%')->orWhere('listingTitle', 'like', '%' . $s . '%')->orWhere('snippet', 'like', '%' . $s . '%')
                ->orWhereIn('id', FbmMessage::active()->forUser($uid)->where('body', 'like', '%' . $s . '%')->select('threadId')));
        }
        // (2026-12-24) with something from the buyer you have not opened here; whose last message is the buyer's; about one item
        if ($request->boolean('unread')) {
            $q->where('unseen', true);
        }
        if ($request->boolean('wrote')) {
            $q->where('lastFrom', 'them');
        }
        $item = (string) $request->query('item', '');
        if ($item === 'none') {
            $q->whereNull('listingId');
        } elseif (ctype_digit($item)) {
            $q->where('listingId', (int) $item);
        }
        $total = (clone $q)->count();
        $page = max(1, (int) $request->query('page', 1));
        // newest first (or oldest first): by when the chat's last message was, as Facebook says
        $dir = $request->query('sort') === 'old' ? 'asc' : 'desc';
        $rows = $q->orderByRaw('CASE WHEN lastMessageAt IS NULL THEN 1 ELSE 0 END')->orderBy('lastMessageAt', $dir)->orderBy('id', $dir)
            ->skip(($page - 1) * 50)->take(50)->get();
        $ids = $rows->pluck('id')->all();
        // each chat's last message (what the row shows, rather than Facebook's own lines)
        $last = FbmMessage::active()->whereIn('id', FbmMessage::active()->whereIn('threadId', $ids)->whereIn('status', ['read', 'sent'])->selectRaw('MAX(id)')->groupBy('threadId'))
            ->get(['id', 'threadId', 'direction', 'body'])->keyBy('threadId');
        $review = FbmMessage::active()->whereIn('threadId', $ids)->where('status', 'review')->selectRaw('threadId, COUNT(*) n')->groupBy('threadId')->pluck('n', 'threadId');
        $queued = FbmMessage::active()->whereIn('threadId', $ids)->whereIn('status', ['queued', 'sending'])->selectRaw('threadId, COUNT(*) n')->groupBy('threadId')->pluck('n', 'threadId');
        $flows = FbmFlow::active()->forUser($uid)->get(['id', 'name', 'graph'])->keyBy('id');
        $graphs = [];
        $counts = [
            'needs_you' => FbmThread::active()->forUser($uid)->where('status', 'needs_you')->count(),
            'review' => FbmMessage::active()->forUser($uid)->where('status', 'review')->distinct('threadId')->count('threadId'),
            'in_flow' => FbmThread::active()->forUser($uid)->whereIn('runStatus', ['active', 'waiting'])->count(),
            'unanswered' => FbmThread::active()->forUser($uid)->where('unanswered', true)->where('status', 'open')->count(),
            'unread' => FbmThread::active()->forUser($uid)->whereIn('status', ['open', 'needs_you'])->where('unseen', true)->count(),
            'wrote' => FbmThread::active()->forUser($uid)->whereIn('status', ['open', 'needs_you'])->where('lastFrom', 'them')->count(),
        ];
        // the chats still to be read from Facebook (one at each of the extension's steps, about a minute each)
        $reading = ['left' => FbmThread::active()->forUser($uid)->where('needsRead', true)->where('readTries', '<', FbMarketplace::MAX_TRIES)->count(),
            'all' => FbmThread::active()->forUser($uid)->count()];
        // the items your chats are about, for "By item"
        $byItem = FbmThread::active()->forUser($uid)->where('status', '!=', 'ignored')->selectRaw('listingId, COUNT(*) as n')->groupBy('listingId')->get()
            ->mapWithKeys(fn ($r) => [(string) ($r->listingId ?? '') => (int) $r->n]);
        $items = FbmListing::active()->forUser($uid)->whereIn('id', $byItem->keys()->filter()->map(fn ($k) => (int) $k)->values()->all())->orderBy('title')->get(['id', 'title'])
            ->map(fn ($l) => ['id' => $l->id, 'title' => $l->title, 'n' => (int) ($byItem[(string) $l->id] ?? 0)])->values();

        return $this->ok(['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 50)), 'counts' => $counts, 'reading' => $reading,
            'items' => $items, 'noItem' => (int) ($byItem[''] ?? 0),
            'threads' => $rows->map(function (FbmThread $t) use ($review, $queued, $flows, &$graphs, $last) {
                $f = $t->flowId ? ($flows[$t->flowId] ?? null) : null;
                $g = $f ? ($graphs[$f->id] ??= FbmGraph::from($f->graph)) : null;

                return [
                    'id' => $t->id, 'buyer' => $t->buyerName ?: 'A buyer', 'about' => $t->listingTitle, 'snippet' => $t->snippet, 'status' => $t->status,
                    'statusText' => FbmThread::STATUSES[$t->status] ?? $t->status, 'label' => $t->label, 'unread' => (bool) $t->unread,
                    'role' => $t->role, 'why' => $t->status === 'needs_you' ? $t->handoffReason : null,
                    'flow' => $f ? $f->name : null, 'run' => $t->runStatus, 'step' => $g && in_array($t->runStatus, ['active', 'waiting'], true) ? $g->label($t->stepId) : null,
                    'next' => in_array($t->runStatus, ['active', 'waiting'], true) && $t->nextAt ? $t->nextAt->format('M j, g:i A') : null,
                    'outcome' => in_array($t->runStatus, ['done', 'stopped'], true) ? $t->outcome : null,
                    'review' => (int) ($review[$t->id] ?? 0), 'queued' => (int) ($queued[$t->id] ?? 0),
                    'at' => self::shortWhen($t->lastMessageAt), 'atFull' => $t->lastMessageAt ? $t->lastMessageAt->copy()->timezone('Asia/Manila')->format('M j, Y g:i A') : null, 'url' => $t->threadUrl,
                    'imported' => $t->importedAt !== null, 'unanswered' => (bool) $t->unanswered && $t->status === 'open', 'reading' => (bool) $t->importRead && (bool) $t->needsRead,
                    // (2026-12-24) the last message read from the chat (yours with "You: "), else the inbox's line unless it is one of Facebook's own
                    'last' => ($m = $last[$t->id] ?? null) ? ($m->direction === 'out' ? 'You: ' : '') . $m->body : null,
                    'fbLine' => ! isset($last[$t->id]) && $t->snippet && preg_match(FbmChatLines::SYSTEM, (string) $t->snippet) ? true : false,
                    'unseen' => (bool) $t->unseen, 'lastFrom' => $t->lastFrom,
                ];
            })->values()]);
    }

    /** A chat's time as an inbox shows it: today's time, Yesterday, the weekday, the day, or the day and year. */
    private static function shortWhen(?Carbon $at): ?string
    {
        if (! $at) {
            return null;
        }
        $at = $at->copy()->timezone('Asia/Manila');
        $now = Carbon::now('Asia/Manila');

        return match (true) {
            $at->isSameDay($now) => $at->format('g:i A'),
            $at->isSameDay($now->copy()->subDay()) => 'Yesterday',
            $at->gte($now->copy()->subDays(6)->startOfDay()) => $at->format('D'),
            $at->year === $now->year => $at->format('M j'),
            default => $at->format('M j, Y'),
        };
    }

    private function findThread($id): ?FbmThread
    {
        return FbmThread::active()->forUser($this->uid())->find((int) $id);
    }

    private function threadData(FbmThread $t): array
    {
        $f = $t->flowId ? FbmFlow::active()->find($t->flowId) : null;
        $g = $f ? FbmGraph::from($f->graph) : null;
        $l = $t->listingId ? FbmListing::active()->find($t->listingId) : null;
        $flows = FbmFlow::active()->forUser($t->usersId)->where('isOn', true)->get();
        $would = FbMarketplace::flowFor($t);
        $ctx = (array) ($t->context ?? []);
        // (1.14.1) where the chat's read is: waiting (how many before it), the AI reading its words, or why the last one did not work
        $ahead = $t->needsRead ? FbmThread::active()->forUser($t->usersId)->where('needsRead', true)->where('readTries', '<', FbMarketplace::MAX_TRIES)->where('id', '!=', $t->id)
            ->where(fn ($q) => $q->where('importRead', '<', (int) $t->importRead)->orWhere(fn ($w) => $w->where('importRead', (int) $t->importRead)
                ->where('lastMessageAt', $t->importRead ? '>' : '<', $t->lastMessageAt ?? ($t->importRead ? '1970-01-01' : '2999-01-01'))))->count() : 0;
        $error = is_array($ctx['readError'] ?? null) ? $ctx['readError'] : null;

        return [
            'id' => $t->id, 'buyer' => $t->buyerName ?: 'A buyer', 'about' => $t->listingTitle, 'url' => $t->threadUrl ?: (FbMarketplace::canOpen($t) ? FbMarketplace::chatTask($t, '', '')['url'] : null), 'status' => $t->status,
            'statusText' => FbmThread::STATUSES[$t->status] ?? $t->status, 'why' => $t->handoffReason, 'label' => $t->label, 'role' => $t->role,
            'listing' => $l ? ['id' => $l->id, 'title' => $l->title, 'price' => $l->priceText(), 'status' => FbmListing::STATUSES[$l->status] ?? $l->status, 'url' => $l->listingUrl,
                'photo' => count((array) $l->photos) ? FbMarketplace::photoUrl($l, 0) : null, 'edit' => route('fb-marketplace.listings', ['q' => mb_substr($l->title, 0, 80)])] : null,
            // (1.14.1) its last line as the inbox shows it, and its time, until (and beside) the chat's own read
            'snippet' => $t->snippet, 'fbLine' => $t->snippet && preg_match(FbmChatLines::SYSTEM, (string) $t->snippet) ? true : false, 'at' => $t->lastMessageAt ? $t->lastMessageAt->copy()->timezone('Asia/Manila')->format('M j, Y g:i A') : null,
            'atAgo' => optional($t->lastMessageAt)->diffForHumans(),
            'readState' => [
                'waiting' => (bool) $t->needsRead && $t->readTries < FbMarketplace::MAX_TRIES, 'ahead' => $ahead, 'aiReading' => is_array($ctx['chatAi'] ?? null),
                'aiError' => is_array($ctx['chatAiError'] ?? null) ? (string) ($ctx['chatAiError']['why'] ?? '') : null,
                'error' => $error ? (string) ($error['why'] ?? '') : null, 'gaveUp' => $error && ! $t->needsRead,
                'seen' => is_array($ctx['readSeen'] ?? null) ? $ctx['readSeen'] : null, 'byAi' => (($ctx['readSeen'] ?? [])['by'] ?? '') === 'ai',
            ],
            'listingId' => $t->listingId,
            'flow' => $f ? ['id' => $f->id, 'name' => $f->name, 'on' => (bool) $f->isOn] : null,
            'run' => $t->runStatus, 'step' => $g && in_array($t->runStatus, ['active', 'waiting'], true) ? $g->label($t->stepId) : null,
            'next' => in_array($t->runStatus, ['active', 'waiting'], true) && $t->nextAt ? $t->nextAt->format('M j, g:i A') : null,
            'outcome' => $t->outcome, 'wouldFlow' => $would ? $would->name : null,
            'flowsOn' => $flows->map(fn ($x) => ['id' => $x->id, 'name' => $x->name])->values(),
            'readAt' => optional($t->readAt)->diffForHumans(), 'needsRead' => (bool) $t->needsRead,
            'imported' => $t->importedAt !== null, 'importedAt' => optional($t->importedAt)->format('M j, Y'), 'unanswered' => (bool) $t->unanswered && $t->status === 'open',
            'messages' => FbmMessage::active()->where('threadId', $t->id)->orderBy('id')->limit(200)->get()->map(fn ($m) => [
                'id' => $m->id, 'dir' => $m->direction, 'text' => $m->body, 'status' => $m->status, 'author' => $m->author,
                'due' => $m->status === 'queued' && $m->dueAt ? $m->dueAt->format('g:i A') : null, 'error' => in_array($m->status, ['failed', 'unsure', 'cancelled'], true) ? $m->error : null,
                // (2026-12-24) when Facebook says it was sent; else (read from a chat that was there before) not known
                'imported' => (bool) $m->imported, 'at' => $m->facebookAt ? self::msgWhen($m->facebookAt) : ($m->imported ? null : self::msgWhen($m->sentAt ?? $m->created_at)),
            ])->values(),
            'trail' => array_reverse(array_map(fn ($e) => ['at' => $e['at'] ?? '', 'text' => $e['text'] ?? '', 'step' => $g && ! empty($e['step']) ? $g->label($e['step']) : null],
                (array) ($t->trail ?? []))),
        ];
    }

    /** A message's time: the day and time, with the year when it is not this year's. */
    private static function msgWhen(?Carbon $at): ?string
    {
        if (! $at) {
            return null;
        }
        $at = $at->copy()->timezone('Asia/Manila');

        return $at->format($at->year === Carbon::now('Asia/Manila')->year ? 'M j, g:i A' : 'M j, Y g:i A');
    }

    public function thread(Request $request)
    {
        $t = FbMarketplace::installed() ? $this->findThread($request->query('id')) : null;
        if (! $t) {
            return $this->fail('That chat was not found.', 404);
        }
        if ($t->unseen) {
            $t->forceFill(['unseen' => false])->save();   // (opened here: no longer under Unread)
        }

        return $this->ok($this->threadData($t));
    }

    /** Takes the chat out of its flow; the flow's messages that did not go yet stay unsent. */
    private function stopFlow(FbmThread $t, string $why): void
    {
        if (in_array($t->runStatus, ['active', 'waiting'], true)) {
            $t->forceFill(['runStatus' => 'stopped', 'nextAt' => null, 'outcome' => $why]);
            $t->note($why, $t->stepId);
            $t->save();
        }
        FbmMessage::active()->where('threadId', $t->id)->where('author', 'flow')->whereIn('status', ['queued', 'review'])
            ->update(['status' => 'cancelled', 'error' => 'Not sent: ' . mb_strtolower($why) . '.']);
    }

    public function threadAction(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $t = $this->findThread($request->input('id'));
        if (! $t) {
            return $this->fail('That chat was not found.', 404);
        }
        $now = FbMarketplace::now();
        $message = fn () => FbmMessage::active()->where('threadId', $t->id)->find((int) $request->input('messageId'));
        $action = (string) $request->input('action');
        switch ($action) {
            case 'reply':
                $text = trim((string) $request->input('text', ''));
                if ($text === '') {
                    return $this->fail('Type the message.');
                }
                if (mb_strlen($text) > FbmGraph::MAX_MESSAGE) {
                    return $this->fail('Keep it under ' . FbmGraph::MAX_MESSAGE . ' letters.');
                }
                if (! FbMarketplace::canOpen($t)) {
                    return $this->fail('DS AXIS cannot open this chat yet: it is found again at the next inbox read.');
                }
                $this->stopFlow($t, 'You answered');
                $t->unanswered = false;
                FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => 'out', 'body' => $text, 'fingerprint' => FbMarketplace::fingerprint('out', $text),
                    'status' => 'queued', 'author' => 'admin', 'dueAt' => $now, 'delete_status' => 'active']);
                $t->note('You wrote: "' . mb_substr($text, 0, 120) . '"');
                $t->save();
                $msg = 'It goes at the extension\'s next step (within a few minutes). The flow leaves this chat to you; "Back to the flow" gives it back.';
                break;
            case 'approve':
                $m = $message();
                if (! $m || $m->status !== 'review') {
                    return $this->fail('That message is not waiting for you any more.');
                }
                $text = trim((string) $request->input('text', $m->body));
                if ($text === '') {
                    return $this->fail('The message is empty.');
                }
                $m->forceFill(['body' => mb_substr($text, 0, FbmGraph::MAX_MESSAGE), 'fingerprint' => FbMarketplace::fingerprint('out', $text), 'status' => 'queued', 'dueAt' => $now])->save();
                $t->note('You approved: "' . mb_substr($text, 0, 120) . '"');
                $t->save();
                $msg = 'Approved: it goes at the extension\'s next step.';
                break;
            case 'cancel':
                $m = $message();
                if (! $m || ! in_array($m->status, ['queued', 'review'], true)) {
                    return $this->fail('That message is not waiting to go.');
                }
                $m->forceFill(['status' => 'cancelled', 'error' => 'Not sent: you cancelled it.'])->save();
                $msg = 'It will not be sent.';
                break;
            case 'retry':
                $m = $message();
                if (! $m || $m->status !== 'failed') {
                    return $this->fail('Only a message that failed can be sent again.');
                }
                $m->forceFill(['status' => 'queued', 'dueAt' => $now, 'tries' => 0, 'error' => null])->save();
                $msg = 'It is tried again at the extension\'s next step.';
                break;
            case 'handback':
                $t->forceFill(['status' => 'open', 'handoffReason' => null]);
                if ($t->runStatus === 'stopped' || $t->runStatus === 'done') {
                    $t->note('You gave the chat back: the flow answers the buyer\'s next message.');
                }
                $t->save();
                $msg = 'Given back: the flow answers the buyer\'s next message.';
                break;
            case 'start':
                $flow = FbmFlow::active()->forUser($uid)->where('isOn', true)->find((int) $request->input('flowId')) ?? FbMarketplace::flowFor($t);
                if (! $flow) {
                    return $this->fail('No reply flow is on for this chat. Switch one on in Reply flows.');
                }
                $this->stopFlow($t, 'Put into "' . $flow->name . '" by you');
                $t->forceFill(['status' => 'open', 'handoffReason' => null])->save();
                FbmEngine::start($t, $now, $flow);
                $msg = 'The chat is in "' . $flow->name . '" now.';
                break;
            case 'stop':
                $this->stopFlow($t, 'Taken out of the flow by you');
                $msg = 'Taken out of the flow. Messages it wrote that did not go yet will not be sent.';
                break;
            case 'ignore':
                $this->stopFlow($t, 'You set the chat to be ignored');
                $t->forceFill(['status' => 'ignored', 'unanswered' => false])->save();
                $msg = 'Ignored: no flow answers it, even when they write again.';
                break;
            case 'close':
                $t->forceFill(['status' => 'closed', 'handoffReason' => null, 'unanswered' => false])->save();
                $msg = 'Done. If they write again, it opens again and the flow answers.';
                break;
            case 'reopen':
                $t->forceFill(['status' => 'open'])->save();
                $msg = 'Open again.';
                break;
            case 'read':
                if (! FbMarketplace::canOpen($t)) {
                    return $this->fail('DS AXIS cannot open this chat yet: it is found again at the next inbox read.');
                }
                // (one from before that was never read is still read quietly: what was written before is not answered)
                $t->forceFill(['needsRead' => true, 'readTries' => 0, 'importRead' => $t->importedAt !== null && $t->readAt === null])->save();
                $msg = 'The chat is read again at the extension\'s next step.';
                break;
            case 'listing':
                $lid = (int) $request->input('listingId', 0);
                if ($lid > 0 && ! FbmListing::active()->forUser($uid)->whereKey($lid)->exists()) {
                    return $this->fail('That listing was not found.');
                }
                $t->forceFill(['listingId' => $lid ?: null])->save();
                $msg = $lid ? 'The chat is about that listing now: the AI answers from it.' : 'No listing for this chat.';
                break;
            case 'label':
                $t->forceFill(['label' => mb_substr(trim((string) $request->input('label', '')), 0, 60) ?: null])->save();
                $msg = 'Label saved.';
                break;
            default:
                return $this->fail('What should happen to the chat?');
        }
        FbMarketplace::forgetCount($uid);

        return $this->ok($this->threadData($t->fresh()), $msg);
    }

    /**
     * Inbox > Not answered > "Let a flow answer them": the chats from before whose last message
     * is the buyer's go into a flow (the chosen one, else each chat's own), a couple of minutes
     * apart, so the answers go out one by one like the others.
     */
    public function threadsStart(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $flow = (int) $request->input('flowId', 0) > 0 ? FbmFlow::active()->forUser($uid)->where('isOn', true)->find((int) $request->input('flowId')) : null;
        if ((int) $request->input('flowId', 0) > 0 && ! $flow) {
            return $this->fail('That reply flow is not on.');
        }
        if (! $flow && ! FbmFlow::active()->forUser($uid)->where('isOn', true)->exists()) {
            return $this->fail('No reply flow is on. Switch one on in Reply flows first.');
        }
        $now = FbMarketplace::now();
        $started = 0;
        $none = 0;
        $threads = FbmThread::active()->forUser($uid)->where('unanswered', true)->where('status', 'open')
            ->where(fn ($q) => $q->whereNull('runStatus')->orWhereNotIn('runStatus', ['active', 'waiting']))
            ->orderByDesc('lastMessageAt')->orderByDesc('id')->limit(100)->get();
        foreach ($threads as $t) {
            if (FbmEngine::start($t, $now, $flow, false)) {
                $t->forceFill(['nextAt' => $now->copy()->addMinutes(2 * $started)])->save();
                $started++;
            } else {
                $none++;
            }
        }
        FbMarketplace::forgetCount($uid);
        if ($started) {
            FbMarketplace::log($uid, 'flow', $started . ' chat(s) from before went into ' . ($flow ? '"' . $flow->name . '"' : 'their reply flows') . ' (you asked).');
        }

        return $this->ok(['started' => $started, 'none' => $none], $started
            ? $started . ' chat(s) went into ' . ($flow ? '"' . $flow->name . '"' : 'their flows') . ': they are answered one by one over the next ' . max(2, 2 * $started) . ' minutes or so'
                . ($none ? '; ' . $none . ' had no flow that takes them' : '') . '.'
            : 'No flow that is on takes these chats.');
    }

    // ==================== flows ====================

    private function findFlow($id): ?FbmFlow
    {
        return FbmFlow::active()->forUser($this->uid())->find((int) $id);
    }

    private function listingsContext(int $uid): array
    {
        return FbmListing::active()->forUser($uid)->whereNotIn('status', ['removed'])->orderByDesc('id')->limit(300)->get(['id', 'title', 'status'])
            ->map(fn ($l) => ['value' => $l->id, 'label' => $l->title . ($l->status === 'listed' ? '' : ' (' . mb_strtolower(FbmListing::STATUSES[$l->status] ?? $l->status) . ')')])->values()->all();
    }

    public function flowsData()
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $flows = FbmFlow::active()->forUser($uid)->orderByDesc('isOn')->orderByDesc('isDefault')->orderBy('name')->get();
        $ids = $flows->pluck('id')->all();
        $runs = FbmThread::active()->whereIn('flowId', $ids)->selectRaw('flowId, runStatus, COUNT(*) n')->groupBy('flowId', 'runStatus')->get()->groupBy('flowId');
        $sent = [];
        foreach ($ids as $fid) {
            $sent[$fid] = FbmMessage::active()->where('author', 'flow')->where('status', 'sent')->whereIn('threadId', FbmThread::where('flowId', $fid)->select('id'))->count();
        }
        $handed = FbmThread::active()->whereIn('flowId', $ids)->where('outcome', 'Handed to you')->selectRaw('flowId, COUNT(*) n')->groupBy('flowId')->pluck('n', 'flowId');

        return $this->ok(['flows' => $flows->map(function (FbmFlow $f) use ($runs, $sent, $handed) {
            $by = collect($runs[$f->id] ?? [])->pluck('n', 'runStatus');
            $g = FbmGraph::from($f->graph)->validate();

            return [
                'id' => $f->id, 'name' => $f->name, 'on' => (bool) $f->isOn, 'default' => (bool) $f->isDefault,
                'active' => (int) ($by['active'] ?? 0) + (int) ($by['waiting'] ?? 0), 'done' => (int) ($by['done'] ?? 0) + (int) ($by['stopped'] ?? 0),
                'sent' => (int) ($sent[$f->id] ?? 0), 'handed' => (int) ($handed[$f->id] ?? 0), 'ai' => $g->usesAi(),
                'scope' => $this->scopeText((array) ($g->start()['data'] ?? [])),
                'problem' => $g->firstError(), 'url' => route('fb-marketplace.flow', ['id' => $f->id]),
            ];
        })->values()]);
    }

    private function scopeText(array $d): string
    {
        $what = ($d['scope'] ?? 'all') === 'listings' ? count((array) ($d['listingIds'] ?? [])) . ' listing(s)' : 'Every listing';

        return $what . (! empty($d['others']) ? ' + items listed on Facebook itself' : '');
    }

    public function flowCreate(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $t = FbmTemplates::all()[(string) $request->input('template', '')] ?? null;
        $graph = $t ? $t['graph'] : ['version' => 1, 'steps' => [['id' => 's1', 'kind' => 'start', 'data' => ['scope' => 'all', 'listingIds' => [], 'others' => true]]]];
        $name = trim((string) $request->input('name', '')) ?: ($t['name'] ?? 'New reply flow');
        $first = ! FbmFlow::active()->forUser($uid)->exists();
        $flow = FbmFlow::create(['usersId' => $uid, 'name' => mb_substr($name, 0, 160), 'graph' => FbmGraph::from($graph)->toJson(), 'isOn' => false,
            'isDefault' => $first, 'delete_status' => 'active']);

        return $this->ok(['url' => route('fb-marketplace.flow', ['id' => $flow->id])], 'Flow made. It is off until you switch it on.');
    }

    private function stats(FbmFlow $flow, FbmGraph $g): array
    {
        $at = FbmThread::active()->where('flowId', $flow->id)->whereIn('runStatus', ['active', 'waiting'])->selectRaw('stepId, COUNT(*) n')->groupBy('stepId')->pluck('n', 'stepId');
        $sent = FbmMessage::active()->where('author', 'flow')->whereIn('threadId', FbmThread::where('flowId', $flow->id)->select('id'))
            ->selectRaw("stepId, SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) sent, SUM(CASE WHEN status = 'review' THEN 1 ELSE 0 END) review, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) failed")
            ->groupBy('stepId')->get()->keyBy('stepId');
        $nodes = [];
        foreach ($g->nodes() as $id => $n) {
            $parts = [];
            if ($n['kind'] === 'start') {
                $parts[] = FbmThread::active()->where('flowId', $flow->id)->count() . ' chat(s) went in';
            }
            if (in_array($n['kind'], FbmGraph::sending(), true) && ($row = $sent[$id] ?? null)) {
                $parts[] = (int) $row->sent . ' sent';
                if ((int) $row->review > 0) {
                    $parts[] = (int) $row->review . ' for you to approve';
                }
                if ((int) $row->failed > 0) {
                    $parts[] = (int) $row->failed . ' failed';
                }
            }
            if (($here = (int) ($at[$id] ?? 0)) > 0) {
                $parts[] = $here . ' here';
            }
            if ($parts) {
                $nodes[$id] = ['text' => implode(' · ', $parts)];
            }
        }

        return ['nodes' => $nodes];
    }

    private function context(int $uid): array
    {
        return [
            'listings' => $this->listingsContext($uid),
            'ai' => FbmAi::available(),
            'tokens' => [
                ['label' => 'Buyer\'s first name', 'token' => '{buyer_first_name|po}'],
                ['label' => 'Buyer\'s name', 'token' => '{buyer_name}'],
                ['label' => 'Item', 'token' => '{title|item}'],
                ['label' => 'Price', 'token' => '{price}'],
                ['label' => 'Where', 'token' => '{location}'],
                ['label' => 'Listing link', 'token' => '{link}'],
            ],
        ];
    }

    public function flowGet(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->query('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $g = FbmGraph::from($flow->graph)->validate();

        return $this->ok([
            'flow' => ['id' => $flow->id, 'name' => $flow->name, 'on' => (bool) $flow->isOn, 'default' => (bool) $flow->isDefault],
            'graph' => $g->toArray(), 'errors' => $g->errors(), 'warnings' => $g->warnings(),
            'stats' => $this->stats($flow, $g), 'context' => $this->context($this->uid()),
            'setup' => ['ai' => FbmAi::available(), 'enabled' => FbMarketplace::settings($this->uid())['enabled']],
        ]);
    }

    public function flowCheck(Request $request)
    {
        $g = FbmGraph::from((string) $request->input('graph'))->validate();

        return $this->ok(['errors' => $g->errors(), 'warnings' => $g->warnings()]);
    }

    public function flowSave(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $v = Validator::make($request->all(), ['name' => 'required|string|max:160', 'graph' => 'required|string|max:2000000'], ['name.required' => 'Give the flow a name.']);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $g = FbmGraph::from((string) $request->input('graph'))->validate();
        $ids = array_keys($g->nodes());
        $lost = FbmThread::active()->where('flowId', $flow->id)->whereIn('runStatus', ['active', 'waiting'])->whereNotIn('stepId', $ids ?: ['-'])->count();
        if ($lost > 0 && ! $request->boolean('confirm')) {
            return $this->fail($lost . ' chat' . ($lost === 1 ? ' is' : 's are') . ' at steps you took out: if you save, the flow ends there for ' . ($lost === 1 ? 'it' : 'them') . '.', 409, ['needsConfirm' => true]);
        }
        $flow->name = trim((string) $request->input('name'));
        $flow->graph = $g->toJson();
        $wasOn = $flow->isOn;
        if ($flow->isOn && ! $g->isValid()) {
            $flow->isOn = false;
        }
        $flow->save();

        return $this->ok([
            'flow' => ['id' => $flow->id, 'name' => $flow->name, 'on' => (bool) $flow->isOn, 'default' => (bool) $flow->isDefault],
            'graph' => $g->toArray(), 'errors' => $g->errors(), 'warnings' => $g->warnings(), 'stats' => $this->stats($flow, $g),
        ], $g->isValid() ? 'Saved.' : 'Saved, with problems to fix before it can be switched on' . ($wasOn ? ' (it was switched off)' : '') . '.');
    }

    public function flowSwitch(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $on = $request->boolean('on');
        if ($on) {
            $g = FbmGraph::from($flow->graph)->validate();
            if (! $g->isValid()) {
                return $this->fail('Fix this first: ' . $g->firstError());
            }
            if ($g->usesAi() && ! FbmAi::available()) {
                return $this->fail('The AI answers or decides in this flow, and no AI key is set. Add one in Studio > Settings, or use written messages only.');
            }
        }
        $flow->isOn = $on;
        $flow->save();
        $enabled = FbMarketplace::settings($this->uid())['enabled'];

        return $this->ok(['on' => $on], $on
            ? ($enabled ? 'On: buyers who write are answered by this flow.' : 'On. The Marketplace manager itself is off: switch it on in Overview so the inbox is read.')
            : 'Off: no new chat goes in; chats in it wait where they are.');
    }

    public function flowDefault(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        FbmFlow::active()->forUser($this->uid())->where('id', '!=', $flow->id)->update(['isDefault' => false]);
        $flow->isDefault = true;
        $flow->save();

        return $this->ok(null, '"' . $flow->name . '" answers first the chats whose listing has no flow of its own.');
    }

    public function flowCopy(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $new = $flow->replicate(['isOn', 'isDefault']);
        $new->name = mb_substr('Copy of ' . $flow->name, 0, 160);
        $new->isOn = false;
        $new->isDefault = false;
        $new->save();

        return $this->ok(['url' => route('fb-marketplace.flow', ['id' => $new->id])], 'Copied.');
    }

    public function flowDelete(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $flow->update(['delete_status' => 'deleted', 'isOn' => false, 'isDefault' => false]);
        foreach (FbmThread::active()->where('flowId', $flow->id)->whereIn('runStatus', ['active', 'waiting'])->get() as $t) {
            $this->stopFlow($t, 'The flow was deleted');
        }
        FbmListing::active()->forUser($this->uid())->where('flowId', $flow->id)->update(['flowId' => null]);

        return $this->ok(null, 'Deleted.');
    }

    /** An AI step tried on a buyer's message: the reply it would write, or the path it would pick. */
    public function flowTry(Request $request)
    {
        if (! FbmAi::available()) {
            return $this->fail('No AI key is set yet (Studio > Settings).');
        }
        $uid = $this->uid();
        $said = trim(mb_substr((string) $request->input('text', ''), 0, 1000));
        if ($said === '') {
            return $this->fail('Type what a buyer writes, e.g. "Available pa po? Last price?"');
        }
        $kind = (string) $request->input('kind');
        $data = (array) json_decode((string) $request->input('step', '{}'), true);
        $node = FbmGraph::from(['steps' => [['id' => 's1', 'kind' => 'start', 'data' => []], ['id' => 's2', 'kind' => $kind, 'data' => $data]]])->node('s2');
        if (! $node || ! in_array($kind, ['reply', 'decide'], true)) {
            return $this->fail('Only an AI step can be tried.');
        }
        $l = FbmListing::active()->forUser($uid)->find((int) $request->input('listingId', 0))
            ?? FbmListing::active()->forUser($uid)->whereIn('status', ['listed', 'draft', 'queued'])->orderByDesc('id')->first();
        $t = new FbmThread(['usersId' => $uid, 'buyerName' => 'Maria Santos', 'listingTitle' => $l ? $l->title : 'the item']);
        $messages = [['direction' => 'in', 'body' => $said]];
        try {
            if ($kind === 'reply') {
                $r = FbmAi::reply($t, $l, $messages, (string) $node['data']['instruction'], FbMarketplace::settings($uid));

                return $this->ok(['text' => $r['text'], 'unsure' => $r['unsure'], 'why' => $r['why'], 'listing' => $l ? $l->title : null],
                    ($r['unsure'] ? 'The AI was not sure (the chat would be handed to you, with this holding reply for you to approve): ' : 'The AI would answer: ') . $r['text']
                    . ($l ? ' (about "' . $l->title . '")' : ''));
            }
            $pick = FbmAi::decide($t, $l, $messages, (array) $node['data']['branches'], (string) $node['data']['instruction']);
            $labels = FbmGraph::branchDefs('decide', (array) $node['data']);

            return $this->ok(['key' => $pick['key'], 'why' => $pick['why']], 'The AI would pick "' . ($labels[$pick['key']] ?? $pick['key']) . '"' . ($pick['why'] !== '' ? ': ' . $pick['why'] : '.'));
        } catch (\Throwable $e) {
            return $this->fail('The AI could not answer: ' . $e->getMessage());
        }
    }

    // ==================== settings ====================

    public function settingsSave(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $v = Validator::make($request->all(), [
            'dayStart' => 'required|integer|min:0|max:23',
            'dayEnd' => 'required|integer|min:1|max:24',
            'inboxEvery' => 'required|integer|min:3|max:240',
            'replyMin' => 'required|integer|min:0|max:120',
            'replyMax' => 'required|integer|min:0|max:240',
            'repliesPerDay' => 'required|integer|min:1|max:500',
            'listingsPerDay' => 'required|integer|min:1|max:50',
            'listingGap' => 'required|integer|min:5|max:600',
            'publish' => 'required|in:auto,review',
            'location' => 'nullable|string|max:120',
            'about' => 'nullable|string|max:4000',
        ], [
            'inboxEvery.min' => 'Read the inbox at most every 3 minutes.',
            'listingGap.min' => 'Keep at least 5 minutes between two listings.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        if ((int) $request->input('dayEnd') <= (int) $request->input('dayStart')) {
            return $this->fail('The hours end before they start.');
        }
        if ((int) $request->input('replyMax') < (int) $request->input('replyMin')) {
            return $this->fail('The longest wait before a reply is shorter than the shortest.');
        }
        $s = FbMarketplace::saveSettings($this->uid(), [
            'dayStart' => (int) $request->input('dayStart'), 'dayEnd' => (int) $request->input('dayEnd'), 'inboxEvery' => (int) $request->input('inboxEvery'),
            'replyMin' => (int) $request->input('replyMin'), 'replyMax' => (int) $request->input('replyMax'), 'repliesPerDay' => (int) $request->input('repliesPerDay'),
            'listingsPerDay' => (int) $request->input('listingsPerDay'), 'listingGap' => (int) $request->input('listingGap'), 'publish' => (string) $request->input('publish'),
            'location' => trim((string) $request->input('location', '')), 'about' => trim((string) $request->input('about', '')),
        ]);

        return $this->ok(['settings' => $s], 'Settings saved.');
    }
}
