<?php

namespace App\Services\FbMarketplace;

use App\Models\FbmFlow;
use App\Models\FbmMessage;
use App\Models\FbmSetting;
use App\Models\FbmThread;
use App\Models\StudioShareSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The Marketplace chats waiting for an answer (2026-12-25, the user: "create me a notification number if i have unanswered
 * inbox message in the marketplace manager. also, check regularly even if i am not in the marketplace manager"): the chats
 * in the Inbox (open or handed to you; never ignored or done, never one about a listing set as not needed, never one a flow
 * keeps out of the Inbox for now) with
 *
 *   - the buyer's message last, and no flow working on it right now (a switched-on flow at a step: it answers by itself), or
 *   - handed to you (needs you), or
 *   - a reply waiting for your OK,
 *
 * and nothing of ours on its way (a reply queued or going). Answering, Ignore and Done take one off.
 *
 * The number shows on every page: the top bar's Marketplace icon (the newest few in its menu, with how the inbox is read)
 * and Facebook > Marketplace manager > Inbox in the sidebar. Pages read it kept for KEEP_SECONDS; the top bar asks for it
 * fresh every minute, on any page (the Inbox page, every time its list loads). What it counts comes from the Sharer
 * extension's reads of the Facebook inbox, which go on whatever page is open (or none), while Chrome is open.
 */
class FbmWaiting
{
    /** How many the top bar's menu lists. */
    public const SHOW = 6;

    public const KEEP_SECONDS = 30;

    /** The extension counts as not there when it has not asked for work for this long. */
    public const AWAY_MINUTES = 10;

    /** The chats waiting for an answer (also Inbox > "Waiting for you"). */
    public static function query(int $uid)
    {
        $on = FbmFlow::active()->forUser($uid)->where('isOn', true)->pluck('id')->map(fn ($x) => (int) $x)->all();
        $review = FbmMessage::active()->forUser($uid)->where('status', 'review')->select('threadId');
        $going = FbmMessage::active()->forUser($uid)->where('direction', 'out')->whereIn('status', ['queued', 'sending'])->select('threadId');

        // (each column is checked for NULL first: a NULL inside NOT (...) would leave a chat out)
        return FbMarketplace::inInbox(FbmThread::active()->forUser($uid), $uid)
            ->whereIn('status', ['open', 'needs_you'])
            ->whereNotIn('id', $going)
            ->where(fn ($w) => $w->where('status', 'needs_you')
                ->orWhereIn('id', $review)
                ->orWhere(fn ($b) => $b->whereNotNull('lastFrom')->where('lastFrom', 'them')
                    ->where(fn ($r) => $r->whereNull('runStatus')->orWhere('runStatus', '!=', 'active')->orWhereNull('flowId')->orWhereNotIn('flowId', $on ?: [0]))));
    }

    /**
     * @return array{used: bool, count: int, unread: int, items: array<int, array<string, mixed>>, reads: array{note: string, ok: bool, readAt: ?string}}
     */
    public static function summary(int $uid, bool $fresh = false): array
    {
        $none = ['used' => false, 'count' => 0, 'unread' => 0, 'items' => [], 'reads' => ['note' => '', 'ok' => true, 'readAt' => null]];
        if ($uid < 1) {
            return $none;
        }
        $key = 'fbm:waiting:' . $uid;
        try {
            if (! $fresh && is_array($kept = Cache::get($key))) {
                return $kept;
            }
            if (! FbMarketplace::installed()) {
                return $none;
            }
            $row = FbmSetting::where('usersId', $uid)->first();
            // (the manager never opened: nothing to show, no icon in the top bar)
            $out = $row ? self::read($uid, $row) : $none;
            Cache::put($key, $out, self::KEEP_SECONDS);

            return $out;
        } catch (\Throwable $e) {
            Log::warning('[FbMarketplace] Counting the chats that wait for an answer failed: ' . $e->getMessage());

            return $none;
        }
    }

    /** After an answer, Ignore or Done in the Inbox: the next page shows the new number. */
    public static function forget(int $uid): void
    {
        Cache::forget('fbm:waiting:' . $uid);
        Cache::forget('fbm:needs:' . $uid);
    }

    private static function read(int $uid, FbmSetting $row): array
    {
        $q = self::query($uid);
        $count = (clone $q)->count();
        $unread = (clone $q)->where('unseen', true)->count();
        $rows = $q->orderByRaw('CASE WHEN lastMessageAt IS NULL THEN 1 ELSE 0 END')->orderByDesc('lastMessageAt')->orderByDesc('id')->limit(self::SHOW)->get();
        $ids = $rows->pluck('id')->all();
        // each chat's last message from the buyer (what the menu shows), and the ones with a reply for your OK
        $lastIn = $ids ? FbmMessage::active()->whereIn('id', FbmMessage::active()->whereIn('threadId', $ids)->where('direction', 'in')->selectRaw('MAX(id)')->groupBy('threadId'))
            ->get(['id', 'threadId', 'body', 'photos'])->keyBy('threadId') : collect();
        $review = $ids ? FbmMessage::active()->whereIn('threadId', $ids)->where('status', 'review')->distinct()->pluck('threadId')->map(fn ($x) => (int) $x)->flip() : collect();

        $items = $rows->map(function (FbmThread $t) use ($lastIn, $review) {
            $m = $lastIn[$t->id] ?? null;
            $why = $t->status === 'needs_you' ? 'Needs you' : (isset($review[$t->id]) ? 'Reply to approve' : null);

            return [
                'id' => (int) $t->id,
                'name' => $t->buyerName ?: 'A buyer',
                'about' => (string) $t->listingTitle,
                'line' => mb_substr($t->status === 'needs_you' && $t->handoffReason ? (string) $t->handoffReason : ($m ? $m->shown() : (string) $t->snippet), 0, 160),
                'why' => $why,
                'at' => self::when($t->lastMessageAt),
                'unread' => (bool) $t->unseen,
                'url' => route('fb-marketplace.inbox', ['id' => $t->id, 'waiting' => 1]),
            ];
        })->values()->all();

        return ['used' => true, 'count' => $count, 'unread' => $unread, 'items' => $items, 'reads' => self::reads($uid, $row)];
    }

    /** How the Facebook inbox is read just now: by itself (when), or why not. */
    public static function reads(int $uid, FbmSetting $row): array
    {
        $now = FbMarketplace::now();
        $c = FbMarketplace::settings($uid);
        $readAt = $row->inboxReadAt ? $row->inboxReadAt->diffForHumans() : null;
        $last = $readAt ? 'Last read ' . $readAt . '.' : 'Not read from Facebook yet.';
        $ss = StudioShareSetting::active()->forUser($uid)->first();

        [$note, $ok] = match (true) {
            $row->pausedUntil && $row->pausedUntil->gt($now) => ['Paused until ' . $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A') . '. ' . $last, false],
            ! $c['enabled'] => ['Not read by itself: the manager is switched off (Marketplace manager > Overview). ' . $last, false],
            ! $ss || ! $ss->agentTokenHash => ['Not read: the Sharer extension is not connected (Studio > Settings). ' . $last, false],
            ! $ss->agentSeenAt || $ss->agentSeenAt->lt($now->copy()->subMinutes(self::AWAY_MINUTES)) => ['Not read just now: the extension has not asked for work '
                . ($ss->agentSeenAt ? 'since ' . $ss->agentSeenAt->diffForHumans() : 'yet') . ' (Chrome closed?). ' . $last, false],
            ! FbMarketplace::inHours($c, $now) => ['Read by itself in your hours, ' . $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00: next at '
                . FbMarketplace::nextOpen($c, $now)->format('g:i A') . '. ' . $last, true],
            default => ['Read by itself every ' . $c['inboxEvery'] . ' minutes. ' . $last, true],
        };

        return ['note' => $note, 'ok' => $ok, 'readAt' => $readAt];
    }

    /** A chat's time as an inbox shows it: today's time, Yesterday, the weekday, the day, or the day and year. */
    public static function when(?Carbon $at): ?string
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
}
