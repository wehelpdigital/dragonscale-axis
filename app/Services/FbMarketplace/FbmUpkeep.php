<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmListing;
use App\Models\FbmMessage;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioShareSetting;
use Carbon\Carbon;

/**
 * Marketplace manager > upkeep (2026-12-24, the user's list): what keeps the listings and the chats right by itself.
 *
 *  - Not needed: a listing set so is hidden from the manager, never read again from Facebook, and no flow answers its
 *    chats (they are hidden too); "Needed again" brings it back.
 *  - Inventory: how many you have (stock, null: not counted) and how many went (soldCount). None left: sold here and,
 *    with fbSync, marked sold on Facebook; stock added again: on sale again (and available on Facebook).
 *  - Presses on Your listings (Sharer 1.15.0, mp_card, mc-<userId>): Renew / Relist where Facebook offers it, and Mark
 *    as sold / available for the inventory. Every Settings > renewDays (3, give or take a day, at a random minute in the
 *    hours) the listed listings are looked at for a Renew; an expired one the day's read finds brings that look closer
 *    (15 to 90 minutes).
 *  - The buyer's Marketplace profile (mp_buyer, mb-<threadId>): its address from the chat, then once what it shows
 *    (rating, ratings, joined, where they live, how fast they answer, badges), a few a day, minutes apart.
 */
class FbmUpkeep
{
    /** The Sharer version with mp_card, mp_buyer and mp_scan (older ones keep doing everything else). */
    public const NEW_AGENT = '1.15.0';

    public const CARD_STEP_MINUTES = 15;

    public const CARD_TRIES = 3;

    public const BUYERS_PER_DAY = 40;

    public const BUYER_TRIES = 3;

    public static function agentNew(?StudioShareSetting $ss): bool
    {
        return $ss !== null && version_compare((string) ($ss->agentVersion ?: '0'), self::NEW_AGENT, '>=');
    }

    private static function none(): array
    {
        return ['task' => null, 'wait' => 900, 'message' => null];
    }

    // ==================== random times ====================

    /** A random minute on that day inside the working hours (the last half hour left free). */
    public static function randomOn(Carbon $day, array $c): Carbon
    {
        $from = (int) $c['dayStart'] * 60;
        $to = max($from, (int) $c['dayEnd'] * 60 - 30);

        return $day->copy()->timezone('Asia/Manila')->startOfDay()->addMinutes(random_int($from, $to));
    }

    /** That time when it is in the hours, else a random minute soon after they open. */
    public static function inHoursAt(Carbon $when, array $c): Carbon
    {
        $when = $when->copy()->timezone('Asia/Manila');
        if (FbMarketplace::inHours($c, $when)) {
            return $when;
        }

        return FbMarketplace::nextOpen($c, $when)->copy()->addMinutes(random_int(5, 90));
    }

    /** About $days from now (give or take $jitter days), at a random minute in the hours. */
    public static function nextRound(Carbon $now, int $days, int $jitter, array $c): Carbon
    {
        $d = max(1, $days + random_int(-$jitter, $jitter));

        return self::randomOn($now->copy()->timezone('Asia/Manila')->addDays($d), $c);
    }

    // ==================== not needed ====================

    /** The listings set as not needed (the queries that leave them out). */
    public static function notNeededIds(int $uid): array
    {
        return FbmListing::where('usersId', $uid)->where('notNeeded', true)->pluck('id')->map(fn ($x) => (int) $x)->all();
    }

