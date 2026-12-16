<?php

namespace App\Services\Studio;

use App\Models\StudioAccount;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * "Priority (AI picks the next time)" in the Scheduler composer (2026-12-17, the user:
 * "the prioritize option will fit it to the next scheduled ai decided post, and move or
 * adjust the supposedly scheduled posts after that new prioritized scheduled post. it does
 * not have to be "now" ... but ai decides when is the best schedule nearest to post it").
 *
 * Per account:
 *  - The queue: the account's AI-picked posts still waiting (autoTime, not priority, status
 *    scheduled, never tried, at least LEAD_MINUTES away, their post scheduled). Posts at a
 *    time the admin set, priority posts and anything already going out never move.
 *  - P: the soonest good time (StudioBestTime::soonest) with the queue left out of the
 *    spacing check, so it is the nearest time the AI would pick if the queue were not there.
 *  - The times on offer: the queue's times, plus P when it is at least SPACING_HOURS from
 *    all of them (a free good time, before, between or after them).
 *  - In order, the new post(s) first and then the queue take the times on offer, earliest
 *    first: the new post gets the nearest AI time and every queued post after it moves
 *    back to the next one. A post left over (when P was not free) gets a fresh AI time
 *    after the last, kept SPACING_HOURS from the rest.
 *  - Reddit is left as Best time: its own posting limits order its posts (one per
 *    subreddit every few days, two a day per company), so nothing moves for it.
 *
 * plan() only works it out (the composer shows it); apply() moves the queued posts, each
 * update guarded so a post that started meanwhile stays where it is.
 */
class StudioPriority
{
    /** A queued post at least this far away may move; the new post is at least this far away too. */
    public const LEAD_MINUTES = 20;

    /** Most queued posts looked at per account. */
    public const MAX_QUEUE = 200;

    protected const TZ = 'Asia/Manila';

    public function __construct(protected StudioBestTime $engine)
    {
    }

    /**
     * Where $count new priority posts on this account go, and what moves for them.
     *
     * @param  int[]  $ignore  post targets left out (the post being edited: its old platforms)
     * @return array{account: StudioAccount, times: Carbon[], reason: string, moves: array<int, array{targetId: int, postId: int, title: string, from: Carbon, to: Carbon, reason: string}>}
     */
    public function plan(StudioAccount $account, int $count = 1, array $ignore = []): array
    {
        $count = max(1, $count);
        $after = self::now()->addMinutes(self::LEAD_MINUTES);
        $spacing = StudioBestTime::SPACING_HOURS * 3600;

        if ($account->platform === 'reddit') {
            return $this->inOrder($account, $count, $after, $ignore);
        }

        $queue = $this->queue($account, $after, $ignore);
        $skip = array_merge($ignore, $queue->pluck('id')->map(fn ($id) => (int) $id)->all());
        $nearest = $this->engine->soonest($account, $after, $skip);
        $p = Carbon::instance($nearest['at'])->timezone(self::TZ);

        // the times on offer: the queue's, and the nearest good time when it is free
        $slots = [];
        foreach ($queue as $t) {
            $slots[] = ['at' => Carbon::instance($t->scheduledAt)->timezone(self::TZ), 'kind' => 'queue'];
        }
        $free = $queue->every(fn ($t) => abs($t->scheduledAt->getTimestamp() - $p->getTimestamp()) >= $spacing);
        if ($free) {
            $slots[] = ['at' => $p, 'kind' => 'nearest'];
        }
        usort($slots, fn ($a, $b) => $a['at']->getTimestamp() <=> $b['at']->getTimestamp());

        // the new posts first, then the queue, each to the next time on offer
        $times = [];
        $moves = [];
        $taken = [];
        $total = $count + $queue->count();
        for ($i = 0; $i < $total; $i++) {
            if (isset($slots[$i])) {
                $at = $slots[$i]['at'];
                $why = $slots[$i]['kind'] === 'nearest'
                    ? 'Moved back for a priority post, to the next good time. ' . $nearest['reason']
                    : 'Moved back for a priority post: it now goes at the next time the AI picked on this account.';
            } else {
                // left over: a fresh AI time after the last, away from all the others
                $from = end($taken) ? Carbon::createFromTimestamp(end($taken), self::TZ) : $after;
                $fresh = $this->engine->soonest($account, $from->max($after), $skip, $taken);
                $at = Carbon::instance($fresh['at'])->timezone(self::TZ);
                $why = 'Moved back for a priority post. ' . $fresh['reason'];
            }
            $taken[] = $at->getTimestamp();

            if ($i < $count) {
                $times[] = $at;

                continue;
            }
            $t = $queue[$i - $count];
            if ($t->scheduledAt->getTimestamp() === $at->getTimestamp()) {
                continue; // it keeps its time
            }
            $moves[] = [
                'targetId' => (int) $t->id,
                'postId' => (int) $t->postId,
                'title' => $t->post ? $t->post->excerpt(40) : 'A post',
                'from' => Carbon::instance($t->scheduledAt)->timezone(self::TZ),
                'to' => $at,
                'reason' => self::cut($why),
            ];
        }

        $first = $times[0];
        if (! $moves) {
            $reason = $first->getTimestamp() === $p->getTimestamp()
                ? 'Priority: the soonest good time on this account; nothing else had to move. ' . $nearest['reason']
                : 'Priority: the next good time on this account; nothing else had to move.';
        } else {
            $bumped = $queue->first(fn ($t) => $t->scheduledAt->getTimestamp() === $first->getTimestamp());
            $reason = 'Priority: took the next AI-picked time on this account'
                . ($bumped && $bumped->post ? ' (from "' . $bumped->post->excerpt(40) . '")' : '')
                . '; ' . count($moves) . ' waiting ' . (count($moves) === 1 ? 'post' : 'posts') . ' moved back one time each to make room.';
        }

        return ['account' => $account, 'times' => $times, 'reason' => self::cut($reason), 'moves' => $moves];
    }

