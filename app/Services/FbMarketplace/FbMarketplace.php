<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmFlow;
use App\Models\FbmListing;
use App\Models\FbmLog;
use App\Models\FbmMessage;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/**
 * Facebook > Marketplace manager (2026-12-23): John Tugare's Facebook Marketplace through the
 * "DS AXIS Facebook Sharer" extension (1.12.0) in his signed-in Chrome. Its steps, handed out
 * by StudioGroupShares::pick() with the Sharer's other work:
 *
 *   ms-<messageId>  mp_send    a reply in a Marketplace chat (it first reads the chat: when the
 *                              buyer wrote again meanwhile it sends nothing and says so)
 *   mt-<threadId>   mp_thread  one chat read: its messages, the buyer, the listing
 *   mi-<userId>     mp_inbox   the Marketplace inbox read: which chats have something new
 *   ml-<listingId>  mp_list    a listing put on Marketplace (photos, title, price, category,
 *                              condition, words, where), published or left for the admin
 *
 * and (1.13.0; 1.13.1 also your Marketplace profile) what is on Facebook already, brought in once (FbmImport): mm-<userId> mp_mine
 * ("Your listings", also once a day while on), mx-<userId> mp_inbox (the whole inbox), each
 * chat read quietly (mt-, no flow answers what was written before), md-<listingId> mp_item
 * (a listing's own page: its words and photos).
 *
 * What the chats say goes into reply flows (FbmGraph, run by FbmEngine every minute).
 *
 * 1.14.0 (the user: "the inbox is not being pulled as well in the marketplace manager, make sure
 * everything works"): 1.13.x read only chats that link to their own page; the inbox's rows can
 * be ones that are only pressed (the chat opens in a small box), so a chat may have no address:
 * it is kept with how to find its row again (context.open {name, title}) and its steps open the
 * inbox and press that row (canOpen, chatTask); the address Facebook shows then is kept. The
 * inbox read goes on to Messenger's "Marketplace" chats when the inbox page showed none with an
 * address (task.alsoUrl; values.inboxSource keeps where they were). A chat from Messenger whose
 * item is none of your listings may be one you buy (role "unsure"): no flow answers it by itself.
 * When no row could be read at all, the AI reads the page's words (values.inboxAi, FbmImport).
 *
 * 1.14.1 (the user: "the inbox was pulled but when i opened it, it did not show the message as well
 * as the item being referred to. also it is not arranged, it says 19 minutes ago on the latest but
 * those are old inbox items"): the chats with no address of their own were found by a LIKE on the
 * context column's JSON text, which MySQL keeps with a space after each ":" (its JSON type), so on
 * the live database no step ever opened one and none was read (openable now asks for the JSON value
 * itself); a chat's time is its last message's as the inbox shows it (1.14.0 took the "19m" on the
 * buyer's picture, when they were last active), kept in the inbox's own order (newest first), and a
 * chat's time later than Facebook's is put right at the next read (fixTime); a chat a read did not
 * reach before is from before, read quietly and never answered by itself; a chat read says which
 * listing it is about (the link at its top, its first lines) and, when no message could be picked out
 * of it, the AI reads its words (context.chatAi, FbmImport::readChatWithAi); what the last read saw and
 * why one did not work stay on the chat for the Inbox (context.readSeen, readError).
 *
 * 2026-12-24 (the user's list; Sharer 1.15.0 for the new steps, FbmUpkeep and FbmScan): a reply flow is one listing's own
 * (flowFor: the chat's listing's flow, nothing for a chat with no listing); a listing set as not needed is left out of
 * everything (its chats too: inInbox); a listing can keep its chats out of the Inbox while its flow works them
 * (inboxAfterFlow, until the flow's "Show in my inbox", a hand-over or you answering: shownAt); and the new steps
 *
 *   mc-<userId>    mp_card    presses on Your listings: Renew where Facebook offers it, Mark as sold / available (the inventory)
 *   mb-<threadId>  mp_buyer   the buyer's Marketplace profile: rating, joined, where, how fast they answer
 *   mk-<userId>    mp_scan    the AI's check of how Facebook draws its pages (FbmScan), now and then and when reads go wrong
 *
 * Every step carries the words the AI's check learned (task.hints, FbmScan::hints()).
 *
 * 2026-12-24 (the user: "in the flow and inbox, when replying add option to reply images as well"): a reply may carry
 * photos (fbm_messages.photos): yours from the Inbox, a "Send a message" step's and an AI reply's when the buyer asks
 * for pictures. mp_send then has task.media (signed links, like mp_list's); Sharer 1.16.0 attaches them in the chat.
 * An older extension sends the replies without photos and holds the ones with photos.
 */
class FbMarketplace
{
    public const MIN_AGENT = '1.14.1';

    /** (2026-12-24) the extension that attaches a reply's photos in the chat. */
    public const PHOTO_AGENT = '1.16.0';

    /**
     * 2026-12-24: the inbox read that takes new unread chats (1.14.0-1.17.0 left out a row starting with Facebook's
     * hidden "Unread") and never Facebook's "New notification" pop-up; older ones still read, the Overview asks for it.
     * 2027-01-01: 1.21.0, which reads only Messenger's Marketplace chats, never your own (DS AXIS keeps those out from
     * any extension too: marketplaceRow), and never reads or answers another chat than the one asked for.
     */
    public const INBOX_AGENT = '1.21.0';

    public static function agentInbox(?StudioShareSetting $ss): bool
    {
        return $ss !== null && version_compare((string) ($ss->agentVersion ?: '0'), self::INBOX_AGENT, '>=');
    }

    /** The most photos one reply carries. */
    public const MAX_REPLY_PHOTOS = 10;

    /** A step handed out and never reported is given back after this. */
    public const STEP_MINUTES = 12;

    public const MAX_TRIES = 3;

    /** Why a reply was not sent when the buyer wrote again before it went (mp_send's "stale"). */
    public const STALE = 'Not sent: the buyer wrote again before it went.';

    /** The inbox address the extension reads (selling). */
    public const INBOX_URL = 'https://www.facebook.com/marketplace/inbox/';
    /** Messenger on Facebook (1.14.0): its "Marketplace" chats when the inbox page has none with an address. */
    public const MESSENGER_URL = 'https://www.facebook.com/messages/';

    public const CREATE_URL = 'https://www.facebook.com/marketplace/create/item';