    public static function setNeeded(FbmListing $l, bool $needed, Carbon $now): string
    {
        $uid = (int) $l->usersId;
        if (! $needed) {
            $l->forceFill(['notNeeded' => true, 'notNeededAt' => $now, 'cardAction' => null, 'cardStepAt' => null, 'needsDetails' => false, 'detailsStepAt' => null])->save();
            $stopped = 0;
            foreach (FbmThread::active()->where('listingId', $l->id)->whereIn('runStatus', ['active', 'waiting'])->get() as $t) {
                $t->forceFill(['runStatus' => 'stopped', 'nextAt' => null, 'outcome' => 'Its listing is set as not needed']);
                $t->note('Its listing was set as not needed: the flow stops here.', $t->stepId);
                $t->save();
                $stopped++;
            }
            FbmMessage::active()->where('author', 'flow')->whereIn('status', ['queued', 'review'])->whereIn('threadId', FbmThread::where('listingId', $l->id)->select('id'))
                ->update(['status' => 'cancelled', 'error' => 'Not sent: its listing is set as not needed.']);
            FbmThread::active()->where('listingId', $l->id)->where('needsRead', true)->update(['needsRead' => false]);
            FbMarketplace::log($uid, 'listing', '"' . $l->title . '" set as not needed: hidden here, not read again from Facebook, no flow answers its chats.', null, (int) $l->id);
            FbMarketplace::forgetCount($uid);

            return 'Not needed: it is hidden from the manager' . ($stopped ? ' and its ' . $stopped . ' chat(s) left their flow' : '') . '. Listings > Not needed brings it back.';
        }
        $l->forceFill(['notNeeded' => false, 'notNeededAt' => null]);
        if ($l->importedAt && $l->fbListingId && ! $l->detailsAt) {
            $l->needsDetails = true;
        }
        $l->save();
        FbMarketplace::log($uid, 'listing', '"' . $l->title . '" is needed again.', null, (int) $l->id);
        FbMarketplace::forgetCount($uid);

        return 'Needed again: it is back in the manager, and its flow answers its chats.';
    }

    // ==================== inventory ====================

    /** Is it on Facebook (a press on its card can reach it)? */
    public static function onFacebook(FbmListing $l): bool
    {
        return $l->fbListingId !== null || $l->importedAt !== null || $l->listedAt !== null;
    }

    /** n more went (Listings > "Sold one", a minus to take one back). */
    public static function sold(FbmListing $l, int $n, Carbon $now): string
    {
        if ($l->stock === null) {
            return 'Set how many you have first (Edit > Inventory).';
        }
        $before = $l->left();
        $l->soldCount = max(0, (int) $l->soldCount + $n);
        $l->save();
        FbMarketplace::log((int) $l->usersId, 'listing', '"' . $l->title . '": ' . ($n > 0 ? $n . ' sold' : abs($n) . ' taken back') . ', ' . $l->left() . ' left.', null, (int) $l->id);

        return self::stockMoved($l, $before, $now) ?? ($l->left() . ' left of ' . $l->stock . '.');
    }

    /**
     * After the stock or what went changed: none left makes it sold (and sold on Facebook with fbSync); some again
     * puts a sold one back on sale. The message, or null when nothing else moved.
     */
    public static function stockMoved(FbmListing $l, ?int $before, Carbon $now): ?string
    {
        if ($l->stock === null || $l->notNeeded) {
            return null;
        }
        $left = $l->left();
        $uid = (int) $l->usersId;
        if ($left <= 0 && $l->status !== 'sold' && in_array($l->status, ['listed', 'needs_you', 'draft', 'failed', 'queued'], true)) {
            $l->forceFill(['status' => $l->status === 'queued' ? 'draft' : 'sold', 'soldAt' => $l->status === 'queued' ? $l->soldAt : $now])->save();
            $fb = $l->fbSync && self::onFacebook($l) && $l->status === 'sold';
            if ($fb) {
                $l->forceFill(['cardAction' => 'sold', 'cardTries' => 0, 'cardError' => null])->save();
            }
            FbMarketplace::log($uid, 'listing', '"' . $l->title . '": none left, so it is sold here' . ($fb ? ' and marked sold on Facebook at the extension\'s next step' : '') . '.', null, (int) $l->id);

            return 'None left: it is sold' . ($fb ? ', and marked sold on Facebook next.' : ' here. (Mark it sold on Facebook too, or switch on "Keep Facebook in step".)');
        }
        if ($left > 0 && $l->status === 'sold' && ($before === null || $before <= 0)) {
            $l->forceFill(['status' => $l->listedAt || $l->importedAt ? 'listed' : 'draft', 'soldAt' => null])->save();
            $fb = $l->fbSync && self::onFacebook($l) && $l->status === 'listed';
            if ($fb) {
                $l->forceFill(['cardAction' => 'available', 'cardTries' => 0, 'cardError' => null])->save();
            }
            FbMarketplace::log($uid, 'listing', '"' . $l->title . '": ' . $left . ' in stock again, so it is on sale' . ($fb ? ' (available on Facebook again at the extension\'s next step)' : '') . '.', null, (int) $l->id);

            return $left . ' in stock: on sale again' . ($fb ? ', and available on Facebook next.' : '.');
        }

        return null;
    }