    /**
     * Move the queued posts of a plan. Returns how many moved; a post that started (or was
     * changed) since the plan was made is left alone.
     */
    public function apply(array $plan): int
    {
        $moved = 0;
        $posts = [];
        $now = self::now()->format('Y-m-d H:i:s');
        foreach ($plan['moves'] as $m) {
            $done = StudioPostTarget::whereKey($m['targetId'])
                ->where('delete_status', 'active')
                ->where('status', 'scheduled')
                ->where('scheduledAt', $m['from']->format('Y-m-d H:i:s'))
                ->where(fn ($q) => $q->whereNull('attempts')->orWhere('attempts', 0))
                ->update(['scheduledAt' => $m['to']->format('Y-m-d H:i:s'), 'timeReason' => $m['reason'], 'updated_at' => $now]);
            if ($done === 1) {
                $moved++;
                $posts[$m['postId']] = true;
            }
        }

        // each moved post shows the time of its first platform still waiting
        foreach (array_keys($posts) as $id) {
            $post = StudioPost::find($id);
            if ($post && $post->status === 'scheduled') {
                $first = StudioPostTarget::active()->where('postId', $id)->where('status', 'scheduled')->min('scheduledAt');
                if ($first) {
                    $post->forceFill(['scheduledAt' => $first])->save();
                }
            }
        }

        return $moved;
    }

    /**
     * The old platforms of the posts being edited: [target ids to leave out, accountId => [[at, reason], ...]
     * of priority times still ahead, which a saved edit keeps (so saving again never pushes the others back twice)].
     *
     * @param  Collection<int, StudioPost>  $posts
     */
    public static function editing(Collection $posts): array
    {
        if ($posts->isEmpty()) {
            return [[], []];
        }
        $soonest = self::now()->addMinutes(5);
        $ignore = [];
        $kept = [];
        $targets = StudioPostTarget::active()->whereIn('postId', $posts->pluck('id'))->orderBy('scheduledAt')->orderBy('id')->get();
        foreach ($targets as $t) {
            $ignore[] = (int) $t->id;
            if ($t->priority && $t->status === 'scheduled' && $t->scheduledAt && $t->scheduledAt->gte($soonest) && ! $t->attempts) {
                $kept[(int) $t->accountId][] = [Carbon::instance($t->scheduledAt)->timezone(self::TZ), (string) $t->timeReason];
            }
        }

        return [$ignore, $kept];
    }

    /** The account's AI-picked posts still waiting, soonest first. */
    protected function queue(StudioAccount $account, Carbon $after, array $ignore): Collection
    {
        return StudioPostTarget::active()
            ->with('post')
            ->where('accountId', $account->id)
            ->where('status', 'scheduled')
            ->where('autoTime', true)
            ->where('priority', false)
            ->whereNotNull('scheduledAt')
            ->where('scheduledAt', '>=', $after->format('Y-m-d H:i:s'))
            ->where(fn ($q) => $q->whereNull('attempts')->orWhere('attempts', 0))
            ->when($ignore, fn ($q) => $q->whereNotIn('id', $ignore))
            ->whereHas('post', fn ($q) => $q->where('delete_status', 'active')->where('status', 'scheduled'))
            ->orderBy('scheduledAt')->orderBy('id')
            ->limit(self::MAX_QUEUE)
            ->get()
            ->values();
    }

    /** Reddit: Best time's soonest times, one after another; nothing moves. */
    protected function inOrder(StudioAccount $account, int $count, Carbon $after, array $ignore): array
    {
        $times = [];
        $taken = [];
        $first = null;
        for ($i = 0; $i < $count; $i++) {
            $from = $taken ? Carbon::createFromTimestamp(end($taken), self::TZ) : $after;
            $pick = $this->engine->soonest($account, $from->max($after), $ignore, $taken);
            $at = Carbon::instance($pick['at'])->timezone(self::TZ);
            $first ??= $pick;
            $times[] = $at;
            $taken[] = $at->getTimestamp();
        }

        return ['account' => $account, 'times' => $times, 'moves' => [],
            'reason' => self::cut('Priority: the soonest good time. Reddit\'s posting limits decide the order of its posts, so nothing else moves. ' . $first['reason'])];
    }

    protected static function cut(string $text): string
    {
        return mb_strlen($text) > 255 ? rtrim(mb_substr($text, 0, 254)) . "\u{2026}" : $text;
    }

    protected static function now(): Carbon
    {
        return Carbon::now(self::TZ);
    }
}
