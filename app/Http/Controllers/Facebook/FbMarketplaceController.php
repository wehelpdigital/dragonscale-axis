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
use App\Services\FbMarketplace\FbmScan;
use App\Services\FbMarketplace\FbmTemplates;
use App\Services\FbMarketplace\FbmUpkeep;
use App\Services\FbMarketplace\FbmWaiting;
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
 *
 * 2026-12-24 (the user's list): a reply flow is one listing's own (made, copied to other listings, a flow on no listing
 * given one: flowCreate, flowCopy, flowAttach; no default flow any more); a listing can be set as not needed (hidden,
 * never read again, no flow); its inventory (stock, sold, "Keep Facebook in step"); its chats can wait out of the Inbox
 * while its flow works them (inboxAfterFlow: Inbox > "Show them"); the buyer's Marketplace profile on the chat; the
 * Overview redrawn; Settings > Automatic upkeep (renew, buyer profiles, the AI's check of Facebook's pages: upkeep).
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
        foreach (['index', 'data', 'switch', 'import', 'listings', 'listings-data', 'listing-save', 'listing-action', 'listing-write', 'inbox', 'inbox-data', 'inbox-check', 'waiting',
            'thread', 'thread-action', 'threads-start', 'threads-archive', 'flows', 'flows-data', 'flow-create', 'flow', 'flow-get', 'flow-check', 'flow-save', 'flow-switch',
            'flow-copy', 'flow-attach', 'flow-delete', 'flow-try', 'flow-photo', 'settings', 'settings-save', 'upkeep'] as $r) {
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
            'location' => FbMarketplace::settings($this->uid())['location'], 'ai' => FbmAi::available(), 'maxPhotos' => self::MAX_PHOTOS,
        ] : []);
    }

    public function inbox()
    {
        return $this->page('inbox', 'inbox', FbMarketplace::installed() ? [
            'listings' => FbmListing::active()->forUser($this->uid())->needed()->whereIn('status', ['listed', 'sold', 'needs_you'])->orderByDesc('id')->limit(300)->get(['id', 'title']),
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
        $listing = $flow->listingId ? FbmListing::active()->forUser($this->uid())->find($flow->listingId) : null;

        return $this->page('flow', 'flows', ['flow' => $flow, 'listing' => $listing,
            'others' => FbmListing::active()->forUser($this->uid())->needed()->whereNotIn('status', ['removed'])->where('id', '!=', (int) $flow->listingId)
                ->orderBy('title')->limit(300)->get(['id', 'title'])]);
    }

    public function settings()
    {
        return $this->page('settings', 'settings', FbMarketplace::installed() ? ['settings' => FbMarketplace::settings($this->uid()), 'ai' => FbmAi::available(),
            'upkeep' => $this->upkeepState($this->uid())] : []);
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
        // (2026-12-24) never what is set as not needed
        $needed = fn () => FbmListing::active()->forUser($uid)->needed();
        $chats = fn () => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false);

        return [
            'enabled' => $c['enabled'],
            'hours' => $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00',
            'inHours' => FbMarketplace::inHours($c, $now),
            'paused' => $row->pausedUntil && $row->pausedUntil->gt($now) ? ['until' => $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A'), 'why' => $row->pauseReason] : null,
            'ai' => FbmAi::available(),
            'flowsOn' => FbmFlow::active()->forUser($uid)->where('isOn', true)->whereNotNull('listingId')->count(),
            'extension' => [
                'connected' => (bool) ($ss && $ss->agentTokenHash),
                'version' => $version ?: null,
                'needs' => FbMarketplace::MIN_AGENT,
                'can' => $ss ? FbMarketplace::agentCan($ss) : false,
                // (2026-12-24) renewing, marking sold / available, buyer profiles and the AI's check of the pages need this one
                'new' => FbmUpkeep::agentNew($ss), 'newVersion' => FbmUpkeep::NEW_AGENT,
                // (2026-12-24) new unread chats and no notifications in the inbox need this one
                'inbox' => FbMarketplace::agentInbox($ss), 'inboxVersion' => FbMarketplace::INBOX_AGENT,
                'seen' => $ss && $ss->agentSeenAt ? $ss->agentSeenAt->diffForHumans() : null,
                'seenRecently' => $ss && $ss->agentSeenAt && $ss->agentSeenAt->gt($now->copy()->subMinutes(10)),
                'state' => $ss ? $ss->agentState : null,
                'message' => $ss ? $ss->agentMessage : null,
            ],
            'inboxReadAt' => $row->inboxReadAt ? $row->inboxReadAt->diffForHumans() : null,
            // what is on Facebook already, brought in (FbmImport)
            'import' => FbmImport::state($uid, $ss),
            'numbers' => [
                'listed' => $needed()->where('status', 'listed')->count(),
                'waiting' => $needed()->whereIn('status', ['queued', 'posting'])->count(),
                'sold' => $needed()->where('status', 'sold')->count(),
                // (2026-12-24) listed with one or none left, listed with no reply flow switched on, set as not needed
                'lowStock' => $needed()->where('status', 'listed')->whereNotNull('stock')->whereRaw('stock <= soldCount + 1')->count(),
                'noFlow' => $needed()->where('status', 'listed')->whereNotIn('id', FbmFlow::active()->forUser($uid)->where('isOn', true)->whereNotNull('listingId')->select('listingId'))->count(),
                'notNeeded' => FbmListing::active()->forUser($uid)->where('notNeeded', true)->count(),
                'chats' => $chats()->count(),
                'needsYou' => $chats()->where('status', 'needs_you')->count(),
                'review' => FbmMessage::active()->forUser($uid)->where('status', 'review')->whereIn('threadId', $chats()->select('id'))->count(),
                'inFlows' => $chats()->whereIn('runStatus', ['active', 'waiting'])->count(),
                'held' => FbMarketplace::heldOnly($chats(), $uid)->count(),
                'sentToday' => FbmMessage::active()->forUser($uid)->where('status', 'sent')->whereIn('author', ['flow', 'admin'])->where('sentAt', '>=', $day)->count(),
                'buyersToday' => FbmMessage::active()->forUser($uid)->where('direction', 'in')->where('created_at', '>=', $day)->whereIn('threadId', $chats()->select('id'))
                    ->distinct('threadId')->count('threadId'),
                'repliesPerDay' => $c['repliesPerDay'],
            ],
            'jobs' => $this->jobs($uid, $c, $row, $ss, $now),
        ];
    }

    /** (2026-12-24) Overview > "Coming up": what runs by itself next, and when. */
    private function jobs(int $uid, array $c, $row, ?StudioShareSetting $ss, Carbon $now): array
    {
        $v = (array) $row->values;
        $when = function ($at) use ($now) {
            if (! $at) {
                return null;
            }
            $at = $at instanceof Carbon ? $at->copy() : Carbon::parse($at, 'Asia/Manila');
            $at->timezone('Asia/Manila');

            return ['at' => $at->format($at->isSameDay($now) ? 'g:i A' : 'M j, g:i A'), 'due' => $at->lte($now)];
        };
        // (the inbox and Your listings are read only inside the hours: a time after they close is when they open again)
        $open = fn (Carbon $at) => FbMarketplace::nextOpen($c, $at);
        $on = $c['enabled'];
        $new = FbmUpkeep::agentNew($ss);
        $off = 'Off (the manager is off)';
        $jobs = [];
        $next = FbmMessage::active()->forUser($uid)->where('status', 'queued')->min('dueAt');
        $jobs[] = ['key' => 'reply', 'icon' => 'bx-send', 'label' => 'Next reply to a buyer', 'when' => $next ? $when(Carbon::parse($next)) : null,
            'note' => $next ? 'A few minutes after they wrote, like a person' : 'Nothing waiting to go'];
        $jobs[] = ['key' => 'inbox', 'icon' => 'bx-envelope', 'label' => 'Inbox read', 'when' => $on ? ($row->inboxReadAt ? $when($open($row->inboxReadAt->copy()->addMinutes($c['inboxEvery']))) : ['at' => 'At the next step', 'due' => true]) : null,
            'note' => $on ? 'Every ' . $c['inboxEvery'] . ' minutes, ' . $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00' : $off];
        $jobs[] = ['key' => 'listings', 'icon' => 'bx-store', 'label' => 'Your listings checked', 'when' => $on ? ($row->listingsReadAt ? $when($open($row->listingsReadAt->copy()->addHours(FbmImport::SYNC_HOURS))) : ['at' => 'At the next step', 'due' => true]) : null,
            'note' => $on ? 'Once a day: sold, expired, prices' : $off];
        $jobs[] = ['key' => 'renew', 'icon' => 'bx-revision', 'label' => 'Expired listings renewed', 'when' => $on && $c['renew'] && $new ? $when($v['nextRenewAt'] ?? null) : null,
            'note' => ! $c['renew'] ? 'Off (Settings)' : (! $on ? $off : (! $new ? 'Needs the Sharer extension ' . FbmUpkeep::NEW_AGENT : 'About every ' . $c['renewDays'] . ' day(s), at a random time'))];
        $jobs[] = ['key' => 'scan', 'icon' => 'bx-scan', 'label' => 'The AI checks Facebook\'s pages', 'when' => $on && $c['scan'] && $new ? $when($v['nextScanAt'] ?? null) : null,
            'note' => ! $c['scan'] ? 'Off (Settings)' : (! $on ? $off : (! $new ? 'Needs the Sharer extension ' . FbmUpkeep::NEW_AGENT : 'About every ' . $c['scanDays'] . ' days, sooner when reads go wrong'))];
        $buyers = FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->whereNotNull('buyerProfileUrl')->whereNull('buyerInfoAt')->where('buyerTries', '<', FbmUpkeep::BUYER_TRIES)->count();
        $jobs[] = ['key' => 'buyers', 'icon' => 'bx-user-check', 'label' => 'Buyer profiles read', 'when' => $on && $c['buyerProfiles'] && $new && $buyers ? ['at' => $buyers . ' waiting', 'due' => false] : null,
            'note' => ! $c['buyerProfiles'] ? 'Off (Settings)' : (! $on ? $off : (! $new ? 'Needs the Sharer extension ' . FbmUpkeep::NEW_AGENT : ($buyers ? 'A few an hour' : 'None waiting')))];

        return $jobs;
    }

    public function data()
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet (php artisan migrate).', 503);
        }
        $uid = $this->uid();
        $chats = fn () => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false);
        $needs = $chats()->where('status', 'needs_you')->orderByDesc('lastMessageAt')->limit(8)->get();
        // (2026-12-24) the Overview's "Your listings": the ones you sell, with what is left, their chats and their flow
        $listings = FbmListing::active()->forUser($uid)->needed()->whereIn('status', ['listed', 'needs_you', 'queued', 'posting', 'failed', 'sold'])
            ->orderByRaw("CASE status WHEN 'needs_you' THEN 0 WHEN 'failed' THEN 1 WHEN 'listed' THEN 2 WHEN 'posting' THEN 3 WHEN 'queued' THEN 4 ELSE 5 END")
            ->orderByDesc('id')->limit(10)->get();
        $flows = FbmFlow::active()->forUser($uid)->whereIn('listingId', $listings->pluck('id'))->orderBy('id')->get()->keyBy('listingId');
        $chatN = $chats()->whereIn('listingId', $listings->pluck('id'))->selectRaw('listingId, COUNT(*) n')->groupBy('listingId')->pluck('n', 'listingId');

        return $this->ok([
            'status' => $this->status($uid),
            'listings' => $listings->map(fn ($l) => [
                'id' => $l->id, 'title' => $l->title, 'priceText' => $l->priceText(), 'status' => $l->status, 'statusText' => FbmListing::STATUSES[$l->status] ?? $l->status,
                'left' => $l->left(), 'stock' => $l->stock, 'chats' => (int) ($chatN[$l->id] ?? 0), 'expired' => (bool) $l->fbExpired,
                'cover' => count((array) $l->photos) ? FbMarketplace::photoUrl($l, 0) : (array_values((array) $l->photoUrls)[0] ?? null),
                'flow' => ($f = $flows[$l->id] ?? null) ? ['name' => $f->name, 'on' => (bool) $f->isOn, 'url' => route('fb-marketplace.flow', ['id' => $f->id])] : null,
            ])->values(),
            'needsYou' => $needs->map(fn ($t) => ['id' => $t->id, 'buyer' => $t->buyerName ?: 'A buyer', 'about' => $t->listingTitle, 'why' => $t->handoffReason,
                'at' => optional($t->lastMessageAt)->diffForHumans()])->values(),
            'review' => FbmMessage::active()->forUser($uid)->where('status', 'review')->whereIn('threadId', $chats()->select('id'))->orderBy('id')->limit(8)->get()->map(function ($m) {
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
        $noFlow = $on && ! FbmFlow::active()->forUser($uid)->where('isOn', true)->whereNotNull('listingId')->exists();

        return $this->ok(['status' => $this->status($uid)], $on
            ? ($noFlow ? 'On: the inbox is read, and the chats show here. No listing has a reply flow switched on yet, so nothing is answered (Reply flows).' : 'On: the inbox is read and each listing\'s reply flow answers its buyers.')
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

    /**
     * (2026-12-25, the user: "in the marketplace inbox can you have a button to recheck inbox manually") "Check the inbox now":
     * the extension reads the Marketplace inbox at its next step (about a minute), before its time, outside the hours and with
     * the manager off too; the chats with something new are read right after it.
     */
    public function inboxCheck()
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $now = FbMarketplace::now();
        $row = FbMarketplace::row($uid);
        if ($row->pausedUntil && $row->pausedUntil->gt($now)) {
            return $this->fail('The Marketplace manager is paused until ' . $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A')
                . ($row->pauseReason ? ': ' . $row->pauseReason : '.') . ' The inbox is read again after that.');
        }
        $going = $this->inboxCheckState($uid);
        if ($going['going']) {
            return $this->ok(['check' => $going], 'It is reading your inbox right now: the chats show here in a minute.');
        }
        if (in_array($row->importState, ['listings', 'inbox'], true)) {
            return $this->ok(['check' => $going], 'It is bringing in what is on Facebook already, which reads your whole inbox: the chats show here as it goes.');
        }
        FbMarketplace::checkInboxNow($uid, $now);
        $ss = StudioShareSetting::active()->forUser($uid)->first();
        $msg = 'At the extension\'s next step (about a minute) it reads your Marketplace inbox, then the chats with something new. Nothing is answered outside your hours.';
        if (! $ss || ! $ss->agentTokenHash) {
            $msg = 'Asked. It is read once the Sharer extension is connected: set it up in Studio > Settings.';
        } elseif (! FbMarketplace::agentCan($ss)) {
            $msg = 'Asked. It is read once the Sharer extension ' . FbMarketplace::MIN_AGENT . ' asks for work: download it again in Studio > Settings.';
        } elseif (! $ss->agentSeenAt || $ss->agentSeenAt->lt($now->copy()->subMinutes(10))) {
            $msg = 'Asked. The extension has not asked for work ' . ($ss->agentSeenAt ? 'since ' . $ss->agentSeenAt->diffForHumans() : 'yet')
                . ': open Chrome where it is installed, signed in to Facebook, and the inbox is read at its next step.';
        }

        return $this->ok(['check' => $this->inboxCheckState($uid)], $msg);
    }

    /** "Check the inbox now" on the Inbox page: when it was last read, a check asked for, a read going. */
    private function inboxCheckState(int $uid): array
    {
        $row = FbMarketplace::row($uid);
        $now = FbMarketplace::now();
        $step = ((array) $row->values)['inboxStepAt'] ?? null;
        $going = is_string($step) && Carbon::parse($step)->gte($now->copy()->subMinutes(FbMarketplace::STEP_MINUTES));

        return ['readAt' => $row->inboxReadAt ? $row->inboxReadAt->diffForHumans() : null,
            'readAtFull' => $row->inboxReadAt ? $row->inboxReadAt->copy()->timezone('Asia/Manila')->format('M j, g:i A') : null,
            'asked' => FbMarketplace::inboxAsked($row), 'going' => $going];
    }

    /**
     * (2026-12-25) The Marketplace chats waiting for your answer, for the top bar's icon on every page (asked for every
     * minute) and the sidebar: how many, the newest few, and how the Facebook inbox is read just now (FbmWaiting).
     */
    public function waiting(): JsonResponse
    {
        return $this->ok(FbmWaiting::summary($this->uid(), true));
    }

    // ==================== listings ====================

    /** @param array $flows listingId => FbmFlow (its own reply flow) */
    private function listingRow(FbmListing $l, array $flows): array
    {
        $photos = [];
        foreach (array_values((array) $l->photos) as $i => $p) {
            $photos[] = ['i' => $i, 'url' => FbMarketplace::photoUrl($l, $i), 'name' => (string) ($p['name'] ?? '')];
        }
        $chats = FbmThread::active()->where('listingId', $l->id)->count();
        $coming = array_values((array) $l->photoUrls);
        $f = $flows[$l->id] ?? null;

        return [
            'id' => $l->id, 'title' => $l->title, 'price' => (float) $l->price, 'priceText' => $l->priceText(), 'category' => $l->category,
            'condition' => $l->condition, 'conditionText' => FbmListing::CONDITIONS[$l->condition] ?? '', 'description' => (string) $l->description,
            'location' => (string) $l->location, 'aiNotes' => (string) $l->aiNotes,
            // (2026-12-24) its own reply flow, not needed, its chats out of the Inbox until its flow shows them, the inventory, renewing
            'flow' => $f ? ['id' => $f->id, 'name' => $f->name, 'on' => (bool) $f->isOn, 'url' => route('fb-marketplace.flow', ['id' => $f->id])] : null,
            'notNeeded' => (bool) $l->notNeeded, 'inboxAfterFlow' => (bool) $l->inboxAfterFlow,
            'stock' => $l->stock, 'soldCount' => (int) $l->soldCount, 'left' => $l->left(), 'fbSync' => (bool) $l->fbSync,
            'expired' => (bool) $l->fbExpired, 'renewed' => optional($l->renewedAt)->diffForHumans(), 'card' => $l->cardAction, 'cardError' => $l->cardError,
            'onFacebook' => FbmUpkeep::onFacebook($l),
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
        // (2026-12-24) set as not needed: only under "Not needed"
        if ($show === 'not_needed') {
            $q->where('notNeeded', true);
        } else {
            $q->needed();
        }
        if ($show === 'low') {
            $q->whereNotNull('stock')->whereRaw('stock <= soldCount + 1')->where('status', '!=', 'removed');
        } elseif ($show === 'selling') {
            $q->whereIn('status', ['draft', 'queued', 'posting', 'listed', 'needs_you', 'failed']);
        } elseif ($show === 'imported') {
            $q->whereNotNull('importedAt');
        } elseif (array_key_exists($show, FbmListing::STATUSES)) {
            $q->where('status', $show);
        }
        if (($s = trim((string) $request->query('q', ''))) !== '') {
            $q->where('title', 'like', '%' . $s . '%');
        }
        $flows = $this->flowsByListing($uid);
        $counts = FbmListing::active()->forUser($uid)->needed()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $counts['imported'] = FbmListing::active()->forUser($uid)->needed()->whereNotNull('importedAt')->count();
        $counts['not_needed'] = FbmListing::active()->forUser($uid)->where('notNeeded', true)->count();
        $counts['low'] = FbmListing::active()->forUser($uid)->needed()->whereNotNull('stock')->whereRaw('stock <= soldCount + 1')->where('status', '!=', 'removed')->count();

        return $this->ok([
            'listings' => $q->orderByRaw("CASE status WHEN 'needs_you' THEN 0 WHEN 'failed' THEN 1 WHEN 'posting' THEN 2 WHEN 'queued' THEN 3 WHEN 'draft' THEN 4 WHEN 'listed' THEN 5 ELSE 6 END")
                ->orderByDesc('id')->limit(300)->get()->map(fn ($l) => $this->listingRow($l, $flows))->values(),
            'counts' => $counts,
        ]);
    }

    /** listingId => its reply flow (the newest, when two). */
    private function flowsByListing(int $uid): array
    {
        return FbmFlow::active()->forUser($uid)->whereNotNull('listingId')->orderBy('id')->get()->keyBy('listingId')->all();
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
            // (2026-12-24) the inventory, Facebook kept in step with it, its chats in the Inbox only once its flow shows them
            'stock' => 'nullable|integer|min:0|max:1000000',
            'soldCount' => 'nullable|integer|min:0|max:1000000',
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
            'stock.integer' => 'How many you have is a whole number (or leave it empty when you do not count).',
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
        $before = $l->exists ? $l->left() : null;
        $stock = $request->filled('stock') ? (int) $request->input('stock') : null;
        $l->fill([
            'title' => trim((string) $request->input('title')),
            'price' => round((float) $request->input('price'), 2),
            'category' => $category ?: null,
            'condition' => $condition ?: null,
            'description' => trim((string) $request->input('description', '')),
            'location' => trim((string) $request->input('location', '')) ?: null,
            'aiNotes' => trim((string) $request->input('aiNotes', '')) ?: null,
            'photos' => $kept,
            'stock' => $stock,
            'soldCount' => $stock === null ? 0 : (int) $request->input('soldCount', $l->soldCount ?? 0),
            'fbSync' => $request->boolean('fbSync'),
            'inboxAfterFlow' => $request->boolean('inboxAfterFlow'),
        ]);
        $isNew = ! $l->exists;
        $l->save();
        // (2026-12-24) none left: sold (and on Facebook with "Keep Facebook in step"); stock again: on sale
        $moved = FbmUpkeep::stockMoved($l, $isNew ? null : $before, FbMarketplace::now());
        if ($request->boolean('queue')) {
            $r = $this->queue($l);
            if ($r !== null) {
                return $this->ok(['listing' => $this->listingRow($l, $this->flowsByListing($uid))], 'Saved, not sent to Facebook yet: ' . $r);
            }
        }
        $said = $l->status === 'queued' ? 'Saved: the extension lists it on Marketplace at its next step.'
            : (in_array($l->status, ['listed', 'sold'], true) ? 'Saved. (This changes what DS AXIS and the AI know; change the listing on Facebook too.)' : ($isNew ? 'Saved as a draft.' : 'Saved.'));

        return $this->ok(['listing' => $this->listingRow($l->fresh(), $this->flowsByListing($uid))], $moved ? $said . ' ' . $moved : $said);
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
        if ($l->stock !== null && $l->left() <= 0) {
            return 'none are left (Inventory): add stock first.';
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
                $fb = $l->fbSync && FbmUpkeep::onFacebook($l);
                if ($fb) {
                    $l->forceFill(['cardAction' => 'sold', 'cardTries' => 0, 'cardError' => null])->save();
                }
                FbMarketplace::log($uid, 'listing', '"' . $l->title . '" marked as sold.', null, (int) $l->id);
                $msg = 'Marked as sold. The AI now tells buyers it is sold.' . ($fb ? ' It is marked sold on Facebook at the extension\'s next step.' : ' (Mark it as sold on Facebook too.)');
                break;
            case 'unsold':
                if ($l->stock !== null && $l->left() <= 0) {
                    return $this->fail('None are left: add stock first (Edit > Inventory), then it goes back on sale by itself.');
                }
                $l->forceFill(['status' => $l->listedAt || $l->importedAt ? 'listed' : 'draft', 'soldAt' => null])->save();
                $fb = $l->fbSync && FbmUpkeep::onFacebook($l) && $l->status === 'listed';
                if ($fb) {
                    $l->forceFill(['cardAction' => 'available', 'cardTries' => 0, 'cardError' => null])->save();
                }
                $msg = 'Back on sale.' . ($fb ? ' It is marked available on Facebook at the extension\'s next step.' : '');
                break;
            // (2026-12-24) the inventory: one more sold (or one taken back)
            case 'soldone':
            case 'soldback':
                if ($l->stock === null) {
                    return $this->fail('Set how many you have first (Edit > Inventory).');
                }
                if ($action === 'soldone' && $l->left() <= 0) {
                    return $this->fail('None are left to sell.');
                }
                if ($action === 'soldback' && (int) $l->soldCount <= 0) {
                    return $this->fail('None were sold yet.');
                }
                $msg = FbmUpkeep::sold($l, $action === 'soldone' ? 1 : -1, $now);
                break;
            // (2026-12-24) hidden from the manager, never read again from Facebook, no flow answers its chats; and back
            case 'notneeded':
            case 'needed':
                if ($l->status === 'posting') {
                    return $this->fail('The extension is listing it right now: wait a few minutes.');
                }
                $msg = FbmUpkeep::setNeeded($l, $action === 'needed', $now);
                break;
            // (2026-12-24) Renew on Facebook, when Facebook offers it on the card
            case 'renew':
                if (! FbmUpkeep::onFacebook($l) || ! in_array($l->status, ['listed', 'needs_you'], true)) {
                    return $this->fail('Only a listing that is on Facebook can be renewed.');
                }
                $l->forceFill(['cardAction' => 'renew', 'cardTries' => 0, 'cardError' => null, 'cardStepAt' => null])->save();
                $msg = 'At the extension\'s next step it looks for Facebook\'s Renew on its card and presses it (only when Facebook offers it).';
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
                // (2026-12-24) its own reply flow goes with it
                foreach (FbmFlow::active()->forUser($uid)->where('listingId', $l->id)->get() as $f) {
                    $this->deleteFlow($f, 'Its listing was deleted');
                }
                FbmThread::active()->where('listingId', $l->id)->update(['listingId' => null]);
                $msg = 'Deleted here. (A listing on Facebook stays there until you delete it on Facebook.)';
                break;
            default:
                return $this->fail('What should happen to it?');
        }
        FbMarketplace::forgetCount($uid);

        return $this->ok($action === 'delete' ? null : ['listing' => $this->listingRow($l->fresh(), $this->flowsByListing($uid))], $msg);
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

    /**
     * A listing's photo, a reply's (2026-12-24: m) or one added to a flow's step (p, a path DS AXIS stored), for the
     * extension and this admin's pages (a signed address, no sign-in).
     */
    public function photo(Request $request)
    {
        abort_unless(FbMarketplace::installed(), 404);
        if ($request->filled('p')) {
            $path = (string) $request->query('p');
            abort_unless(FbMarketplace::isPhotoPath($path), 404);
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            return StudioStorage::serve($request, $path, $ext === 'png' ? 'image/png' : ($ext === 'webp' ? 'image/webp' : 'image/jpeg'));
        }
        if ($request->filled('m')) {
            $m = FbmMessage::active()->find((int) $request->query('m'));
            $p = $m ? (array_values((array) ($m->photos ?? []))[(int) $request->query('i')] ?? null) : null;
            // (a listing's photo is the same file: it is the owner's, as every photo of the reply)
            abort_unless(is_array($p) && ! empty($p['path']) && str_starts_with((string) $p['path'], 'studio/' . $m->usersId . '/'), 404);

            return StudioStorage::serve($request, (string) $p['path'], (string) ($p['mime'] ?? 'image/jpeg'));
        }
        $l = FbmListing::active()->find((int) $request->query('l'));
        $p = $l ? (array_values((array) $l->photos)[(int) $request->query('i')] ?? null) : null;
        abort_unless($p && ! empty($p['path']), 404);

        return StudioStorage::serve($request, (string) $p['path'], (string) ($p['mime'] ?? 'image/jpeg'));
    }

    /** (2026-12-24) A photo added to a flow's "Send a message" or "AI reply" step: stored, its path and a link to show it. */
    public function flowPhoto(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $v = Validator::make($request->all(), ['photo' => 'required|file|mimes:jpg,jpeg,png,webp|max:10240'], [
            'photo.required' => 'Pick a photo.',
            'photo.mimes' => 'Photos must be JPG, PNG or WEBP.',
            'photo.max' => 'A photo may be at most 10 MB.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        try {
            $p = FbMarketplace::storePhoto($this->uid(), $request->file('photo'));
        } catch (\Throwable $e) {
            report($e);

            return $this->fail('The photo could not be saved: ' . $e->getMessage(), 500);
        }

        return $this->ok($p + ['url' => FbMarketplace::pathPhotoUrl($p['path'])], 'Photo added. Save the flow to keep it.');
    }

    // ==================== inbox ====================

    public function inboxData(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        // (2026-12-24) never a chat about a listing set as not needed; the ones a flow keeps out of the Inbox for now only under "Show them" (held)
        $held = $request->boolean('held');
        $base = fn () => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false);
        $shown = fn () => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid);
        $show = (string) $request->query('show', 'open');
        // (2026-12-25) the archived chats are only under "Archived"
        $archived = fn () => FbMarketplace::archivedOnly(FbmThread::active()->forUser($uid), $uid);
        $q = $held ? FbMarketplace::heldOnly($base(), $uid) : ($show === 'archived' ? $archived() : $shown());
        match ($show) {
            'needs_you' => $q->where('status', 'needs_you'),
            'review' => $q->whereIn('id', FbmMessage::active()->forUser($uid)->where('status', 'review')->select('threadId')),
            'in_flow' => $q->whereIn('runStatus', ['active', 'waiting']),
            // chats from before the manager whose last message is the buyer's (FbmImport)
            'unanswered' => $q->where('unanswered', true)->where('status', 'open'),
            'ignored' => $q->where('status', 'ignored'),
            'archived' => null,
            'closed' => $q->where('status', 'closed'),
            'all' => null,
            default => $held ? null : $q->whereIn('status', ['open', 'needs_you']),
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
        // (2026-12-25) the chats waiting for your answer: the number in the top bar and the sidebar (FbmWaiting)
        if ($request->boolean('waiting')) {
            $q->whereIn('id', FbmWaiting::query($uid)->select('id'));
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
            ->get(['id', 'threadId', 'direction', 'body', 'photos'])->keyBy('threadId');
        $review = FbmMessage::active()->whereIn('threadId', $ids)->where('status', 'review')->selectRaw('threadId, COUNT(*) n')->groupBy('threadId')->pluck('n', 'threadId');
        $queued = FbmMessage::active()->whereIn('threadId', $ids)->whereIn('status', ['queued', 'sending'])->selectRaw('threadId, COUNT(*) n')->groupBy('threadId')->pluck('n', 'threadId');
        $flows = FbmFlow::active()->forUser($uid)->get(['id', 'name', 'graph'])->keyBy('id');
        $graphs = [];
        $waiting = FbmWaiting::summary($uid, true);
        $counts = [
            'waiting' => $waiting['count'],
            'open' => $shown()->whereIn('status', ['open', 'needs_you'])->count(),
            'needs_you' => $shown()->where('status', 'needs_you')->count(),
            'review' => FbmMessage::active()->forUser($uid)->where('status', 'review')->whereIn('threadId', $base()->select('id'))->distinct('threadId')->count('threadId'),
            'in_flow' => $shown()->whereIn('runStatus', ['active', 'waiting'])->count(),
            'unanswered' => $shown()->where('unanswered', true)->where('status', 'open')->count(),
            'unread' => $shown()->whereIn('status', ['open', 'needs_you'])->where('unseen', true)->count(),
            'wrote' => $shown()->whereIn('status', ['open', 'needs_you'])->where('lastFrom', 'them')->count(),
            'all' => $shown()->count(),
            // (2026-12-24) with the AI for now: shown once their flow shows them
            'held' => FbMarketplace::heldOnly($base(), $uid)->count(),
            'archived' => $archived()->count(),
        ];
        // the chats still to be read from Facebook (one at each of the extension's steps, about a minute each)
        $reading = ['left' => $base()->where('needsRead', true)->where('readTries', '<', FbMarketplace::MAX_TRIES)->count(),
            'all' => $base()->count()];
        // the items your chats are about, for "By item"
        $byItem = $shown()->where('status', '!=', 'ignored')->selectRaw('listingId, COUNT(*) as n')->groupBy('listingId')->get()
            ->mapWithKeys(fn ($r) => [(string) ($r->listingId ?? '') => (int) $r->n]);
        $items = FbmListing::active()->forUser($uid)->whereIn('id', $byItem->keys()->filter()->map(fn ($k) => (int) $k)->values()->all())->orderBy('title')->get(['id', 'title'])
            ->map(fn ($l) => ['id' => $l->id, 'title' => $l->title, 'n' => (int) ($byItem[(string) $l->id] ?? 0)])->values();

        return $this->ok(['total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / 50)), 'counts' => $counts, 'reading' => $reading,
            'check' => $this->inboxCheckState($uid), 'waiting' => $waiting,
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
                    'last' => ($m = $last[$t->id] ?? null) ? ($m->direction === 'out' ? 'You: ' : '') . $m->shown() : null,
                    'fbLine' => ! isset($last[$t->id]) && $t->snippet && preg_match(FbmChatLines::SYSTEM, (string) $t->snippet) ? true : false,
                    'unseen' => (bool) $t->unseen, 'lastFrom' => $t->lastFrom,
                    // (2026-12-25) archived (when), and whether the buyer wrote since
                    'archived' => $t->archivedAt ? self::shortWhen($t->archivedAt) : null, 'archivedNew' => $t->archivedAt && ! empty(((array) ($t->context ?? []))['archivedNew']),
                    // (2026-12-24) the buyer's Marketplace profile, and what it shows
                    'profile' => $t->buyerProfileUrl, 'rating' => is_array($t->buyerInfo) ? ($t->buyerInfo['rating'] ?? null) : null,
                    'ratings' => is_array($t->buyerInfo) ? ($t->buyerInfo['ratings'] ?? null) : null,
                ];
            })->values()]);
    }

    /** A chat's time as an inbox shows it: today's time, Yesterday, the weekday, the day, or the day and year. */
    private static function shortWhen(?Carbon $at): ?string
    {
        return FbmWaiting::when($at);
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
        // (2026-12-24) a chat is answered by its listing's own flow only
        $own = $l ? FbMarketplace::flowOf($l) : null;
        $flows = $own && $own->isOn ? collect([$own]) : collect();
        $would = FbMarketplace::flowFor($t);
        $info = is_array($t->buyerInfo) ? $t->buyerInfo : null;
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
                'photo' => count((array) $l->photos) ? FbMarketplace::photoUrl($l, 0) : (array_values((array) $l->photoUrls)[0] ?? null), 'edit' => route('fb-marketplace.listings', ['q' => mb_substr($l->title, 0, 80)]),
                'left' => $l->left(), 'stock' => $l->stock, 'held' => (bool) $l->inboxAfterFlow,
                // (2026-12-24) its photos, to send in a reply
                'photos' => array_map(fn ($i) => FbMarketplace::photoUrl($l, $i), array_keys(array_values((array) $l->photos)))] : null,
            // (2026-12-24) a reply's photos go with Sharer 1.16.0
            'photosOk' => FbMarketplace::agentPhotos(StudioShareSetting::active()->forUser($t->usersId)->first()), 'photoAgent' => FbMarketplace::PHOTO_AGENT,
            'maxPhotos' => FbMarketplace::MAX_REPLY_PHOTOS,
            // (2026-12-24) its listing's own flow (made or not), whether its flow keeps it out of the Inbox for now, the buyer's profile
            'ownFlow' => $own ? ['id' => $own->id, 'name' => $own->name, 'on' => (bool) $own->isOn, 'url' => route('fb-marketplace.flow', ['id' => $own->id])] : null,
            'makeFlow' => $l && ! $own ? route('fb-marketplace.flows', ['listing' => $l->id]) : null,
            'held' => FbMarketplace::isHeld($t), 'shown' => $t->shownAt !== null,
            'buyer2' => ['profile' => $t->buyerProfileUrl, 'info' => $info, 'readAt' => optional($t->buyerInfoAt)->diffForHumans(),
                'waiting' => $t->buyerProfileUrl && ! $t->buyerInfoAt && $t->buyerTries < FbmUpkeep::BUYER_TRIES],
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
            // (2026-12-26) yours (you answered it): no flow answers it until you give it back
            'outcome' => $t->outcome, 'yours' => FbmEngine::isYours($t), 'wouldFlow' => $would && ! FbmEngine::isYours($t) ? $would->name : null,
            'flowsOn' => $flows->map(fn ($x) => ['id' => $x->id, 'name' => $x->name])->values(),
            'readAt' => optional($t->readAt)->diffForHumans(), 'needsRead' => (bool) $t->needsRead,
            'imported' => $t->importedAt !== null, 'importedAt' => optional($t->importedAt)->format('M j, Y'), 'unanswered' => (bool) $t->unanswered && $t->status === 'open',
            // (2026-12-25) archived: when, and when the buyer wrote since (not read)
            'archived' => $t->archivedAt ? $t->archivedAt->copy()->timezone('Asia/Manila')->format('M j, Y') : null,
            'archivedNew' => $t->archivedAt && ! empty($ctx['archivedNew']) ? Carbon::parse($ctx['archivedNew'], 'Asia/Manila')->format('M j, g:i A') : null,
            'messages' => FbmMessage::active()->where('threadId', $t->id)->orderBy('id')->limit(200)->get()->map(fn ($m) => [
                'id' => $m->id, 'dir' => $m->direction, 'text' => $m->body, 'status' => $m->status, 'author' => $m->author,
                'photos' => array_map(fn ($i) => FbMarketplace::messagePhotoUrl($m, $i), array_keys(array_values(array_filter((array) ($m->photos ?? []), 'is_array')))),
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
            $t->forceFill(['runStatus' => 'stopped', 'nextAt' => null, 'outcome' => $why, 'shownAt' => $t->shownAt ?? FbMarketplace::now()]);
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
        // (2026-12-25) an archived chat you answer, put in a flow or open again is followed again
        $wasArchived = $t->archivedAt !== null;
        switch ($action) {
            case 'reply':
                $text = trim((string) $request->input('text', ''));
                // (2026-12-24, the user: "when replying add option to reply images as well"): photos you add, and the chat's listing's
                $v = Validator::make($request->all(), [
                    'photos' => 'nullable|array|max:' . FbMarketplace::MAX_REPLY_PHOTOS,
                    'photos.*' => 'file|mimes:jpg,jpeg,png,webp|max:10240',
                    'listingPhotos' => 'nullable|array|max:' . FbMarketplace::MAX_REPLY_PHOTOS,
                    'listingPhotos.*' => 'integer|min:0|max:50',
                ], [
                    'photos.max' => 'A reply carries at most ' . FbMarketplace::MAX_REPLY_PHOTOS . ' photos.',
                    'photos.*.mimes' => 'Photos must be JPG, PNG or WEBP.',
                    'photos.*.max' => 'A photo may be at most 10 MB.',
                ]);
                if ($v->fails()) {
                    return $this->fail($v->errors()->first());
                }
                $files = (array) $request->file('photos', []);
                $picks = array_map('intval', (array) $request->input('listingPhotos', []));
                if ($text === '' && ! $files && ! $picks) {
                    return $this->fail('Type the message or add a photo.');
                }
                if (mb_strlen($text) > FbmGraph::MAX_MESSAGE) {
                    return $this->fail('Keep it under ' . FbmGraph::MAX_MESSAGE . ' letters.');
                }
                if (count($files) + count($picks) > FbMarketplace::MAX_REPLY_PHOTOS) {
                    return $this->fail('A reply carries at most ' . FbMarketplace::MAX_REPLY_PHOTOS . ' photos.');
                }
                if (! FbMarketplace::canOpen($t)) {
                    return $this->fail('DS AXIS cannot open this chat yet: it is found again at the next inbox read.');
                }
                $l = $picks && $t->listingId ? FbmListing::active()->forUser($uid)->find($t->listingId) : null;
                $own = [];
                foreach ($files as $file) {
                    try {
                        $own[] = FbMarketplace::storePhoto($uid, $file);
                    } catch (\Throwable $e) {
                        report($e);

                        return $this->fail('A photo could not be saved: ' . $e->getMessage(), 500);
                    }
                }
                $photos = FbMarketplace::replyPhotos($l, $picks, $own, $uid);
                if ($text === '' && ! $photos) {
                    return $this->fail('Those photos are not on the listing any more. Pick them again.');
                }
                $this->stopFlow($t, 'You answered');
                $t->unanswered = false;
                $m = FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => 'out', 'body' => $text, 'fingerprint' => FbMarketplace::fingerprint('out', $text),
                    'status' => 'queued', 'author' => 'admin', 'dueAt' => $now, 'delete_status' => 'active', 'photos' => $photos ?: null]);
                $t->note('You wrote: "' . $m->shown(120) . '"');
                $t->save();
                // (2026-12-26) answered: it does not need you any more (a send that fails hands it back to you)
                FbmEngine::youAnswered($t, $now, 'You answered');
                $msg = 'It goes at the extension\'s next step (within a few minutes). The flow leaves this chat to you; "Back to the flow" gives it back.';
                if ($photos && ! FbMarketplace::agentPhotos(StudioShareSetting::active()->forUser($uid)->first())) {
                    $msg = 'Saved. It waits for the Sharer extension ' . FbMarketplace::PHOTO_AGENT . ', which sends photos: download it again (Studio > Settings) and reload it.';
                }
                break;
            case 'approve':
                $m = $message();
                if (! $m || $m->status !== 'review') {
                    return $this->fail('That message is not waiting for you any more.');
                }
                $text = trim((string) $request->input('text', $m->body));
                if ($text === '' && $m->photoCount() === 0) {
                    return $this->fail('The message is empty.');
                }
                $m->forceFill(['body' => mb_substr($text, 0, FbmGraph::MAX_MESSAGE), 'fingerprint' => FbMarketplace::fingerprint('out', $text), 'status' => 'queued', 'dueAt' => $now])->save();
                $t->note('You approved: "' . mb_substr($text, 0, 120) . '"');
                $t->save();
                if ($t->status === 'needs_you') {
                    FbmEngine::youAnswered($t, $now, 'You approved the answer');
                }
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
                if ($t->status === 'needs_you') {
                    FbmEngine::youAnswered($t, $now, 'You sent it again');
                }
                $msg = 'It is tried again at the extension\'s next step.';
                break;
            case 'handback':
                $t->forceFill(['status' => 'open', 'handoffReason' => null]);
                FbmEngine::notYours($t);
                if ($t->runStatus === 'stopped' || $t->runStatus === 'done') {
                    $t->note('You gave the chat back: the flow answers the buyer\'s next message.');
                }
                $t->save();
                $msg = 'Given back: the flow answers the buyer\'s next message.';
                break;
            case 'start':
                // (2026-12-24) only the chat's listing's own flow
                $flow = FbMarketplace::flowFor($t);
                if (! $flow) {
                    return $this->fail($t->listingId ? 'This chat\'s listing has no reply flow switched on. Make or switch on its flow in Reply flows.'
                        : 'This chat is about none of your listings: pick its listing first (a flow is one listing\'s own).');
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
            // (2026-12-25, the user: "add option to not follow any inbox meaning to archive it since its not relevant anymore")
            case 'archive':
                FbMarketplace::archive($t, $now);
                $msg = 'Archived: it is out of your Inbox and not followed any more (never read again or answered, even when they write). Inbox > Archived brings it back.';
                break;
            case 'unarchive':
                $msg = FbMarketplace::unarchive($t) ? 'Back in your Inbox. They wrote while it was archived: the chat is read again (nothing is answered by itself).' : 'Back in your Inbox.';
                break;
            case 'ignore':
                $this->stopFlow($t, 'You set the chat to be ignored');
                $t->forceFill(['status' => 'ignored', 'unanswered' => false])->save();
                $msg = 'Ignored: no flow answers it, even when they write again.';
                break;
            case 'close':
                FbmEngine::notYours($t);   // "If they write again, it opens again and the flow answers."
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
                $was = $t->listingId;
                $t->forceFill(['listingId' => $lid ?: null])->save();
                // (2026-12-24) a flow is one listing's own: the other listing's flow lets it go
                if ($was !== ($lid ?: null) && in_array($t->runStatus, ['active', 'waiting'], true)) {
                    $this->stopFlow($t, 'Its listing changed');
                }
                $msg = $lid ? 'The chat is about that listing now: its flow answers the buyer\'s next message, from that listing.' : 'No listing for this chat.';
                break;
            case 'label':
                $t->forceFill(['label' => mb_substr(trim((string) $request->input('label', '')), 0, 60) ?: null])->save();
                $msg = 'Label saved.';
                break;
            // (2026-12-24) a chat the flow keeps out of the Inbox for now, shown now; the buyer's profile read again
            case 'show':
                $t->forceFill(['shownAt' => $now])->save();
                $msg = 'It shows in your Inbox now. The flow goes on with it.';
                break;
            case 'buyer':
                if (! $t->buyerProfileUrl) {
                    return $this->fail('The buyer\'s profile is not known yet: it is found when the chat is read (Sharer ' . FbmUpkeep::NEW_AGENT . ').');
                }
                $t->forceFill(['buyerInfoAt' => null, 'buyerTries' => 0, 'buyerStepAt' => null])->save();
                $msg = 'Their profile is read again at one of the extension\'s next steps.';
                break;
            default:
                return $this->fail('What should happen to the chat?');
        }
        if ($wasArchived && in_array($action, ['reply', 'approve', 'start', 'handback', 'reopen'], true)) {
            $t->refresh();
            if ($t->archivedAt) {
                FbMarketplace::unarchive($t);
                $msg .= ' It is back in your Inbox (it was archived).';
            }
        }
        FbMarketplace::forgetCount($uid);
        FbmWaiting::forget($uid);

        return $this->ok($this->threadData($t->fresh()), $msg);
    }

    /**
     * (2026-12-25) Inbox > Select > Archive / Bring back: many chats at once (the ones picked on the page).
     */
    public function threadsArchive(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $v = Validator::make($request->all(), ['ids' => 'required|array|min:1|max:500', 'ids.*' => 'integer|min:1', 'archive' => 'required|boolean'], [
            'ids.required' => 'Pick the chats first.',
            'ids.max' => 'Pick at most 500 chats at once.',
        ]);
        if ($v->fails()) {
            return $this->fail($v->errors()->first());
        }
        $uid = $this->uid();
        $now = FbMarketplace::now();
        $archive = $request->boolean('archive');
        $n = 0;
        $read = 0;
        foreach (FbmThread::active()->forUser($uid)->whereIn('id', array_map('intval', (array) $request->input('ids')))->get() as $t) {
            if ($archive && ! $t->archivedAt) {
                FbMarketplace::archive($t, $now);
                $n++;
            } elseif (! $archive && $t->archivedAt) {
                $read += FbMarketplace::unarchive($t) ? 1 : 0;
                $n++;
            }
        }
        FbMarketplace::forgetCount($uid);
        FbmWaiting::forget($uid);
        $chats = $n . ' chat' . ($n === 1 ? '' : 's');

        return $this->ok(['done' => $n], $archive
            ? ($n ? $chats . ' archived: out of your Inbox and not followed any more. Inbox > Archived brings them back.' : 'Those chats were archived already.')
            : ($n ? $chats . ' back in your Inbox.' . ($read ? ' ' . $read . ' had new messages while archived: they are read again (nothing is answered by itself).' : '') : 'Those chats were not archived.'));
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
        // (2026-12-24) each chat goes into its listing's own flow
        $flow = null;
        if (! FbmFlow::active()->forUser($uid)->where('isOn', true)->whereNotNull('listingId')->exists()) {
            return $this->fail('No listing has a reply flow switched on. Make or switch one on in Reply flows first.');
        }
        $now = FbMarketplace::now();
        $started = 0;
        $none = 0;
        $threads = FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->where('unanswered', true)->where('status', 'open')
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
                . ($none ? '; ' . $none . ' are about a listing with no flow switched on (or none of your listings)' : '') . '.'
            : 'None of these chats is about a listing with a reply flow switched on.');
    }

    // ==================== flows ====================

    private function findFlow($id): ?FbmFlow
    {
        return FbmFlow::active()->forUser($this->uid())->find((int) $id);
    }

    /** A flow's numbers for the Reply flows page. */
    private function flowSummary(FbmFlow $f, array $runs, array $sent, array $handed): array
    {
        $by = collect($runs[$f->id] ?? [])->pluck('n', 'runStatus');
        $g = FbmGraph::from($f->graph)->validate();

        return [
            'id' => $f->id, 'name' => $f->name, 'on' => (bool) $f->isOn,
            'active' => (int) ($by['active'] ?? 0) + (int) ($by['waiting'] ?? 0), 'done' => (int) ($by['done'] ?? 0) + (int) ($by['stopped'] ?? 0),
            'sent' => (int) ($sent[$f->id] ?? 0), 'handed' => (int) ($handed[$f->id] ?? 0), 'ai' => $g->usesAi(), 'shows' => $g->shows(),
            'steps' => max(0, count($g->nodes()) - 1), 'problem' => $g->firstError(), 'url' => route('fb-marketplace.flow', ['id' => $f->id]),
        ];
    }

    /**
     * (2026-12-24) Reply flows: each listing you sell with its own flow (or none yet), and the flows on no listing (made
     * before flows were one listing's own), to give a listing.
     */
    public function flowsData()
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $flows = FbmFlow::active()->forUser($uid)->orderBy('id')->get();
        $ids = $flows->pluck('id')->all();
        $runs = FbmThread::active()->whereIn('flowId', $ids)->selectRaw('flowId, runStatus, COUNT(*) n')->groupBy('flowId', 'runStatus')->get()->groupBy('flowId')->all();
        $sent = FbmMessage::where('fbm_messages.delete_status', 'active')->where('fbm_messages.author', 'flow')->where('fbm_messages.status', 'sent')
            ->join('fbm_threads', 'fbm_threads.id', '=', 'fbm_messages.threadId')->whereIn('fbm_threads.flowId', $ids ?: [0])
            ->selectRaw('fbm_threads.flowId as fid, COUNT(*) as n')->groupBy('fbm_threads.flowId')->pluck('n', 'fid')->all();
        $handed = FbmThread::active()->whereIn('flowId', $ids)->where('outcome', 'Handed to you')->selectRaw('flowId, COUNT(*) n')->groupBy('flowId')->pluck('n', 'flowId')->all();
        $byListing = $flows->whereNotNull('listingId')->keyBy('listingId');
        $listings = FbmListing::active()->forUser($uid)->needed()->whereNotIn('status', ['removed'])
            ->orderByRaw("CASE status WHEN 'listed' THEN 0 WHEN 'needs_you' THEN 1 WHEN 'posting' THEN 2 WHEN 'queued' THEN 3 WHEN 'draft' THEN 4 ELSE 5 END")->orderByDesc('id')->limit(300)->get();
        $chatN = FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->whereIn('listingId', $listings->pluck('id'))
            ->selectRaw('listingId, COUNT(*) n')->groupBy('listingId')->pluck('n', 'listingId');

        return $this->ok([
            'listings' => $listings->map(fn (FbmListing $l) => [
                'id' => $l->id, 'title' => $l->title, 'priceText' => $l->priceText(), 'status' => $l->status, 'statusText' => FbmListing::STATUSES[$l->status] ?? $l->status,
                'cover' => count((array) $l->photos) ? FbMarketplace::photoUrl($l, 0) : (array_values((array) $l->photoUrls)[0] ?? null),
                'chats' => (int) ($chatN[$l->id] ?? 0), 'inboxAfterFlow' => (bool) $l->inboxAfterFlow, 'left' => $l->left(),
                'flow' => ($f = $byListing[$l->id] ?? null) ? $this->flowSummary($f, $runs, $sent, $handed) : null,
            ])->values(),
            // made before a flow was one listing's own (or its listing was set as not needed / taken down)
            'loose' => $flows->filter(fn ($f) => ! $f->listingId || ! $listings->contains('id', $f->listingId))
                ->map(fn ($f) => $this->flowSummary($f, $runs, $sent, $handed) + ['listing' => $f->listingId ? FbmListing::whereKey($f->listingId)->value('title') : null])->values(),
        ]);
    }

    /** A listing of this admin that can have a flow (not set as not needed, not deleted). */
    private function flowListing(int $uid, $id): ?FbmListing
    {
        return FbmListing::active()->forUser($uid)->needed()->find((int) $id);
    }

    /** (2026-12-24) A listing's own reply flow: blank, from a ready-made one, or a copy of another listing's. */
    public function flowCreate(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $l = $this->flowListing($uid, $request->input('listingId'));
        if (! $l) {
            return $this->fail('Pick the listing the flow answers (a reply flow is one listing\'s own).');
        }
        if ($own = FbMarketplace::flowOf($l)) {
            return $this->fail('"' . $l->title . '" has its flow already: open it to change it.', 422, ['url' => route('fb-marketplace.flow', ['id' => $own->id])]);
        }
        $from = (int) $request->input('copyFrom', 0) > 0 ? FbmFlow::active()->forUser($uid)->find((int) $request->input('copyFrom')) : null;
        if ((int) $request->input('copyFrom', 0) > 0 && ! $from) {
            return $this->fail('The flow to copy was not found.');
        }
        $t = $from ? null : (FbmTemplates::all()[(string) $request->input('template', '')] ?? null);
        $graph = $from ? $from->graph : ($t ? FbmGraph::from($t['graph'])->toJson() : FbmGraph::from(['version' => 1, 'steps' => [['id' => 's1', 'kind' => 'start', 'data' => []]]])->toJson());
        $flow = FbmFlow::create(['usersId' => $uid, 'listingId' => $l->id, 'name' => mb_substr($l->title, 0, 140) . ' · replies', 'graph' => FbmGraph::from($graph)->toJson(),
            'isOn' => false, 'isDefault' => false, 'delete_status' => 'active']);

        return $this->ok(['url' => route('fb-marketplace.flow', ['id' => $flow->id])], 'Flow made for "' . $l->title . '". It is off until you switch it on.');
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
            'ai' => FbmAi::available(),
            'tokens' => [
                ['label' => 'Buyer\'s first name', 'token' => '{buyer_first_name|po}'],
                ['label' => 'Buyer\'s name', 'token' => '{buyer_name}'],
                ['label' => 'Item', 'token' => '{title|item}'],
                ['label' => 'Price', 'token' => '{price}'],
                ['label' => 'Where', 'token' => '{location}'],
                ['label' => 'Listing link', 'token' => '{link}'],
                // (2026-12-24) the inventory
                ['label' => 'How many are left', 'token' => '{stock_left}'],
                ['label' => 'How many you had', 'token' => '{stock}'],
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
        $l = $flow->listingId ? FbmListing::active()->forUser($this->uid())->find($flow->listingId) : null;

        return $this->ok([
            'flow' => ['id' => $flow->id, 'name' => $flow->name, 'on' => (bool) $flow->isOn, 'listingId' => $flow->listingId],
            'graph' => $g->toArray(), 'errors' => $g->errors(), 'warnings' => $g->warnings(),
            'stats' => $this->stats($flow, $g), 'context' => $this->context($this->uid()) + ['listing' => $l ? ['id' => $l->id, 'title' => $l->title, 'left' => $l->left(), 'stock' => $l->stock,
                // (2026-12-24) its photos, to send in a step; links for the photos added to its steps
                'photos' => array_map(fn ($i) => FbMarketplace::photoUrl($l, $i), array_keys(array_values((array) $l->photos)))] : null,
                'photoUrls' => $this->stepPhotoUrls($g), 'maxPhotos' => FbMarketplace::MAX_REPLY_PHOTOS],
            'setup' => $this->flowSetup($l, $g),
        ]);
    }

    /** (2026-12-24) path => a link to show it, for each photo added to the flow's steps. */
    private function stepPhotoUrls(FbmGraph $g): array
    {
        $out = [];
        foreach ($g->nodes() as $n) {
            foreach ((array) (($n['data'] ?? [])['images'] ?? []) as $p) {
                if (is_array($p) && FbMarketplace::isPhotoPath((string) ($p['path'] ?? ''), $this->uid())) {
                    $out[$p['path']] = FbMarketplace::pathPhotoUrl((string) $p['path']);
                }
            }
        }

        return $out;
    }

    /** What the flow page warns about: no AI key, the manager off, its listing (none, not needed, its chats held without a step that shows them). */
    private function flowSetup(?FbmListing $l, FbmGraph $g): array
    {
        return ['ai' => FbmAi::available(), 'enabled' => FbMarketplace::settings($this->uid())['enabled'],
            'listing' => $l ? ['id' => $l->id, 'title' => $l->title, 'notNeeded' => (bool) $l->notNeeded, 'held' => (bool) $l->inboxAfterFlow] : null, 'shows' => $g->shows()];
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
            'flow' => ['id' => $flow->id, 'name' => $flow->name, 'on' => (bool) $flow->isOn, 'listingId' => $flow->listingId],
            'graph' => $g->toArray(), 'errors' => $g->errors(), 'warnings' => $g->warnings(), 'stats' => $this->stats($flow, $g),
            'setup' => $this->flowSetup($flow->listingId ? FbmListing::active()->forUser($this->uid())->find($flow->listingId) : null, $g),
        ], $g->isValid() ? 'Saved.' : 'Saved, with problems to fix before it can be switched on' . ($wasOn ? ' (it was switched off)' : '') . '.');
    }

    public function flowSwitch(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $on = $request->boolean('on');
        if ($on && ! $flow->listingId) {
            return $this->fail('Give it a listing first (Reply flows > "Use it for"): a reply flow answers one listing\'s chats.');
        }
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
            ? ($enabled ? 'On: buyers who write about this listing are answered by this flow.' : 'On. The Marketplace manager itself is off: switch it on in Overview so the inbox is read.')
            : 'Off: no new chat goes in; chats in it wait where they are.');
    }

    /**
     * (2026-12-24, the user: "user can also duplicate from already existing"): the flow copied to other listings, each its
     * own copy, off until switched on (on when this one is on and $on). A listing with a flow already keeps it, unless
     * $replace: then its old flow goes (its chats leave it) and the copy takes its place.
     */
    public function flowCopy(Request $request)
    {
        $uid = $this->uid();
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('listingIds', [])))));
        if ($ids === []) {
            return $this->fail('Pick the listings to copy it to.');
        }
        $replace = $request->boolean('replace');
        $g = FbmGraph::from($flow->graph)->validate();
        $turnOn = $request->boolean('on') && $flow->isOn && $g->isValid();
        $made = 0;
        $kept = [];
        foreach (FbmListing::active()->forUser($uid)->needed()->whereIn('id', $ids)->get() as $l) {
            if ((int) $l->id === (int) $flow->listingId) {
                continue;
            }
            $had = FbMarketplace::flowOf($l);
            if ($had && ! $replace) {
                $kept[] = $l->title;
                continue;
            }
            if ($had) {
                $this->deleteFlow($had, 'Its flow was replaced by a copy of "' . $flow->name . '"');
            }
            FbmFlow::create(['usersId' => $uid, 'listingId' => $l->id, 'name' => mb_substr($l->title, 0, 140) . ' · replies', 'graph' => $g->toJson(),
                'isOn' => $turnOn, 'isDefault' => false, 'delete_status' => 'active']);
            $made++;
        }
        if ($made) {
            FbMarketplace::log($uid, 'flow', '"' . $flow->name . '" copied to ' . $made . ' listing(s).');
        }

        return $this->ok(['made' => $made, 'kept' => $kept], $made
            ? 'Copied to ' . $made . ' listing(s)' . ($turnOn ? ', switched on' : ' (off until you switch each on)') . '.' . ($kept ? ' ' . count($kept) . ' kept their own flow (tick "Replace their flow" to change that).' : '')
            : ($kept ? 'Those listings have their own flow already: tick "Replace their flow" to put this one in its place.' : 'Nothing was copied.'));
    }

    /** (2026-12-24) A flow made before flows were one listing's own (or whose listing is gone) given a listing that has none. */
    public function flowAttach(Request $request)
    {
        $uid = $this->uid();
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $l = $this->flowListing($uid, $request->input('listingId'));
        if (! $l) {
            return $this->fail('Pick the listing it should answer.');
        }
        if (FbMarketplace::flowOf($l)) {
            return $this->fail('"' . $l->title . '" has its own flow already. Use "Copy to listings" with "Replace their flow" instead.');
        }
        if ($flow->listingId && $flow->listingId !== $l->id) {
            foreach (FbmThread::active()->where('flowId', $flow->id)->whereIn('runStatus', ['active', 'waiting'])->get() as $t) {
                $this->stopFlow($t, 'The flow went to another listing');
            }
        }
        $flow->forceFill(['listingId' => $l->id, 'isDefault' => false])->save();

        return $this->ok(['url' => route('fb-marketplace.flow', ['id' => $flow->id])], '"' . $flow->name . '" answers the chats about "' . $l->title . '" now.');
    }

    /** A flow taken out: off, its chats leave it, the messages it wrote that did not go are not sent. */
    private function deleteFlow(FbmFlow $flow, string $why): void
    {
        $flow->update(['delete_status' => 'deleted', 'isOn' => false, 'isDefault' => false]);
        foreach (FbmThread::active()->where('flowId', $flow->id)->whereIn('runStatus', ['active', 'waiting'])->get() as $t) {
            $this->stopFlow($t, $why);
        }
    }

    public function flowDelete(Request $request)
    {
        $flow = FbMarketplace::installed() ? $this->findFlow($request->input('id')) : null;
        if (! $flow) {
            return $this->fail('That flow was not found.', 404);
        }
        $this->deleteFlow($flow, 'The flow was deleted');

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
        // (2026-12-24) the flow's own listing
        $own = (int) $request->input('flowId', 0) > 0 ? FbmFlow::active()->forUser($uid)->find((int) $request->input('flowId')) : null;
        $l = FbmListing::active()->forUser($uid)->find((int) ($own->listingId ?? $request->input('listingId', 0)))
            ?? FbmListing::active()->forUser($uid)->needed()->whereIn('status', ['listed', 'draft', 'queued'])->orderByDesc('id')->first();
        $t = new FbmThread(['usersId' => $uid, 'buyerName' => 'Maria Santos', 'listingTitle' => $l ? $l->title : 'the item']);
        $messages = [['direction' => 'in', 'body' => $said]];
        try {
            if ($kind === 'reply') {
                // (2026-12-24) with its photos when the buyer asks for pictures, when the step says so
                $photos = ! empty($node['data']['photos']) ? count(FbmEngine::stepPhotos($node['data'], $l, $uid, true)) : 0;
                $r = FbmAi::reply($t, $l, $messages, (string) $node['data']['instruction'], FbMarketplace::settings($uid), $photos);

                return $this->ok(['text' => $r['text'], 'unsure' => $r['unsure'], 'why' => $r['why'], 'photos' => $r['photos'] ? $photos : 0, 'listing' => $l ? $l->title : null],
                    ($r['unsure'] ? 'The AI was not sure (the chat would be handed to you, with this holding reply for you to approve): ' : 'The AI would answer: ') . $r['text']
                    . ($r['photos'] ? ' (+ ' . $photos . ' photo' . ($photos === 1 ? '' : 's') . ')' : '')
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
            // (2026-12-24) Automatic upkeep
            'renewDays' => 'nullable|integer|min:1|max:30',
            'scanDays' => 'nullable|integer|min:7|max:90',
        ], [
            'renewDays.min' => 'Look for Renew at most once a day.',
            'scanDays.min' => 'Let the AI check Facebook\'s pages at most once a week.',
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
            'renew' => $request->boolean('renew'), 'renewDays' => (int) $request->input('renewDays', 3),
            'buyerProfiles' => $request->boolean('buyerProfiles'),
            'scan' => $request->boolean('scan'), 'scanDays' => (int) $request->input('scanDays', 30),
        ]);

        return $this->ok(['settings' => $s, 'upkeep' => $this->upkeepState($this->uid())], 'Settings saved.');
    }

    /** (2026-12-24) Settings > Automatic upkeep: when renewing and the AI's check of the pages run, and what it learned. */
    private function upkeepState(int $uid): array
    {
        $v = (array) (FbMarketplace::row($uid)->values ?? []);
        $fmt = fn ($x) => ! empty($x) ? Carbon::parse($x, 'Asia/Manila')->format('M j, g:i A') : null;
        $ss = StudioShareSetting::active()->forUser($uid)->first();

        return [
            'renew' => ['last' => $fmt($v['renewAt'] ?? null), 'next' => $fmt($v['nextRenewAt'] ?? null),
                'renewed' => FbmListing::active()->forUser($uid)->needed()->whereNotNull('renewedAt')->where('renewedAt', '>=', FbMarketplace::now()->subDays(30))->count(),
                'expired' => FbmListing::active()->forUser($uid)->needed()->where('fbExpired', true)->count()],
            'scan' => FbmScan::state($uid),
            'buyers' => FbmThread::active()->forUser($uid)->whereNotNull('buyerInfoAt')->count(),
            'agentNew' => FbmUpkeep::agentNew($ss), 'newVersion' => FbmUpkeep::NEW_AGENT,
        ];
    }

    /** Settings > "Check the pages now", "Look for Renew now", a learned word forgotten. */
    public function upkeep(Request $request)
    {
        if (! FbMarketplace::installed()) {
            return $this->fail('The Marketplace manager is not installed on this server yet.', 503);
        }
        $uid = $this->uid();
        $now = FbMarketplace::now();
        switch ((string) $request->input('action')) {
            case 'scan':
                FbmScan::now($uid, $now);
                $msg = 'At the extension\'s next step it opens your Marketplace pages (only looking), then the AI reads them.';
                break;
            case 'renew':
                FbmUpkeep::renewNow($uid, $now);
                $msg = 'At the extension\'s next step it looks on Your listings for listings Facebook asks to renew, and renews them.';
                break;
            case 'unlearn':
                if (! FbmScan::unlearn($uid, (string) $request->input('list'), (string) $request->input('word'))) {
                    return $this->fail('That word was not found.');
                }
                $msg = 'Forgotten.';
                break;
            default:
                return $this->fail('What should happen?');
        }
        $ss = StudioShareSetting::active()->forUser($uid)->first();
        if (! FbmUpkeep::agentNew($ss)) {
            $msg .= ' (It needs the Sharer extension ' . FbmUpkeep::NEW_AGENT . ': download it again in Studio > Settings.)';
        }

        return $this->ok(['upkeep' => $this->upkeepState($uid)], $msg);
    }
}