    // ==================== presses on Your listings ====================

    /** The extension's step: the cards to press (renew / sold / available), when some wait. */
    public static function cardTask(StudioShareSetting $ss, int $uid, array $c, FbmSetting $row, Carbon $now): array
    {
        if (FbmImport::pending($row)) {
            return self::none();
        }
        self::planRenew($uid, $c, $row, $now);
        $q = FbmListing::active()->forUser($uid)->needed()->whereNotNull('cardAction')->whereNull('cardStepAt')->where('cardTries', '<', self::CARD_TRIES);
        if (! (clone $q)->exists()) {
            return self::none();
        }
        if (! self::agentNew($ss)) {
            return ['task' => null, 'wait' => 900, 'held' => true,
                'message' => 'Download the Sharer extension again (Studio > Settings): version ' . self::NEW_AGENT . ' renews your listings and marks them sold or available on Facebook.'];
        }
        $items = [];
        // the inventory's presses first, then the renewing
        foreach ($q->orderByRaw("CASE cardAction WHEN 'renew' THEN 1 ELSE 0 END")->orderBy('id')->limit(12)->get() as $l) {
            $items[] = ['id' => $l->id, 'action' => $l->cardAction, 'fbId' => (string) ($l->fbListingId ?? ''), 'title' => $l->title, 'price' => $l->priceText()];
            $l->forceFill(['cardStepAt' => $now])->save();
        }
        $what = array_count_values(array_column($items, 'action'));

        return ['task' => ['id' => 'mc-' . $uid, 'type' => 'mp_card', 'url' => FbmImport::MINE_URL, 'items' => $items],
            'wait' => 60, 'message' => 'On Your listings: ' . implode(', ', array_map(fn ($a, $n) => $n . ' to ' . ($a === 'renew' ? 'renew if Facebook asks' : 'mark ' . $a), array_keys($what), $what))];
    }

    /** At the planned time the listed listings get a look for Facebook's Renew; the next look is planned. */
    private static function planRenew(int $uid, array $c, FbmSetting $row, Carbon $now): void
    {
        if (! $c['renew']) {
            return;
        }
        $v = (array) $row->values;
        if (empty($v['nextRenewAt'])) {
            $v['nextRenewAt'] = self::nextRound($now, random_int(1, max(1, $c['renewDays'])), 0, $c)->format('Y-m-d H:i:s');
            $row->values = $v;
            $row->save();

            return;
        }
        if (Carbon::parse($v['nextRenewAt'], 'Asia/Manila')->gt($now)) {
            return;
        }
        $n = 0;
        foreach (FbmListing::active()->forUser($uid)->needed()->where('status', 'listed')->whereNull('cardAction')->orderBy('id')->limit(40)->get() as $l) {
            if (! self::onFacebook($l) || ($l->stock !== null && $l->left() <= 0)) {
                continue;
            }
            $l->forceFill(['cardAction' => 'renew', 'cardTries' => 0, 'cardError' => null])->save();
            $n++;
        }
        $v = (array) $row->fresh()->values;
        $v['renewAt'] = $now->copy()->timezone('Asia/Manila')->format('Y-m-d H:i:s');
        $v['nextRenewAt'] = self::nextRound($now, $c['renewDays'], 1, $c)->format('Y-m-d H:i:s');
        $row->values = $v;
        $row->save();
        if ($n) {
            FbMarketplace::log($uid, 'listing', 'Looking on Your listings for any of your ' . $n . ' listing(s) Facebook asks to renew.');
        }
    }