    public const DEFAULTS = [
        // the extension reads the Marketplace inbox and the flows answer (listings go whenever one is queued)
        'enabled' => false,
        // hours the inbox is read and messages go (Manila)
        'dayStart' => 7,
        'dayEnd' => 22,
        // minutes between two inbox reads
        'inboxEvery' => 10,
        // a reply goes this many minutes after it is written (like a person), at random in between
        'replyMin' => 1,
        'replyMax' => 4,
        'repliesPerDay' => 80,
        'listingsPerDay' => 5,
        // minutes between two listings
        'listingGap' => 20,
        // auto: Publish is pressed; review: the form is filled in and left open for the admin to press Publish
        'publish' => 'auto',
        // where the items are (a listing's own place wins)
        'location' => '',
        // what the AI knows about the seller: meet-ups, payment, delivery, when they answer
        'about' => '',
        // 2026-12-24 (FbmUpkeep, FbmScan; Sharer 1.15.0): Renew on Facebook where it asks, looked for every few days at a random time
        'renew' => true,
        'renewDays' => 3,
        // each buyer's Marketplace profile read once (rating, joined, where)
        'buyerProfiles' => true,
        // the AI checks how Facebook draws its Marketplace pages about every N days (at random), and sooner when reads go wrong
        'scan' => true,
        'scanDays' => 30,
    ];

    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed !== null) {
            return self::$installed;
        }
        try {
            return self::$installed = Schema::hasTable('fbm_listings') && Schema::hasTable('fbm_threads') && Schema::hasTable('fbm_messages')
                && Schema::hasTable('fbm_flows') && Schema::hasTable('fbm_settings') && Schema::hasTable('fbm_log');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Tests: forget what was looked up. */
    public static function forget(): void
    {
        self::$installed = null;
        FbmScan::forget();
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    // ==================== settings ====================

    public static function row(int $uid): FbmSetting
    {
        return FbmSetting::firstOrCreate(['usersId' => $uid], ['values' => self::DEFAULTS]);
    }

    public static function settings(int $uid): array
    {
        $row = self::installed() ? FbmSetting::where('usersId', $uid)->first() : null;
        $v = array_merge(self::DEFAULTS, array_intersect_key((array) ($row->values ?? []), self::DEFAULTS));
        $v['enabled'] = (bool) $v['enabled'];
        $v['dayStart'] = max(0, min(23, (int) $v['dayStart']));
        $v['dayEnd'] = max($v['dayStart'] + 1, min(24, (int) $v['dayEnd']));
        $v['inboxEvery'] = max(3, min(240, (int) $v['inboxEvery']));
        $v['replyMin'] = max(0, min(120, (int) $v['replyMin']));
        $v['replyMax'] = max($v['replyMin'], min(240, (int) $v['replyMax']));
        $v['repliesPerDay'] = max(1, min(500, (int) $v['repliesPerDay']));
        $v['listingsPerDay'] = max(1, min(50, (int) $v['listingsPerDay']));
        $v['listingGap'] = max(5, min(600, (int) $v['listingGap']));
        $v['publish'] = in_array($v['publish'], ['auto', 'review'], true) ? $v['publish'] : 'auto';
        $v['renew'] = (bool) $v['renew'];
        $v['renewDays'] = max(1, min(30, (int) $v['renewDays']));
        $v['buyerProfiles'] = (bool) $v['buyerProfiles'];
        $v['scan'] = (bool) $v['scan'];
        $v['scanDays'] = max(7, min(90, (int) $v['scanDays']));

        return $v;
    }

    public static function saveSettings(int $uid, array $values): array
    {
        $row = self::row($uid);
        // (what the import and the inbox keep there, such as your Facebook id, stays)
        $row->values = array_merge((array) ($row->values ?? []), self::settings($uid), array_intersect_key($values, self::DEFAULTS));
        $row->save();

        return self::settings($uid);
    }

    public static function inHours(array $c, Carbon $now): bool
    {
        $h = $now->copy()->timezone('Asia/Manila')->hour;

        return $h >= $c['dayStart'] && $h < $c['dayEnd'];
    }

    /** When the hours open next (now when they are open). */
    public static function nextOpen(array $c, Carbon $now): Carbon
    {
        $local = $now->copy()->timezone('Asia/Manila');
        if (self::inHours($c, $local)) {
            return $local;
        }
        $open = $local->copy()->startOfDay()->addHours($c['dayStart']);

        return $local->hour >= $c['dayEnd'] ? $open->addDay() : $open;
    }

    // ==================== small helpers ====================

    public static function log(int $uid, string $kind, string $message, ?int $threadId = null, ?int $listingId = null): void
    {
        try {
            FbmLog::create(['usersId' => $uid, 'kind' => mb_substr($kind, 0, 20), 'message' => mb_substr($message, 0, 500), 'threadId' => $threadId, 'listingId' => $listingId]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Chats handed to the admin (the sidebar's number). */
    public static function needsYouCount(int $uid): int
    {
        if ($uid <= 0 || ! self::installed()) {
            return 0;
        }

        // (2026-12-24) never a chat about a listing set as not needed
        return Cache::remember('fbm:needs:' . $uid, 60, fn () => self::inInbox(FbmThread::active()->forUser($uid), $uid, false)->where('status', 'needs_you')->count()
            + FbmMessage::active()->forUser($uid)->where('status', 'review')->whereIn('threadId', self::inInbox(FbmThread::active()->forUser($uid), $uid, false)->select('id'))->count());
    }

    /**
     * 2026-12-24: the chats the manager shows. Never one about a listing set as not needed; $hideHeld: nor one its listing
     * keeps out of the Inbox while its flow works it (inboxAfterFlow), until the flow shows it (shownAt), hands it over or
     * stops. (Each column is checked for NULL first: NOT (... NULL ...) would leave a chat out.)
     * 2026-12-25: never an archived one either (archivedAt): not followed any more, so it is never read, answered or counted.
     */
    public static function inInbox($query, int $uid, bool $hideHeld = true)
    {
        $query->whereNull('archivedAt');
        $notNeeded = FbmUpkeep::notNeededIds($uid);
        if ($notNeeded) {
            $query->where(fn ($w) => $w->whereNull('listingId')->orWhereNotIn('listingId', $notNeeded));
        }
        if ($hideHeld && ($held = self::heldListingIds($uid))) {
            $query->whereNot(fn ($w) => self::heldWhere($w, $held));
        }

        return $query;
    }

    /** (2026-12-25) The archived chats (Inbox > Archived), never one about a listing set as not needed. */
    public static function archivedOnly($query, int $uid)
    {
        $query->whereNotNull('archivedAt');
        $notNeeded = FbmUpkeep::notNeededIds($uid);
        if ($notNeeded) {
            $query->where(fn ($w) => $w->whereNull('listingId')->orWhereNotIn('listingId', $notNeeded));
        }

        return $query;
    }

    /**
     * (2026-12-25, the user: "in the market manager add option to not follow any inbox meaning to archive it since its not
     * relevant anymore") Archives a chat: out of its flow (what the flow wrote and did not send stays unsent), out of the
     * Inbox, the counts and the number waiting for an answer, never read from Facebook again or answered. What you wrote
     * yourself and is on its way still goes.
     */
    public static function archive(FbmThread $t, Carbon $now): void
    {
        if (in_array($t->runStatus, ['active', 'waiting'], true)) {
            $t->forceFill(['runStatus' => 'stopped', 'nextAt' => null, 'outcome' => 'You archived the chat']);
            $t->note('You archived the chat: no flow answers it any more.', $t->stepId);
        }
        FbmMessage::active()->where('threadId', $t->id)->where('author', 'flow')->whereIn('status', ['queued', 'review'])
            ->update(['status' => 'cancelled', 'error' => 'Not sent: you archived the chat.']);
        $ctx = (array) ($t->context ?? []);
        unset($ctx['archivedNew']);
        $t->forceFill(['archivedAt' => $now, 'context' => $ctx, 'unanswered' => false, 'unseen' => false, 'needsRead' => false])->save();
    }

    /**
     * Brings an archived chat back to the Inbox. When the buyer wrote while it was archived, the chat is read again,
     * quietly (as a chat from before: nothing is answered by itself; it shows as not answered when their message is last).
     * True when it is read again.
     */
    public static function unarchive(FbmThread $t): bool
    {
        $ctx = (array) ($t->context ?? []);
        $new = ! empty($ctx['archivedNew']);
        unset($ctx['archivedNew']);
        $t->forceFill(['archivedAt' => null, 'context' => $ctx]);
        $read = $new && self::canOpen($t);
        if ($read) {
            $t->forceFill(['needsRead' => true, 'readTries' => 0, 'importRead' => true]);
        }
        $t->save();

        return $read;
    }

    /** The chats the flow keeps out of the Inbox for now (Inbox > "Show them"). */
    public static function heldOnly($query, int $uid)
    {
        $held = self::heldListingIds($uid);

        return $held ? $query->where(fn ($w) => self::heldWhere($w, $held)) : $query->whereRaw('1 = 0');
    }

    public static function heldWhere($w, array $held)
    {
        return $w->whereNotNull('listingId')->whereIn('listingId', $held)->whereNull('shownAt')->whereNotNull('status')->where('status', '!=', 'needs_you')
            ->whereNotNull('runStatus')->whereIn('runStatus', ['active', 'waiting', 'done']);
    }

    /** The listings whose chats show in the Inbox only once their flow shows them. */
    public static function heldListingIds(int $uid): array
    {
        return FbmListing::where('usersId', $uid)->where('inboxAfterFlow', true)->where('notNeeded', false)->where('delete_status', 'active')
            ->pluck('id')->map(fn ($x) => (int) $x)->all();
    }

    /** Is this chat kept out of the Inbox by its flow just now? */
    public static function isHeld(FbmThread $t): bool
    {
        if (! $t->listingId || $t->shownAt || $t->status === 'needs_you' || ! in_array($t->runStatus, ['active', 'waiting', 'done'], true)) {
            return false;
        }
        $l = FbmListing::find($t->listingId);

        return $l && $l->inboxAfterFlow && ! $l->notNeeded;
    }

    public static function forgetCount(int $uid): void
    {
        Cache::forget('fbm:needs:' . $uid);
    }

    /** Words as compared between reads: lower case, single spaces, no emoji differences. */
    public static function normal(string $text): string
    {
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));

        return trim(preg_replace('/[^\p{L}\p{N} .,!?\'"-]/u', '', $t));
    }

    public static function fingerprint(string $direction, string $text): string
    {
        return sha1($direction . '|' . self::normal($text));
    }

    /**
     * The same words as Facebook shows them: letters and digits only, or (both 12 letters or
     * more) one starting with the other's first 40 (Facebook may cut a long message, change a
     * link or drop an emoji). marketplace.js compares the same way.
     */
    public static function sameWords(string $a, string $b): bool
    {
        $x = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($a));
        $y = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($b));
        if ($x === $y) {
            return $x !== '';
        }
        if (mb_strlen($x) < 12 || mb_strlen($y) < 12) {
            return false;
        }

        return str_starts_with($x, mb_substr($y, 0, 40)) || str_starts_with($y, mb_substr($x, 0, 40));
    }

    /** A listing photo for the extension or the admin's page (signed, for some hours). */
    public static function photoUrl(FbmListing $l, int $i, int $hours = 6): string
    {
        return URL::temporarySignedRoute('fb-marketplace.photo', now()->addHours($hours), ['l' => $l->id, 'i' => $i]);
    }

    /** (2026-12-24) a reply's photo, for the extension and the Inbox (signed, for some hours). */
    public static function messagePhotoUrl(FbmMessage $m, int $i, int $hours = 6): string
    {
        return URL::temporarySignedRoute('fb-marketplace.photo', now()->addHours($hours), ['m' => $m->id, 'i' => $i]);
    }

    /** (2026-12-24) a photo added to a flow's step, for the flow page (signed: only a path DS AXIS stored is ever served). */
    public static function pathPhotoUrl(string $path, int $hours = 6): string
    {
        return URL::temporarySignedRoute('fb-marketplace.photo', now()->addHours($hours), ['p' => $path]);
    }

    /** Is this a photo storePhoto() kept (Studio storage, folder marketplace), of this user when given? */
    public static function isPhotoPath(string $path, ?int $uid = null): bool
    {
        return (bool) preg_match('#^studio/(\d+)/marketplace/\d{4}/\d{2}/[A-Za-z0-9]{32}\.(jpe?g|png|webp)$#', $path, $m) && ($uid === null || (int) $m[1] === $uid);
    }

    /**
     * (2026-12-24) The photos a reply carries: the listing's (by their place, ones it no longer has skipped) then photos
     * added to the step or the reply, at most MAX_REPLY_PHOTOS. Each {path, mime, name, sizeBytes}.
     * @param list<int> $picks the listing's photos, by place (0 is its first)
     * @param list<array> $own photos stored for the step or the reply
     */
    public static function replyPhotos(?FbmListing $l, array $picks, array $own, int $uid): array
    {
        $out = [];
        $mine = $l ? array_values((array) $l->photos) : [];
        foreach (array_values(array_unique(array_map('intval', $picks))) as $i) {
            $p = $mine[$i] ?? null;
            if (is_array($p) && ! empty($p['path'])) {
                $out[] = ['path' => (string) $p['path'], 'mime' => (string) ($p['mime'] ?? 'image/jpeg'), 'name' => mb_substr((string) ($p['name'] ?? 'photo.jpg'), 0, 120), 'sizeBytes' => (int) ($p['sizeBytes'] ?? 0)];
            }
        }
        foreach ($own as $p) {
            if (is_array($p) && self::isPhotoPath((string) ($p['path'] ?? ''), $uid)) {
                $out[] = ['path' => (string) $p['path'], 'mime' => (string) ($p['mime'] ?? 'image/jpeg'), 'name' => mb_substr((string) ($p['name'] ?? 'photo.jpg'), 0, 120), 'sizeBytes' => (int) ($p['sizeBytes'] ?? 0)];
            }
        }

        return array_slice($out, 0, self::MAX_REPLY_PHOTOS);
    }

    /** (2026-12-24) Does the extension attach a reply's photos (Sharer 1.16.0)? */
    public static function agentPhotos(?StudioShareSetting $ss): bool
    {
        return $ss !== null && version_compare((string) ($ss->agentVersion ?: '0'), self::PHOTO_AGENT, '>=');
    }

    public static function agentCan(StudioShareSetting $ss): bool
    {
        return version_compare((string) ($ss->agentVersion ?: '0'), self::MIN_AGENT, '>=');
    }

    // ==================== the extension's steps ====================

    /** There is something for the extension: the inbox is on, or a listing / a message waits. */
    public static function hasWork(StudioShareSetting $ss): bool
    {
        if (! self::installed()) {
            return false;
        }
        try {
            $uid = (int) $ss->usersId;

            return self::settings($uid)['enabled']
                || FbmListing::active()->forUser($uid)->whereIn('status', ['queued', 'posting'])->exists()
                || FbmMessage::active()->forUser($uid)->whereIn('status', ['queued', 'sending'])->exists()
                // (2026-12-24) a press on Your listings the inventory asked for
                || FbmListing::active()->forUser($uid)->needed()->whereNotNull('cardAction')->where('cardTries', '<', FbmUpkeep::CARD_TRIES)->exists()
                // what is on Facebook already, once the manager was opened (2026-12-23)
                || FbmImport::pending($row = FbmSetting::where('usersId', $uid)->first())
                // (2026-12-25) "Check the inbox now", with the manager off too
                || self::inboxAsked($row);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Steps handed out and never reported: given back. */
    public static function expireStale(int $uid, Carbon $now): void
    {
        $old = $now->copy()->subMinutes(self::STEP_MINUTES);
        foreach (FbmMessage::active()->forUser($uid)->where('status', 'sending')->where('stepAt', '<', $old)->get() as $m) {
            // it may have gone: the next read of the chat finds it (then it counts as sent)
            $m->forceFill(['status' => 'unsure', 'stepAt' => null, 'error' => 'The extension started sending it and never said how it went. The chat is read again to see.'])->save();
            FbmThread::where('id', $m->threadId)->update(['needsRead' => true]);
        }
        foreach (FbmListing::active()->forUser($uid)->where('status', 'posting')->where('stepAt', '<', $old)->get() as $l) {
            $l->forceFill(['status' => 'needs_you', 'stepAt' => null,
                'lastError' => 'The extension started listing it and never said how it went. Look at your Marketplace listings: if it is there, press "It is listed"; if not, press "List it again".'])->save();
        }
        FbmThread::active()->forUser($uid)->whereNotNull('stepAt')->where('stepAt', '<', $old)->update(['stepAt' => null]);
        foreach (FbmListing::active()->forUser($uid)->whereNotNull('detailsStepAt')->where('detailsStepAt', '<', $old)->get() as $l) {
            $tries = $l->detailsTries + 1;
            $l->forceFill(['detailsStepAt' => null, 'detailsTries' => min(255, $tries), 'needsDetails' => $tries < FbmImport::MAX_TRIES && $l->needsDetails])->save();
        }
        // (2026-12-24) presses on Your listings, a buyer's profile, the AI's check of the pages
        foreach (FbmListing::active()->forUser($uid)->whereNotNull('cardStepAt')->where('cardStepAt', '<', $now->copy()->subMinutes(FbmUpkeep::CARD_STEP_MINUTES))->get() as $l) {
            $l->forceFill(['cardStepAt' => null, 'cardTries' => min(255, (int) $l->cardTries + 1), 'cardError' => 'The extension started and never said how it went.'])->save();
        }
        foreach (FbmThread::active()->forUser($uid)->whereNotNull('buyerStepAt')->where('buyerStepAt', '<', $old)->get() as $t) {
            $t->forceFill(['buyerStepAt' => null, 'buyerTries' => min(255, (int) $t->buyerTries + 1)])->save();
        }
        $row = FbmSetting::where('usersId', $uid)->first();
        if ($row && ! empty($row->values['scanStepAt']) && Carbon::parse($row->values['scanStepAt'], 'Asia/Manila')->lt($now->copy()->subMinutes(FbmScan::STEP_MINUTES))) {
            $v = (array) $row->values;
            unset($v['scanStepAt']);
            $v['nextScanAt'] = $now->copy()->timezone('Asia/Manila')->addMinutes(random_int(60, 180))->format('Y-m-d H:i:s');
            $row->values = $v;
            $row->save();
        }
        if ($row && isset($row->values['inboxStepAt']) && Carbon::parse($row->values['inboxStepAt'])->lt($old)) {
            $v = (array) $row->values;
            unset($v['inboxStepAt']);
            $row->values = $v;
            $row->save();
        }
        if ($row && $row->importStepAt && $row->importStepAt->lt($old)) {
            FbmImport::expire($row);
        }
    }

    /** Is a Marketplace step going now (handed out, not reported, not stale)? */
    public static function going(int $uid, Carbon $now): bool
    {
        $since = $now->copy()->subMinutes(self::STEP_MINUTES);
        $row = FbmSetting::where('usersId', $uid)->first();

        return FbmMessage::active()->forUser($uid)->where('status', 'sending')->where('stepAt', '>=', $since)->exists()
            || FbmListing::active()->forUser($uid)->where('status', 'posting')->where('stepAt', '>=', $since)->exists()
            || FbmThread::active()->forUser($uid)->whereNotNull('stepAt')->where('stepAt', '>=', $since)->exists()
            || FbmListing::active()->forUser($uid)->whereNotNull('detailsStepAt')->where('detailsStepAt', '>=', $since)->exists()
            || ($row && isset($row->values['inboxStepAt']) && Carbon::parse($row->values['inboxStepAt'])->gte($since))
            || ($row && $row->importStepAt && $row->importStepAt->gte($since))
            || FbmListing::active()->forUser($uid)->whereNotNull('cardStepAt')->where('cardStepAt', '>=', $now->copy()->subMinutes(FbmUpkeep::CARD_STEP_MINUTES))->exists()
            || FbmThread::active()->forUser($uid)->whereNotNull('buyerStepAt')->where('buyerStepAt', '>=', $since)->exists()
            || ($row && ! empty($row->values['scanStepAt']) && Carbon::parse($row->values['scanStepAt'], 'Asia/Manila')->gte($now->copy()->subMinutes(FbmScan::STEP_MINUTES)));
    }

    private static function none(): array
    {
        return ['task' => null, 'wait' => 900, 'message' => null];
    }

    private static function held(int $seconds, string $message): array
    {
        return ['task' => null, 'wait' => max(60, min(900, $seconds)), 'message' => $message, 'held' => true];
    }

    /**
     * The next Marketplace step: {task, wait, message, held?}. Order: a reply that is due > a
     * chat to read > bringing in what is on Facebook already (FbmImport; outside the hours too)
     * > the inbox (every few minutes in the hours) > a listing to put up > (2026-12-24, Sharer 1.15.0)
     * presses on Your listings > the AI's check of the pages > a buyer's profile. Each step carries
     * the words the AI's check learned (hints).
     */
    public static function nextTask(StudioShareSetting $ss, Carbon $now): array
    {
        if (! self::hasWork($ss)) {
            return self::none();
        }
        if (! self::agentCan($ss)) {
            return self::held(900, 'Download the extension again (Studio > Settings) and reload it: version ' . self::MIN_AGENT . ' is needed for the Marketplace manager.');
        }
        $uid = (int) $ss->usersId;
        $c = self::settings($uid);
        $row = self::row($uid);
        if ($row->pausedUntil && $row->pausedUntil->gt($now)) {
            return self::held((int) $now->diffInSeconds($row->pausedUntil), 'The Marketplace manager is paused until ' . $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A')
                . ($row->pauseReason ? ': ' . $row->pauseReason : '.'));
        }
        self::expireStale($uid, $now);
        if (self::going($uid, $now)) {
            return ['task' => null, 'wait' => 60, 'message' => 'A Marketplace step is still going.'];
        }
        $inHours = self::inHours($c, $now);
        // (2026-12-25) a press of "Check the inbox now": the inbox, then its chats with something new, read outside the hours too
        $checking = ! $inHours && self::checking($row, $now);
        // what is on Facebook already is only read, so it is brought in outside the hours too (FbmImport)
        if (! $inHours && ! FbmImport::pending($row) && ! $checking) {
            $open = self::nextOpen($c, $now);

            return self::held((int) $now->diffInSeconds($open), 'The Marketplace manager works ' . $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00 (Manila).');
        }
        // a short breath after any other step of the extension
        $last = (int) Cache::get(StudioGroupShares::key($ss, 'last'), 0);
        if ($last && $last > $now->getTimestamp() - 60) {
            return ['task' => null, 'wait' => 60, 'message' => 'Next Marketplace step in a minute.'];
        }

        $waits = [];
        foreach ($inHours ? ['sendTask', 'threadTask', 'importTask', 'inboxTask', 'listingTask', 'cardTask', 'scanTask', 'buyerTask'] : ($checking ? ['threadTask', 'importTask', 'inboxTask'] : ['importTask']) as $step) {
            $r = match ($step) {
                'importTask' => FbmImport::task($ss, $uid, $c, $row, $now, $inHours),
                'cardTask' => FbmUpkeep::cardTask($ss, $uid, $c, $row, $now),
                'scanTask' => $c['enabled'] ? FbmScan::task($ss, $uid, $c, $row, $now) : self::none(),
                'buyerTask' => $c['enabled'] ? FbmUpkeep::buyerTask($ss, $uid, $c, $row, $now) : self::none(),
                'sendTask' => self::sendTask($uid, $c, $row, $now, $ss),
                default => self::$step($uid, $c, $row, $now),
            };
            if ($r['task']) {
                // the words the AI's check of Facebook's pages learned, for marketplace.js (FbmScan)
                if (($hints = FbmScan::hints($uid)) !== []) {
                    $r['task']['hints'] = $hints;
                }

                return $r;
            }
            if ($r['message'] !== null) {
                $waits[] = $r;
            }
        }
        if (! $inHours) {
            $open = self::nextOpen($c, $now);

            return self::held((int) $now->diffInSeconds($open), 'The Marketplace manager works ' . $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00 (Manila).');
        }
        $best = null;
        foreach ($waits as $w) {
            if ($best === null || $w['wait'] < $best['wait']) {
                $best = $w;
            }
        }

        return $best ?? self::none();
    }

    private static function sendTask(int $uid, array $c, FbmSetting $row, Carbon $now, ?StudioShareSetting $ss = null): array
    {
        // (2026-12-24) a reply with photos waits for the extension that attaches them (the others still go)
        $photosOk = self::agentPhotos($ss);
        $oldAgent = false;
        $sentToday = FbmMessage::active()->forUser($uid)->where('direction', 'out')->where('status', 'sent')->whereIn('author', ['flow', 'admin'])
            ->where('sentAt', '>=', $now->copy()->timezone('Asia/Manila')->startOfDay())->count();
        $due = FbmMessage::active()->forUser($uid)->where('status', 'queued')->where('dueAt', '<=', $now)->orderBy('dueAt')->orderBy('id')->limit(20)->get();
        foreach ($due as $m) {
            if ($m->author === 'flow' && $sentToday >= $c['repliesPerDay']) {
                return self::held(900, 'Today\'s ' . $c['repliesPerDay'] . ' replies (Settings) are sent; the flows\' next ones go tomorrow.');
            }
            // a chat's messages go in order: never past an earlier one waiting for approval or going
            if (FbmMessage::active()->where('threadId', $m->threadId)->where('id', '<', $m->id)->whereIn('status', ['review', 'queued', 'sending'])->exists()) {
                continue;
            }
            if ($m->photoCount() > 0 && ! $photosOk) {
                $oldAgent = true;
                continue;
            }
            $t = FbmThread::active()->forUser($uid)->find($m->threadId);
            if (! $t || ! self::canOpen($t)) {
                $m->forceFill(['status' => 'failed', 'error' => 'The chat is gone.'])->save();
                continue;
            }
            $lastIn = FbmMessage::active()->where('threadId', $t->id)->where('direction', 'in')->orderByDesc('id')->value('body');
            // what the admin wrote goes as it is; and a chat whose reads keep disagreeing with the extension's (twice "the
            // buyer wrote again" in 2 hours) gets its answer without that check, so a flaky read cannot loop
            $stale = FbmMessage::active()->where('threadId', $t->id)->where('status', 'cancelled')->where('error', self::STALE)
                ->where('updated_at', '>=', $now->copy()->subHours(2))->count();
            $m->forceFill(['status' => 'sending', 'stepAt' => $now])->save();
            $extra = [
                'text' => (string) $m->body, 'lastIn' => $lastIn !== null ? mb_substr((string) $lastIn, 0, 600) : '',
                'force' => $m->author === 'admin' || $stale >= 2, 'again' => $m->tries > 0,
            ];
            // (2026-12-24) its photos, downloaded by the extension's worker (as a new listing's), attached in the chat
            $media = [];
            foreach (array_values((array) ($m->photos ?? [])) as $i => $p) {
                if (is_array($p) && ! empty($p['path'])) {
                    $media[] = ['mediaUrl' => self::messagePhotoUrl($m, $i), 'mediaKind' => 'image', 'mime' => (string) ($p['mime'] ?? 'image/jpeg'),
                        'fileName' => (string) ($p['name'] ?? 'photo.jpg'), 'sizeBytes' => (int) ($p['sizeBytes'] ?? 0)];
                }
            }
            if ($media) {
                $extra['media'] = $media;
            }

            return ['task' => self::chatTask($t, 'ms-' . $m->id, 'mp_send', $extra), 'wait' => 60,
                'message' => 'Answering ' . ($t->buyerName ?: 'a buyer') . ' on Marketplace' . ($media ? ' (with ' . count($media) . ' photo' . (count($media) === 1 ? '' : 's') . ')' : '')];
        }
        if ($oldAgent) {
            $other = FbmMessage::active()->forUser($uid)->where('status', 'queued')->where('dueAt', '>', $now)->min('dueAt');

            return self::held($other ? (int) $now->diffInSeconds(Carbon::parse($other), false) : 900,
                'A reply with photos waits: download the Sharer extension again (Studio > Settings) and reload it. Version ' . self::PHOTO_AGENT . ' attaches photos in the chat.');
        }
        $next = FbmMessage::active()->forUser($uid)->where('status', 'queued')->min('dueAt');
        if ($next) {
            $at = Carbon::parse($next);

            return ['task' => null, 'wait' => max(30, (int) $now->diffInSeconds($at, false)), 'message' => 'Next Marketplace reply at ' . $at->copy()->timezone('Asia/Manila')->format('g:i A') . '.'];
        }

        return ['task' => null, 'wait' => 900, 'message' => null];
    }

    private static function threadTask(int $uid, array $c, FbmSetting $row, Carbon $now): array
    {
        // (the chats there before, read quietly, are FbmImport's while it brings them in; 1.14.1: after
        // that, a chat from before a read finds is read quietly here, after the ones with something new)
        $q = fn () => self::inInbox(self::openable(FbmThread::active()->forUser($uid)->where('needsRead', true)->whereNull('stepAt')->where('readTries', '<', self::MAX_TRIES)), $uid, false);
        $t = $q()->where('importRead', false)->orderBy('lastMessageAt')->orderBy('id')->first()
            ?? (FbmImport::pending($row) ? null : $q()->where('importRead', true)->orderByDesc('lastMessageAt')->orderBy('id')->first());
        if (! $t) {
            return ['task' => null, 'wait' => 900, 'message' => null];
        }
        $t->forceFill(['stepAt' => $now])->save();

        return ['task' => self::chatTask($t, 'mt-' . $t->id, 'mp_thread'),
            'wait' => 60, 'message' => 'Reading the Marketplace chat with ' . ($t->buyerName ?: 'a buyer')];
    }

    private static function inboxTask(int $uid, array $c, FbmSetting $row, Carbon $now): array
    {
        // (2026-12-25, the user: "in the marketplace inbox can you have a button to recheck inbox manually"): "Check the inbox now"
        // reads it at the next step, before its time, outside the hours and with the manager off too (reading only: nothing is answered
        // outside the hours, and with the manager off the chats it finds are read quietly)
        $asked = self::inboxAsked($row);
        if (! $asked && (! $c['enabled'] || ! self::inHours($c, $now))) {
            return ['task' => null, 'wait' => 900, 'message' => null];
        }
        $at = $row->inboxReadAt ? $row->inboxReadAt->copy()->addMinutes($c['inboxEvery']) : null;
        if (! $asked && $at && $at->gt($now)) {
            return ['task' => null, 'wait' => (int) $now->diffInSeconds($at), 'message' => 'Next Marketplace inbox read at ' . $at->copy()->timezone('Asia/Manila')->format('g:i A') . '.'];
        }
        $v = (array) $row->values;
        if (is_array($v['inboxAi'] ?? null)) {
            if (! FbmImport::aiLate($row, $now, 'inboxAi')) {
                return ['task' => null, 'wait' => 60, 'message' => 'The AI is reading your Marketplace inbox.'];
            }
            FbmImport::readInboxWithAi($uid, $now, false);   // fb:marketplace is not running: read again without it
            $row->refresh();
            $v = (array) $row->values;
        }
        $v['inboxStepAt'] = $now->toDateTimeString();
        unset($v['inboxNow']);   // asked for once: a step that fails is asked for again with the button
        $row->values = $v;
        $row->save();

        return ['task' => ['id' => 'mi-' . $uid, 'type' => 'mp_inbox', 'max' => 40] + self::inboxUrls($row),
            'wait' => 60, 'message' => 'Reading the Marketplace inbox'];
    }

    /** How long a press of "Check the inbox now" keeps its reads going outside the hours (the inbox, then its chats with something new). */
    public const CHECK_MINUTES = 20;

    /** "Check the inbox now" (the Inbox page): the inbox is read at the extension's next step. */
    public static function checkInboxNow(int $uid, Carbon $now): void
    {
        $row = self::row($uid);
        $v = (array) $row->values;
        $v['inboxNow'] = $v['inboxCheckAt'] = $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        $row->values = $v;
        $row->save();
    }

    /** Is a check of the inbox asked for and not handed to the extension yet? */
    public static function inboxAsked(?FbmSetting $row): bool
    {
        return $row !== null && ! empty(((array) $row->values)['inboxNow']);
    }

    /** Within CHECK_MINUTES of a press of "Check the inbox now": the reads it starts go on outside the hours. */
    public static function checking(?FbmSetting $row, Carbon $now): bool
    {
        $at = $row ? (((array) $row->values)['inboxCheckAt'] ?? null) : null;

        return is_string($at) && $at !== '' && Carbon::parse($at, 'Asia/Manila')->gt($now->copy()->subMinutes(self::CHECK_MINUTES));
    }

    /**
     * Where the inbox is read (1.14.0): where the chats were found the last time (values.inboxSource), else the
     * inbox page and then, when it shows no chat with its address, Messenger's "Marketplace" chats.
     * @return array{url: string, alsoUrl?: string}
     */
    public static function inboxUrls(FbmSetting $row): array
    {
        return match (((array) $row->values)['inboxSource'] ?? null) {
            'messenger' => ['url' => self::MESSENGER_URL],
            'inbox' => ['url' => self::INBOX_URL],
            default => ['url' => self::INBOX_URL, 'alsoUrl' => self::MESSENGER_URL],
        };
    }

    /** Can a step open this chat: its address, or (1.14.0) its row in the inbox to press. */
    public static function canOpen(?FbmThread $t): bool
    {
        return $t !== null && ((string) $t->threadUrl !== '' || trim((string) (((array) ($t->context ?? []))['open']['name'] ?? '')) !== '');
    }

    /**
     * Only the chats a step can open (their address, or their row to press). 1.14.1: by the JSON value
     * itself, never a LIKE on the column's text (MySQL writes its JSON type as {"open": {"name": ...}}).
     */
    public static function openable($query)
    {
        return $query->where(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('threadUrl')->where('threadUrl', '!=', ''))
            ->orWhere(fn ($w) => $w->whereNotNull('context->open->name')->where('context->open->name', '!=', '')));
    }

    /**
     * The step for one chat: its own address, else (1.14.0) the page its row is on and the row to press
     * (open {name, title, role}): the inbox page, or Messenger for a chat found there.
     */
    public static function chatTask(FbmThread $t, string $id, string $type, array $more = []): array
    {
        $task = ['id' => $id, 'type' => $type, 'url' => (string) $t->threadUrl, 'buyerName' => (string) $t->buyerName] + $more;
        $ctx = (array) ($t->context ?? []);
        if ((string) $t->threadUrl === '' && is_array($ctx['open'] ?? null)) {
            $task['url'] = ($ctx['source'] ?? '') === 'messenger' ? self::MESSENGER_URL : self::INBOX_URL;
            $task['open'] = ['name' => mb_substr((string) ($ctx['open']['name'] ?? ''), 0, 160), 'title' => mb_substr((string) ($ctx['open']['title'] ?? ''), 0, 200),
                'role' => in_array($t->role, ['selling', 'buying'], true) ? $t->role : ''];
        }

        return $task;
    }

    /** A chat's own address from a step's result (1.14.0: learned once a chat with none was opened), with its key. */
    public static function learnUrl(FbmThread $t, string $url): void
    {
        if ($url === '' || ! preg_match('#^https://(www\.|web\.|m\.)?(facebook|messenger)\.com/#i', $url) || $url === (string) $t->threadUrl) {
            return;
        }
        $t->threadUrl = mb_substr($url, 0, 500);
        // its own key from now on (so the next inbox read finds it by its address), when no other chat has it
        if (preg_match('#/t/([A-Za-z0-9_.:-]{1,60})/?#', $url, $m) && preg_match('/^(p|a)-/', (string) $t->threadKey)
            && ! FbmThread::where('usersId', $t->usersId)->where('threadKey', $m[1])->where('id', '!=', $t->id)->exists()) {
            $t->threadKey = $m[1];
        }
    }

    /**
     * The chat this inbox row is (1.14.0): by its key; else one with the same buyer and item (a chat first
     * seen without its address, by the AI or by its row, and now with it; or the other way round).
     */
    private static function chatFor(int $uid, string $key, string $name, string $title, bool $linked, \Illuminate\Support\Collection $pool): FbmThread
    {
        $t = FbmThread::where('usersId', $uid)->where('threadKey', $key)->first();
        if ($t) {
            return $t;
        }
        $n = self::normal($name);
        if ($n !== '') {
            $title = self::normal($title);
            foreach ($pool as $x) {
                $bare = (string) $x->threadUrl === '' || preg_match('/^(p|a)-/', (string) $x->threadKey);
                if (! $bare && $linked) {
                    continue;   // two chats with their own address are two chats
                }
                if (self::normal((string) $x->buyerName) === $n && ($title === '' || (string) $x->listingTitle === '' || self::sameWords((string) $x->listingTitle, $title))) {
                    return $x;
                }
            }
        }

        return new FbmThread(['usersId' => $uid, 'threadKey' => mb_substr($key, 0, 60)]);
    }

    private static function listingTask(int $uid, array $c, FbmSetting $row, Carbon $now): array
    {
        $l = FbmListing::active()->forUser($uid)->where('status', 'queued')->orderBy('queuedAt')->orderBy('id')->first();
        if (! $l) {
            return ['task' => null, 'wait' => 900, 'message' => null];
        }
        $today = FbmListing::active()->forUser($uid)->whereNotNull('listedAt')->where('listedAt', '>=', $now->copy()->timezone('Asia/Manila')->startOfDay())->count();
        if ($today >= $c['listingsPerDay']) {
            return self::held(900, 'Today\'s ' . $c['listingsPerDay'] . ' listings (Settings) are up; the next goes tomorrow.');
        }
        $lastAt = FbmListing::active()->forUser($uid)->max('listedAt');
        if ($lastAt && Carbon::parse($lastAt)->addMinutes($c['listingGap'])->gt($now)) {
            $at = Carbon::parse($lastAt)->addMinutes($c['listingGap']);

            return ['task' => null, 'wait' => (int) $now->diffInSeconds($at), 'message' => 'Next Marketplace listing after ' . $at->copy()->timezone('Asia/Manila')->format('g:i A') . '.', 'held' => true];
        }
        $media = [];
        foreach (array_values((array) $l->photos) as $i => $p) {
            $media[] = ['mediaUrl' => self::photoUrl($l, $i), 'mediaKind' => 'image', 'mime' => (string) ($p['mime'] ?? 'image/jpeg'),
                'fileName' => 'photo-' . ($i + 1) . '.' . (pathinfo((string) ($p['path'] ?? ''), PATHINFO_EXTENSION) ?: 'jpg'), 'sizeBytes' => (int) ($p['sizeBytes'] ?? 0)];
        }
        $l->forceFill(['status' => 'posting', 'stepAt' => $now])->save();

        return ['task' => [
            'id' => 'ml-' . $l->id, 'type' => 'mp_list', 'url' => self::CREATE_URL,
            'title' => $l->title, 'price' => (string) (int) round((float) $l->price), 'category' => (string) $l->category,
            'condition' => FbmListing::CONDITIONS[$l->condition] ?? '', 'description' => (string) $l->description,
            'location' => (string) ($l->location ?: $c['location']), 'media' => $media, 'publish' => $c['publish'] === 'auto',
        ], 'wait' => 60, 'message' => 'Listing "' . mb_substr($l->title, 0, 60) . '" on Marketplace'];
    }

    // ==================== reports ====================

    public static function ownsTaskId(string $id): bool
    {
        return (bool) preg_match('/^(ms|mt|mi|ml|mm|mx|md|mb|mc|mk)-\d{1,18}$/', $id);
    }

    /** How a Marketplace step went; the message to show, or null when DS AXIS no longer has it. */
    public static function report(StudioShareSetting $ss, string $id, bool $ok, string $code, string $said, array $result): ?string
    {
        if (! self::installed() || ! preg_match('/^(ms|mt|mi|ml|mm|mx|md|mb|mc|mk)-(\d+)$/', $id, $m)) {
            return null;
        }
        $uid = (int) $ss->usersId;
        $now = self::now();
        if (! $ok && $code === 'fb_limit') {
            $row = self::row($uid);
            $row->forceFill(['pausedUntil' => $now->copy()->addHours(12), 'pauseReason' => 'Facebook said: ' . mb_substr($said, 0, 300)])->save();
            self::log($uid, 'limit', 'Facebook showed a limit (' . mb_substr($said, 0, 200) . '). The Marketplace manager rests for 12 hours.');
        }
        self::forgetCount($uid);

        return match ($m[1]) {
            'ms' => ($msg = FbmMessage::active()->forUser($uid)->find((int) $m[2])) ? self::reportSend($uid, $msg, $ok, $code, $said, $result, $now) : null,
            'mt' => ($t = FbmThread::active()->forUser($uid)->find((int) $m[2])) ? self::reportThread($uid, $t, $ok, $code, $said, $result, $now) : null,
            'mi' => (int) $m[2] === $uid ? self::reportInbox($uid, $ok, $code, $said, $result, $now) : null,
            // what is on Facebook already (FbmImport, 1.13.0)
            'mx' => (int) $m[2] === $uid ? self::reportInbox($uid, $ok, $code, $said, $result, $now, true) : null,
            'mm' => (int) $m[2] === $uid ? FbmImport::reportMine($uid, $ok, $code, $said, $result, $now) : null,
            'md' => ($l = FbmListing::active()->forUser($uid)->find((int) $m[2])) ? FbmImport::reportItem($uid, $l, $ok, $code, $said, $result, $now) : null,
            // 2026-12-24 (Sharer 1.15.0): presses on Your listings, a buyer's profile, the AI's check of the pages
            'mc' => (int) $m[2] === $uid ? FbmUpkeep::reportCard($uid, $ok, $code, $said, $result, $now) : null,
            'mb' => ($t = FbmThread::active()->forUser($uid)->find((int) $m[2])) ? FbmUpkeep::reportBuyer($uid, $t, $ok, $code, $said, $result, $now) : null,
            'mk' => (int) $m[2] === $uid ? FbmScan::report($uid, $ok, $code, $said, $result, $now) : null,
            default => ($l = FbmListing::active()->forUser($uid)->find((int) $m[2])) ? self::reportListing($uid, $l, $ok, $code, $said, $result, $now) : null,
        };
    }

    /**
     * The inbox read: each chat with its last line. $import (mx-, FbmImport): the whole inbox;
     * chats DS AXIS never read are read once quietly (importRead: no flow answers what was written
     * before), and only a chat that moved since DS AXIS last read it is answered as usual.
     * 1.14.0: where the chats were (inbox page or Messenger) is kept for the next reads, what each
     * page showed is kept for the Overview (values.inboxSeen), and when no chat could be read but the
     * page had words, the AI reads them next (values.inboxAi, by fb:marketplace; FbmImport).
     */
    private static function reportInbox(int $uid, bool $ok, string $code, string $said, array $result, Carbon $now, bool $import = false): string
    {
        $row = self::row($uid);
        $first = ! $row->inboxReadAt;
        // (the read before this one: a chat it did not reach that was there already is from before)
        $since = $row->inboxReadAt ? $row->inboxReadAt->copy() : null;
        $v = (array) $row->values;
        unset($v['inboxStepAt']);
        $row->values = $v;
        $row->inboxReadAt = $now;
        $row->save();
        if (! $ok) {
            if ($import) {
                FbmImport::inboxRead($row, false, $said ?: $code);
            }
            self::log($uid, 'error', 'The Marketplace inbox could not be read: ' . ($said ?: $code));

            return 'The inbox could not be read: ' . ($said ?: $code);
        }
        $source = in_array($result['source'] ?? '', ['inbox', 'messenger'], true) ? (string) $result['source'] : '';
        // (the import reads the whole inbox: up to 300 chats; 80 at the regular reads)
        $list = array_slice(array_values(array_filter((array) ($result['threads'] ?? []), 'is_array')), 0, $import ? 300 : 80);
        $got = self::takeChats($uid, $list, $source, $import, $first, $now, $since);
        $seen = count((array) ($result['threads'] ?? []));
        $v = (array) $row->fresh()->values;
        if ($got['taken'] > 0 && $source !== '') {
            $v['inboxSource'] = $source;
        } elseif ($got['taken'] === 0) {
            unset($v['inboxSource']);   // the page the chats were on showed none: both are looked at next time
        }
        $v['inboxSeen'] = self::inboxSketch($result, $now, $got['taken']);
        // no chat read at all, but the page had words: the AI reads them (new words only, at the regular reads)
        $words = $got['taken'] === 0 ? FbmImport::pageWords((string) ($result['text'] ?? '')) : '';
        $ai = $words !== '' && FbmAi::available() && ($import || sha1($words) !== ($v['inboxAiHash'] ?? null));
        if ($ai) {
            $v['inboxAi'] = ['at' => $now->format('Y-m-d H:i:s'), 'words' => mb_substr($words, 0, 30000), 'import' => $import, 'first' => $first, 'source' => $source ?: 'inbox',
                'role' => (string) (($result['seen'] ?? [])['role'] ?? ''), 'since' => $since ? $since->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s') : null];
            $v['inboxAiHash'] = sha1($words);
        }
        $row->values = $v;
        if ($import && $ai) {
            $row->importStepAt = null;   // the step went; the import waits for the AI's read (FbmImport::task)
        }
        $row->save();
        $where = $source === 'messenger' ? ' (in Messenger\'s Marketplace chats)' : '';
        if ($got['taken'] === 0 && FbmThread::active()->forUser($uid)->exists()) {
            FbmScan::issue($uid, 'inbox', 'the inbox read found no chat' . ($ai ? ' (the AI reads its words)' : ''), $now);
        }
        if ($import) {
            if ($ai) {
                $msg = 'Your inbox was read' . $where . ', but no chat could be picked out of it: the AI reads the page next.';
                self::log($uid, 'import', $msg);

                return $msg;
            }
            FbmImport::inboxRead($row, true, $got['taken'] ? '' : self::inboxNote($v['inboxSeen']), $got['taken'], $got['new']);
            $msg = 'Your whole inbox read' . $where . ': ' . $got['taken'] . ' chat(s), ' . $got['new'] . ' new here; ' . $got['quiet'] . ' from before are read one by one (nothing is answered)'
                . ($got['changed'] ? ', ' . $got['changed'] . ' with something new' : '') . '.';
            self::log($uid, $got['taken'] ? 'import' : 'error', $got['taken'] ? $msg : mb_substr('No chat was found in your Marketplace inbox. ' . self::inboxNote($v['inboxSeen']), 0, 1000));

            return $msg;
        }
        $mine = $got['personal'] ? ' ' . $got['personal'] . ' of your own Messenger chat(s) left out (no Marketplace item on their row).' : '';
        $msg = 'Inbox read' . $where . ': ' . $seen . ' chat(s), ' . $got['new'] . ' new, ' . $got['changed'] . ' with something new.' . $mine . ($ai ? ' The AI reads the page next.' : '');
        if ($got['new'] || $got['changed']) {
            self::log($uid, 'inbox', $msg);
        }

        return $msg;
    }

    /**
     * The chats of an inbox read (the extension's, or the AI's: FbmImport::readInboxWithAi): each kept or
     * matched here, and the ones with something new to read. {taken, new, changed, quiet}
     * 1.14.1: each chat's time is the one the inbox shows ("2h", "Dec 5"), in the inbox's own order (the
     * newest first: a chat is never later than the one above it); ours, when later than Facebook's, is put
     * right (fixTime: later than the latest time Facebook's words can mean); $since (the read before): a chat
     * new here whose last message came before that read is one it did not reach, from before: read quietly,
     * never answered by itself.
     */
    public static function takeChats(int $uid, array $list, string $source, bool $import, bool $first, Carbon $now, ?Carbon $since = null): array
    {
        $enabled = self::settings($uid)['enabled'];
        $n = ['taken' => 0, 'new' => 0, 'changed' => 0, 'quiet' => 0, 'notices' => 0, 'personal' => 0];
        $done = [];
        // the chats here a row may be without its address (or the other way round), looked through once
        $pool = FbmThread::active()->forUser($uid)->whereNotNull('buyerName')->where('buyerName', '!=', '')->orderByDesc('id')->limit(500)->get();
        // (2026-12-24) which way round this Facebook writes a day ("12/12/2025", "7 Dec"), from the rows' own times
        FbmImport::learnOrder($uid, FbmImport::orderFrom(array_map(fn ($r) => is_array($r) ? (string) ($r['when'] ?? '') : '', $list)));
        $order = FbmImport::dateOrder($uid);
        $titles = self::titlesOf($uid);
        $floor = null;
        foreach ($list as $r) {
            if (! is_array($r)) {
                continue;
            }
            $key = mb_substr((string) preg_replace('/[^A-Za-z0-9_.:-]/', '', (string) ($r['key'] ?? '')), 0, 60);
            $url = (string) ($r['url'] ?? '');
            $linked = (bool) preg_match('#^https://(www\.|web\.|m\.)?(facebook|messenger)\.com/#i', $url);
            $open = is_array($r['open'] ?? null) ? $r['open'] : [];
            $openName = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($open['name'] ?? ''))), 0, 160);
            // a chat with its own address, or (1.14.0) a row that is only pressed: the buyer's name finds it again
            if ($key === '' || isset($done[$key]) || (! $linked && ($openName === '' || ! preg_match('/^(p|a)-/', $key)))) {
                continue;
            }
            $done[$key] = true;
            // its time as the inbox shows it, and where it is in the inbox's order
            $whenText = mb_substr(trim((string) ($r['when'] ?? '')), 0, 40);
            $name = trim((string) ($r['name'] ?? ''));
            $title = trim((string) ($r['title'] ?? ''));
            $snippet = mb_substr(trim((string) ($r['snippet'] ?? '')), 0, 300);
            // (2026-12-24) one of Facebook's notifications ("New notification" / "Your ad for ... is scheduled or running") or its other boxes: never a chat
            if (FbmImport::notChat($name !== '' ? $name : $openName, $title, $snippet, $uid, $titles) !== null) {
                $n['notices']++;
                continue;
            }
            if ($name !== '' && self::titleLike($titles, $name) && ($title === '' || ! self::titleLike($titles, $title))) {
                // (2026-12-24) a row without the buyer's name: its lines are one place up ("DC Solar Pump · Wala pa po · 7 Dec")
                if ($whenText === '' && $snippet !== '' && mb_strlen($snippet) <= 24 && FbmImport::when($snippet, $now, $order) !== null) {
                    $whenText = $snippet;
                    $snippet = '';
                }
                if ($title !== '') {
                    $snippet = $snippet !== '' ? $snippet : $title;
                }
                [$name, $title] = ['', $name];
            }
            $ownAt = FbmImport::when($whenText, $now, $order);
            if ($ownAt !== null && $ownAt->gt($now)) {
                $ownAt = $now->copy();
            }
            $latest = $ownAt !== null ? FbmImport::whenLatest($whenText, $now, $order) : null;
            $at = $ownAt !== null ? $ownAt->copy() : null;
            if ($floor !== null && ($at === null || $at->gt($floor))) {
                $at = $floor->copy()->subSecond();
            }
            if ($at !== null) {
                $floor = $at->copy();
            }
            // (a quarter of an hour's room: a message that came while that read was going)
            $old = $latest !== null && $since !== null && $latest->lt($since->copy()->subMinutes(15));
            // (2027-01-01) a Messenger row with no item on it is never taken for a chat here by the name alone: it may be
            // your own chat with the same person, whose address would then be kept for their Marketplace chat
            $byName = $source === 'messenger' && $title === '' ? '' : ($name !== '' ? $name : ($title === '' ? $openName : ''));
            $t = self::chatFor($uid, $key, $byName, $title, $linked, $pool);
            $isNew = ! $t->exists;
            // (2027-01-01) a chat DS AXIS took out (one of Facebook's notifications, one of your own chats): never back
            if (! $isNew && $t->delete_status !== 'active') {
                continue;
            }
            // (2027-01-01, the user: "there are times it gets chat history and not marketplace chats") Messenger lists your own
            // chats too, and at times its "Marketplace" was not open yet when the list was read: a chat new here from Messenger
            // comes in only when its row shows a Marketplace item ("Pedro Lim · Mountain bike") or one of your listings
            if ($isNew && $source === 'messenger' && ! self::marketplaceRow($uid, $r, $name, $title, $titles)) {
                $n['personal']++;
                continue;
            }
            if ($isNew) {
                $pool->prepend($t);
            }
            $n['taken']++;
            $unread = ! empty($r['unread']);
            $ctx = (array) ($t->context ?? []);
            if ($linked) {
                self::learnUrl($t, $url);
            } else {
                $ctx['open'] = ['name' => $openName, 'title' => mb_substr(trim((string) ($open['title'] ?? '')), 0, 200)];
            }
            if ($source !== '') {
                $ctx['source'] = $source;
            }
            // (2026-12-24) the time as the row showed it, for a look later
            $ctx['when'] = $whenText;
            $t->context = $ctx;
            if ($name !== '') {
                $t->buyerName = mb_substr($name, 0, 160);
            }
            if ($title !== '') {
                $t->listingTitle = mb_substr($title, 0, 200);
            } elseif (trim((string) $t->listingTitle) === '' && ($l = self::listingNamed($uid, (string) ($r['alt'] ?? '')))) {
                // (1.14.1: the row shows no item, but its picture is named after one of your listings)
                $t->listingTitle = $l->title;
            }
            if (in_array($r['role'] ?? '', ['selling', 'buying'], true)) {
                $t->role = $r['role'];
            } elseif ($isNew && $source === 'messenger') {
                $t->role = 'unsure';   // Messenger's Marketplace chats hold the ones you buy too
            }
            $moved = $isNew ? (! $old && ($unread || ! $first)) : ($snippet !== '' && $snippet !== (string) $t->snippet) || ($unread && ! $t->unread);
            // (2026-12-25) an archived chat is not followed: never read again or answered; something new from the buyer is only noted
            if (! $isNew && $t->archivedAt) {
                if ($moved && ! self::snippetIsOurs($t, $snippet)) {
                    $t->context = array_merge((array) ($t->context ?? []), ['archivedNew' => $now->format('Y-m-d H:i:s')]);
                    $at2 = $ownAt !== null ? $ownAt->copy() : $now->copy();
                    if (! $t->lastMessageAt || $t->lastMessageAt->lt($at2)) {
                        $t->lastMessageAt = $at2;
                    }
                }
                $t->snippet = $snippet ?: $t->snippet;
                $t->unread = $unread;
                $t->save();

                continue;
            }
            if ($unread && ($isNew || $moved)) {
                $t->unseen = true;   // (2026-12-24: Inbox > Unread until you open it here)
            }
            // (something new: when the inbox says, never before what we had)
            $movedAt = $ownAt !== null ? $ownAt->copy() : $now->copy();
            if ($t->lastMessageAt && $t->lastMessageAt->gt($movedAt)) {
                $movedAt = $t->lastMessageAt->copy();
            }
            if ($import) {
                // a new unread chat while the manager is on and already reading the inbox is answered as usual; the rest is from before
                $live = $isNew ? ($unread && ! $first && $enabled && ! $old) : ($moved && $t->readAt !== null);
                $t->snippet = $snippet ?: $t->snippet;
                $t->unread = $unread;
                if ($isNew) {
                    $t->forceFill(['status' => 'open', 'delete_status' => 'active', 'importedAt' => $now, 'lastMessageAt' => $at,
                        'listingId' => self::matchListing($uid, (string) $t->listingTitle), 'context' => array_merge((array) ($t->context ?? []), ['before' => true])]);
                    $n['new']++;
                }
                if ($live && ! self::snippetIsOurs($t, $snippet)) {
                    $t->forceFill(['needsRead' => true, 'importRead' => false, 'readTries' => 0, 'lastMessageAt' => $movedAt]);
                    $n['changed']++;
                } else {
                    self::fixTime($t, $latest, $at);
                    if (! $t->readAt && ! $t->needsRead) {
                        $t->forceFill(['needsRead' => true, 'importRead' => true, 'readTries' => 0]);
                        $n['quiet']++;
                    }
                }
                self::sureRole($t);
                $t->save();

                continue;
            }
            $t->snippet = $snippet ?: $t->snippet;
            $t->unread = $unread;
            if ($isNew) {
                $t->status = 'open';
                $t->delete_status = 'active';
                $t->listingId = self::matchListing($uid, (string) $t->listingTitle);
                $n['new']++;
            }
            if ($moved && ! self::snippetIsOurs($t, $snippet)) {
                $t->needsRead = true;
                $t->readTries = 0;
                $t->lastMessageAt = $movedAt;
                $n['changed']++;
            } elseif ($isNew) {
                // the chats there were before the manager was switched on, or (1.14.1) that the read before did not reach:
                // kept and read once quietly, never answered unless the buyer writes again
                $t->context = array_merge((array) ($t->context ?? []), ['before' => true]);
                $t->lastMessageAt = $at;
                $t->importedAt = $now;
                $t->forceFill(['needsRead' => true, 'importRead' => true, 'readTries' => 0]);
                $n['quiet']++;
            } else {
                self::fixTime($t, $latest, $at);
            }
            self::sureRole($t);
            $t->save();
        }

        return $n;
    }

    /**
     * 1.14.1: a chat's time as the inbox shows it now, when ours is unknown or later than Facebook's (1.14.0
     * took the "19m" on the buyer's picture for it, and an import's chats got the time they came in).
     */
    private static function fixTime(FbmThread $t, ?Carbon $latest, ?Carbon $at): void
    {
        if ($at === null) {
            return;
        }
        if ($t->lastMessageAt === null || ($latest !== null && $t->lastMessageAt->gt($latest->copy()->addMinutes(5)))) {
            $t->lastMessageAt = $at;

            return;
        }
        // (2026-12-24) a day read the wrong way round before ("11/12/2025" taken as 12 November): when none of
        // the chat's messages gave its own time, the row's is the one
        if ($t->exists && $t->lastMessageAt->lt($at->copy()->subDays(2))
            && ! FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->whereNotNull('facebookAt')->exists()) {
            $t->lastMessageAt = $at;
        }
    }

    /**
     * (2027-01-01) Does an inbox row from Messenger show a Marketplace chat? Sharer 1.21.0 says whether its first line was
     * "Buyer · Item" (`dot`), the way Messenger names a Marketplace chat; an older one (and the AI) gives the item as the
     * title. Else only a row that names one of your listings ($name / $title as takeChats has them, the row's picture).
     * Your own chats with friends and family name no item.
     */
    public static function marketplaceRow(int $uid, array $r, string $name, string $title, array $titles): bool
    {
        if (array_key_exists('dot', $r) ? ! empty($r['dot']) : $title !== '') {
            return true;
        }

        return ($name !== '' && self::titleLike($titles, $name)) || ($title !== '' && self::titleLike($titles, $title))
            || self::listingNamed($uid, (string) ($r['alt'] ?? '')) !== null;
    }

    /** Your listings' titles as compared (titleLike), once per inbox read. */
    public static function titlesOf(int $uid): array
    {
        return FbmListing::active()->forUser($uid)->orderByDesc('id')->limit(300)->pluck('title')
            ->map(fn ($x) => self::normal((string) $x))->filter(fn ($x) => mb_strlen($x) >= 6)->values()->all();
    }

    /** A row's line that is one of your listings' titles (the same words, or one the start of the other, 20 letters or more). */
    public static function titleLike(array $titles, string $line): bool
    {
        $want = self::normal($line);
        if (mb_strlen($want) < 6) {
            return false;
        }
        foreach ($titles as $have) {
            if ($have === $want || (min(mb_strlen($have), mb_strlen($want)) >= 20 && (str_starts_with($have, $want) || str_starts_with($want, $have)))) {
                return true;
            }
        }

        return false;
    }

    /** One of your listings by its Facebook id. */
    public static function listingByFbId(int $uid, string $fbId): ?FbmListing
    {
        return preg_match('/^\d{5,20}$/', $fbId) ? FbmListing::active()->forUser($uid)->where('fbListingId', $fbId)->orderByDesc('id')->first() : null;
    }

    /** One of your listings named exactly so (a row's picture name: 1.14.1). */
    private static function listingNamed(int $uid, string $name): ?FbmListing
    {
        $want = self::normal($name);
        if (mb_strlen($want) < 3) {
            return null;
        }
        foreach (FbmListing::active()->forUser($uid)->whereNotIn('status', ['removed'])->orderByDesc('id')->limit(300)->get(['id', 'title']) as $l) {
            if (self::normal($l->title) === $want) {
                return $l;
            }
        }

        return null;
    }

    /**
     * 1.14.1: the listing a chat's first lines name (the chat's header and the listing card at its top):
     * a line that is one of your listings' titles, else a long title in them.
     */
    public static function listingInLines(int $uid, array $lines): ?FbmListing
    {
        // each line, and each part of one ("Maria Santos · Rice thresher", "₱15,000 · Rice thresher")
        $set = [];
        foreach (array_slice(array_values(array_filter($lines, 'is_string')), 0, 40) as $line) {
            $line = mb_substr($line, 0, 300);
            foreach (array_merge([$line], preg_split('/\s+[·•|]\s+/u', $line) ?: []) as $part) {
                if (($x = self::normal($part)) !== '') {
                    $set[$x] = true;
                }
            }
        }
        if ($set === []) {
            return null;
        }
        $text = ' ' . implode(' | ', array_keys($set)) . ' ';
        $best = null;
        foreach (FbmListing::active()->forUser($uid)->whereNotIn('status', ['removed'])->orderByDesc('id')->limit(300)->get(['id', 'title']) as $l) {
            $want = self::normal($l->title);
            if ($want === '') {
                continue;
            }
            if (isset($set[$want])) {
                return $l;
            }
            if ($best === null && mb_strlen($want) >= 10 && str_contains($text, $want)) {
                $best = $l;
            }
        }

        return $best;
    }

    /** A chat about one of your listings is one you sell (a Messenger chat was "unsure" until then). */
    private static function sureRole(FbmThread $t): void
    {
        if ($t->role === 'unsure' && $t->listingId) {
            $t->role = 'selling';
        }
    }

    /**
     * What the inbox pages showed (1.14.0), for the Overview: {at, found, pages: [{kind, path, links, rows,
     * found, bare, folder, tabs, heads, words}]} (the inbox page, then Messenger when it was looked at).
     */
    public static function inboxSketch(array $result, Carbon $now, int $found): array
    {
        $one = fn ($x, int $n) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $x)), 0, $n);
        $all = isset($result['seenAll']) && is_array($result['seenAll']) ? $result['seenAll'] : (isset($result['seen']) && is_array($result['seen']) ? [$result['seen']] : []);
        $pages = [];
        foreach (array_slice($all, 0, 3) as $s) {
            if (! is_array($s)) {
                continue;
            }
            $pages[] = [
                'kind' => ($s['kind'] ?? '') === 'messenger' ? 'messenger' : 'inbox', 'path' => $one($s['path'] ?? '', 120),
                'links' => (int) ($s['links'] ?? 0), 'rows' => (int) ($s['rows'] ?? 0), 'found' => (int) ($s['found'] ?? 0), 'bare' => (int) ($s['bare'] ?? 0),
                'folder' => array_key_exists('folder', $s) && $s['folder'] !== null ? (bool) $s['folder'] : null,
                'tabs' => array_values(array_filter(array_map(fn ($x) => $one($x, 30), array_slice((array) ($s['tabs'] ?? []), 0, 6)))),
                'heads' => array_values(array_filter(array_map(fn ($x) => $one($x, 60), array_slice((array) ($s['heads'] ?? []), 0, 4)))),
                'words' => $one($s['words'] ?? '', 200),
            ];
        }

        return ['at' => $now->format('Y-m-d H:i:s'), 'found' => $found, 'pages' => $pages];
    }

    /** What the inbox pages showed, in a line (the note when no chat was found). */
    public static function inboxNote(array $sketch): string
    {
        $parts = [];
        foreach ((array) ($sketch['pages'] ?? []) as $p) {
            $bits = [($p['kind'] === 'messenger' ? 'Messenger' : 'The inbox page') . ' (' . $p['path'] . ')'];
            if ($p['kind'] === 'messenger' && $p['folder'] === false) {
                $bits[] = 'its "Marketplace" chats did not open';
            }
            $bits[] = $p['links'] . ' chat links, ' . $p['rows'] . ' chat rows';
            if ($p['tabs']) {
                $bits[] = 'tabs "' . implode('", "', $p['tabs']) . '"';
            }
            if ($p['words'] !== '') {
                $bits[] = 'its words begin "' . mb_substr($p['words'], 0, 120) . '"';
            }
            $parts[] = implode(', ', $bits);
        }

        return $parts ? 'What it showed: ' . implode('; ', $parts) . '.' : '';
    }

    /** The chat list's last line is what we sent (Facebook shows "You: ..."): nothing new from the buyer. */
    private static function snippetIsOurs(FbmThread $t, string $snippet): bool
    {
        if (! preg_match('/^(you|ikaw)\s*:\s*(.+)$/iu', $snippet, $m)) {
            return false;
        }
        $last = FbmMessage::active()->where('threadId', $t->id ?: 0)->where('direction', 'out')->orderByDesc('id')->value('body');

        return $last !== null && str_starts_with(self::normal((string) $last), rtrim(self::normal($m[2]), '.… '));
    }

    /** Our listing a chat is about, by its title. */
    public static function matchListing(int $uid, string $title): ?int
    {
        $want = self::normal($title);
        if ($want === '') {
            return null;
        }
        $best = null;
        foreach (FbmListing::active()->forUser($uid)->whereIn('status', ['listed', 'sold', 'needs_you', 'posting'])->orderByDesc('id')->limit(300)->get(['id', 'title']) as $l) {
            $have = self::normal($l->title);
            if ($have === $want) {
                return (int) $l->id;
            }
            if ($best === null && $have !== '' && (str_contains($want, $have) || str_contains($have, $want))) {
                $best = (int) $l->id;
            }
        }

        return $best;
    }

    private static function reportThread(int $uid, FbmThread $t, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $t->stepAt = null;
        $ctx = (array) ($t->context ?? []);
        if (! $ok) {
            $t->readTries = min(255, $t->readTries + 1);
            if ($code === 'not_found' || $t->readTries >= self::MAX_TRIES) {
                $t->needsRead = false;
                $t->importRead = false;
            }
            // (1.14.1: why, for the Inbox)
            $ctx['readError'] = ['at' => $now->format('Y-m-d H:i:s'), 'why' => mb_substr($said ?: $code ?: 'The step did not say.', 0, 300), 'last' => ! $t->needsRead];
            $t->context = $ctx;
            $t->save();
            if ($code !== 'not_found') {
                FbmScan::issue($uid, 'chat', 'a chat could not be read (' . mb_substr($said ?: $code, 0, 80) . ')', $now);
            }

            return 'The chat could not be read: ' . ($said ?: $code);
        }
        // a chat that was there before the manager, read the first time: kept, nothing answered (FbmImport)
        $quiet = (bool) $t->importRead;
        $t->importRead = false;
        $t->needsRead = false;
        $t->readTries = 0;
        $t->readAt = $now;
        $t->unread = false;
        self::learnUrl($t, (string) ($result['url'] ?? ''));   // 1.14.0: a chat opened from its row shows its address
        foreach (['buyerName' => 160, 'listingTitle' => 200] as $f => $max) {
            $in = $f === 'buyerName' ? ($result['name'] ?? '') : ($result['title'] ?? '');
            if (trim((string) $in) !== '') {
                $t->{$f} = mb_substr(trim((string) $in), 0, $max);
            }
        }
        // 1.14.1: the listing the chat is about: the link at its top (one of yours, by its Facebook id), else its first lines
        $item = is_array($result['item'] ?? null) ? $result['item'] : [];
        $itemId = (string) ($item['id'] ?? '');
        if (($mine = self::listingByFbId($uid, $itemId)) !== null) {
            $t->listingId = $mine->id;
            // (the chat's header names it as Facebook does; else, or when the header's words are not that listing's (2026-12-24), your listing's title)
            $t->listingTitle = trim((string) ($result['title'] ?? '')) !== '' && self::titleLike([self::normal((string) $mine->title)], (string) $t->listingTitle)
                ? $t->listingTitle : $mine->title;
            self::sureRole($t);
        } elseif (trim((string) ($item['title'] ?? '')) !== '' && trim((string) $t->listingTitle) === '') {
            $t->listingTitle = mb_substr(trim((string) $item['title']), 0, 200);
        }
        if (! $t->listingId && $t->listingTitle) {
            $t->listingId = self::matchListing($uid, (string) $t->listingTitle);
        }
        if (! $t->listingId && ($named = self::listingInLines($uid, (array) ($result['top'] ?? []))) !== null) {
            $t->listingId = $named->id;
            $t->listingTitle = $t->listingTitle ?: $named->title;
        }
        if (preg_match('/^\d{5,20}$/', $itemId)) {
            $ctx['itemId'] = $itemId;
        }
        // (2026-12-24, Sharer 1.15.0) the buyer's profile: its address, read once later (FbmUpkeep::buyerTask)
        $profile = FbmUpkeep::profileAddress(is_array($result['profile'] ?? null) ? $result['profile'] : []);
        if ($profile['url'] !== null && $profile['url'] !== (string) $t->buyerProfileUrl) {
            $t->buyerProfileUrl = $profile['url'];
            $t->buyerFbId = $profile['id'] ?? $t->buyerFbId;
        }
        $messages = (array) ($result['messages'] ?? []);
        $words = trim((string) ($result['text'] ?? ''));
        // no message could be picked out of the chat, but it had words: the AI reads them (fb:marketplace, FbmImport::readChatWithAi)
        $ai = $messages === [] && $words !== '' && FbmAi::available();
        $seen = is_array($result['seen'] ?? null) ? $result['seen'] : [];
        $ctx['readSeen'] = ['at' => $now->format('Y-m-d H:i:s'), 'messages' => count($messages), 'where' => mb_substr((string) ($seen['where'] ?? ''), 0, 20),
            'rows' => (int) ($seen['rows'] ?? 0), 'blocks' => (int) ($seen['blocks'] ?? 0), 'list' => (bool) ($seen['list'] ?? false), 'words' => $words !== '' ? mb_strlen($words) : 0];
        unset($ctx['readError'], $ctx['chatAiError']);
        if ($ai) {
            $ctx['chatAi'] = ['at' => $now->format('Y-m-d H:i:s'), 'words' => mb_substr($words, 0, 12000), 'quiet' => $quiet];
        }
        $t->context = $ctx;
        self::sureRole($t);
        $t->save();
        $news = self::ingest($uid, $t, $messages, $now, $quiet);
        // (2026-12-24) no buyer's name from the chat's top, or one of your listings' titles there: the name Facebook's lines give them
        $buyer = trim((string) ($news['buyer'] ?? ''));
        $had = trim((string) $t->buyerName);
        if ($buyer !== '' && ($had === '' || self::titleLike(self::titlesOf($uid), $had) || self::normal($had) === self::normal((string) $t->listingTitle))) {
            $t->buyerName = mb_substr($buyer, 0, 160);
            $t->save();
        }
        if ($ai) {
            FbmScan::issue($uid, 'chat', 'no message could be picked out of a chat', $now);

            return 'Chat with ' . ($t->buyerName ?: 'a buyer') . ' read, but no message could be picked out of it: the AI reads its words next.';
        }

        return 'Chat with ' . ($t->buyerName ?: 'a buyer') . ' read: ' . $news['in'] . ' new message(s) from them' . ($news['out'] ? ', ' . $news['out'] . ' of yours' : '')
            . ($quiet ? ($t->unanswered ? ' (from before; their last message waits for an answer)' : ' (from before)') : '') . '.';
    }

    /**
     * The messages a read of the chat found, oldest first ([{from: them|me, text}]): the new ones
     * are kept, our queued / unsure ones that are now there count as sent, and what changed moves
     * the chat's flow (FbmEngine::buyerWrote, adminWrote). $quiet: a chat that was there before
     * the manager (FbmImport), read the first time: its messages are kept (imported, no time of
     * their own) and nothing moves; it is marked unanswered when its last message is the buyer's.
     * @return array{in: int, out: int}
     */
    public static function ingest(int $uid, FbmThread $t, array $read, Carbon $now, bool $quiet = false): array
    {
        // 2026-12-24: who wrote each one and when, from Facebook's own line for it; Facebook's lines left out (FbmChatLines)
        FbmImport::learnOrder($uid, FbmImport::orderFrom(FbmChatLines::whens($read)));
        $lines = FbmChatLines::normalize($read, $now, FbmImport::dateOrder($uid));
        $list = [];
        foreach (array_slice($lines, -40) as $r) {
            $dir = $r['from'] === 'them' ? 'in' : 'out';
            $at = $r['at'] && $r['at']->gt($now) ? $now->copy() : $r['at'];
            $list[] = ['direction' => $dir, 'body' => $r['text'], 'fp' => self::fingerprint($dir, $r['text']), 'at' => $at];
        }
        // what we have, oldest first
        $stored = array_reverse(FbmMessage::active()->where('threadId', $t->id)->whereIn('status', ['read', 'sent'])->orderByDesc('id')->limit(40)
            ->pluck('fingerprint')->all());
        [$from, $overlap] = self::newFrom($list, $stored);
        $firstRead = $stored === [];
        $known = array_flip($stored);
        $new = ['in' => 0, 'out' => 0];
        $buyerNew = false;
        $adminNew = false;
        foreach (array_slice($list, $from) as $m) {
            if (! $overlap && isset($known[$m['fp']])) {
                continue; // (the read did not reach what we have: only what we do not have yet is new)
            }
            if ($m['direction'] === 'out') {
                // one of ours that went (sent, or unsure / sending and now seen)
                $ours = FbmMessage::active()->where('threadId', $t->id)->where('direction', 'out')->where('fingerprint', $m['fp'])
                    ->whereIn('status', ['sending', 'unsure', 'sent', 'failed'])->orderByDesc('id')->first();
                if (! $ours) {
                    // the same words shown a little differently (a cut, a link, an emoji): still ours, and its fingerprint becomes the read one
                    $ours = FbmMessage::active()->where('threadId', $t->id)->where('direction', 'out')->whereIn('author', ['flow', 'admin'])
                        ->whereIn('status', ['sending', 'unsure', 'sent', 'failed'])->where('updated_at', '>=', $now->copy()->subDays(3))
                        ->orderByDesc('id')->limit(10)->get()->first(fn ($o) => self::sameWords((string) $o->body, $m['body']));
                    if ($ours) {
                        $ours->fingerprint = $m['fp'];
                    }
                }
                if ($ours) {
                    if ($ours->status !== 'sent') {
                        $ours->forceFill(['status' => 'sent', 'sentAt' => $ours->sentAt ?? $now, 'error' => null]);
                    }
                    $ours->save();
                    continue;
                }
                FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => 'out', 'body' => $m['body'], 'fingerprint' => $m['fp'],
                    'status' => 'sent', 'author' => 'facebook', 'sentAt' => $quiet ? null : $now, 'imported' => $quiet, 'facebookAt' => $m['at'], 'delete_status' => 'active']);
                $new['out']++;
                if (! $firstRead) {
                    $adminNew = true;
                }
                continue;
            }
            FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => 'in', 'body' => $m['body'], 'fingerprint' => $m['fp'],
                'status' => 'read', 'sentAt' => $quiet ? null : $now, 'imported' => $quiet, 'facebookAt' => $m['at'], 'delete_status' => 'active']);
            $new['in']++;
            $buyerNew = true;
        }
        // on a first read only the buyer's messages after our last one are waiting for an answer
        $lastIsTheirs = $list !== [] && end($list)['direction'] === 'in';
        // (2026-12-24) the chat's last message: whose it is, and its time as Facebook's line for it says
        $lastAt = $list !== [] ? end($list)['at'] : null;
        if ($list !== []) {
            $t->lastFrom = $lastIsTheirs ? 'them' : 'me';
        }
        $new['buyer'] = FbmChatLines::buyerOf($lines);
        if ($quiet) {
            // (else its time stays the one the inbox showed: "2h", "Dec 5")
            if ($lastAt) {
                $t->lastMessageAt = $lastAt;
            }
            $t->unanswered = $lastIsTheirs && $t->status === 'open' && ! in_array($t->runStatus, ['active', 'waiting'], true);
            $t->save();

            return $new;
        }
        if ($new['in'] || $new['out']) {
            $t->lastMessageAt = $lastAt ?? $now;
            $t->unanswered = false;
            if ($buyerNew) {
                $t->unseen = true;   // (Inbox > Unread until you open it here)
            }
            $t->save();
        } elseif ($t->isDirty()) {
            $t->save();
        }
        if ($adminNew) {
            FbmEngine::adminWrote($t, $now);
        } elseif ($buyerNew && $lastIsTheirs) {
            FbmEngine::buyerWrote($t, $now);
        }

        return $new;
    }

    /**
     * Where the new messages of a read start: after the place where the end of what we have
     * (its last 3, else 2, else 1 messages in a row) is found, latest first, so a buyer who
     * writes the same words again ("Available pa?") still counts. [index, found].
     */
    public static function newFrom(array $read, array $stored): array
    {
        if ($stored === []) {
            return [0, false];
        }
        $fps = array_column($read, 'fp');
        $s = count($stored);
        for ($need = min(3, $s); $need >= 1; $need--) {
            for ($j = count($fps) - 1; $j >= $need - 1; $j--) {
                $hit = true;
                for ($k = 0; $k < $need; $k++) {
                    if ($fps[$j - $k] !== $stored[$s - 1 - $k]) {
                        $hit = false;
                        break;
                    }
                }
                if ($hit) {
                    return [$j + 1, true];
                }
            }
        }

        return [0, false];
    }

    private static function reportSend(int $uid, FbmMessage $m, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $t = FbmThread::active()->find($m->threadId);
        $m->stepAt = null;
        if ($ok && $t && (string) ($result['url'] ?? '') !== '') {
            self::learnUrl($t, (string) $result['url']);
            $t->save();
        }
        if ($ok && ($result['state'] ?? '') === 'stale') {
            // the buyer wrote again meanwhile: nothing was sent; the flow answers the newer messages
            $m->forceFill(['status' => 'cancelled', 'error' => self::STALE])->save();
            if ($t) {
                // back to the step that wrote it first (the flow's later messages that did not go are written again too),
                // so the newer messages are not taken for an answer to words that never went
                $flow = $m->author === 'flow' && $m->stepId && in_array($t->runStatus, ['active', 'waiting'], true) && $t->flowId ? FbmFlow::active()->find($t->flowId) : null;
                $rewound = $flow && FbmGraph::from($flow->graph)->has((string) $m->stepId);
                if ($rewound) {
                    FbmMessage::active()->where('threadId', $t->id)->where('author', 'flow')->where('status', 'queued')->where('id', '>', $m->id)
                        ->update(['status' => 'cancelled', 'error' => self::STALE]);
                    FbmEngine::rewind($t, (string) $m->stepId, $now);
                }
                self::ingest($uid, $t, (array) ($result['messages'] ?? []), $now);
                $t->refresh();
                if ($rewound && $t->runStatus === 'active') {
                    (new FbmEngine())->advance($t, $now);
                }
            }

            return 'Not sent: the buyer wrote again first, so the answer is written again.';
        }
        if ($ok) {
            $m->forceFill(['status' => 'sent', 'sentAt' => $now, 'error' => null])->save();
            if ($t) {
                $t->lastMessageAt = $now;
                $t->unread = false;
                $t->lastFrom = 'me';   // (2026-12-26) ours is the last message now (the chat's read, when it came, says it exactly)
                $took = isset($result['photos']) ? (int) $result['photos'] : null;
                $t->note('Sent: "' . $m->shown(120) . '"' . ($took !== null && $m->photoCount() > $took ? ' (Facebook took ' . $took . ' of the ' . $m->photoCount() . ' photos)' : ''), $m->stepId);
                $t->save();
                if (! empty($result['messages'])) {
                    self::ingest($uid, $t, (array) $result['messages'], $now);
                }
            }

            return 'Sent to ' . ($t->buyerName ?? 'the buyer') . '.';
        }
        if ($code === 'unsure') {
            $m->forceFill(['status' => 'unsure', 'error' => mb_substr($said ?: 'Send was pressed, then the step broke.', 0, 500)])->save();
            if ($t) {
                $t->forceFill(['needsRead' => true])->save();
            }

            return 'It may have gone: the chat is read again to see.';
        }
        $m->tries = min(255, $m->tries + 1);
        $why = mb_substr($said ?: $code ?: 'It did not go.', 0, 500);
        if (in_array($code, ['no_composer', 'no_composer_blocked'], true)) {
            FbmScan::issue($uid, 'send', 'the message box was not found', $now);
        }
        // (1.16.0) the chat took no photos: the AI's check of the pages looks at the chat sooner
        if (in_array($code, ['no_photo_box', 'photos_not_shown'], true)) {
            FbmScan::issue($uid, 'send', 'the chat\'s photo button was not found', $now);
        }
        if ($m->tries >= self::MAX_TRIES || in_array($code, ['not_found', 'no_composer_blocked'], true)) {
            $m->forceFill(['status' => 'failed', 'error' => $why])->save();
            if ($t) {
                FbmEngine::handoff($t, 'A message could not be sent: ' . $why, $now);
            }

            return 'Not sent (' . $why . '). The chat is handed to you.';
        }
        $m->forceFill(['status' => 'queued', 'dueAt' => $now->copy()->addMinutes(10 * $m->tries), 'error' => $why])->save();

        return 'Not sent (' . $why . '); tried again in ' . (10 * $m->tries) . ' minutes.';
    }

    private static function reportListing(int $uid, FbmListing $l, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $l->stepAt = null;
        $url = (string) ($result['listingUrl'] ?? '');
        if ($url !== '' && preg_match('#^https://(www\.|web\.|m\.)?facebook\.com/marketplace/item/(\d+)#i', $url, $mm)) {
            $l->listingUrl = mb_substr($url, 0, 500);
            $l->fbListingId = $mm[2];
        }
        if ($ok && ($result['state'] ?? 'listed') === 'listed') {
            $l->forceFill(['status' => 'listed', 'listedAt' => $now, 'lastError' => null, 'tries' => 0])->save();
            self::log($uid, 'listing', 'Listed "' . $l->title . '" on Marketplace.', null, (int) $l->id);

            return 'Listed "' . $l->title . '".';
        }
        if ($ok || $code === 'needs_you' || $code === 'unsure') {
            $why = $ok ? 'The form is filled in, in the Facebook tab: look it over and press Publish there, then press "It is listed" here.'
                : ($code === 'unsure' ? ($said ?: 'Publish was pressed, then the step broke.') . ' Look at your Marketplace listings, then press "It is listed" or "List it again".'
                    : ($said ?: 'Finish it in the Facebook tab.'));
            $l->forceFill(['status' => 'needs_you', 'lastError' => mb_substr($why, 0, 500)])->save();
            self::log($uid, 'listing', '"' . $l->title . '" needs you: ' . $why, null, (int) $l->id);

            return '"' . $l->title . '" needs you.';
        }
        $l->tries = min(255, $l->tries + 1);
        $why = mb_substr($said ?: $code ?: 'It was not listed.', 0, 500);
        $l->forceFill(['status' => $l->tries >= self::MAX_TRIES || $code === 'media_too_big' ? 'failed' : 'queued', 'lastError' => $why,
            'queuedAt' => $now->copy()->addMinutes(15)])->save();
        self::log($uid, 'error', '"' . $l->title . '" was not listed: ' . $why, null, (int) $l->id);
        if ($code !== 'media_too_big') {
            FbmScan::issue($uid, 'list', 'a listing could not be put up (' . mb_substr($why, 0, 80) . ')', $now);
        }

        return 'Not listed: ' . $why;
    }

    // ==================== listing photos ====================

    /** Stores an uploaded photo for a listing: [path, mime, name, sizeBytes]. */
    public static function storePhoto(int $uid, \Illuminate\Http\UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $ext = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) ? $ext : 'jpg';
        $path = StudioStorage::newPath($uid, $ext, 'marketplace');
        StudioStorage::putLocalFile($path, $file->getRealPath(), $file->getMimeType() ?: 'image/jpeg');

        return ['path' => $path, 'mime' => $file->getMimeType() ?: 'image/jpeg', 'name' => mb_substr($file->getClientOriginalName(), 0, 120), 'sizeBytes' => (int) $file->getSize()];
    }

    // ==================== flows ====================

    /**
     * The reply flow for a chat (2026-12-24, the user: "reply flows are per product not as a whole"): its listing's own,
     * when it is on. None for a chat about no listing of yours, one where you are the buyer, or one about a listing set
     * as not needed: those are yours to answer.
     */
    public static function flowFor(FbmThread $t): ?FbmFlow
    {
        if ($t->role === 'buying' || ! $t->listingId) {
            return null;
        }
        $l = FbmListing::active()->find($t->listingId);
        if (! $l || $l->notNeeded) {
            return null;
        }

        return self::flowOf($l, true);
    }

    /** A listing's own reply flow (the newest, when two); $on: only when it is switched on. */
    public static function flowOf(FbmListing $l, bool $on = false): ?FbmFlow
    {
        $q = FbmFlow::active()->forUser($l->usersId)->where('listingId', $l->id);
        if ($on) {
            $q->where('isOn', true);
        }

        return $q->orderByDesc('id')->first();
    }
}
