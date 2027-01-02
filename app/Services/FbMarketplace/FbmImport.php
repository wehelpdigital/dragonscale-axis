<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmListing;
use App\Models\FbmMessage;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Marketplace manager (2026-12-23): what is on Facebook already, brought into DS AXIS. It
 * starts by itself the first time the manager is opened (fbm_settings has a row and no
 * importState) as soon as the Sharer extension 1.13.1 asks for work, and again with
 * "Check Facebook again" (Overview). Only reading: nothing is typed or pressed on Facebook
 * but a chat or a listing to open it, so it also goes outside the manager's hours.
 *
 *   listings  mm-<uid>  mp_mine   "Your listings": each listing's address, title, price, what
 *                                 Facebook says about it (Active, Sold...) and its cover photo.
 *                                 New ones come in (importedAt); ones DS AXIS put up are matched
 *                                 by their address (or title) and follow Facebook (sold there:
 *                                 sold here). Read again once a day while the manager is on.
 *            mm-<uid>  mp_mine   (1.13.1) your Marketplace profile (source "profile"), during the
 *                                 import, when "Your listings" showed some without their address:
 *                                 the extension gives your Facebook id (values.fbUserId); the
 *                                 profile only gives addresses (1.13.2: never a listing of its own)
 *   inbox     mx-<uid>  mp_inbox  the whole Marketplace inbox (import: up to 300 chats, its
 *                                 time "2h" / "Dec 5" kept as the chat's last message time;
 *                                 1.14.0: rows with no address of their own too, then Messenger's
 *                                 "Marketplace" chats when the page had none with one; and when no
 *                                 row could be read, the AI reads the page's words: readInboxWithAi)
 *   chats     mt-<id>   mp_thread each chat that was there, read once QUIETLY: no flow answers
 *                                 what was written before (FbMarketplace::ingest $quiet); a chat
 *                                 whose last message is the buyer's is marked unanswered for the
 *                                 admin (answer it, or "Let a flow answer them")
 *             md-<id>   mp_item   each new listing's page: its words, condition, category, place
 *                                 and photos (downloaded from Facebook's servers by fb:marketplace)
 *   done
 */
class FbmImport
{
    /**
     * 1.13.1: cards found by their photo and price too, what the page showed, your Facebook id.
     * 1.13.2: only your own (1.13.1 also took the Marketplace feed's listings of other sellers).
     * 1.13.3: a card also found by its price, its photo loaded or not; a seller's control counts
     * before it fades in; the step lists every card it saw, yours or not (values.mineSketch).
     * 1.13.4: a card with its old price crossed out beside the new one is read (1.13.3 left it
     * out as two cards), Facebook's "Tip: Renew your listing?" line is never its title, and the
     * page's words come too: the AI reads them for any listing of yours it missed (readWithAi).
     * 1.13.5: every listing photo on the page with the words right after it (photoFor), so a
     * listing the AI found, or a card whose photo the extension missed, gets its photo.
     * 1.14.0: the inbox's chats with no address of their own (opened by pressing their row), Messenger's
     * Marketplace chats, what the inbox showed (values.inboxSeen) and the AI reading its words.
     * 1.14.1: a chat's time is its last message's (1.14.0 took the "19m" on the buyer's picture), and a chat
     * read says which listing it is about and sends its words when no message could be picked out of it.
     */
    public const MIN_AGENT = '1.14.1';

    /** Facebook's own lines on a card of Your listings, never a listing's title (as marketplace.js's NOT_TITLE). */
    public const NOT_TITLE = '/^(tip\b|ⓘ|renew your listing|keep your listings up to date|marking items as sold|promotion (completed|ended|running|active)|promoted\b|boosted\b|(listed|posted|nai-?lista|ipinost)\b|this listing (is|was|will)|your listing (is|was|will|has)|we (removed|limited)|needs attention|i-?renew'
        // 2026-12-24: a card's "Promote now" / "Promote again" button was taken for its title
        . '|(promote|boost|i-?promote|i-?boost)( (now|again|it|listing|this listing|ngayon|ulit))?$|renew( listing| now)?$|relist( this item)?$|mark as (sold|available|pending|in stock|out of stock)$|share$|edit listing$|more options\b)/iu';

    /**
     * A line that is never a listing's title: one of Facebook's own (NOT_TITLE), also behind a dot or a
     * sign ("· Listed on 20/11/2025", 2026-12-24), or only a date.
     */
    public static function notTitle(string $title, ?int $uid = null): bool
    {
        $t = trim((string) preg_replace('/^[^\p{L}\p{N}ⓘ]+/u', '', $title));

        return $t === '' || preg_match(self::NOT_TITLE, $t) === 1 || preg_match('#^[\d\s/.,:-]+$#u', $t) === 1
            // (2026-12-24) or one of Facebook's notifications ("Your ad for ... is scheduled or running")
            || preg_match(self::NOTICE_TEXT, $t) === 1
            // (2026-12-24) or a line the AI's check of Facebook's pages learned is one of Facebook's own (FbmScan)
            || ($uid !== null && FbmScan::learned($uid, 'notTitle', $t));
    }

    /**
     * 2026-12-24 (the user: "marketplace manager captured notification not from marketplace"): the names of Facebook's
     * own boxes (its "New notification" pop-up, its business tools), never a buyer's (as marketplace.js's NOT_CHAT).
     */
    public const NOT_CHAT_NAME = '/^(?:(?:\d+\s+)?(?:new|unread|bagong)\s+)?(?:notifications?|abiso|mga abiso)$|^(?:facebook|meta|messenger|facebook marketplace|marketplace|meta business suite|business suite|meta for business|ads manager|meta ads|facebook ads|meta verified|facebook pay|meta pay|facebook security|security alert)$/iu';

    /** Facebook's own notification sentences ("Your ad for ... is scheduled or running", "... reacted to your post"), never a chat's item or message. */
    public const NOTICE_TEXT = '/^your (?:ad|ads|boost|boosted (?:post|reel|video)|page|post|reel|story|video|event|fundraiser|profile|account)\b.{0,120}\b(?:is|was|has|have|got|reached|scheduled|running|approved|rejected|ended|completed|live|performing|under review|not approved|paused)\b'
        . '|\bis scheduled or running\b|\b(?:reacted to|commented on|replied to) your\b|\b(?:mentioned|tagged) you\b|\bsent you a friend request\b|\baccepted your friend request\b|\binvited you to\b'
        . '|\bhas a birthday\b|\bmemories with\b|\bis live now\b|\bwent live\b|\bnew login\b|\blogged in from\b|\bpeople you may know\b|\bsuggested for you\b/iu';

    /**
     * A row of the inbox that is not a Marketplace chat: one of Facebook's notifications or other boxes on the page
     * ("New notification" / "Your ad for Oops, Mine Co. is scheduled or running." / "1m" came in as a chat with the
     * Sharer extension 1.14.0-1.17.0). The name is one of Facebook's own (NOT_CHAT_NAME, or learned as such: FbmScan
     * notChat), or the row's item is a notification's sentence (its last line too, when it shows no item of its own),
     * never when that item is one of your listings ($titles: FbMarketplace::titlesOf). What it was, or null for a chat.
     */
    public static function notChat(string $name, string $title, string $snippet, ?int $uid = null, ?array $titles = null): ?string
    {
        $one = fn ($x) => trim((string) preg_replace('/\s+/u', ' ', $x));
        [$name, $title, $snippet] = [$one($name), $one($title), $one($snippet)];
        if ($name !== '' && (preg_match(self::NOT_CHAT_NAME, $name) === 1 || ($uid !== null && FbmScan::learned($uid, 'notChat', $name)))) {
            return $name . ($title !== '' ? ': ' . $title : ($snippet !== '' ? ': ' . $snippet : ''));
        }
        if ($title !== '' && $titles !== null && FbMarketplace::titleLike($titles, $title)) {
            return null;
        }
        if ($title !== '' && preg_match(self::NOTICE_TEXT, $title) === 1) {
            return $title;
        }
        if (($title === '' || $title === $snippet) && $snippet !== '' && preg_match(self::NOTICE_TEXT, $snippet) === 1) {
            return $snippet;
        }

        return null;
    }

    /**
     * The "chats" that were one of Facebook's notifications (notChat), out of DS AXIS: the chat and its messages,
     * out of any flow, each logged. The migration 2026_12_24_600000 runs it once per admin. @return int how many
     */
    public static function takeOutNotices(int $uid): int
    {
        $titles = FbMarketplace::titlesOf($uid);
        $out = 0;
        foreach (FbmThread::where('usersId', $uid)->where('delete_status', 'active')->orderBy('id')->get() as $t) {
            $open = (array) ((((array) ($t->context ?? []))['open'] ?? null) ?: []);
            $what = self::notChat((string) ($t->buyerName ?: ($open['name'] ?? '')), (string) $t->listingTitle, (string) $t->snippet, $uid, $titles);
            // (a chat you or a flow wrote in is a real one, whatever its row said)
            if ($what === null || FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->whereIn('author', ['flow', 'admin'])->exists()) {
                continue;
            }
            FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->update(['delete_status' => 'deleted']);
            $t->forceFill(['delete_status' => 'deleted', 'runStatus' => in_array($t->runStatus, ['active', 'waiting'], true) ? 'stopped' : $t->runStatus, 'nextAt' => null,
                'needsRead' => false, 'unread' => false, 'unseen' => false, 'unanswered' => false])->save();
            FbMarketplace::log($uid, 'inbox', '"' . mb_substr($what, 0, 120) . '" was taken out of the Inbox: it was one of Facebook\'s notifications, not a Marketplace chat.', (int) $t->id);
            $out++;
        }

        return $out;
    }

    /**
     * (2027-01-01) The admin's own Messenger chats that came in as Marketplace chats, out of DS AXIS (the chat and its
     * messages, out of any flow, each logged): found in Messenger (context.source), and nothing in them names a
     * Marketplace item (no listing of yours, no item title, no listing link read in the chat), and neither you nor a flow
     * wrote in them here. FbMarketplace::takeChats keeps such chats out from now on. The migration 2027_01_01_100000
     * runs it once per admin. @return int how many
     */
    public static function takeOutPersonal(int $uid): int
    {
        $out = 0;
        foreach (FbmThread::where('usersId', $uid)->where('delete_status', 'active')->whereNull('listingId')->orderBy('id')->get() as $t) {
            $ctx = (array) ($t->context ?? []);
            if (($ctx['source'] ?? '') !== 'messenger' || trim((string) $t->listingTitle) !== '' || ! empty($ctx['itemId']) || $t->role === 'selling'
                || FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->whereIn('author', ['flow', 'admin'])->exists()) {
                continue;
            }
            FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->update(['delete_status' => 'deleted']);
            $t->forceFill(['delete_status' => 'deleted', 'runStatus' => in_array($t->runStatus, ['active', 'waiting'], true) ? 'stopped' : $t->runStatus, 'nextAt' => null,
                'needsRead' => false, 'unread' => false, 'unseen' => false, 'unanswered' => false])->save();
            FbMarketplace::log($uid, 'inbox', 'The chat with ' . ($t->buyerName ?: 'someone') . ' was taken out of the Inbox: it was one of your own Messenger chats, not a Marketplace chat.', (int) $t->id);
            $out++;
        }
        if ($out) {
            FbmWaiting::forget($uid);
        }

        return $out;
    }

    public const MINE_URL = 'https://www.facebook.com/marketplace/you/selling';

    public static function profileUrl(string $fbUserId): string
    {
        return 'https://www.facebook.com/marketplace/profile/' . $fbUserId . '/';
    }

    public const MAX_TRIES = 3;

    /** "Your listings" is read again this often while the manager is on (sold on Facebook: sold here). */
    public const SYNC_HOURS = 24;

    /** Photos downloaded from Facebook per minute (fb:marketplace). */
    public const PHOTOS_PER_RUN = 12;

    public const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    public const STATES = [
        'new' => 'Starts as soon as the Sharer extension asks for work',
        'listings' => 'Reading your listings on Facebook',
        'inbox' => 'Reading your Marketplace inbox',
        'chats' => 'Reading each chat and listing',
        'done' => 'Done',
    ];

    public static function itemUrl(string $fbId): string
    {
        return 'https://www.facebook.com/marketplace/item/' . $fbId . '/';
    }

    public static function agentCan(StudioShareSetting $ss): bool
    {
        return version_compare((string) ($ss->agentVersion ?: '0'), self::MIN_AGENT, '>=');
    }

    /** Something to bring in: the manager was opened (its settings row) and the import is not done. */
    public static function pending(?FbmSetting $row): bool
    {
        return $row !== null && $row->importState !== 'done';
    }

    /** From the top: the listings, the inbox, then each chat and listing ($who: you = "Check Facebook again"). */
    public static function start(int $uid, Carbon $now, string $who = 'you'): FbmSetting
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        unset($v['mineProfile'], $v['mineSeen'], $v['mineAi'], $v['inboxAi'], $v['inboxSource']);   // (the inbox is looked for on both pages again)
        $row->forceFill(['importState' => 'listings', 'importStartedAt' => $now, 'importDoneAt' => null, 'importStepAt' => null, 'importTries' => 0,
            'importNote' => null, 'importCounts' => null, 'values' => $v])->save();
        FbMarketplace::log($uid, 'import', $who === 'you' ? 'You asked to check Facebook again: your listings and chats are read.'
            : 'Bringing in what is on Facebook already: your listings, then your Marketplace chats.');

        return $row;
    }

    private static function nothing(): array
    {
        return ['task' => null, 'wait' => 900, 'message' => null];
    }

    /**
     * The import's next step; once it is done, the day's read of "Your listings" while the
     * manager is on (in its hours). {task, wait, message, held?}
     */
    public static function task(StudioShareSetting $ss, int $uid, array $c, FbmSetting $row, Carbon $now, bool $inHours): array
    {
        if (! self::pending($row)) {
            $due = ! $row->listingsReadAt || $row->listingsReadAt->lt($now->copy()->subHours(self::SYNC_HOURS));
            if ($c['enabled'] && $inHours && $due && self::agentCan($ss)) {
                return self::mineTask($uid, $row, $now, 'Reading your Marketplace listings (the day\'s check)');
            }

            return self::nothing();
        }
        if (! self::agentCan($ss)) {
            return ['task' => null, 'wait' => 900, 'held' => true,
                'message' => 'Download the Sharer extension again (Studio > Settings) and reload it: version ' . self::MIN_AGENT . ' brings in your Facebook listings and chats.'];
        }
        if ($row->importState === null || ! isset(self::STATES[$row->importState])) {
            $row = self::start($uid, $now, 'first');
        }
        if ($row->importState === 'listings') {
            $v = (array) $row->values;
            // 1.13.4: the AI reads the page's words first (fb:marketplace); it waited too long: on without it
            if (is_array($v['mineAi'] ?? null)) {
                if (! self::aiLate($row, $now)) {
                    return ['task' => null, 'wait' => 60, 'message' => 'The AI is reading your listings.'];
                }
                self::readWithAi($uid, $now, false);

                return ['task' => null, 'wait' => 60, 'message' => 'Reading your Marketplace listings'];
            }
            $me = (string) ($v['fbUserId'] ?? '');
            if (! empty($v['mineProfile']) && preg_match('/^\d{5,20}$/', $me)) {
                $row->forceFill(['importStepAt' => $now])->save();

                return ['task' => ['id' => 'mm-' . $uid, 'type' => 'mp_mine', 'url' => self::profileUrl($me), 'max' => 300, 'source' => 'profile'],
                    'wait' => 60, 'message' => 'Reading your listings on your Marketplace profile'];
            }

            return self::mineTask($uid, $row, $now, 'Reading your Marketplace listings');
        }
        if ($row->importState === 'inbox') {
            // 1.14.0: the AI reads the inbox's words first (fb:marketplace); it waited too long: on without it
            if (is_array(((array) $row->values)['inboxAi'] ?? null)) {
                if (! self::aiLate($row, $now, 'inboxAi')) {
                    return ['task' => null, 'wait' => 60, 'message' => 'The AI is reading your Marketplace inbox.'];
                }
                self::readInboxWithAi($uid, $now, false);

                return ['task' => null, 'wait' => 60, 'message' => 'Reading your Marketplace chats'];
            }
            $row->forceFill(['importStepAt' => $now])->save();

            return ['task' => ['id' => 'mx-' . $uid, 'type' => 'mp_inbox', 'max' => 300, 'import' => true] + FbMarketplace::inboxUrls($row),
                'wait' => 60, 'message' => 'Reading your whole Marketplace inbox'];
        }
        // each chat that was there, newest first, then each new listing's page
        $t = FbMarketplace::inInbox(FbMarketplace::openable(FbmThread::active()->forUser($uid)->where('importRead', true)->where('needsRead', true)->whereNull('stepAt')
            ->where('readTries', '<', FbMarketplace::MAX_TRIES)), $uid, false)->orderByDesc('lastMessageAt')->orderBy('id')->first();
        if ($t) {
            $t->forceFill(['stepAt' => $now])->save();

            return ['task' => FbMarketplace::chatTask($t, 'mt-' . $t->id, 'mp_thread'),
                'wait' => 60, 'message' => 'Reading the chat with ' . ($t->buyerName ?: 'a buyer') . ' (from before)'];
        }
        $l = FbmListing::active()->forUser($uid)->needed()->where('needsDetails', true)->whereNull('detailsStepAt')->where('detailsTries', '<', self::MAX_TRIES)
            ->whereNotNull('fbListingId')->orderBy('id')->first();
        if ($l) {
            $l->forceFill(['detailsStepAt' => $now])->save();

            return ['task' => ['id' => 'md-' . $l->id, 'type' => 'mp_item', 'url' => self::itemUrl((string) $l->fbListingId), 'title' => $l->title],
                'wait' => 60, 'message' => 'Reading your listing "' . mb_substr($l->title, 0, 60) . '"'];
        }
        if (FbmThread::active()->forUser($uid)->where('importRead', true)->where('needsRead', true)->whereNotNull('stepAt')->exists()
            || FbmListing::active()->forUser($uid)->where('needsDetails', true)->whereNotNull('detailsStepAt')->exists()) {
            return ['task' => null, 'wait' => 60, 'message' => 'Bringing in your Facebook listings and chats.'];
        }
        self::finish($uid, $row, $now);

        return self::nothing();
    }

    private static function mineTask(int $uid, FbmSetting $row, Carbon $now, string $message): array
    {
        $row->forceFill(['importStepAt' => $now])->save();

        return ['task' => ['id' => 'mm-' . $uid, 'type' => 'mp_mine', 'url' => self::MINE_URL, 'max' => 300], 'wait' => 60, 'message' => $message];
    }

    private static function finish(int $uid, FbmSetting $row, Carbon $now): void
    {
        $n = self::numbers($uid);
        $counts = array_merge((array) ($row->importCounts ?? []), ['unanswered' => $n['unanswered']]);
        $row->forceFill(['importState' => 'done', 'importDoneAt' => $now, 'importStepAt' => null, 'importTries' => 0, 'importCounts' => $counts])->save();
        FbMarketplace::log($uid, 'import', 'Brought in from Facebook: ' . (int) ($counts['listings'] ?? 0) . ' listing(s) (' . (int) ($counts['newListings'] ?? 0) . ' new here), '
            . (int) ($counts['chats'] ?? 0) . ' chat(s) (' . (int) ($counts['newChats'] ?? 0) . ' new here)'
            . ($n['unanswered'] ? '. ' . $n['unanswered'] . ' chat(s) from before wait for an answer (Inbox > Not answered).' : '.'));
    }

    /** The import's step was handed out and never reported: tried again, then the next part. */
    public static function expire(FbmSetting $row): void
    {
        $tries = $row->importTries + 1;
        $row->importStepAt = null;
        $row->importTries = min(255, $tries);
        if ($tries >= self::MAX_TRIES && in_array($row->importState, ['listings', 'inbox'], true)) {
            $v = (array) $row->values;
            unset($v['mineProfile']);
            $row->values = $v;
            $row->importNote = ($row->importState === 'listings' ? 'Your listings' : 'Your inbox') . ' could not be read: the extension never said how it went.';
            $row->importState = $row->importState === 'listings' ? 'inbox' : 'chats';
            $row->importTries = 0;
        }
        $row->save();
    }

    // ==================== what the extension read ====================

    /**
     * mm-<uid>: "Your listings" (or, during the import, your Marketplace profile: source "profile").
     * When "Your listings" showed some without their address and the extension gave your Facebook
     * id, the import looks at your Marketplace profile next (its cards link to each listing) before
     * the inbox, only for those addresses: nothing new comes from it (2026-12-23: what is not on
     * Your listings is not yours to manage). When none was found, what the page showed is the note.
     */
    public static function reportMine(int $uid, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $row = FbMarketplace::row($uid);
        $importing = $row->importState === 'listings';
        $v = (array) $row->values;
        $profile = ! empty($v['mineProfile']) || ($result['source'] ?? '') === 'profile';
        $me = (string) ($result['fbUserId'] ?? '');
        if (preg_match('/^\d{5,20}$/', $me)) {
            $v['fbUserId'] = $me;
        }
        $seenText = self::seenText((array) ($result['seen'] ?? []));
        $row->forceFill(['importStepAt' => null, 'listingsReadAt' => $now]);
        if (! $ok) {
            $why = $said ?: $code ?: 'it did not open';
            if ($importing && $profile) {
                // a second look only: on to the inbox
                unset($v['mineProfile'], $v['mineSeen']);
                $row->forceFill(['importState' => 'inbox', 'importTries' => 0]);
            } elseif ($importing) {
                $row->importTries = min(255, $row->importTries + 1);
                if ($row->importTries >= self::MAX_TRIES || $code === 'not_found') {
                    $row->forceFill(['importState' => 'inbox', 'importTries' => 0, 'importNote' => mb_substr('Your listings could not be read: ' . $why, 0, 500)]);
                }
            }
            $row->values = $v;
            $row->save();
            FbMarketplace::log($uid, 'error', ($profile ? 'Your Marketplace profile' : 'Your Marketplace listings') . ' could not be read: ' . $why);

            return ($profile ? 'Your Marketplace profile' : 'Your listings') . ' could not be read: ' . $why;
        }
        $photos = $profile ? [] : self::photoList((array) ($result['photos'] ?? []));
        $got = self::applyRead($uid, (array) ($result['listings'] ?? []), $profile, $now, $photos);
        $sketch = $profile ? null : self::sketch((array) ($result['seen'] ?? []), $now);
        if ($sketch !== null) {
            $v['mineSketch'] = $sketch;
        }
        $others = $sketch ? max(0, $sketch['cardCount'] - $sketch['ownCount']) : 0;
        $msg = ($profile ? 'Your Marketplace profile read: ' : 'Your listings read: ') . $got['seen'] . ' on Facebook, ' . $got['new'] . ' new here'
            . ($got['changed'] ? ', ' . $got['changed'] . ' changed here to follow Facebook' : '')
            . ($others ? ' (' . $others . ' other card(s) on the page were not yours)' : '') . '.';
        if ($got['seen'] === 0 && $seenText !== '') {
            $msg .= ' What the page showed: ' . $seenText;
        }
        // 1.13.4: on Your listings the AI also reads the page's words (fb:marketplace, a minute or two later), then the import goes on
        $words = $profile ? '' : self::pageWords((string) ($result['text'] ?? ''));
        if ($words !== '' && FbmAi::available()) {
            $v['mineAi'] = ['at' => $now->format('Y-m-d H:i:s'), 'words' => $words, 'photos' => $photos, 'seenText' => mb_substr($seenText, 0, 300)] + $got;
            $row->values = $v;
            $row->save();
            FbMarketplace::log($uid, 'import', mb_substr($msg . ' The AI reads the page next, for any listing of yours the extension missed.', 0, 1000));
            self::afterRead($uid, $profile, $got, $now);

            return $msg;
        }
        $msg .= self::onwards($row, $v, $profile, $got, $seenText);
        $row->values = $v;
        $row->save();
        self::afterRead($uid, $profile, $got, $now);
        if ($got['new'] || $got['changed'] || $importing || $got['seen'] === 0) {
            FbMarketplace::log($uid, $got['seen'] === 0 ? 'error' : 'import', mb_substr($msg, 0, 1000));
        }

        return $msg;
    }

    /**
     * (2026-12-24) After a read of Your listings: one Facebook says expired brings the look for its Renew closer
     * (FbmUpkeep), and a read that found none of the listings you have there is something for the AI's check (FbmScan).
     */
    private static function afterRead(int $uid, bool $profile, array $got, Carbon $now): void
    {
        if ($profile) {
            return;
        }
        if (! empty($got['expired'])) {
            FbmUpkeep::expiredSeen($uid, $now);
        }
        if ($got['seen'] === 0 && FbmListing::active()->forUser($uid)->needed()->where('status', 'listed')->whereNotNull('fbSeenAt')->exists()) {
            FbmScan::issue($uid, 'mine', 'Your listings read found none of your listings', $now);
        }
    }

    /** The listings a read gave: each brought in or matched here. {seen, new, changed, noAddress, expired} */
    private static function applyRead(int $uid, array $listings, bool $profile, Carbon $now, array $photos = []): array
    {
        $seen = 0;
        $new = 0;
        $changed = 0;
        $noAddress = 0;
        $expired = 0;
        $ids = [];
        // (2026-12-24) the listings set as not needed: never read again, nor brought in again by their title
        $skip = FbmListing::active()->forUser($uid)->where('notNeeded', true)->pluck('title')->map(fn ($x) => FbMarketplace::normal((string) $x))->filter()->flip()->all();
        foreach (array_slice($listings, 0, 400) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($r['title'] ?? ''))), 0, 100);
            if ($title === '' || self::notTitle($title, $uid)) {
                continue;
            }
            $fbId = preg_match('/^\d{5,20}$/', (string) ($r['id'] ?? '')) ? (string) $r['id'] : null;
            // (1.15.0) Facebook says it expired, or offers its Renew on the card
            $isExpired = ! empty($r['expired']);
            if ($fbId !== null && isset($ids[$fbId])) {
                continue;
            }
            if ($fbId !== null) {
                $ids[$fbId] = true;
            } else {
                $noAddress++;
            }
            $price = self::price((string) ($r['price'] ?? ''));
            $fbStatus = mb_substr(trim((string) ($r['status'] ?? '')), 0, 60);
            $status = self::statusFrom($fbStatus);
            $image = self::photoAddress((string) ($r['image'] ?? ''));
            if ($image === '') {
                $image = self::photoFor($title, $photos); // 1.13.5: the photo shown with its title
            }
            $seen++;
            $l = self::find($uid, $fbId, $title);
            if (! $l && $profile) {
                // the profile only gives the address of one read on Your listings
                $seen--;

                continue;
            }
            if ($l ? $l->notNeeded : isset($skip[FbMarketplace::normal($title)])) {
                continue;   // set as not needed: left as it is
            }
            if (! $l) {
                $l = self::bringIn($uid, $title, $price, $fbStatus, $status, $fbId, $image, $now);
                $new++;
                if ($isExpired) {
                    $l->forceFill(['fbExpired' => true])->save();
                    $expired++;
                }

                continue;
            }
            if (self::sync($uid, $l, $fbId, $title, $price, $fbStatus, $status, $image, $now, $profile ? null : $isExpired)) {
                $changed++;
            }
            if ($isExpired && ! $profile) {
                $expired++;
            }
        }
        self::matchChats($uid);

        return ['seen' => $seen, 'new' => $new, 'changed' => $changed, 'noAddress' => $noAddress, 'expired' => $expired];
    }

    private static function bringIn(int $uid, string $title, ?float $price, string $fbStatus, string $status, ?string $fbId, string $image, Carbon $now): FbmListing
    {
        return FbmListing::create([
            'usersId' => $uid, 'title' => $title, 'price' => $price ?? 0, 'status' => $status, 'photos' => [],
            'listingUrl' => $fbId ? self::itemUrl($fbId) : null, 'fbListingId' => $fbId, 'importedAt' => $now, 'fbStatus' => $fbStatus ?: null,
            'fbSeenAt' => $now, 'needsDetails' => $fbId !== null, 'photoUrls' => $image !== '' ? [$image] : null,
            'lastError' => $status === 'removed' ? mb_substr('Facebook says: ' . $fbStatus, 0, 500) : null, 'delete_status' => 'active',
        ]);
    }

    /** The chats about a listing brought in. */
    private static function matchChats(int $uid): void
    {
        foreach (FbmThread::active()->forUser($uid)->whereNull('listingId')->whereNotNull('listingTitle')->limit(500)->get() as $t) {
            $id = FbMarketplace::matchListing($uid, (string) $t->listingTitle);
            if ($id) {
                $t->forceFill(['listingId' => $id])->save();
            }
        }
    }

    /**
     * After a read of Your listings (or of the profile) in the import: the profile next for the
     * addresses of the ones without, else on to the inbox. Returns what to add to the read's message.
     */
    private static function onwards(FbmSetting $row, array &$v, bool $profile, array $got, string $seenText): string
    {
        if ($row->importState !== 'listings') {
            return '';
        }
        $counts = (array) ($row->importCounts ?? []);
        $counts = $profile ? $counts : array_merge($counts, ['listings' => $got['seen'], 'newListings' => $got['new']]);
        if (! $profile && $got['noAddress'] > 0 && isset($v['fbUserId'])) {
            // a second look, on your Marketplace profile, before the inbox
            $v['mineProfile'] = true;
            $v['mineSeen'] = mb_substr($seenText, 0, 300);
            $row->forceFill(['importTries' => 0, 'importCounts' => $counts]);

            return ' Your Marketplace profile is looked at next for the address of ' . $got['noAddress'] . ' of them.';
        }
        unset($v['mineProfile']);
        $note = null;
        if ((int) ($counts['listings'] ?? 0) === 0) {
            $shown = $profile && ($v['mineSeen'] ?? '') !== '' ? $v['mineSeen'] : $seenText;
            $note = 'No listings of yours were found on Facebook (Your listings showed none). What Your listings showed: '
                . ($shown !== '' ? $shown : 'nothing the extension could tell.');
        }
        unset($v['mineSeen']);
        $row->forceFill(['importState' => 'inbox', 'importTries' => 0, 'importCounts' => $counts, 'importNote' => $note !== null ? mb_substr($note, 0, 500) : $row->importNote]);

        return '';
    }

    /** The words of Your listings the extension sent (1.13.4), for the AI. */
    public static function pageWords(string $text): string
    {
        $t = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', str_replace("\r", '', $text));
        $t = trim((string) preg_replace("/\n{3,}/", "\n\n", $t));

        return mb_strlen($t) < 20 ? '' : mb_substr($t, 0, 40000);
    }

    /**
     * 1.13.4 (the user: "let's use ai"): the AI reads the words of Your listings the extension sent,
     * every listing of yours on it with its price and status. One the extension missed is brought in
     * (its address from your Marketplace profile next, in the import); one already here follows the
     * AI's price and status. Only a title the page's words show counts. Then the import goes on as
     * after any read. Run by fb:marketplace; $ai false (it waited too long): what the extension read.
     */
    public static function readWithAi(int $uid, Carbon $now, bool $ai = true): ?string
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $wait = $v['mineAi'] ?? null;
        if (! is_array($wait)) {
            return null;
        }
        unset($v['mineAi']);
        $got = ['seen' => (int) ($wait['seen'] ?? 0), 'new' => (int) ($wait['new'] ?? 0), 'changed' => (int) ($wait['changed'] ?? 0), 'noAddress' => (int) ($wait['noAddress'] ?? 0)];
        $read = ['at' => $now->format('Y-m-d H:i:s'), 'found' => 0, 'new' => 0, 'error' => null];
        $kind = 'import';
        try {
            if (! $ai) {
                throw new RuntimeException('it did not read the page in time');
            }
            $more = self::applyAi($uid, FbmAi::readListings((string) ($wait['words'] ?? '')), (string) ($wait['words'] ?? ''), $now, (array) ($wait['photos'] ?? []));
            $read = array_merge($read, ['found' => $more['found'], 'new' => $more['new']]);
            $got['seen'] = max($got['seen'], $more['found']);
            $got['new'] += $more['new'];
            $got['changed'] += $more['changed'];
            $got['noAddress'] += $more['new'];
            if ($more['new'] > 0) {
                FbmScan::issue($uid, 'mine', 'the AI found ' . $more['new'] . ' listing(s) of yours the extension missed', $now);
            }
            $msg = 'The AI read Your listings: ' . $more['found'] . ' of yours on it'
                . ($more['new'] ? ', ' . $more['new'] . ' the extension missed, brought in here' : ', none the extension missed')
                . ($more['changed'] ? ', ' . $more['changed'] . ' changed here to follow it' : '') . '.';
        } catch (\Throwable $e) {
            $read['error'] = mb_substr($e->getMessage(), 0, 200);
            $msg = 'The AI could not read Your listings (' . $read['error'] . '): what the extension read is kept.';
            $kind = 'error';
        }
        $sketch = is_array($v['mineSketch'] ?? null) ? $v['mineSketch'] : ['at' => $read['at'], 'cardCount' => 0, 'ownCount' => 0, 'cards' => []];
        $v['mineSketch'] = array_merge($sketch, ['ai' => $read]);
        $msg .= self::onwards($row, $v, false, $got, (string) ($wait['seenText'] ?? ''));
        $row->values = $v;
        $row->save();
        FbMarketplace::log($uid, $kind, mb_substr($msg, 0, 1000));

        return $msg;
    }

    /** The AI's listings: each brought in or matched here (by its title). {found, new, changed} */
    private static function applyAi(int $uid, array $list, string $words, Carbon $now, array $photos = []): array
    {
        $page = FbMarketplace::normal(str_replace('~~', ' ', $words));
        $here = FbmListing::active()->forUser($uid)->orderByDesc('id')->limit(600)->get();
        $found = 0;
        $new = 0;
        $changed = 0;
        $done = [];
        foreach (array_slice($list, 0, 400) as $r) {
            $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($r['title'] ?? ''))), 0, 100);
            $want = FbMarketplace::normal($title);
            // only a title the page shows (never one the AI made up), and never one of Facebook's lines
            if (mb_strlen($want) < 3 || self::notTitle($title, $uid) || ! str_contains($page, mb_substr($want, 0, 60)) || isset($done[$want])) {
                continue;
            }
            $done[$want] = true;
            $found++;
            $price = self::price((string) ($r['price'] ?? ''));
            $fbStatus = mb_substr(trim((string) ($r['status'] ?? '')), 0, 60);
            $status = self::statusFrom($fbStatus);
            $image = self::photoFor($title, $photos); // 1.13.5: the AI reads words only: the photo shown with its title
            $l = $here->first(fn ($x) => self::sameTitle(FbMarketplace::normal((string) $x->title), $want));
            if ($l && $l->notNeeded) {
                continue;   // (2026-12-24) set as not needed: left as it is
            }
            if (! $l) {
                $here->prepend(self::bringIn($uid, $title, $price, $fbStatus, $status, null, $image, $now));
                $new++;

                continue;
            }
            if ($l->importedAt === null && in_array($l->status, ['draft', 'queued', 'posting'], true)) {
                continue; // one of ours still waiting to be listed
            }
            if (self::sync($uid, $l, null, (string) $l->title, $price, $fbStatus, $status, $image, $now)) {
                $changed++;
            }
        }
        if ($new) {
            self::matchChats($uid);
        }

        return ['found' => $found, 'new' => $new, 'changed' => $changed];
    }

    /**
     * The listing photos on Your listings the extension sent (1.13.5): [{src, near}], only Facebook's
     * own photo servers, near = the words right after each photo (normal()).
     */
    public static function photoList(array $in): array
    {
        $out = [];
        foreach (array_slice($in, 0, 200) as $p) {
            if (! is_array($p)) {
                continue;
            }
            $src = self::photoAddress((string) ($p['src'] ?? ''));
            if ($src === '') {
                continue;
            }
            $near = [];
            foreach (array_slice((array) ($p['near'] ?? []), 0, 5) as $w) {
                $n = FbMarketplace::normal(mb_substr((string) $w, 0, 160));
                if ($n !== '') {
                    $near[] = $n;
                }
            }
            if ($near) {
                $out[] = ['src' => $src, 'near' => $near];
            }
        }

        return $out;
    }

    /** The photo shown right before a listing's title on the page (the first one), else ''. */
    public static function photoFor(string $title, array $photos): string
    {
        $want = FbMarketplace::normal($title);
        if (mb_strlen($want) < 3) {
            return '';
        }
        foreach ($photos as $p) {
            foreach (array_slice((array) ($p['near'] ?? []), 0, 4) as $n) {
                $n = (string) $n;
                if ($n === $want || self::sameTitle($n, $want) || (mb_strlen($want) >= 12 && str_starts_with($n, mb_substr($want, 0, 60)))) {
                    return (string) $p['src'];
                }
            }
        }

        return '';
    }

    /** The same title: the same words, or one the start of the other (a card cut it short). */
    private static function sameTitle(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if ($a === $b) {
            return true;
        }
        $short = mb_strlen($a) < mb_strlen($b) ? $a : $b;
        $long = $short === $a ? $b : $a;

        return mb_strlen($short) >= 24 && str_starts_with($long, $short);
    }

    /** Waiting for the AI's read for more than a quarter of an hour (fb:marketplace not running): the import goes on without it. */
    public static function aiLate(FbmSetting $row, Carbon $now, string $which = 'mineAi'): bool
    {
        $at = ((array) $row->values)[$which]['at'] ?? null;

        return $at !== null && Carbon::parse($at, 'Asia/Manila')->lt($now->copy()->subMinutes(15));
    }

    /** fb:marketplace: the AI reads the listings pages and the inbox pages waiting for it. */
    public static function aiReads(Carbon $now): int
    {
        $n = 0;
        foreach (FbmSetting::whereNotNull('values')->get(['id', 'usersId', 'values']) as $row) {
            $v = (array) $row->values;
            try {
                if (is_array($v['mineAi'] ?? null)) {
                    self::readWithAi((int) $row->usersId, $now);
                    $n++;
                }
                if (is_array($v['inboxAi'] ?? null)) {
                    self::readInboxWithAi((int) $row->usersId, $now);
                    $n++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        // 1.14.1: the chats read with no message picked out of them, by their words
        foreach (FbmThread::active()->whereNotNull('context->chatAi')->orderBy('id')->limit(10)->get() as $t) {
            try {
                self::readChatWithAi($t, $now);
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /**
     * 1.14.1: the AI reads the words of a chat the extension read without picking one message out of it
     * (Facebook drew it in a way it did not know): each message, the buyer's or yours, in order, and the
     * item the chat names. Only messages the words show count. Kept like a read of the chat (ingest; a
     * chat from before quietly). When the AI cannot, the chat says so (context.chatAiError).
     */
    public static function readChatWithAi(FbmThread $t, Carbon $now): ?string
    {
        $ctx = (array) ($t->context ?? []);
        $wait = $ctx['chatAi'] ?? null;
        if (! is_array($wait)) {
            return null;
        }
        unset($ctx['chatAi']);
        $t->context = $ctx;
        $t->save();
        $uid = (int) $t->usersId;
        $words = (string) ($wait['words'] ?? '');
        try {
            $read = FbmAi::readChat($words, (string) $t->buyerName, (string) $t->listingTitle);
        } catch (\Throwable $e) {
            $ctx['chatAiError'] = ['at' => $now->format('Y-m-d H:i:s'), 'why' => mb_substr($e->getMessage(), 0, 200)];
            $t->context = $ctx;
            $t->save();
            FbMarketplace::log($uid, 'error', mb_substr('The AI could not read the chat with ' . ($t->buyerName ?: 'a buyer') . ' (' . $e->getMessage() . ').', 0, 1000), (int) $t->id);

            return null;
        }
        $page = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($words));
        $messages = [];
        foreach ($read['messages'] as $m) {
            // only what the chat's words show (never a message the AI made up)
            $bare = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(mb_substr($m['text'], 0, 80)));
            if ($bare === '' || ! str_contains($page, $bare)) {
                continue;
            }
            $messages[] = $m;
        }
        if (! $t->listingId && $read['item'] !== '' && str_contains($page, preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($read['item'])))) {
            $t->listingTitle = $t->listingTitle ?: mb_substr($read['item'], 0, 200);
            $t->listingId = FbMarketplace::matchListing($uid, $read['item']);
            if ($t->listingId && $t->role === 'unsure') {
                $t->role = 'selling';
            }
        }
        $ctx['readSeen'] = array_merge((array) ($ctx['readSeen'] ?? []), ['messages' => count($messages), 'by' => 'ai']);
        $t->context = $ctx;
        $t->save();
        $news = FbMarketplace::ingest($uid, $t, $messages, $now, ! empty($wait['quiet']));
        $msg = 'The AI read the chat with ' . ($t->buyerName ?: 'a buyer') . ': ' . count($messages) . ' message(s), ' . $news['in'] . ' new from them.';
        FbMarketplace::log($uid, 'inbox', $msg, (int) $t->id);

        return $msg;
    }

    /**
     * 1.14.0: the AI reads the words of the inbox page the extension sent when it could not pick one chat out
     * of it: each chat (the buyer, the item, the last line) is kept like a row with no address of its own, found
     * again by its buyer's name when it is opened. Only a name the page's words show counts. During the import
     * the chats are read next; $ai false (it waited too long): the import goes on without them.
     */
    public static function readInboxWithAi(int $uid, Carbon $now, bool $ai = true): ?string
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $wait = $v['inboxAi'] ?? null;
        if (! is_array($wait)) {
            return null;
        }
        unset($v['inboxAi']);
        $import = ! empty($wait['import']) && $row->importState === 'inbox';
        $read = ['at' => $now->format('Y-m-d H:i:s'), 'found' => 0, 'new' => 0, 'error' => null];
        $got = ['taken' => 0, 'new' => 0, 'changed' => 0, 'quiet' => 0];
        $kind = $import ? 'import' : 'inbox';
        try {
            if (! $ai) {
                throw new RuntimeException('it did not read the page in time');
            }
            $words = (string) ($wait['words'] ?? '');
            $page = FbMarketplace::normal($words);
            $source = ($wait['source'] ?? '') === 'messenger' ? 'messenger' : 'inbox';
            $role = in_array($wait['role'] ?? '', ['selling', 'buying'], true) ? (string) $wait['role'] : '';
            $rows = [];
            foreach (FbmAi::readInbox($words) as $c) {
                $name = FbMarketplace::normal($c['name']);
                // only a name the page shows (never one the AI made up), never a menu's word
                if (mb_strlen($name) < 2 || ! str_contains($page, $name) || preg_match('/^(selling|buying|inbox|chats|marketplace|messages|notifications|you)$/i', $name)) {
                    continue;
                }
                $rows[] = ['key' => 'a-' . substr(sha1($name . '|' . FbMarketplace::normal($c['title'])), 0, 20), 'url' => '', 'name' => $c['name'], 'title' => $c['title'],
                    'snippet' => $c['last'], 'when' => $c['when'], 'unread' => $c['unread'], 'role' => $role, 'open' => ['name' => $c['name'], 'title' => $c['title']]];
            }
            $since = ! empty($wait['since']) ? Carbon::parse((string) $wait['since'], 'Asia/Manila') : null;
            $got = FbMarketplace::takeChats($uid, $rows, $source, $import, $import && ! empty($wait['first']), $now, $since);
            $read = array_merge($read, ['found' => $got['taken'], 'new' => $got['new']]);
            $msg = 'The AI read your Marketplace inbox: ' . $got['taken'] . ' chat(s), ' . $got['new'] . ' new here'
                . ($import ? ($got['quiet'] ? '; ' . $got['quiet'] . ' from before are read one by one (nothing is answered)' : '') : ($got['changed'] ? ', ' . $got['changed'] . ' with something new' : '')) . '.';
        } catch (\Throwable $e) {
            $read['error'] = mb_substr($e->getMessage(), 0, 200);
            $msg = 'The AI could not read your Marketplace inbox (' . $read['error'] . ').';
            $kind = 'error';
        }
        $seen = is_array($v['inboxSeen'] ?? null) ? $v['inboxSeen'] : ['at' => $read['at'], 'found' => 0, 'pages' => []];
        $v['inboxSeen'] = array_merge($seen, ['ai' => $read]);
        if ($got['taken'] > 0) {
            $v['inboxSource'] = ($wait['source'] ?? '') === 'messenger' ? 'messenger' : 'inbox';
        }
        $row->values = $v;
        $row->save();
        if ($import) {
            self::inboxRead($row, true, $got['taken'] ? '' : 'No chat was found in your Marketplace inbox. ' . FbMarketplace::inboxNote($v['inboxSeen']), $got['taken'], $got['new']);
        }
        if ($kind !== 'inbox' || $got['new'] || $got['changed']) {
            FbMarketplace::log($uid, $kind, mb_substr($msg, 0, 1000));
        }

        return $msg;
    }

    /**
     * Every card the extension saw on Your listings (1.13.3), yours or not and why, for the Overview:
     * {at, cardCount, ownCount, cards: [{title, price, own, why}]}, or null from an older extension.
     */
    public static function sketch(array $s, Carbon $now): ?array
    {
        if (! array_key_exists('cards', $s)) {
            return null;
        }
        $cards = [];
        foreach (array_slice((array) $s['cards'], 0, 12) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $one = fn ($k, $n) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($c[$k] ?? ''))), 0, $n);
            $cards[] = ['title' => $one('title', 60), 'price' => $one('price', 30), 'own' => ! empty($c['own']), 'why' => $one('why', 60)];
        }

        return ['at' => $now->format('Y-m-d H:i:s'), 'cardCount' => max(count($cards), (int) ($s['cardCount'] ?? 0)), 'ownCount' => max(0, (int) ($s['ownCount'] ?? 0)), 'cards' => $cards];
    }

    /** What the extension saw on the page, in a line (shown when no listing was found there). */
    public static function seenText(array $s): string
    {
        if (! $s) {
            return '';
        }
        $parts = ['page ' . mb_substr(trim((string) ($s['path'] ?? '')), 0, 120)];
        $parts[] = (int) ($s['links'] ?? 0) . ' listing links, ' . (int) ($s['photos'] ?? 0) . ' photos, ' . (int) ($s['prices'] ?? 0) . ' prices, '
            . (int) ($s['buttons'] ?? 0) . ' "Mark as sold" buttons';
        $heads = array_values(array_filter(array_map(fn ($h) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $h)), 0, 60), array_slice((array) ($s['heads'] ?? []), 0, 6))));
        if ($heads) {
            $parts[] = 'headings "' . implode('", "', $heads) . '"';
        }
        $words = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($s['words'] ?? ''))), 0, 160);
        if ($words !== '') {
            $parts[] = 'its words begin "' . $words . '"';
        }

        return implode('; ', $parts) . '.';
    }

    /** A listing already here: by its Facebook address, else (one with none yet) by its title. */
    private static function find(int $uid, ?string $fbId, string $title): ?FbmListing
    {
        if ($fbId !== null) {
            $l = FbmListing::active()->forUser($uid)->where('fbListingId', $fbId)->orderByDesc('id')->first();
            if ($l) {
                return $l;
            }
        }
        $want = FbMarketplace::normal($title);

        // ones brought in before without an address, or ours whose Publish never said where it went (not one waiting to be listed)
        return FbmListing::active()->forUser($uid)->whereNull('fbListingId')
            ->where(fn ($q) => $q->whereNotNull('importedAt')->orWhereIn('status', ['needs_you', 'failed', 'listed']))
            ->orderByDesc('id')->limit(400)->get()->first(fn ($l) => FbMarketplace::normal((string) $l->title) === $want);
    }

    /**
     * A listing here follows what Facebook says. Ones brought in follow it in everything; ones
     * DS AXIS put up only move forward: sold there is sold here, there after an unsure Publish is
     * listed, but one the admin marked sold or taken down here stays so. True when its status changed.
     */
    private static function sync(int $uid, FbmListing $l, ?string $fbId, string $title, ?float $price, string $fbStatus, string $status, string $image, Carbon $now, ?bool $expired = null): bool
    {
        $imported = $l->importedAt !== null;
        $before = $l->status;
        $l->fbStatus = $fbStatus !== '' ? $fbStatus : $l->fbStatus;
        $l->fbSeenAt = $now;
        if ($expired !== null) {
            $l->fbExpired = $expired;
        }
        if (in_array($l->cardAction, ['sold', 'available'], true)) {
            // (2026-12-24) the inventory asked Facebook to follow it: until that press is made, Facebook is behind, not the listing
            $status = '';
        }
        if ($fbId !== null && ! $l->fbListingId) {
            $l->fbListingId = $fbId;
            $l->listingUrl = $l->listingUrl ?: self::itemUrl($fbId);
            if ($imported && ! $l->detailsAt) {
                $l->needsDetails = true;
            }
        }
        if ($imported) {
            $l->title = $title;
            if ($price !== null) {
                $l->price = $price;
            }
            if (! (array) $l->photos && ! (array) $l->photoUrls && $image !== '') {
                $l->photoUrls = [$image];
            }
        }
        if ($l->status !== 'posting') {
            switch ($status) {
                case 'sold':
                    if ($l->status !== 'sold') {
                        $l->forceFill(['status' => 'sold', 'soldAt' => $l->soldAt ?? $now]);
                    }
                    break;
                case 'listed':
                    if (in_array($l->status, ['needs_you', 'failed'], true) || ($imported && in_array($l->status, ['sold', 'removed', 'draft'], true))) {
                        $l->forceFill(['status' => 'listed', 'listedAt' => $imported ? $l->listedAt : ($l->listedAt ?? $now), 'lastError' => null, 'soldAt' => $imported ? null : $l->soldAt]);
                    }
                    break;
                case 'removed':
                    if ($imported) {
                        $l->forceFill(['status' => 'removed', 'lastError' => mb_substr('Facebook says: ' . $fbStatus, 0, 500)]);
                    } elseif ($l->status === 'listed') {
                        $l->forceFill(['status' => 'needs_you', 'lastError' => mb_substr('Facebook says: "' . $fbStatus . '". Look at it on Facebook.', 0, 500)]);
                    }
                    break;
                case 'draft':
                    if ($imported && $l->status !== 'draft') {
                        $l->status = 'draft';
                    }
                    break;
            }
        }
        $l->save();
        if ($before !== $l->status) {
            FbMarketplace::log($uid, 'listing', '"' . $l->title . '" is ' . mb_strtolower(FbmListing::STATUSES[$l->status] ?? $l->status) . ' now, as on Facebook'
                . ($fbStatus !== '' ? ' ("' . $fbStatus . '")' : '') . '.', null, (int) $l->id);
        }

        return $before !== $l->status;
    }

    /** md-<listingId>: the listing's own page. */
    public static function reportItem(int $uid, FbmListing $l, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $l->detailsStepAt = null;
        if (! $ok) {
            $l->detailsTries = min(255, $l->detailsTries + 1);
            if ($code === 'not_found') {
                $l->needsDetails = false;
                if ($l->importedAt && $l->status === 'listed') {
                    $l->forceFill(['status' => 'removed', 'fbStatus' => 'Not on Facebook any more', 'lastError' => 'Facebook says the listing is not there any more.']);
                }
            } elseif ($l->detailsTries >= self::MAX_TRIES) {
                $l->needsDetails = false;
            }
            $l->save();

            return 'The page of "' . $l->title . '" could not be read: ' . ($said ?: $code);
        }
        if (($result['mine'] ?? null) === false && $l->importedAt) {
            // someone else's listing (its page has a way to message the seller, no seller's controls): not yours to manage
            self::takeOut($uid, $l, 'its page on Facebook is someone else\'s listing (it has "Message seller")');

            return '"' . $l->title . '" is someone else\'s listing: taken out.';
        }
        $first = $l->detailsAt === null;
        $l->needsDetails = false;
        $l->detailsAt = $now;
        $got = [];
        if ($l->importedAt) {
            $desc = trim(mb_substr((string) ($result['description'] ?? ''), 0, 5000));
            if ($desc !== '' && ($first || trim((string) $l->description) === '')) {
                $l->description = $desc;
                $got[] = 'its words';
            }
            if (! $l->condition && ($cond = self::condition((string) ($result['condition'] ?? '')))) {
                $l->condition = $cond;
                $got[] = 'condition';
            }
            if (! $l->category && ($cat = self::category((string) ($result['category'] ?? '')))) {
                $l->category = $cat;
                $got[] = 'category';
            }
            $where = mb_substr(trim((string) ($result['location'] ?? '')), 0, 120);
            if ($where !== '' && ! $l->location) {
                $l->location = $where;
                $got[] = 'place';
            }
            $photos = [];
            foreach (array_slice((array) ($result['photos'] ?? []), 0, 20) as $u) {
                $a = self::photoAddress((string) $u);
                if ($a !== '' && ! in_array($a, $photos, true)) {
                    $photos[] = $a;
                }
            }
            // (2026-12-23) a listing with only the small cover from Your listings gets its page's own, bigger photos
            $small = self::onlyCover((array) $l->photos);
            if ($photos && (! (array) $l->photos || $small)) {
                if ($small) {
                    foreach ((array) $l->photos as $p) {
                        try {
                            StudioStorage::delete($p['path'] ?? null);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                    $l->photos = [];
                }
                $l->photoUrls = array_slice($photos, 0, 10);
                $got[] = count($l->photoUrls) . ' photo(s)' . ($small ? ' (bigger than the cover it had)' : '');
            }
        }
        $l->save();

        return 'Read "' . $l->title . '"' . ($got ? ': ' . implode(', ', $got) : '') . '.';
    }

    /**
     * Its photos are only the small cover Your listings showed (one photo from Facebook, under 600 px wide or of an
     * unknown size), never one the admin added.
     */
    public static function onlyCover(array $photos): bool
    {
        if (count($photos) !== 1) {
            return false;
        }
        $p = (array) reset($photos);

        return str_starts_with((string) ($p['name'] ?? ''), 'facebook-') && (int) ($p['w'] ?? 0) < 600;
    }

    /** A listing brought in that is not yours: out of DS AXIS, its photos with it, its chats no longer about it. */
    public static function takeOut(int $uid, FbmListing $l, string $why): void
    {
        foreach ((array) $l->photos as $p) {
            try {
                StudioStorage::delete($p['path'] ?? null);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $l->forceFill(['delete_status' => 'deleted', 'photos' => [], 'photoUrls' => null, 'needsDetails' => false, 'detailsStepAt' => null])->save();
        FbmThread::where('usersId', $uid)->where('listingId', $l->id)->update(['listingId' => null]);
        FbMarketplace::log($uid, 'import', '"' . mb_substr((string) $l->title, 0, 80) . '" was taken out: ' . $why . '.', null, (int) $l->id);
    }

    /**
     * 2026-12-24 (the user: "not chats are get and not arranged in a good way"): what was read before Facebook's
     * lines were understood, put right once (the migration 2026_12_24_100000):
     *  - the account's way of writing a day, from what was read ("9 December 2026", "Listed on 20/11/2025");
     *  - each chat's messages read again from what was kept (FbmChatLines: who wrote each one and when, without
     *    Facebook's own lines), its time the last message's, whose that is, and whether it waits for you;
     *  - an inbox row read one place up (the item where the buyer's name goes): the item, the buyer's name
     *    and the last message where they belong;
     *  - "listings" that were only Facebook's "· Listed on ..." line, taken out.
     * A chat with a message a flow or you wrote is left as it is. @return array{chats: int, messages: int, listings: int, order: string}
     */
    public static function tidyChats(int $uid): array
    {
        $threads = FbmThread::where('usersId', $uid)->where('delete_status', 'active')->orderBy('id')->get();
        $rowsOf = [];
        $said = [];
        foreach ($threads as $t) {
            $rowsOf[$t->id] = FbmMessage::where('threadId', $t->id)->where('delete_status', 'active')->orderBy('id')->get();
            foreach ($rowsOf[$t->id] as $m) {
                $said[] = ['text' => (string) $m->body];
            }
        }
        $listings = FbmListing::active()->forUser($uid)->orderBy('id')->get();
        self::learnOrder($uid, self::orderFrom(array_merge(FbmChatLines::whens($said), $listings->pluck('title')->map(fn ($x) => (string) $x)->all(),
            $threads->map(fn ($t) => (string) (((array) ($t->context ?? []))['when'] ?? ''))->all())));
        $order = self::dateOrder($uid);
        $out = 0;
        foreach ($listings as $l) {
            if (self::notTitle((string) $l->title)) {
                self::takeOut($uid, $l, 'it was one of Facebook\'s own lines on Your listings, not a listing');
                $out++;
            }
        }
        $titles = FbMarketplace::titlesOf($uid);
        $fixed = 0;
        $made = 0;
        foreach ($threads as $t) {
            $t->refresh();
            $rows = $rowsOf[$t->id];
            $lines = [];
            $ours = $rows->contains(fn ($m) => in_array($m->author, ['flow', 'admin'], true) || ! in_array($m->status, ['read', 'sent'], true));
            if ($rows->isNotEmpty() && ! $ours) {
                $now = $rows->max(fn ($m) => $m->created_at)?->copy()->timezone('Asia/Manila') ?? Carbon::now('Asia/Manila');
                $lines = FbmChatLines::normalize($rows->map(fn ($m) => ['from' => $m->direction === 'in' ? 'them' : 'me', 'text' => (string) $m->body])->all(), $now, $order);
                $same = count($lines) === $rows->count();
                foreach ($lines as $i => $r) {
                    $same = $same && $rows[$i]->body === $r['text'] && ($rows[$i]->direction === 'in') === ($r['from'] === 'them');
                }
                if (! $same) {
                    $imported = $rows->contains(fn ($m) => (bool) $m->imported);
                    FbmMessage::whereIn('id', $rows->pluck('id')->all())->update(['delete_status' => 'deleted']);
                    foreach ($lines as $r) {
                        $dir = $r['from'] === 'them' ? 'in' : 'out';
                        FbmMessage::create(['usersId' => $uid, 'threadId' => $t->id, 'direction' => $dir, 'body' => $r['text'], 'fingerprint' => FbMarketplace::fingerprint($dir, $r['text']),
                            'status' => $dir === 'in' ? 'read' : 'sent', 'author' => $dir === 'out' ? 'facebook' : null, 'imported' => $imported, 'sentAt' => $imported ? null : $now,
                            'facebookAt' => $r['at'] && $r['at']->gt($now) ? $now->copy() : $r['at'], 'delete_status' => 'active']);
                        $made++;
                    }
                }
                if ($lines !== []) {
                    $last = end($lines);
                    $t->lastFrom = $last['from'] === 'them' ? 'them' : 'me';
                    if ($last['at']) {
                        $t->lastMessageAt = $last['at']->gt($now) ? $now->copy() : $last['at'];
                    }
                    if ($t->importedAt) {
                        $t->unanswered = $t->lastFrom === 'them' && $t->status === 'open' && ! in_array($t->runStatus, ['active', 'waiting'], true);
                    }
                }
            }
            $buyer = FbmChatLines::buyerOf($lines);
            // an inbox row read one place up: its first line, the item, was taken for the buyer's name
            $open = trim((string) ((((array) ($t->context ?? []))['open'] ?? [])['name'] ?? ''));
            $nameIsItem = FbMarketplace::titleLike($titles, (string) $t->buyerName);
            $openIsItem = $open !== '' && FbMarketplace::titleLike($titles, $open);
            if (($nameIsItem || $openIsItem) && ! FbMarketplace::titleLike($titles, (string) $t->listingTitle)) {
                $snip = trim((string) $t->snippet);
                if (trim((string) $t->listingTitle) !== '' && ($snip === '' || (mb_strlen($snip) <= 24 && self::when($snip, Carbon::now('Asia/Manila'), $order) !== null))) {
                    $t->snippet = $t->listingTitle;
                }
                $t->listingTitle = $nameIsItem ? $t->buyerName : $open;
                if ($nameIsItem) {
                    $t->buyerName = $buyer !== '' ? mb_substr($buyer, 0, 160) : null;
                }
                $t->listingId = $t->listingId ?: FbMarketplace::matchListing($uid, (string) $t->listingTitle);
            } elseif ($buyer !== '' && (trim((string) $t->buyerName) === '' || $nameIsItem)) {
                $t->buyerName = mb_substr($buyer, 0, 160);
            }
            // a chat tied to one of your listings shows that listing's title when the words it had are not it
            if ($t->listingId && ($l = FbmListing::active()->forUser($uid)->find($t->listingId)) && ! FbMarketplace::titleLike([FbMarketplace::normal((string) $l->title)], (string) $t->listingTitle)) {
                $t->listingTitle = $l->title;
            }
            if ($t->isDirty()) {
                $t->save();
                $fixed++;
            }
        }

        return ['chats' => $fixed, 'messages' => $made, 'listings' => $out, 'order' => $order];
    }

    /** mx-<uid> went: the chats are read next (or, after a few tries, without the inbox). */
    public static function inboxRead(FbmSetting $row, bool $ok, string $why, int $seen = 0, int $new = 0): void
    {
        $row->importStepAt = null;
        if (! $ok) {
            $row->importTries = min(255, $row->importTries + 1);
            if ($row->importTries >= self::MAX_TRIES) {
                $row->forceFill(['importState' => 'chats', 'importTries' => 0, 'importNote' => mb_substr('Your inbox could not be read: ' . $why, 0, 500)]);
            }
            $row->save();

            return;
        }
        $row->forceFill(['importState' => 'chats', 'importTries' => 0, 'importCounts' => array_merge((array) ($row->importCounts ?? []), ['chats' => $seen, 'newChats' => $new])]
            + ($seen === 0 && $why !== '' ? ['importNote' => mb_substr($why, 0, 500)] : []))->save();
    }

    // ==================== the photos ====================

    /** A photo's address on Facebook's own servers (fbcdn.net), or '' (nothing else is ever downloaded). */
    public static function photoAddress(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || ! preg_match('#^https://#i', $url)) {
            return '';
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host !== '' && ($host === 'fbcdn.net' || str_ends_with($host, '.fbcdn.net')) ? $url : '';
    }

    /** fb:marketplace, every minute: the photos of the listings brought in, from Facebook's servers. @return int downloaded */
    public static function fetchPhotos(int $max = self::PHOTOS_PER_RUN): int
    {
        $tried = 0;
        $got = 0;
        foreach (FbmListing::active()->needed()->whereNotNull('photoUrls')->where('needsDetails', false)->orderBy('id')->limit(10)->get() as $l) {
            $urls = array_values((array) $l->photoUrls);
            $photos = array_values((array) $l->photos);
            $left = [];
            foreach ($urls as $u) {
                if (count($photos) >= 10) {
                    break;
                }
                if ($tried >= $max) {
                    $left[] = $u;

                    continue;
                }
                $tried++;
                $p = self::download((int) $l->usersId, (string) $u, count($photos) + 1);
                if ($p) {
                    $photos[] = $p;
                    $got++;
                }
            }
            $l->photos = $photos;
            $l->photoUrls = $left ?: null;
            $l->save();
            if ($tried >= $max) {
                break;
            }
        }

        return $got;
    }

    /** One photo from Facebook's servers, stored with the listing's own: [path, mime, name, sizeBytes] or null. */
    private static function download(int $uid, string $url, int $n): ?array
    {
        if (self::photoAddress($url) === '') {
            return null;
        }
        try {
            $r = Http::timeout(20)->connectTimeout(8)->withOptions(['allow_redirects' => false])
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36', 'Accept' => 'image/webp,image/jpeg,image/png,image/*'])
                ->get($url);
        } catch (\Throwable $e) {
            return null;
        }
        if (! $r->successful()) {
            return null;
        }
        $bytes = $r->body();
        $size = strlen($bytes);
        if ($size < 100 || $size > self::MAX_PHOTO_BYTES) {
            return null;
        }
        // what the bytes are, not what the header says
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
        if ($ext === null) {
            return null;
        }
        try {
            $path = StudioStorage::newPath($uid, $ext, 'marketplace');
            StudioStorage::putBytes($path, $bytes, $mime);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return ['path' => $path, 'mime' => $mime, 'name' => 'facebook-' . $n . '.' . $ext, 'sizeBytes' => $size, 'w' => (int) ($info[0] ?? 0), 'h' => (int) ($info[1] ?? 0)];
    }

    // ==================== Facebook's words ====================

    /** "₱1,500", "PHP 1,500", "₱15K", "Free" (null: no price in it). */
    public static function price(string $text): ?float
    {
        $s = trim($text);
        if ($s === '') {
            return null;
        }
        if (preg_match('/\b(free|libre|walang bayad)\b/iu', $s)) {
            return 0.0;
        }
        // the first price only: "PHP21,000PHP23,000" (the old one beside it) is 21,000
        if (! preg_match('/(\d[\d,]*(?:\.\d+)?)(?:\s*([km])\b)?/iu', $s, $m)) {
            return null;
        }
        $n = (float) str_replace(',', '', $m[1]);
        if (! empty($m[2])) {
            $n *= strtolower($m[2]) === 'k' ? 1000 : 1000000;
        }

        return round(min($n, 100000000), 2);
    }

    /** What Facebook says about a listing, as a status here: listed, sold, draft or removed. */
    public static function statusFrom(string $fb): string
    {
        $s = mb_strtolower(trim($fb));
        if ($s === '') {
            return 'listed';
        }
        if (preg_match('/(\bsold\b|naibenta|nabenta|out of stock|ubos na)/u', $s)) {
            return 'sold';
        }
        if (preg_match('/(declined|rejected|not approved|removed|doesn.t follow|hindi naaprubahan|tinanggihan|deleted)/u', $s)) {
            return 'removed';
        }
        if (preg_match('/\bdraft\b/u', $s)) {
            return 'draft';
        }

        return 'listed';
    }

    /** Facebook's condition words ("Used - Like New", "Bago") as a condition here. */
    public static function condition(string $text): ?string
    {
        $s = mb_strtolower(trim($text));
        if ($s === '') {
            return null;
        }
        if (preg_match('/like new|parang bago|halos bago/u', $s)) {
            return 'used_like_new';
        }
        if (preg_match('/\bfair\b|katamtaman|for parts/u', $s)) {
            return 'used_fair';
        }
        if (preg_match('/\bgood\b|maayos|mabuti/u', $s)) {
            return 'used_good';
        }
        if (preg_match('/\bnew\b|\bbago\b/u', $s)) {
            return 'new';
        }

        return preg_match('/\bused\b|gamit/u', $s) ? 'used_good' : null;
    }

    /** One of Facebook's categories by its words (null when it is not one of them). */
    public static function category(string $text): ?string
    {
        $want = self::catKey($text);
        if ($want === '') {
            return null;
        }
        foreach (FbmListing::CATEGORIES as $c) {
            if (self::catKey($c) === $want) {
                return $c;
            }
        }

        return null;
    }

    private static function catKey(string $s): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', str_replace('&', ' and ', mb_strtolower($s))));
    }

    /**
     * When a chat's last message was, from the inbox's time ("2h", "3d", "1w", "Yesterday",
     * "Mon", "Dec 5", "12:30 PM"); null when it cannot tell. 2026-12-24: also "7 Dec", "7 Dec 2025"
     * and day-first numbers ("12/12/2025" is 12 December where Facebook writes the day first:
     * $order, the account's own way, FbmImport::dateOrder).
     */
    public static function when(string $text, Carbon $now, string $order = 'mdy'): ?Carbon
    {
        $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
        $local = $now->copy()->timezone('Asia/Manila');
        if ($s === '') {
            return null;
        }
        if (in_array($s, ['now', 'just now', 'ngayon', 'ngayon lang'], true)) {
            return $local;
        }
        if (preg_match('/^(\d{1,3})\s?(s|sec|secs|m|min|mins|h|hr|hrs|d|w|wk|wks|mo|mos|y|yr|yrs)$/', $s, $m)) {
            $n = (int) $m[1];
            $unit = $m[2];

            return match (true) {
                in_array($unit, ['s', 'sec', 'secs'], true) => $local->subSeconds($n),
                in_array($unit, ['m', 'min', 'mins'], true) => $local->subMinutes($n),
                in_array($unit, ['h', 'hr', 'hrs'], true) => $local->subHours($n),
                $unit === 'd' => $local->subDays($n),
                in_array($unit, ['w', 'wk', 'wks'], true) => $local->subWeeks($n),
                in_array($unit, ['mo', 'mos'], true) => $local->subMonths($n),
                default => $local->subYears($n),
            };
        }
        if (preg_match('/^(\d{1,2}):(\d{2})\s?(am|pm)?$/', $s, $m)) {
            $h = (int) $m[1] % 12 + (($m[3] ?? '') === 'pm' ? 12 : 0);
            if (($m[3] ?? '') === '') {
                $h = (int) $m[1];
            }
            $at = $local->copy()->setTime(min(23, $h), min(59, (int) $m[2]));

            return $at->gt($local) ? $at->subDay() : $at;
        }
        $day = self::dayOf($s, $local, $order);

        return $day?->setTime(12, 0);
    }

    /**
     * The latest time Facebook's words can mean (1.14.1): "2h" is at least two hours ago, "Yesterday" before
     * today began, "Mon" / "Dec 5" / "7 Dec" before that day ended, "5m" / "12:30 PM" within the minute; null when unknown.
     */
    public static function whenLatest(string $text, Carbon $now, string $order = 'mdy'): ?Carbon
    {
        $at = self::when($text, $now, $order);
        if ($at === null) {
            return null;
        }
        $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
        $local = $now->copy()->timezone('Asia/Manila');
        $latest = match (true) {
            in_array($s, ['yesterday', 'kahapon'], true) => $local->copy()->startOfDay(),
            (bool) preg_match('/^\d{1,3}\s?(s|sec|secs|m|min|mins)$/', $s), (bool) preg_match('/^\d{1,2}:\d{2}/', $s), in_array($s, ['now', 'just now', 'ngayon', 'ngayon lang'], true) => $at->copy()->addMinute(),
            (bool) preg_match('/^\d{1,3}\s?(h|hr|hrs|d|w|wk|wks|mo|mos|y|yr|yrs)$/', $s) => $at->copy(),   // "2h", "3d", "2w", "4mo", "1y": at least that long ago
            default => $at->copy()->endOfDay(),   // a day: "Mon", "Dec 5", "7 Dec", "12/12/2025"
        };

        return $latest->gt($local) ? $local : $latest;
    }

    /**
     * When a message was sent, from Facebook's line for it (2026-12-24, FbmChatLines): "9 December 2026, 04:27",
     * "Wednesday 20:59", "Today at 10:00", "Yesterday 08:15", "20:59", "December 9, 2026 at 4:27 AM"; null when it cannot tell.
     */
    public static function messageTime(string $text, Carbon $now, string $order = 'mdy'): ?Carbon
    {
        $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
        $local = $now->copy()->timezone('Asia/Manila');
        if ($s === '') {
            return null;
        }
        if (! preg_match('/^(.*?)(?:,|\bat\b)?\s*(\d{1,2})[:.](\d{2})\s?(am|pm|a\.m\.|p\.m\.)?$/u', $s, $m)) {
            return self::dayOf($s, $local, $order)?->setTime(12, 0);
        }
        $h = (int) $m[2];
        $ap = str_replace('.', '', $m[4] ?? '');
        if ($ap === 'pm' && $h < 12) {
            $h += 12;
        } elseif ($ap === 'am' && $h === 12) {
            $h = 0;
        }
        if ($h > 23 || (int) $m[3] > 59) {
            return null;
        }
        $date = trim((string) preg_replace('/(,|\bat)$/u', '', trim($m[1])));
        $bare = $date === '' || in_array($date, ['today', 'ngayon'], true);
        $day = $bare ? $local->copy()->startOfDay() : self::dayOf($date, $local, $order);
        if ($day === null) {
            return null;
        }
        $at = $day->copy()->setTime($h, (int) $m[3]);
        if ($date === '' && $at->gt($local->copy()->addMinutes(5))) {
            $at->subDay();   // "20:59" when it is not that late yet: yesterday's
        }

        return $at->gt($local->copy()->addMinutes(5)) ? null : $at;
    }

    /**
     * The day words name, at its start: "Yesterday", "Wednesday" / "Wed" (the last one before today), "7 Dec",
     * "9 December 2026", "Dec 7", "December 9, 2026", "12/12", "12/12/2025" ($order: dmy, else mdy, unless a
     * number over 12 says which); a day with no year is this year's, or last year's when that is still to come.
     */
    public static function dayOf(string $text, Carbon $local, string $order = 'mdy'): ?Carbon
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)), " ,.");
        if (in_array($s, ['yesterday', 'kahapon'], true)) {
            return $local->copy()->subDay()->startOfDay();
        }
        $days = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'lin' => 0, 'lun' => 1, 'mar' => 2, 'miy' => 3, 'huw' => 4, 'biy' => 5, 'sab' => 6];
        if (preg_match('/^([a-z]{3})[a-z]*$/', $s, $m) && isset($days[$m[1]])) {
            $back = ($local->dayOfWeek - $days[$m[1]] + 7) % 7;

            return $local->copy()->subDays($back === 0 ? 7 : $back)->startOfDay();
        }
        // "Wednesday, 9 December 2026": the date after the day's name
        $s = (string) preg_replace('/^(sun|mon|tue|wed|thu|fri|sat)[a-z]*,? (?=\d|[a-z]{3})/', '', $s);
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $month = $d = $year = null;
        if (preg_match('/^(\d{1,2}) ([a-z]{3})[a-z]*\.?(?:,? (\d{4}))?$/', $s, $m) && isset($months[$m[2]])) {
            [$d, $month, $year] = [(int) $m[1], $months[$m[2]], isset($m[3]) ? (int) $m[3] : null];
        } elseif (preg_match('/^([a-z]{3})[a-z]*\.? (\d{1,2})(?:,? (\d{4}))?$/', $s, $m) && isset($months[$m[1]])) {
            [$d, $month, $year] = [(int) $m[2], $months[$m[1]], isset($m[3]) ? (int) $m[3] : null];
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{2}|\d{4}))?$#', $s, $m)) {
            [$a, $b] = [(int) $m[1], (int) $m[2]];
            $dayFirst = $a > 12 ? true : ($b > 12 ? false : $order === 'dmy');
            [$d, $month] = $dayFirst ? [$a, $b] : [$b, $a];
            $year = isset($m[3]) ? ((int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3]) : null;
        } else {
            return null;
        }
        $y = $year ?? $local->year;
        if (! checkdate($month, $d, $y)) {
            return null;
        }
        $at = Carbon::create($y, $month, $d, 0, 0, 0, 'Asia/Manila');

        return $year === null && $at->gt($local) ? $at->subYear() : $at;
    }

    /**
     * 2026-12-24: which way round the account's Facebook writes a day, from what it showed: a number over 12
     * ("19/11/2025"), "7 Dec" / "9 December 2026" (day first) or "Dec 7" / "December 9" (month first); null when nothing says.
     * @param  iterable<string>  $texts
     */
    public static function orderFrom(iterable $texts): ?string
    {
        foreach ($texts as $t) {
            $s = mb_strtolower(trim((string) $t));
            if (preg_match('#\b(\d{1,2})/(\d{1,2})(?:/\d{2,4})?\b#', $s, $m)) {
                if ((int) $m[1] > 12 && (int) $m[2] <= 12) {
                    return 'dmy';
                }
                if ((int) $m[2] > 12 && (int) $m[1] <= 12) {
                    return 'mdy';
                }
            }
            $mon = '(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?';
            if (preg_match('/(^|[\s,])\d{1,2} ' . $mon . '(\s|,|$)/', $s)) {
                return 'dmy';
            }
            if (preg_match('/(^|[\s,])' . $mon . ' \d{1,2}(\s|,|$)/', $s)) {
                return 'mdy';
            }
        }

        return null;
    }

    /** The account's way of writing a day (dmy / mdy), learned from its pages (orderFrom); month first until one says. */
    public static function dateOrder(int $uid): string
    {
        $o = ((array) (FbMarketplace::row($uid)->values ?? []))['dateOrder'] ?? null;

        return $o === 'dmy' ? 'dmy' : 'mdy';
    }

    /** Keeps what a page showed of the account's way of writing a day. */
    public static function learnOrder(int $uid, ?string $order): void
    {
        if (! in_array($order, ['dmy', 'mdy'], true)) {
            return;
        }
        $row = FbMarketplace::row($uid);
        $v = (array) ($row->values ?? []);
        if (($v['dateOrder'] ?? null) === $order) {
            return;
        }
        $v['dateOrder'] = $order;
        $row->values = $v;
        $row->save();
    }

    // ==================== for the pages ====================

    /** How far it is, for the Overview. */
    public static function numbers(int $uid): array
    {
        return [
            'listings' => FbmListing::active()->forUser($uid)->needed()->whereNotNull('importedAt')->count(),
            'listingsToRead' => FbmListing::active()->forUser($uid)->needed()->where('needsDetails', true)->where('detailsTries', '<', self::MAX_TRIES)->count(),
            'photosToFetch' => FbmListing::active()->forUser($uid)->needed()->whereNotNull('photoUrls')->count(),
            'chats' => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->whereNotNull('importedAt')->count(),
            'chatsToRead' => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->where('importRead', true)->where('needsRead', true)->where('readTries', '<', FbMarketplace::MAX_TRIES)->count(),
            'unanswered' => FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->where('unanswered', true)->where('status', 'open')->count(),
        ];
    }

    public static function state(int $uid, ?StudioShareSetting $ss): array
    {
        $row = FbMarketplace::row($uid);
        $state = $row->importState ?? 'new';
        $n = self::numbers($uid);
        $profile = $state === 'listings' && ! empty(((array) $row->values)['mineProfile']);
        $aiReading = is_array(((array) $row->values)['mineAi'] ?? null);
        $inboxAi = is_array(((array) $row->values)['inboxAi'] ?? null);
        $sketch = ((array) $row->values)['mineSketch'] ?? null;
        if (is_array($sketch) && ! empty($sketch['at'])) {
            $sketch['when'] = Carbon::parse($sketch['at'], 'Asia/Manila')->diffForHumans();
        }
        // 1.14.0: what the inbox pages showed the last time
        $inbox = ((array) $row->values)['inboxSeen'] ?? null;
        if (is_array($inbox) && ! empty($inbox['at'])) {
            $inbox['when'] = Carbon::parse($inbox['at'], 'Asia/Manila')->diffForHumans();
            $inbox['source'] = ((array) $row->values)['inboxSource'] ?? null;
        }

        return [
            'state' => $state, 'stateText' => $aiReading && $state === 'listings' ? 'The AI is reading your listings'
                : ($inboxAi && $state === 'inbox' ? 'The AI is reading your Marketplace inbox' : ($profile ? 'Reading your listings on your Marketplace profile' : (self::STATES[$state] ?? $state))),
            'profilePass' => $profile, 'aiReading' => $aiReading || $inboxAi,
            'inbox' => is_array($inbox) && (! empty($inbox['pages']) || ! empty($inbox['ai'])) ? $inbox : null,
            'going' => $state !== 'done',
            'canAgent' => $ss ? self::agentCan($ss) : false, 'needs' => self::MIN_AGENT,
            'startedAt' => optional($row->importStartedAt)->format('M j, g:i A'), 'doneAt' => optional($row->importDoneAt)->format('M j, g:i A'),
            'listingsReadAt' => optional($row->listingsReadAt)->diffForHumans(),
            'note' => $row->importNote, 'counts' => (array) ($row->importCounts ?? []), 'numbers' => $n,
            'sketch' => is_array($sketch) && (! empty($sketch['cards']) || ! empty($sketch['ai'])) ? $sketch : null,
        ];
    }
}