    /** The day's read found a listing Facebook says expired: the look for Renew comes sooner (15 to 90 minutes). */
    public static function expiredSeen(int $uid, Carbon $now): void
    {
        $c = FbMarketplace::settings($uid);
        if (! $c['renew']) {
            return;
        }
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $soon = self::inHoursAt($now->copy()->addMinutes(random_int(15, 90)), $c);
        if (empty($v['nextRenewAt']) || Carbon::parse($v['nextRenewAt'], 'Asia/Manila')->gt($soon)) {
            $v['nextRenewAt'] = $soon->format('Y-m-d H:i:s');
            $row->values = $v;
            $row->save();
        }
    }

    /** Settings > "Renew now": the look for Renew within a few minutes. */
    public static function renewNow(int $uid, Carbon $now): void
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $v['nextRenewAt'] = $now->copy()->timezone('Asia/Manila')->addMinutes(random_int(1, 4))->format('Y-m-d H:i:s');
        $row->values = $v;
        $row->save();
    }

    /** mc-<uid>: how each press went ({items: [{id, state: done | not_offered | not_found | unsure, said}]}). */
    public static function reportCard(int $uid, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $by = [];
        foreach ((array) ($result['items'] ?? []) as $r) {
            if (is_array($r) && isset($r['id'])) {
                $by[(int) $r['id']] = $r;
            }
        }
        $done = 0;
        $missed = 0;
        foreach (FbmListing::active()->forUser($uid)->whereNotNull('cardStepAt')->get() as $l) {
            $r = $by[$l->id] ?? null;
            $action = (string) $l->cardAction;
            $l->cardStepAt = null;
            $state = $r ? (string) ($r['state'] ?? '') : '';
            $why = mb_substr(trim((string) ($r['said'] ?? '')) ?: ($said ?: $code ?: 'The step did not say.'), 0, 300);
            if ($state === 'done') {
                $l->forceFill(['cardAction' => null, 'cardTries' => 0, 'cardError' => null]);
                if ($action === 'renew') {
                    $l->forceFill(['renewedAt' => $now, 'fbExpired' => false, 'fbStatus' => 'Active']);
                    FbMarketplace::log($uid, 'listing', '"' . $l->title . '" renewed on Facebook.', null, (int) $l->id);
                } else {
                    $l->fbStatus = $action === 'sold' ? 'Sold' : 'Active';
                    FbMarketplace::log($uid, 'listing', '"' . $l->title . '" marked ' . $action . ' on Facebook.', null, (int) $l->id);
                }
                $done++;
            } elseif ($state === 'not_offered') {
                // nothing to press: not expired, or already as wanted
                $l->forceFill(['cardAction' => null, 'cardTries' => 0, 'cardError' => null]);
                if ($action === 'renew') {
                    $l->fbExpired = false;
                } else {
                    $l->fbStatus = $action === 'sold' ? 'Sold' : 'Active';
                }
            } else {
                $l->cardTries = min(255, (int) $l->cardTries + 1);
                $l->cardError = $state === 'not_found' ? 'It was not found on Your listings.' : $why;
                if ($l->cardTries >= self::CARD_TRIES || ($action === 'renew' && $state === 'not_found')) {
                    if ($action !== 'renew') {
                        FbMarketplace::log($uid, 'error', mb_substr('"' . $l->title . '" could not be marked ' . $action . ' on Facebook: ' . $l->cardError . ' Do it on Facebook.', 0, 500), null, (int) $l->id);
                    }
                    $l->cardAction = null;
                }
                $missed++;
            }
            $l->save();
        }
        if (! $ok && $missed) {
            FbmScan::issue($uid, 'card', 'Your listings: ' . ($said ?: $code ?: 'the presses did not work'), $now);
        } elseif ($missed >= 2) {
            FbmScan::issue($uid, 'card', $missed . ' listing(s) not found on Your listings', $now);
        }

        return 'Your listings: ' . $done . ' pressed' . ($missed ? ', ' . $missed . ' not done (tried again later)' : '') . '.';
    }

    // ==================== the buyer's profile ====================

    /** The extension's step: one buyer's Marketplace profile to read (a few a day, minutes apart). */
    public static function buyerTask(StudioShareSetting $ss, int $uid, array $c, FbmSetting $row, Carbon $now): array
    {
        if (! $c['buyerProfiles'] || FbmImport::pending($row) || ! self::agentNew($ss)) {
            return self::none();
        }
        $v = (array) $row->values;
        if (! empty($v['buyerNextAt']) && Carbon::parse($v['buyerNextAt'], 'Asia/Manila')->gt($now)) {
            return self::none();
        }
        $today = FbmThread::active()->forUser($uid)->whereNotNull('buyerInfoAt')->where('buyerInfoAt', '>=', $now->copy()->timezone('Asia/Manila')->startOfDay())->count();
        if ($today >= self::BUYERS_PER_DAY) {
            return self::none();
        }
        $t = FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid, false)->whereNotNull('buyerProfileUrl')->where('buyerProfileUrl', '!=', '')
            ->whereNull('buyerInfoAt')->whereNull('buyerStepAt')->where('buyerTries', '<', self::BUYER_TRIES)->whereIn('status', ['open', 'needs_you'])
            ->orderByDesc('lastMessageAt')->first();
        if (! $t) {
            return self::none();
        }
        $t->forceFill(['buyerStepAt' => $now])->save();

        return ['task' => ['id' => 'mb-' . $t->id, 'type' => 'mp_buyer', 'url' => (string) $t->buyerProfileUrl, 'buyerName' => (string) $t->buyerName],
            'wait' => 60, 'message' => 'Looking at ' . ($t->buyerName ?: 'a buyer') . '\'s Marketplace profile'];
    }

    /** A buyer's profile address from a chat's read: only Facebook's, on its Marketplace profile when there is an id. */
    public static function profileAddress(array $p): array
    {
        $id = preg_match('/^\d{5,20}$/', (string) ($p['id'] ?? '')) ? (string) $p['id'] : null;
        $url = trim((string) ($p['url'] ?? ''));
        // (a person's numeric id is the same on their Marketplace profile)
        if ($id === null && preg_match('#^https://(www\.|web\.|m\.)?facebook\.com/(?:marketplace/profile/|profile\.php\?id=)(\d{5,20})#i', $url, $m)) {
            $id = $m[2];
        }
        if ($id !== null) {
            return ['url' => 'https://www.facebook.com/marketplace/profile/' . $id . '/', 'id' => $id];
        }
        if ($url !== '' && strlen($url) <= 500 && preg_match('#^https://(www\.|web\.|m\.)?facebook\.com/(profile\.php\?id=\d{5,20}|[A-Za-z0-9.]{3,80}/?$)#i', $url)) {
            return ['url' => $url, 'id' => null];
        }

        return ['url' => null, 'id' => null];
    }

    /** mb-<threadId>: what the buyer's profile shows. */
    public static function reportBuyer(int $uid, FbmThread $t, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $row = FbMarketplace::row($uid);
        $v = (array) $row->values;
        $v['buyerNextAt'] = $now->copy()->timezone('Asia/Manila')->addMinutes(random_int(4, 14))->format('Y-m-d H:i:s');
        $row->values = $v;
        $row->save();
        $t->buyerStepAt = null;
        if (! $ok) {
            $t->buyerTries = min(255, (int) $t->buyerTries + 1);
            $t->save();

            return 'The profile of ' . ($t->buyerName ?: 'the buyer') . ' could not be read: ' . ($said ?: $code);
        }
        $info = self::buyerInfo($result);
        $t->forceFill(['buyerInfo' => $info, 'buyerInfoAt' => $now, 'buyerTries' => 0]);
        $address = self::profileAddress(['url' => (string) ($result['url'] ?? ''), 'id' => (string) ($result['id'] ?? '')]);
        if ($address['id'] !== null && ! $t->buyerFbId) {
            $t->buyerFbId = $address['id'];
        }
        $t->save();

        return 'Read ' . ($t->buyerName ?: 'the buyer') . '\'s profile' . ($info['rating'] !== null ? ': rated ' . $info['rating'] . ($info['ratings'] !== null ? ' (' . $info['ratings'] . ')' : '') : '') . '.';
    }

    public const BADGES = ['highly rated', 'very responsive', 'good communication', 'friendly', 'punctual', 'fair pricing', 'item as described',
        'reliable', 'fast shipping', 'quick to respond', 'trusted seller', 'responsive', 'mahusay makipag-usap', 'mabilis sumagot', 'maagap'];

    /**
     * What a profile shows, from the extension's numbers and its lines: {rating, ratings, joined, lives, respond, badges,
     * name, lines (the first few, for a look)}. Only what is there.
     */
    public static function buyerInfo(array $r): array
    {
        $lines = [];
        foreach (array_slice((array) ($r['lines'] ?? []), 0, 120) as $x) {
            $x = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $x)), 0, 160);
            if ($x !== '') {
                $lines[] = $x;
            }
        }
        $rating = is_numeric($r['rating'] ?? null) && (float) $r['rating'] > 0 && (float) $r['rating'] <= 5 ? round((float) $r['rating'], 1) : null;
        $ratings = is_numeric($r['ratings'] ?? null) && (int) $r['ratings'] >= 0 && (int) $r['ratings'] < 1000000 ? (int) $r['ratings'] : null;
        $joined = null;
        $lives = null;
        $respond = null;
        $badges = [];
        foreach ($lines as $i => $line) {
            if ($rating === null && preg_match('/\b([1-5](?:[.,]\d)?)\s*(?:out of 5|\/\s*5|stars?|sa 5|bituin)/iu', $line, $m)) {
                $rating = round((float) str_replace(',', '.', $m[1]), 1);
            }
            if ($rating === null && preg_match('/^([1-5][.,]\d)$/u', $line, $m) && isset($lines[$i + 1]) && preg_match('/^\(\s*(\d{1,6})\s*\)$/u', $lines[$i + 1], $mm)) {
                $rating = round((float) str_replace(',', '.', $m[1]), 1);
                $ratings ??= (int) $mm[1];
            }
            if ($ratings === null && preg_match('/\b(\d{1,6})\s+(?:ratings?|reviews?|rating|marka)\b/iu', $line, $m)) {
                $ratings = (int) $m[1];
            }
            if ($ratings === null && preg_match('/^(?:\S+\s+)?\(\s*(\d{1,6})\s*\)$/u', $line, $m) && $rating !== null) {
                $ratings = (int) $m[1];
            }
            if ($ratings === null && preg_match('/^(no ratings yet|wala pang rating)/iu', $line)) {
                $ratings = 0;
            }
            if ($joined === null && preg_match('/(?:joined(?: facebook)?(?: in)?|sumali sa facebook noong|sumali noong)\s+(?:\D{0,12})?((?:19|20)\d{2})/iu', $line, $m)) {
                $joined = $m[1];
            }
            if ($lives === null && preg_match('/^(?:lives in|from|nakatira sa|mula sa|taga)\s+(.{2,100})$/iu', $line, $m)) {
                $lives = trim($m[1]);
            }
            if ($respond === null && preg_match('/\b(typically|usually|kadalasang|karaniwang)\b.{0,20}\b(repl|respond|sumasagot|tumutugon)/iu', $line)) {
                $respond = mb_substr($line, 0, 100);
            }
            $low = mb_strtolower($line);
            if (in_array($low, self::BADGES, true) && ! in_array($line, $badges, true) && count($badges) < 8) {
                $badges[] = $line;
            }
        }
        $name = mb_substr(trim((string) ($r['name'] ?? '')), 0, 160);

        return ['rating' => $rating, 'ratings' => $ratings, 'joined' => $joined, 'lives' => $lives !== null ? mb_substr($lives, 0, 100) : null,
            'respond' => $respond, 'badges' => $badges, 'name' => $name !== '' ? $name : null, 'lines' => array_slice($lines, 0, 12)];
    }
}
