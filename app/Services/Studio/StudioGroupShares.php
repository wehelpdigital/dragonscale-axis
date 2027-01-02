<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupShare;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioProfileShare;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use App\Services\FbComments\FbComments;
use App\Services\FbFriends\FbFriends;
use App\Services\FbMarketplace\FbMarketplace;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Company Facebook Page posts shared into the Facebook Groups each company
 * targets, by the same "DS AXIS Facebook Sharer" Chrome extension that shares
 * them to the admin's own profile (StudioProfileShares). The admin's personal
 * Facebook must be a member of each group.
 *
 *   plan()          each day, at most groupsDailyMax group shares across all
 *                   companies: a joined, active group that has not had a share
 *                   for groupsGapDays gets the newest Page post of its company
 *                   (last 7 days) it has not had yet, at a random time in the
 *                   sharing hours, at least groupsMinGapMinutes from any other
 *                   share (profile or group); since 2026-12-15 the groups are
 *                   tried in rank order (StudioGroupRank: proven groups by
 *                   score, a part of each round for groups being tested,
 *                   rested and "never" groups left out)
 *   writeCaptions() the AI writes the words for that group (first person,
 *                   short, fits the group, never the same words twice), with a
 *                   tracked link at the end; then they wait for the admin's OK
 *                   (groupsReviewFirst) or are ready
 *   next()          the extension's whole queue, ONE step at a time:
 *                   test > profile share > group_verify > group share >
 *                   group_check > post_metrics
 *   report()        how a step went: shared (pending the group's admins, or
 *                   published), approved/declined, the numbers 1, 3 and 7 days
 *                   later, membership
 *
 * Facebook safety: shares only in the hours, the day's caps and gaps; checks
 * and reads only in the hours, at most READS_PER_DAY a day, READ_GAP_MINUTES
 * apart; nothing while another step is going.
 *
 * 2026-12-16, group campaigns (StudioGroupCampaigns): while an admin's campaign
 * is on (running or paused), plan() plans nothing for them and only the
 * campaign's shares go out, with the campaign's shares a day and days between
 * shares to a group (live()); checks and number reads go on.
 */
class StudioGroupShares
{
    /** A share the extension started but never reported on is "unsure" after this. */
    public const SHARING_MINUTES = 15;

    /** Tries for a share that failed before anything was posted. */
    public const MAX_ATTEMPTS = 3;

    public const AI_ATTEMPTS = 3;

    /** Page posts this recent can go to groups. */
    public const POST_DAYS = 7;

    /** Members are checked again after this; a pending join request after REQUESTED_DAYS. */
    public const VERIFY_DAYS = 14;

    public const REQUESTED_DAYS = 2;

    /** A membership check that failed is tried again after this. */
    public const VERIFY_RETRY_HOURS = 6;

    /** A check or read handed out and never reported comes back after this. */
    public const LEASE_MINUTES = 30;

    /** Approval checks and number reads (group_check + post_metrics) a day, and the gap between steps. */
    public const READS_PER_DAY = 12;

    public const VERIFIES_PER_DAY = 15;

    public const READ_GAP_MINUTES = 5;

    /** A non-share step (check, read) is "going" for at most this long. */
    public const BUSY_MINUTES = 5;

    /** A share waiting for the group's admins is checked daily for this long, then left as it is. */
    public const PENDING_DAYS = 7;

    /** Approval checks per share at most. */
    public const MAX_CHECKS = 12;

    /** Words still waiting for the admin's OK this long after their time are skipped. */
    public const REVIEW_EXPIRE_DAYS = 3;

    public const WORDS_MAX = 2000;

    /** Longest AI words (before the link). */
    public const AI_MAX = 320;

    /** Failures where nothing was posted: worth another try later (at most MAX_ATTEMPTS). */
    public const SAFE_RETRY = ['logged_out', 'challenge', 'no_tab', 'page_not_loaded', 'no_composer', 'timeout_before_post', 'extension_error',
        'no_share_button', 'no_group_choice', 'group_not_found'];

    public const STATUS_CLASS = [
        'writing' => 'bg-info text-white', 'review' => 'bg-warning text-dark', 'ready' => 'bg-primary', 'sharing' => 'bg-primary',
        'pending' => 'bg-warning text-dark', 'published' => 'bg-success', 'declined' => 'bg-danger', 'failed' => 'bg-danger',
        'unsure' => 'bg-warning text-dark', 'skipped' => 'bg-light text-dark',
    ];

    /** Paths under facebook.com/groups/ that are not a group. */
    public const NOT_GROUPS = ['feed', 'discover', 'joins', 'create', 'search', 'notifications', 'your_groups', 'groups', 'categories', 'invites'];

    /** Remembered once true (the tables never go away while the app runs; a "no" is asked again). */
    private static bool $installed = false;

    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = Schema::hasTable('studio_group_shares') && Schema::hasTable('studio_fb_groups')
                && Schema::hasColumn('studio_share_settings', 'groupsEnabled');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The admin's group settings with the defaults filled in (a row made in this request has no database defaults loaded). */
    public static function cfg(StudioShareSetting $s): array
    {
        return [
            'enabled' => $s->groupsEnabled === null ? true : (bool) $s->groupsEnabled,
            'dailyMax' => max(1, min(10, (int) ($s->groupsDailyMax ?? 3))),
            'gapDays' => max(1, (int) ($s->groupsGapDays ?? 7)),
            'reviewFirst' => (bool) $s->groupsReviewFirst,
            // off by default since 2026-12-08: the Page post itself is shared (with its photo), no extra link
            'link' => (bool) $s->groupsLink,
            'minGap' => max(1, (int) ($s->groupsMinGapMinutes ?? 60)),
            'metricsDays' => self::metricsDays($s->metricsDays ?? '1,3,7'),
            // 2026-12-15: the part of each round for groups still being tested (StudioGroupRank)
            'explorePct' => StudioGroupRank::explorePct($s),
        ];
    }

    /**
     * The settings that hold now (2026-12-16): cfg() with a group campaign's say. While a
     * campaign is on, 'regular' is false (the regular group sharing is off), 'enabled' is
     * true (the steps go on for the campaign) and a running campaign's shares a day and
     * days between shares to a group hold. 'campaignId' / 'campaignStatus': the campaign.
     */
    public static function live(StudioShareSetting $s): array
    {
        $c = self::cfg($s);
        $camp = StudioGroupCampaigns::on((int) $s->usersId);
        $c['regular'] = $c['enabled'] && ! $camp;
        $c['campaignId'] = $camp ? (int) $camp->id : null;
        $c['campaignStatus'] = $camp ? $camp->status : null;
        if ($camp) {
            $c['enabled'] = true;
            $c['dailyMax'] = max(1, min(StudioGroupCampaigns::DAILY_MAX, (int) $camp->dailyMax));
            $c['gapDays'] = max(1, (int) $camp->gapDays);
        }

        return $c;
    }

    /** When a group shared at $last may have its next share: gapDays later (a campaign counts whole days: Monday, gap 2, Wednesday). */
    public static function nextAllowed(Carbon $last, array $c): Carbon
    {
        return ! empty($c['campaignId']) ? $last->copy()->timezone('Asia/Manila')->startOfDay()->addDays($c['gapDays']) : $last->copy()->addDays($c['gapDays']);
    }

    /** "1,3,7" → [1, 3, 7] (1-60, at most 5, sorted). */
    public static function metricsDays(?string $text): array
    {
        $days = [];
        foreach (explode(',', (string) $text) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part) && (int) $part >= 1 && (int) $part <= 60) {
                $days[(int) $part] = (int) $part;
            }
        }
        sort($days);

        return array_slice(array_values($days), 0, 5);
    }

    /** A Facebook post address the extension found, or null. */
    public static function permalink($value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (strlen($value) > 500 || ! preg_match('#^https://([a-z0-9-]+\.)?facebook\.com/\S+$#i', $value)) {
            return null;
        }

        return preg_replace('/#.*$/', '', $value);
    }

    /** The group's clean address (https://www.facebook.com/groups/{id}/). */
    public static function groupUrl(StudioFbGroup $g): string
    {
        return StudioFbGroup::cleanUrl((string) $g->url) ?: (string) $g->url;
    }

    /** One key per Facebook group, so a group two companies list still gets one share per gap. */
    public static function fbKey(StudioFbGroup $g): string
    {
        $id = $g->fbGroupId ?: StudioFbGroup::idFromUrl((string) $g->url);

        return $id ? mb_strtolower($id) : 'row' . $g->id;
    }

    // ------------------------------------------------------------------
    // Every minute (studio:run)
    // ------------------------------------------------------------------

    public static function run(): array
    {
        if (! self::installed()) {
            return ['planned' => 0, 'written' => 0, 'expired' => 0];
        }
        $expired = self::expireReviews();
        // 2026-12-16: group campaigns plan their own shares (and end on their day)
        $planned = self::plan() + StudioGroupCampaigns::run();

        return ['planned' => $planned, 'written' => self::writeCaptions(5), 'expired' => $expired];
    }

    /** Words nobody approved within REVIEW_EXPIRE_DAYS of their time: skipped (they can still be approved). */
    public static function expireReviews(): int
    {
        return StudioGroupShare::active()->whereIn('status', ['review', 'writing'])
            ->where('dueAt', '<', self::now()->subDays(self::REVIEW_EXPIRE_DAYS))
            ->update(['status' => 'skipped', 'lastError' => 'Nobody approved it within ' . self::REVIEW_EXPIRE_DAYS . ' days of its time, so it was skipped. Press "Share after all" to share it.']);
    }

    /** Today's group shares for every admin with groups on and the extension set up. */
    public static function plan(): int
    {
        $made = 0;
        $now = self::now();
        foreach (StudioShareSetting::active()->whereNotNull('agentTokenHash')->get() as $s) {
            $c = self::cfg($s);
            // 2026-12-16: off while a group campaign is on (it plans its own)
            if ($c['enabled'] && ! StudioGroupCampaigns::on((int) $s->usersId)) {
                $made += self::planFor($s, $c, $now);
            }
        }

        return $made;
    }

    public static function planFor(StudioShareSetting $s, array $c, Carbon $now): int
    {
        [, $end] = $s->window($now);
        if ($now->gte($end->copy()->subMinutes(15))) {
            return 0; // today's hours are over: tomorrow's shares are planned after midnight
        }
        $uid = (int) $s->usersId;
        $dayStart = $now->copy()->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $mine = fn () => StudioGroupShare::active()->forUser($uid);

        // the day's limit counts today's shares and words from earlier days still waiting for the admin's OK
        $today = $mine()->where('status', '!=', 'skipped')->where('dueAt', '>=', $dayStart)->where('dueAt', '<', $dayEnd)->count();
        $waiting = $mine()->whereIn('status', ['writing', 'review'])->where('dueAt', '<', $dayStart)->count();
        $room = $c['dailyMax'] - $today - $waiting;
        if ($room <= 0) {
            return 0;
        }

        // 2026-12-15: each group's score and standing, worked out within the hour (StudioGroupRank)
        $ranked = StudioGroupRank::installed();
        if ($ranked) {
            StudioGroupRank::ensureFresh($uid, $now);
        }
        $groups = StudioFbGroup::active()->forUser($uid)->where('status', 'active')->where('membership', 'member')
            // never one marked unjoinable (asked to join, not let in for 30 days), even if it was switched back on
            ->when(StudioGroupFinder::installed(), fn ($q) => $q->where(fn ($q) => $q->whereNull('joinStatus')->orWhere('joinStatus', '!=', 'unjoinable')))
            ->orderBy('id')->get();
        if ($groups->isEmpty()) {
            return 0;
        }
        $targets = StudioPostTarget::active()->forUser($uid)->with('post')
            ->where('platform', 'facebook')->where('status', 'published')->whereNotNull('externalUrl')
            ->where('publishedAt', '>=', $now->copy()->subDays(self::POST_DAYS))
            ->orderByDesc('publishedAt')->orderByDesc('id')->limit(100)->get()
            ->filter(fn ($t) => $t->post && $t->post->delete_status === 'active' && $t->post->brandId)
            // 2026-12-14: "No groups" picked in the composer for this post
            ->reject(fn ($t) => self::groupChoice($t) === 'none')->values();
        if ($targets->isEmpty()) {
            return 0;
        }
        $byBrand = $targets->groupBy(fn ($t) => (int) $t->post->brandId);
        $had = [];
        $held = StudioGroupCampaigns::installed();
        foreach ($mine()->whereIn('targetId', $targets->pluck('id'))
            // 2026-12-16: a share a group campaign took back does not count as had: it is planned again when it fits
            ->when($held, fn ($q) => $q->where(fn ($q) => $q->where('status', '!=', 'skipped')->orWhereNull('errorCode')->orWhere('errorCode', '!=', StudioGroupCampaigns::HELD)))
            ->get(['groupId', 'targetId']) as $r) {
            $had[$r->groupId . ':' . $r->targetId] = true;
        }
        $keys = self::groupKeys($uid);
        $recent = self::recentKeys($uid, $now->copy()->subDays($c['gapDays']), $keys);
        $todayTargets = $mine()->where('status', '!=', 'skipped')->where('dueAt', '>=', $dayStart)->where('dueAt', '<', $dayEnd)->pluck('targetId')->all();
        $taken = self::takenTimes($uid, $dayStart, $dayEnd);

        // a post the composer named groups for goes only to those groups (2026-12-14), and those
        // groups come first; the day's limit, the gap per group and the hours still hold
        $fresh = fn ($g) => ($byBrand->get((int) $g->brandId) ?? collect())
            ->reject(fn ($t) => isset($had[$g->id . ':' . $t->id]))
            ->filter(fn ($t) => self::groupAllows($t, $g))->values();
        $named = fn ($g) => $fresh($g)->contains(fn ($t) => is_array(self::groupChoice($t)));
        if ($ranked) {
            // 2026-12-15: the groups that can take a share today, in rank order: "always" groups, tested groups by
            // score with a part of the round (groupsExplorePct) kept for groups being tested, then the rest being
            // tested, then low interaction; rested and "never" groups left out (a rested one a post named stays in)
            $open = $groups->reject(fn ($g) => isset($recent[self::fbKey($g)]) || $fresh($g)->isEmpty())->values();
            $order = StudioGroupRank::order($open, $room, StudioGroupRank::explorePct($s), $named, $now);
        } else {
            $order = $groups->shuffle();
        }
        $made = 0;
        foreach ($order->sortBy(fn ($g) => $named($g) ? 0 : 1)->values() as $g) {
            if ($room <= 0) {
                break;
            }
            $key = self::fbKey($g);
            if (isset($recent[$key])) {
                continue;
            }
            $list = $fresh($g);
            if ($list->isEmpty()) {
                continue;
            }
            // a post that named this group first; else the newest post the group has not had,
            // one another group is not getting today, when there is one
            $asked = $list->filter(fn ($t) => is_array(self::groupChoice($t)))->values();
            $pool = $asked->isNotEmpty() ? $asked : $list;
            $pick = $pool->first(fn ($t) => ! in_array($t->id, $todayTargets, true)) ?: $pool->first();
            $due = self::slot($s, $now, $taken, $c['minGap']);
            if (! $due) {
                break; // no room left in today's hours
            }
            StudioGroupShare::create([
                'usersId' => $uid,
                'brandId' => (int) $g->brandId,
                'groupId' => $g->id,
                'postId' => $pick->post->id,
                'targetId' => $pick->id,
                'postUrl' => mb_substr((string) $pick->externalUrl, 0, 500),
                'status' => 'writing',
                'dueAt' => $due,
                'delete_status' => 'active',
            ]);
            $taken[] = $due;
            $recent[$key] = true;
            $todayTargets[] = $pick->id;
            $room--;
            $made++;
        }

        return $made;
    }

    /**
     * The composer's choice of groups for this Facebook Page post (2026-12-14, target
     * option shareGroups): 'auto' (the system picks, the rules above; also when nothing
     * was chosen), 'none', or the group ids picked.
     */
    public static function groupChoice(StudioPostTarget $t)
    {
        $v = data_get((array) $t->options, 'shareGroups');
        if (is_array($v)) {
            return array_values(array_map('intval', $v));
        }

        return $v === 'none' ? 'none' : 'auto';
    }

    /** May $g get a share of this Page post? */
    public static function groupAllows(StudioPostTarget $t, StudioFbGroup $g): bool
    {
        $choice = self::groupChoice($t);

        return $choice === 'auto' || (is_array($choice) && in_array((int) $g->id, $choice, true));
    }

    /** group row id → its Facebook group key, removed groups included (their history still counts). */
    public static function groupKeys(int $uid): array
    {
        $out = [];
        foreach (StudioFbGroup::forUser($uid)->get(['id', 'fbGroupId', 'url']) as $g) {
            $out[$g->id] = self::fbKey($g);
        }

        return $out;
    }

    /** The Facebook groups that had a share since $since, or have one planned or going. */
    public static function recentKeys(int $uid, Carbon $since, array $keys): array
    {
        $out = [];
        $rows = StudioGroupShare::active()->forUser($uid)->where('status', '!=', 'skipped')
            ->where(fn ($q) => $q->where('dueAt', '>', $since)->orWhere('startedAt', '>', $since)->orWhere('sharedAt', '>', $since)
                ->orWhereIn('status', ['writing', 'review', 'ready', 'sharing']))
            ->pluck('groupId');
        foreach ($rows as $gid) {
            $out[$keys[$gid] ?? 'row' . $gid] = true;
        }

        return $out;
    }

    /** When $g's Facebook group last had a share go out (or maybe go out), not counting share $exclude. */
    public static function groupLastShared(StudioFbGroup $g, ?int $exclude = null): ?Carbon
    {
        $key = self::fbKey($g);
        $ids = collect(self::groupKeys((int) $g->usersId))->filter(fn ($k) => $k === $key)->keys()->all();
        $q = fn () => StudioGroupShare::active()->whereIn('groupId', $ids ?: [$g->id])
            ->when($exclude, fn ($q) => $q->where('id', '!=', $exclude))
            ->whereIn('status', ['sharing', 'pending', 'published', 'declined', 'unsure']);

        return self::latest([$q()->max('startedAt'), $q()->max('sharedAt')]);
    }

    /** Every share time today (planned, going or done), profile and group, for the gaps. */
    public static function takenTimes(int $uid, Carbon $from, Carbon $to): array
    {
        $times = [];
        $add = function ($value) use (&$times, $from, $to) {
            if ($value) {
                $t = $value instanceof Carbon ? $value->copy()->timezone('Asia/Manila') : Carbon::parse($value, 'Asia/Manila');
                if ($t->gte($from) && $t->lt($to)) {
                    $times[] = $t;
                }
            }
        };
        foreach (StudioGroupShare::active()->forUser($uid)->where('status', '!=', 'skipped')
            ->where(fn ($q) => $q->whereBetween('dueAt', [$from, $to])->orWhereBetween('startedAt', [$from, $to]))->get(['dueAt', 'startedAt']) as $r) {
            $add($r->startedAt ?: $r->dueAt);
        }
        foreach (StudioProfileShare::active()->forUser($uid)->whereNotIn('status', ['skipped', 'failed'])
            ->where(fn ($q) => $q->whereBetween('dueAt', [$from, $to])->orWhereBetween('startedAt', [$from, $to])->orWhereBetween('sharedAt', [$from, $to]))
            ->get(['status', 'dueAt', 'startedAt', 'sharedAt']) as $r) {
            $add(in_array($r->status, ['writing', 'review', 'ready'], true) ? $r->dueAt : ($r->sharedAt ?: $r->startedAt));
        }

        return $times;
    }

    /**
     * A random time in $day's sharing hours (from 5 minutes from now), at least
     * $gapMinutes from every time in $taken; null when there is no such room.
     */
    public static function slot(StudioShareSetting $s, Carbon $now, array $taken, int $gapMinutes, ?Carbon $day = null): ?Carbon
    {
        [$start, $end] = $s->window($day ?: $now);
        $from = $start->getTimestamp();
        $from = max($from, $now->getTimestamp() + 5 * 60);
        $to = $end->getTimestamp() - 5 * 60;
        if ($to <= $from) {
            return null;
        }
        $gap = $gapMinutes * 60;
        $free = [[$from, $to]];
        foreach ($taken as $t) {
            $a = $t->getTimestamp() - $gap;
            $b = $t->getTimestamp() + $gap;
            $next = [];
            foreach ($free as [$x, $y]) {
                if ($b <= $x || $a >= $y) {
                    $next[] = [$x, $y];
                    continue;
                }
                if ($a > $x) {
                    $next[] = [$x, $a];
                }
                if ($b < $y) {
                    $next[] = [$b, $y];
                }
            }
            $free = $next;
        }
        $total = array_sum(array_map(fn ($r) => $r[1] - $r[0], $free));
        if ($total <= 0) {
            return null;
        }
        $pick = random_int(0, $total);
        foreach ($free as [$x, $y]) {
            if ($pick <= $y - $x) {
                return Carbon::createFromTimestamp($x + $pick, 'Asia/Manila');
            }
            $pick -= $y - $x;
        }

        return null;
    }

    /** A free slot from $now (or $notBefore, when later): that day, else the next two, else the start of the hours after. */
    private static function slotSoon(StudioShareSetting $s, Carbon $now, int $gap, ?Carbon $notBefore = null): Carbon
    {
        $uid = (int) $s->usersId;
        $from = ($notBefore && $notBefore->gt($now)) ? $notBefore->copy() : $now->copy();
        for ($add = 0; $add < 3; $add++) {
            $day = $from->copy()->startOfDay()->addDays($add);
            $at = self::slot($s, $add === 0 ? $from : $day, self::takenTimes($uid, $day, $day->copy()->addDay()), $gap, $day);
            if ($at) {
                return $at;
            }
        }

        return StudioProfileShares::intoWindow($s, $from->copy()->addDays(3));
    }

    // ------------------------------------------------------------------
    // The words
    // ------------------------------------------------------------------

    public static function writeCaptions(int $limit = 5): int
    {
        $written = 0;
        foreach (StudioGroupShare::active()->where('status', 'writing')->orderBy('dueAt')->limit($limit)->get() as $share) {
            $s = StudioShareSetting::active()->forUser($share->usersId)->first();
            if ($s && self::write($share, $s)) {
                $written++;
            }
        }

        return $written;
    }

    /** True when the words were written. A failure is kept on the share; after three it waits for the admin. */
    public static function write(StudioGroupShare $share, StudioShareSetting $s): bool
    {
        $group = $share->group;
        $post = $share->post;
        if (! $group || $group->delete_status !== 'active') {
            $share->update(['status' => 'skipped', 'lastError' => 'The group was removed from the list.']);

            return false;
        }
        if (! $post || $post->delete_status !== 'active') {
            $share->update(['status' => 'skipped', 'lastError' => 'The Studio post is gone.']);

            return false;
        }
        $c = self::cfg($s);
        $link = $c['link'] ? self::linkFor($share) : null;
        if (! StudioText::available()) {
            $share->update(['status' => 'review', 'text' => $link,
                'lastError' => 'No AI key is set up (Studio > Settings > AI), so the words were not written. Write them here' . ($link ? ', above the link' : '') . ', then approve.']);

            return false;
        }
        try {
            $words = self::words($share, $group, $post, $s, $link !== null);
        } catch (\Throwable $e) {
            $tries = (int) $share->aiAttempts + 1;
            $last = $tries >= self::AI_ATTEMPTS;
            $share->update([
                'aiAttempts' => $tries,
                'status' => $last ? 'review' : 'writing',
                'text' => $last ? $link : $share->text,
                'lastError' => mb_substr('The AI could not write the words: ' . StudioErrors::say($e, 'it could not be reached.') . ($last ? ' Write them here, then approve.' : ''), 0, 500),
            ]);

            return false;
        }
        $share->update([
            'text' => $link ? $words . "\n\n" . $link : $words,
            'aiAttempts' => (int) $share->aiAttempts + 1,
            'status' => $c['reviewFirst'] ? 'review' : 'ready',
            'lastError' => null,
        ]);

        return true;
    }

    /** The AI's words for this group: first person, short, fitting the group, never the same twice. */
    public static function words(StudioGroupShare $share, StudioFbGroup $group, StudioPost $post, StudioShareSetting $s, bool $withLink = false): string
    {
        $brand = $post->brand ?: $group->brand;
        $voice = trim((string) $s->voice);
        $notes = trim((string) $group->notes);
        $camp = $share->campaignId && StudioGroupCampaigns::installed() ? StudioGroupCampaign::find($share->campaignId) : null;
        $brief = $camp ? trim((string) $camp->brief) : '';
        $earlier = StudioGroupShare::active()->forUser($share->usersId)->where('id', '!=', $share->id)->whereNotNull('text')
            ->orderByDesc('id')->limit(8)->pluck('text')->map(fn ($t) => self::stripLinks((string) $t))->filter()->values()->all();

        $system = 'You write the few words a person adds when they share their own company\'s Facebook Page post into a Facebook GROUP they are a member of.'
            . "\nAbout the person: " . ($voice !== '' ? $voice : 'They own or run ' . ($brand ? $brand->name : 'the company') . '.')
            . ($brand ? "\nThe company: " . $brand->name . '. ' . trim((string) $brand->description) . ($brand->website ? ' (' . $brand->website . ')' : '') : '')
            . "\nThe group: " . ($group->name ? '"' . $group->name . '"' : 'a Facebook group (its name is not known yet)') . '.'
            . ($notes !== '' ? "\nWhat the group is about and its rules: " . mb_substr($notes, 0, 1500) : '')
            // 2026-12-16: a group campaign's note for the words
            . ($brief !== '' ? "\nWhat the person wants these group posts to lead to (weave it in naturally, in your own words, never pushy, no links): " . mb_substr($brief, 0, StudioGroupCampaigns::BRIEF_MAX) : '')
            . "\nRules:"
            . "\n- First person, natural and friendly, like a member talking to the group. Not the company's voice, not an ad."
            . "\n- One to three short sentences, at most 280 characters in all."
            . "\n- Fit the group: say why the post is useful to the people in it, or ask them a short question about it. Follow the group's rules."
            . "\n- Start differently from the earlier words below and never repeat them. Do not start with \"Check out\", \"Excited to share\", \"Sharing this\" or \"Hi everyone\"."
            . "\n- No hashtags. No links (the post is attached" . ($withLink ? ' and a link is added after your words' : '') . '). At most one emoji, only if it fits.'
            . "\n- Never pushy, never invent prices, dates or facts the post does not give."
            . "\n- Write in the language of the Page's caption (English, Filipino or Taglish, as it is)."
            . "\nAnswer with the words only.";
        // 2026-12-14: a post may be words only, or several photos
        $ids = $post->mediaIdList();
        if ($ids === []) {
            $what = 'words only (no photo or video)';
        } elseif (count($ids) > 1) {
            $what = count($ids) . ' photos together (an album)';
        } else {
            $media = (int) $post->mediaId === $ids[0] && $post->media ? $post->media : \App\Models\StudioMedia::find($ids[0]);
            $what = 'a ' . ($media && $media->kind === 'image' ? 'photo' : 'video');
        }
        $user = "The Page's caption:\n" . (trim((string) $post->caption) !== '' ? trim((string) $post->caption) : '(no caption)')
            . "\n\nWhat was posted: " . $what . '.';
        if ($earlier) {
            $user .= "\n\nTheir earlier words in groups (start differently, never repeat):\n- " . implode("\n- ", array_map(fn ($t) => mb_substr($t, 0, 160), array_slice($earlier, 0, 8)));
        }

        $text = self::clean(StudioText::complete($system, $user, 400, 0.95));
        if ($text === '') {
            throw new RuntimeException('The AI answered with nothing usable.');
        }
        if (self::isRepeat($text, (int) $share->usersId, (int) $share->id)) {
            throw new RuntimeException('It wrote words already used in a group.');
        }

        return $text;
    }

    /** No quotes, markdown, links or hashtags; whole sentences up to AI_MAX. */
    public static function clean(string $text): string
    {
        $text = trim($text);
        $text = trim((string) preg_replace('/^"(.*)"$/su', '$1', $text));
        $text = str_replace(['**', '__'], '', $text);
        $text = self::stripLinks($text);
        $text = (string) preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $text);
        $text = trim((string) preg_replace('/[ \t]{2,}/', ' ', $text));
        if (mb_strlen($text) > self::AI_MAX) {
            $cut = mb_substr($text, 0, self::AI_MAX);
            $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0);
            $text = $end > 40 ? mb_substr($cut, 0, $end + 1) : rtrim($cut) . '…';
        }

        return trim($text);
    }

    /** The words without the share's own tracked link (and the blank line before it). */
    public static function withoutLink(StudioGroupShare $share, string $text): string
    {
        $link = $share->linkId ? StudioShortLink::find($share->linkId) : null;
        $links = __NAMESPACE__ . '\StudioLinks';
        if (! $link || ! class_exists($links)) {
            return $text;
        }
        $url = (string) $links::shortUrl($link);
        $out = trim((string) preg_replace('~\s*' . preg_quote($url, '~') . '\S*~u', '', $text));

        return $out !== '' ? $out : $text;
    }

    public static function stripLinks(string $text): string
    {
        return trim((string) preg_replace('~\s*(https?://|www\.)\S+~i', '', $text));
    }

    /** The same words (letters only, any case) were used in another group share already. */
    private static function isRepeat(string $text, int $uid, int $exclude): bool
    {
        $norm = fn (string $t) => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(self::stripLinks($t))));
        $mine = $norm($text);
        if ($mine === '') {
            return false;
        }
        foreach (StudioGroupShare::active()->forUser($uid)->where('id', '!=', $exclude)->whereNotNull('text')->orderByDesc('id')->limit(300)->pluck('text') as $t) {
            if ($norm((string) $t) === $mine) {
                return true;
            }
        }

        return false;
    }

    /** The tracked short link for the words (Part L's StudioLinks), or null (no service yet, no website, or it failed). */
    public static function linkFor(StudioGroupShare $share): ?string
    {
        $links = __NAMESPACE__ . '\\StudioLinks';
        if (! class_exists($links) || ! method_exists($links, 'forGroupShare') || ! method_exists($links, 'shortUrl')) {
            return null;
        }
        try {
            if ($share->linkId && ($existing = StudioShortLink::find($share->linkId))) {
                return (string) $links::shortUrl($existing);
            }
            $dest = self::destination($share);
            if ($dest === null) {
                return null;
            }
            $link = $links::forGroupShare($share, $dest);
            $share->forceFill(['linkId' => $link->id])->save();

            return (string) $links::shortUrl($link);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Where the link goes: the first company-website link in the Page post's caption, else the company's website. */
    public static function destination(StudioGroupShare $share): ?string
    {
        $post = $share->post;
        $target = $share->targetId ? StudioPostTarget::find($share->targetId) : null;
        $caption = trim((string) ($target ? $target->caption : '')) ?: trim((string) optional($post)->caption);
        $hosts = [];
        foreach (StudioBrand::active()->whereNotNull('website')->pluck('website') as $site) {
            $h = self::host((string) $site);
            if ($h) {
                $hosts[] = $h;
            }
        }
        if ($hosts && preg_match_all('~https?://[^\s<>"\'\)\]]+~i', $caption, $m)) {
            foreach ($m[0] as $url) {
                $url = rtrim($url, '.,;:!?');
                $h = self::host($url);
                foreach ($hosts as $site) {
                    if ($h && ($h === $site || str_ends_with($h, '.' . $site))) {
                        return $url;
                    }
                }
            }
        }
        $brand = ($post ? $post->brand : null) ?: StudioBrand::find($share->brandId);
        $site = $brand ? trim((string) $brand->website) : '';
        if ($site === '') {
            return null;
        }

        return preg_match('~^https?://~i', $site) ? $site : 'https://' . $site;
    }

    private static function host(string $url): ?string
    {
        $host = parse_url(preg_match('~^https?://~i', $url) ? $url : 'https://' . $url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = mb_strtolower($host);

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    // ------------------------------------------------------------------
    // The extension's queue
    // ------------------------------------------------------------------

    public static function key(StudioShareSetting $s, string $what): string
    {
        return 'studio-share-agent:' . $s->usersId . ':' . $what;
    }

    public static function none(): array
    {
        return ['task' => null, 'wait' => null, 'message' => null];
    }

    /** Nothing to hand out until $at. $held: something is due but held back (its message wins). */
    public static function waitUntil(Carbon $at, Carbon $now, string $message, bool $held = false): array
    {
        return ['task' => null, 'wait' => (int) max(60, min(900, $now->diffInSeconds($at, false))), 'message' => $message, 'held' => $held];
    }

    /** Something is due, but it is outside the hours: wait for their next start. */
    public static function waitForHours(StudioShareSetting $s, Carbon $now, string $message): array
    {
        [$start] = $s->window($now);
        $next = $now->lt($start) ? $start : $s->window($now->copy()->addDay())[0];

        return self::waitUntil($next, $now, $message, true);
    }

    /**
     * The extension's next step: {task, wait, message}. Priority: a test run >
     * a due profile share > a group membership check > a due group share > an
     * approval check > reading a post's numbers. Nothing while a share is
     * going (or, for 5 minutes, a check that has not reported back).
     */
    /** The extension version that knows the group steps (group_verify, group_share, group_check, post_metrics). */
    public const MIN_AGENT = '1.1.0';

    /**
     * The extension version that shares into a group with Facebook's own Share button on
     * the Page post (Share > Group > the group), so the post comes with its photo. Older
     * ones paste the post's address into the group's own post box.
     */
    public const NATIVE_AGENT = '1.3.0';

    /**
     * 2026-12-23: the extension version whose numbers can be trusted (post_metrics). The user: "it
     * says i have 102 commments and 154 reactions but i don't have it when i checked in the group
     * it shared". Facebook shows no numbers under a post nobody reacted to or commented on, and
     * 1.11.0 and older then read the rest of the page (the group's other posts) and kept their
     * numbers and comments. 1.11.1 reads only the post (found by its words, task.match) and counts
     * no number as 0. Older ones are not given numbers to read.
     */
    public const READS_AGENT = '1.11.1';

    /**
     * 2026-12-31, the user: "cant we use the extension to check these" (the posts and shares whose own
     * link the extension never read: they could not be read at all). The version whose post_metrics
     * looks for a post down your profile or the group's "your posts" list by its words (task.find),
     * reads it there and sends its own link back.
     */
    public const FIND_AGENT = '1.20.0';

    /** Your own profile (Facebook opens the signed-in account's). */
    public const PROFILE_URL = 'https://www.facebook.com/me';

    /** A post on a profile: /{name}/posts/{id}, permalink.php, a photo, a video or a reel (the extension's ownPostLink). */
    public const PROFILE_POST = '#^https://(?:www\.|web\.|m\.)?facebook\.com/(?:[^/?\#]+/posts/[^/?\#]+|(?:permalink|story)\.php\?story_fbid=|photo/?\?fbid=|[^/?\#]+/videos/\d+|reel/\d+|watch/?\?v=)#i';

    /** A post in a group: /groups/{id}/posts/{post} or /permalink/{post} (the extension's groupPermalink). */
    public const GROUP_POST = '#^https://(?:www\.|web\.|m\.)?facebook\.com/groups/[^/?\#]+/(?:posts|permalink)/[^/?\#]+#i';

    public static function agentFinds(StudioShareSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::FIND_AGENT, '>=');
    }

    /** Enough words to find a post by (the extension looks for 8 letters or more of matchOf). */
    public static function findable(?string $text): bool
    {
        $k = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(self::matchOf($text))));

        return mb_strlen($k) >= 8;
    }

    /** The post ids in a Facebook address (pfbid… and the numeric ones), as the extension's postKeys. */
    public static function postKeysOf(?string $url): array
    {
        $s = rawurldecode((string) $url);
        preg_match_all('/pfbid0?[0-9A-Za-z]{12,}/', $s, $a);
        preg_match_all('#(?:/posts/|/permalink/|/videos/|/reel/|story_fbid=|[?&]fbid=|/photos/[^/]+/)(\d{6,})#', $s, $b);

        return array_values(array_unique(array_merge($a[0], $b[1])));
    }

    /**
     * How many screens to look down your profile for a post that went out at $since: two for each
     * post and share of yours that went out after it (they are above it), and some to spare.
     */
    public static function profileDepth(int $uid, ?Carbon $since): int
    {
        if (! $since) {
            return 12;
        }
        $after = StudioPostTarget::active()->where('platform', 'fbprofile')->where('status', 'published')->where('publishedAt', '>', $since)
            ->whereIn('postId', StudioPost::select('id')->where('usersId', $uid))->count()
            + StudioProfileShare::active()->forUser($uid)->where('status', 'shared')->where('sharedAt', '>', $since)->count();

        return max(6, min(40, $after * 2 + 6));
    }

    /** The same in the group's "your posts" list: your later posts in that group. */
    public static function groupDepth(StudioGroupShare $share): int
    {
        $since = $share->publishedAt ?: $share->sharedAt;
        $after = $since ? StudioGroupShare::active()->forUser($share->usersId)->where('groupId', $share->groupId)->where('status', 'published')
            ->where(fn ($q) => $q->where('publishedAt', '>', $since)->orWhere(fn ($q) => $q->whereNull('publishedAt')->where('sharedAt', '>', $since)))->count() : 5;

        return max(4, min(30, $after * 2 + 4));
    }

    /**
     * The link the extension found for a share it looked for by its words, or null: a post in the
     * group (or on the profile), never the Page post it shares, nor a link another share or post has.
     *
     * @param  StudioGroupShare|StudioProfileShare  $row
     */
    public static function foundShareLink($row, $value): ?string
    {
        $u = self::permalink($value);
        $group = $row instanceof StudioGroupShare;
        if (! $u || ! preg_match($group ? self::GROUP_POST : self::PROFILE_POST, $u)) {
            return null;
        }
        if (array_intersect(self::postKeysOf($u), self::postKeysOf($row->postUrl)) || (! $group && self::samePage($u, $row->postUrl))) {
            return null;
        }
        $taken = ($group ? StudioGroupShare::query() : StudioProfileShare::query())->where('id', '!=', $row->id)->where('permalink', $u)->exists()
            || (! $group && StudioPostTarget::whereIn('platform', ['fbprofile', 'facebook'])->where('externalUrl', $u)->exists());

        return $taken ? null : $u;
    }

    /** Both are posts of the same page or person (/{name}/posts/...): a share's link is never the Page's. */
    public static function samePage(?string $a, ?string $b): bool
    {
        $who = fn ($u) => preg_match('#facebook\.com/([^/?\#]+)/(?:posts|videos)/#i', (string) $u, $m) ? mb_strtolower($m[1]) : null;

        return $who($a) !== null && $who($a) === $who($b);
    }

    public static function agentCanGroups(StudioShareSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::MIN_AGENT, '>=');
    }

    /**
     * The extension's next step (pick()). What it was told is kept for an hour, so the
     * Flows page can say why a share that is due has not gone yet.
     */
    public static function next(StudioShareSetting $s): array
    {
        $answer = self::pick($s);
        try {
            Cache::put(self::key($s, 'said'), ['at' => self::now()->getTimestamp(), 'task' => ! empty($answer['task']),
                'message' => mb_substr((string) ($answer['message'] ?? ''), 0, 300)], self::now()->addHour());
        } catch (\Throwable $e) {
            report($e);
        }

        return $answer;
    }

    /** What the extension was told at its last check, when it was in the last 10 minutes and no step went: the message, or null. */
    public static function heldBecause(StudioShareSetting $s): ?string
    {
        try {
            $said = Cache::get(self::key($s, 'said'));
        } catch (\Throwable $e) {
            return null;
        }
        if (! is_array($said) || ! empty($said['task']) || (int) ($said['at'] ?? 0) < self::now()->getTimestamp() - 600) {
            return null;
        }
        $m = trim((string) ($said['message'] ?? ''));

        return $m !== '' ? $m : null;
    }

    private static function pick(StudioShareSetting $s): array
    {
        $now = self::now();
        $groups = self::installed();
        StudioProfileShares::expireStale($s, $now);
        StudioExtensionPosts::expireStale($s, $now);
        $finder = $groups && StudioGroupFinder::installed();
        if ($groups) {
            self::expireStale($s, $now);
        }
        if ($finder) {
            StudioGroupFinder::expireStale($s, $now);
        }

        $test = StudioProfileShares::testTask($s, $now);
        if ($test) {
            return self::handed($s, $test, $now);
        }
        if (StudioProfileShares::sharing((int) $s->usersId)
            || ($groups && StudioGroupShare::active()->forUser($s->usersId)->where('status', 'sharing')->exists())) {
            return ['task' => null, 'wait' => 120, 'message' => 'A share is still going.'];
        }
        if (StudioExtensionPosts::going((int) $s->usersId, $now)) {
            return ['task' => null, 'wait' => 120, 'message' => 'A scheduled post is still going.'];
        }
        if ($finder && StudioGroupFinder::joining((int) $s->usersId, $now)) {
            return ['task' => null, 'wait' => 120, 'message' => 'A group join is still going.'];
        }
        if ($groups && Cache::get(self::key($s, 'busy'))) {
            return ['task' => null, 'wait' => 60, 'message' => 'A check is still going.'];
        }

        // 2026-12-09: scheduled posts on the Facebook profile and Reddit (StudioExtensionPosts). Their time is the
        // admin's, so they come before everything planned here; a few minutes after the last step ('block': nothing
        // else goes meanwhile, so the post is next)
        $posts = StudioExtensionPosts::dueTask($s, $now);
        if ($posts['task']) {
            return self::handed($s, $posts, $now);
        }
        if (! empty($posts['block'])) {
            return ['task' => null, 'wait' => (int) $posts['wait'], 'message' => $posts['message']];
        }

        // "Share now" on a profile share: it goes at this check (not held by the hours, the day's count or the gap after a group share)
        $asked = $s->enabled ? StudioProfileShares::nowTask($s, $now) : null;
        if ($asked) {
            return self::handed($s, $asked, $now);
        }

        // 2026-12-23: Facebook > Marketplace manager (extension 1.12.0+). A buyer waits for the answer, so its
        // steps (a reply that is due, a chat to read, the inbox every few minutes, a listing) go before the
        // planned shares; FbMarketplace keeps its own hours, daily numbers and a minute after any other step
        $market = FbMarketplace::installed() ? FbMarketplace::nextTask($s, $now) : ['task' => null, 'wait' => 900, 'message' => null];
        if ($market['task']) {
            return self::handed($s, $market, $now);
        }

        $profile = ($groups ? self::profileHold($s, $now) : null) ?? StudioProfileShares::dueTask($s, $now);
        if ($profile['task']) {
            return self::handed($s, $profile, $now);
        }
        // 2026-12-29: Facebook > Comments manager and Invite people (extension 1.19.0+): the replies you
        // approved, the posts their comments are on, the Comments manager now and then, a few invites;
        // FbComments keeps the day's pace the AI planned (FbcPace) and a breath after any other step
        $comments = FbComments::installed() ? FbComments::nextTask($s, $now) : ['task' => null, 'wait' => 900, 'message' => null];
        if ($comments['task']) {
            return self::handed($s, $comments, $now);
        }
        if (! $groups) {
            $why = ! empty($posts['held']) ? $posts : (! empty($market['held']) || ($profile['message'] === null && $market['message'] !== null) ? $market : $profile);
            if ($why['message'] === null && $comments['message'] !== null) {
                $why = $comments;
            }

            return ['task' => null, 'wait' => (int) $why['wait'], 'message' => $why['message']];
        }
        $waits = [$profile];
        if ($posts['message'] !== null) {
            $waits[] = $posts;
        }
        if ($market['message'] !== null) {
            $waits[] = $market;
        }
        if ($comments['message'] !== null) {
            $waits[] = $comments;
        }
        // Group steps need extension 1.1.0+: an older one fails them as "bad_task".
        if (! self::agentCanGroups($s) && StudioFbGroup::active()->forUser($s->usersId)->where('status', 'active')->exists()) {
            $waits[] = ['task' => null, 'wait' => 900, 'held' => true, 'message' => 'Download the extension again (Studio > Settings) and reload it: version ' . self::MIN_AGENT . ' is needed for Facebook Groups.'];
        }
        foreach (self::agentCanGroups($s) ? ['verifyTask', 'shareTask', 'checkTask', 'metricsTask'] : [] as $step) {
            $r = self::$step($s, $now);
            if ($r['task']) {
                return self::handed($s, $r, $now);
            }
            if ($r['message'] !== null) {
                $waits[] = $r;
            }
        }
        // 2026-12-08: finding and joining groups (extension 1.2.0+), after everything else; since 2026-12-27
        // by the running Group finder batches, which take turns (StudioGroupFinder::nextTask)
        if ($finder && StudioGroupFinder::hasWork($s)) {
            if (! StudioGroupFinder::agentCan($s)) {
                $waits[] = ['task' => null, 'wait' => 900, 'held' => true, 'message' => 'Download the extension again (Studio > Settings) and reload it: version ' . StudioGroupFinder::MIN_AGENT . ' is needed to find and join groups.'];
            } else {
                $r = StudioGroupFinder::nextTask($s, $now);
                if ($r['task']) {
                    return self::handed($s, $r, $now);
                }
                if ($r['message'] !== null) {
                    $waits[] = $r;
                }
            }
        }
        // 2026-12-31: your profile's followers once a day for Page growth, with the friend finder off too
        // (when it has work, it reads them itself in its own pace)
        $followers = StudioProfileFollowers::task($s, $now);
        if ($followers) {
            return self::handed($s, $followers, $now);
        }
        // 2026-12-17: Facebook > Friend finder (extension 1.8.0+), last of all: it only reads and
        // asks for friends when nothing else is due (FbFriends keeps its own, slower pace)
        if (FbFriends::hasWork($s)) {
            $r = FbFriends::nextTask($s, $now);
            if ($r['task']) {
                return self::handed($s, $r, $now);
            }
            if ($r['message'] !== null) {
                $waits[] = $r;
            }
        }
        // why nothing goes now: work that is due but held back (hours, limits, gaps) first, then what comes next
        $said = array_filter($waits, fn ($w) => $w['message'] !== null);
        $held = array_filter($said, fn ($w) => ! empty($w['held']));
        $best = null;
        foreach ($held ?: $said as $w) {
            if ($best === null || (int) ($w['wait'] ?? 600) < (int) ($best['wait'] ?? 600)) {
                $best = $w;
            }
        }

        return ['task' => null, 'wait' => (int) max(60, min(900, (int) ($best['wait'] ?? 600))), 'message' => $best['message'] ?? 'Nothing to share.'];
    }

    /**
     * A due profile share also keeps groupsMinGapMinutes after the last GROUP
     * share ("between any two shares"); profile shares among themselves keep
     * their own timing, as before. Null when it may go.
     */
    private static function profileHold(StudioShareSetting $s, Carbon $now): ?array
    {
        if (! $s->enabled || ! StudioProfileShare::active()->forUser($s->usersId)->where('status', 'ready')->where('dueAt', '<=', $now)->exists()) {
            return null;
        }
        $gap = self::cfg($s)['minGap'];
        $last = self::latest([StudioGroupShare::active()->forUser($s->usersId)
            ->whereIn('status', ['sharing', 'pending', 'published', 'declined', 'unsure', 'failed'])->max('startedAt')]);
        if (! $last || $last->lte($now->copy()->subMinutes($gap))) {
            return null;
        }
        $at = $last->copy()->addMinutes($gap);

        return self::waitUntil($at, $now, 'Next share to your profile after ' . $at->format('g:i A') . ' (at least ' . $gap . ' minutes after the last group share).', true);
    }

    /** Notes a step handed out (the gap between steps, the day's counts, "going" for checks) and returns it. */
    private static function handed(StudioShareSetting $s, array $answer, Carbon $now): array
    {
        $type = (string) ($answer['task']['type'] ?? '');
        try {
            Cache::put(self::key($s, 'last'), $now->getTimestamp(), $now->copy()->addDay());
            $day = $now->format('Y-m-d');
            if ($type === 'group_verify') {
                Cache::put(self::key($s, 'verifies:' . $day), (int) Cache::get(self::key($s, 'verifies:' . $day), 0) + 1, $now->copy()->addDays(2));
            } elseif (in_array($type, ['group_check', 'post_metrics'], true)) {
                Cache::put(self::key($s, 'reads:' . $day), (int) Cache::get(self::key($s, 'reads:' . $day), 0) + 1, $now->copy()->addDays(2));
            }
            // (scheduled posts on the profile / Reddit say they are going themselves: StudioExtensionPosts::going)
            if (! in_array($type, ['share', 'group_share', 'group_join', 'profile_post', 'reddit_post', 'tiktok_post'], true)) {
                Cache::put(self::key($s, 'busy'), (string) $answer['task']['id'], $now->copy()->addMinutes(self::BUSY_MINUTES));
            }
        } catch (\Throwable $e) {
            report($e); // the caps are a courtesy; the step still goes
        }

        return $answer;
    }

    /** A read or membership check may go now: inside the day's count and READ_GAP_MINUTES after the last step. */
    private static function gate(StudioShareSetting $s, Carbon $now, string $counter, int $max, string $what): ?array
    {
        if ((int) Cache::get(self::key($s, $counter . ':' . $now->format('Y-m-d')), 0) >= $max) {
            return ['task' => null, 'wait' => 900, 'message' => 'Today\'s ' . $max . ' ' . $what . ' are done; more tomorrow.', 'held' => true];
        }
        $last = (int) Cache::get(self::key($s, 'last'), 0);
        $left = $last + self::READ_GAP_MINUTES * 60 - $now->getTimestamp();
        if ($last && $left > 0) {
            return ['task' => null, 'wait' => max(60, $left), 'message' => 'Next ' . rtrim($what, 's') . ' in a few minutes.', 'held' => true];
        }

        return null;
    }

    /** Group shares the extension started but never reported on: "unsure", and checked in the group later. */
    public static function expireStale(StudioShareSetting $s, ?Carbon $now = null): void
    {
        $now = $now ?: self::now();
        $stale = StudioGroupShare::active()->forUser($s->usersId)->where('status', 'sharing')
            ->where('startedAt', '<', $now->copy()->subMinutes(self::SHARING_MINUTES))->get();
        foreach ($stale as $share) {
            $share->update(['status' => 'unsure', 'nextCheckAt' => $now->copy()->addMinutes(random_int(30, 90)),
                'lastError' => 'The extension started sharing this but never said how it went. It is looked for in the group soon; or look at the group yourself.']);
            optional($share->group)->forceFill(['lastSharedAt' => $share->startedAt])->save();
        }
    }

    /** group_verify: a new group, one whose check was asked for, or a member not checked for 14 days. */
    public static function verifyTask(StudioShareSetting $s, Carbon $now): array
    {
        $finder = StudioGroupFinder::installed();
        $sharing = (bool) self::live($s)['enabled'];
        if (! $sharing && ! ($finder && StudioGroupFinder::on((int) $s->usersId))) {
            return self::none();
        }
        $g = StudioFbGroup::active()->forUser($s->usersId)
            // group sharing off, a Group finder batch running: only the groups the extension found or asked to join
            ->when(! $sharing, fn ($q) => $q->whereNotNull('joinStatus'))
            ->where(function ($q) use ($now, $finder) {
                $q->whereNull('checkedAt')
                    ->orWhere(fn ($q) => $q->where('membership', 'unknown')->whereNull('checkError')->where('checkedAt', '<', $now->copy()->subMinutes(self::LEASE_MINUTES)))
                    ->orWhere(fn ($q) => $q->where('membership', 'unknown')->whereNotNull('checkError')->where('checkedAt', '<', $now->copy()->subHours(self::VERIFY_RETRY_HOURS)))
                    ->orWhere(fn ($q) => $q->where('status', 'active')->where('membership', 'member')->where('checkedAt', '<', $now->copy()->subDays(self::VERIFY_DAYS)));
                if ($finder) {
                    // a group added by hand and waiting: every 2 days; one the extension asked to join: every 3 days (joined, still waiting, or unjoinable after 30)
                    $q->orWhere(fn ($q) => $q->where('status', 'active')->where('membership', 'requested')->where(fn ($q) => $q->whereNull('joinStatus')->orWhere('joinStatus', '!=', 'requested'))
                        ->where('checkedAt', '<', $now->copy()->subDays(self::REQUESTED_DAYS)))
                        ->orWhere(fn ($q) => $q->where('status', 'active')->where('joinStatus', 'requested')
                            ->where('checkedAt', '<', $now->copy()->subDays(StudioGroupFinder::REQUEST_CHECK_DAYS)));
                } else {
                    $q->orWhere(fn ($q) => $q->where('status', 'active')->where('membership', 'requested')->where('checkedAt', '<', $now->copy()->subDays(self::REQUESTED_DAYS)));
                }
            })
            ->orderBy('checkedAt')->orderBy('id')->first();
        if (! $g) {
            return self::none();
        }
        if (! $s->inWindow($now)) {
            return self::waitForHours($s, $now, 'Group checks wait for your sharing hours.');
        }
        $gate = self::gate($s, $now, 'verifies', self::VERIFIES_PER_DAY, 'group checks');
        if ($gate) {
            return $gate;
        }
        $g->forceFill(['checkedAt' => $now])->save();

        return [
            'task' => ['id' => 'gv-' . $g->id, 'type' => 'group_verify', 'url' => self::groupUrl($g)],
            'wait' => 60,
            'message' => 'Checking you are a member of ' . ($g->name ?: 'a Facebook group'),
        ];
    }

    /** Group shares that went out (or may have) today, for the day's limit. */
    public static function sharedToday(int $uid, ?Carbon $now = null): int
    {
        $today = ($now ?: self::now())->copy()->startOfDay();

        return StudioGroupShare::active()->forUser($uid)->whereIn('status', ['sharing', 'pending', 'published', 'declined', 'unsure', 'failed'])
            ->where('startedAt', '>=', $today)->count();
    }

    /** The last time any share (profile or group) went out, or may have. */
    public static function lastShareAt(int $uid): ?Carbon
    {
        return self::latest([
            StudioProfileShare::active()->forUser($uid)->whereIn('status', ['sharing', 'shared', 'unsure'])->max('startedAt'),
            StudioProfileShare::active()->forUser($uid)->whereIn('status', ['shared', 'unsure'])->max('sharedAt'),
            StudioGroupShare::active()->forUser($uid)->whereIn('status', ['sharing', 'pending', 'published', 'declined', 'unsure', 'failed'])->max('startedAt'),
        ]);
    }

    private static function latest(array $values): ?Carbon
    {
        $best = null;
        foreach ($values as $v) {
            if ($v) {
                $t = $v instanceof Carbon ? $v->copy()->timezone('Asia/Manila') : Carbon::parse($v, 'Asia/Manila');
                if (! $best || $t->gt($best)) {
                    $best = $t;
                }
            }
        }

        return $best;
    }

    /** group_share: the next due, approved share, inside the hours, the day's limit and the gaps. */
    public static function shareTask(StudioShareSetting $s, Carbon $now): array
    {
        $c = self::live($s);
        if (! $c['enabled']) {
            return self::none();
        }
        $uid = (int) $s->usersId;
        $ready = fn () => StudioGroupShare::active()->forUser($uid)->where('status', 'ready')->orderBy('dueAt')->orderBy('id');
        $due = $ready()->where('dueAt', '<=', $now)->limit(20)->get();
        if ($due->isEmpty()) {
            $up = $ready()->first();

            return $up ? self::waitUntil($up->dueAt, $now, 'Next group share at ' . $up->dueAt->format('g:i A') . '.') : self::none();
        }
        if (! $s->inWindow($now)) {
            foreach ($due as $share) {
                $share->update(['dueAt' => StudioProfileShares::intoWindow($s, $now)]);
            }

            return self::waitForHours($s, $now, 'Outside your sharing hours; group shares go on at ' . $due->first()->dueAt->format('M j, g:i A') . '.');
        }
        if (self::sharedToday($uid, $now) >= $c['dailyMax']) {
            foreach ($due as $share) {
                $share->update(['dueAt' => self::slotSoon($s, $now->copy()->addDay()->startOfDay(), $c['minGap'])]);
            }

            return ['task' => null, 'wait' => 900, 'message' => 'Today\'s ' . $c['dailyMax'] . ' group share(s) are done; the next ones are tomorrow.', 'held' => true];
        }
        $last = self::lastShareAt($uid);
        if ($last && $last->gt($now->copy()->subMinutes($c['minGap']))) {
            $at = $last->copy()->addMinutes($c['minGap']);

            return self::waitUntil($at, $now, 'Next group share after ' . $at->format('g:i A') . ' (at least ' . $c['minGap'] . ' minutes between shares).', true);
        }
        $reelWaits = false;
        foreach ($due as $share) {
            // 2026-12-16: while a group campaign is on, only its shares go, and only while it runs
            $held = self::campaignHold($share, $c);
            if ($held) {
                $share->forceFill(['status' => 'skipped', 'errorCode' => StudioGroupCampaigns::HELD, 'lastError' => $held])->save();
                continue;
            }
            $g = $share->group;
            if (! $g || $g->delete_status !== 'active') {
                $share->update(['status' => 'skipped', 'lastError' => 'The group was removed from the list.']);
                continue;
            }
            if ($g->membership === 'not_member') {
                $share->update(['status' => 'skipped', 'lastError' => 'Your Facebook is not a member of this group.']);
                continue;
            }
            if ($g->status !== 'active' || $g->membership !== 'member') {
                continue; // paused, or its membership is checked first
            }
            if (StudioProfileShares::agentTooOldFor($s, $share->postUrl)) {
                $reelWaits = true; // a reel: waits for an extension that finds a reel's Share button

                continue;
            }
            $lastHere = self::groupLastShared($g, $share->id);
            if ($lastHere && self::nextAllowed($lastHere, $c)->gt($now)) {
                $share->update(['dueAt' => self::slotSoon($s, $now, $c['minGap'], self::nextAllowed($lastHere, $c))]);
                continue;
            }
            $text = (string) $share->text;
            if (! $c['link'] && $share->linkId) {
                // tracked links switched off: words written with one go without it
                $text = self::withoutLink($share, $text);
            }
            $share->update(['status' => 'sharing', 'startedAt' => $now, 'attempts' => (int) $share->attempts + 1, 'text' => $text]);
            $brand = $share->brand;
            // Facebook's own Share on the Page post (it keeps the photo); it finds the group by its name
            $native = version_compare((string) ($s->agentVersion ?: '0'), self::NATIVE_AGENT, '>=') && trim((string) $g->name) !== '';

            return [
                'task' => ['id' => 'gs-' . $share->id, 'type' => 'group_share', 'url' => self::groupUrl($g), 'postUrl' => (string) $share->postUrl,
                    'text' => $text, 'dryRun' => false, 'groupName' => (string) ($g->name ?? ''), 'mode' => $native ? 'share' : 'compose',
                    // whose post it is, to tell its Share button from others on the page (extension 1.3.2)
                    'owner' => StudioProfileShares::owners($share->targetId ? StudioPostTarget::find($share->targetId) : null, $brand)],
                'wait' => 60,
                'message' => 'Sharing ' . ($brand ? $brand->name . '\'s' : 'a') . ' Page post to ' . ($g->name ?: 'a Facebook group'),
            ];
        }
        if ($reelWaits) {
            return ['task' => null, 'wait' => 900, 'message' => StudioProfileShares::reelUpdateMessage(), 'held' => true];
        }
        $up = $ready()->where('dueAt', '>', $now)->first();

        return $up ? self::waitUntil($up->dueAt, $now, 'Next group share at ' . $up->dueAt->format('g:i A') . '.') : self::none();
    }

    /**
     * Why $share may not go now because of a group campaign (2026-12-16), or null: while a
     * campaign is on, a regular share waits for it to end; a campaign's share goes only
     * while its campaign runs. $c: live().
     */
    public static function campaignHold(StudioGroupShare $share, array $c): ?string
    {
        if (! StudioGroupCampaigns::installed()) {
            return null;
        }
        $mine = $share->campaignId ? (int) $share->campaignId : null;
        if ($c['campaignId'] && $mine !== $c['campaignId']) {
            $camp = StudioGroupCampaign::find($c['campaignId']);

            return 'The group campaign "' . ($camp ? $camp->name : 'on now') . '" is on, so the regular group sharing is off until it ends.';
        }
        if ($mine && $c['campaignStatus'] !== 'running') {
            $camp = $share->campaign;
            $state = $camp ? ($camp->status === 'paused' ? 'paused' : ($camp->status === 'ended' ? 'over' : 'not running')) : 'gone';

            return 'Its campaign' . ($camp ? ' "' . $camp->name . '"' : '') . ' is ' . $state . ', so it does not go.';
        }

        return null;
    }

    /** The first ~60 characters of the words (no link), for finding the post in the group. */
    public static function matchOf(?string $text): string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', self::stripLinks((string) $text)));
        if (mb_strlen($t) <= 60) {
            return $t;
        }
        $cut = mb_substr($t, 0, 60);
        $space = mb_strrpos($cut, ' ');

        return $space !== false && $space > 30 ? mb_substr($cut, 0, $space) : $cut;
    }

    /** group_check: is a pending share approved yet (or where did a share land)? */
    public static function checkTask(StudioShareSetting $s, Carbon $now): array
    {
        if (! self::live($s)['enabled']) {
            return self::none();
        }
        $q = fn () => StudioGroupShare::active()->forUser($s->usersId)->whereIn('status', ['pending', 'published', 'unsure'])->whereNotNull('nextCheckAt')->orderBy('nextCheckAt')->orderBy('id');
        $share = $q()->where('nextCheckAt', '<=', $now)->first();
        if (! $share) {
            $up = $q()->first();

            return $up ? self::waitUntil($up->nextCheckAt, $now, 'Next group post check at ' . $up->nextCheckAt->format('M j, g:i A') . '.') : self::none();
        }
        $g = $share->group;
        if (! $g) {
            $share->update(['nextCheckAt' => null]);

            return self::none();
        }
        if (! $s->inWindow($now)) {
            return self::waitForHours($s, $now, 'Group post checks wait for your sharing hours.');
        }
        $gate = self::gate($s, $now, 'reads', self::READS_PER_DAY, 'checks and reads');
        if ($gate) {
            return $gate;
        }
        $share->update(['nextCheckAt' => $now->copy()->addMinutes(self::LEASE_MINUTES), 'checks' => (int) $share->checks + 1]);
        $base = rtrim(self::groupUrl($g), '/') . '/';

        return [
            'task' => ['id' => 'gc-' . $share->id, 'type' => 'group_check', 'url' => $base . 'my_posted_content', 'pendingUrl' => $base . 'my_pending_content',
                'match' => self::matchOf($share->text), 'postUrl' => (string) $share->postUrl],
            'wait' => 60,
            'message' => 'Looking for the post in ' . ($g->name ?: 'the group'),
        ];
    }

    /**
     * post_metrics: a group or profile share whose numbers are due (1, 3 and 7 days after it went out),
     * or (2026-12-30) a post on the Facebook profile itself (StudioProfilePostReads: 3 hours, then the same days).
     * (2026-12-31) One whose own link was never read is looked for by its words (extension FIND_AGENT):
     * on your profile, or in the group's "your posts" list.
     */
    public static function metricsTask(StudioShareSetting $s, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        $find = self::agentFinds($s);
        $g = null;
        if (self::live($s)['enabled']) {
            $g = StudioGroupShare::active()->forUser($uid)->where('status', 'published')->when(! $find, fn ($q) => $q->whereNotNull('permalink'))
                ->whereNotNull('nextMetricsAt')->orderBy('nextMetricsAt')->orderBy('id')->first();
        }
        $p = StudioProfileShare::active()->forUser($uid)->where('status', 'shared')->when(! $find, fn ($q) => $q->whereNotNull('permalink'))
            ->whereNotNull('nextMetricsAt')->orderBy('nextMetricsAt')->orderBy('id')->first();
        $t = StudioProfilePostReads::next($s, $now, $find);
        $when = fn ($r) => $r instanceof StudioPostTarget ? $r->metricsNextAt : $r->nextMetricsAt;
        $row = null;
        foreach ([$g, $p, $t] as $r) {
            if ($r && (! $row || $when($r)->lt($when($row)))) {
                $row = $r;
            }
        }
        // posts and shares to look for wait for the newer extension
        $older = ! $find && self::findsWaiting($s, $now) ? ['task' => null, 'wait' => 900, 'held' => true,
            'message' => 'Download the extension again (Studio > Settings) and reload it: version ' . self::FIND_AGENT . ' is needed to find the posts and shares whose own link was never read, and read their numbers.'] : null;
        if (! $row) {
            return $older ?? self::none();
        }
        if ($when($row)->gt($now)) {
            return $older ?? self::waitUntil($when($row), $now, 'Next numbers read at ' . $when($row)->format('M j, g:i A') . '.');
        }
        if (! ($row instanceof StudioPostTarget) && ! $row->permalink
            && (! self::findable($row instanceof StudioGroupShare ? $row->text : $row->caption) || ($row instanceof StudioGroupShare && ! $row->group))) {
            // too few words to find it by (or its group is gone): it cannot be read
            $row->update(['nextMetricsAt' => null]);

            return self::none();
        }
        if (version_compare((string) ($s->agentVersion ?: '0'), self::READS_AGENT, '<')) {
            return ['task' => null, 'wait' => 900, 'held' => true,
                'message' => 'Download the extension again (Studio > Settings) and reload it: version ' . self::READS_AGENT . ' is needed to read the posts\' numbers (older ones could take another post\'s numbers).'];
        }
        if (! $s->inWindow($now)) {
            return self::waitForHours($s, $now, 'Reading the numbers waits for your sharing hours.');
        }
        $gate = self::gate($s, $now, 'reads', self::READS_PER_DAY, 'checks and reads');
        if ($gate) {
            return $gate;
        }
        if ($row instanceof StudioPostTarget) {
            $row->forceFill(['metricsNextAt' => $now->copy()->addMinutes(self::LEASE_MINUTES)])->save();

            $task = StudioProfilePostReads::task($row);

            return ['task' => $task, 'wait' => 60, 'message' => empty($task['find']) ? 'Reading the numbers of a post on your profile' : 'Looking for a post on your profile by its words, to read its numbers'];
        }
        $row->update(['nextMetricsAt' => $now->copy()->addMinutes(self::LEASE_MINUTES)]);
        $kind = $row instanceof StudioGroupShare ? 'group' : 'profile';
        // (2026-12-23) match: the words that were shared, so only that post is read
        $task = ['id' => 'pm-' . ($kind === 'group' ? 'g' : 'p') . $row->id, 'type' => 'post_metrics', 'url' => (string) $row->permalink, 'kind' => $kind,
            'match' => self::matchOf($kind === 'group' ? $row->text : $row->caption)];
        if (! $row->permalink) {
            // (2026-12-31) no link of its own: looked for in the group's "your posts" or down your profile
            $task = array_merge($task, [
                'url' => $kind === 'group' ? rtrim(self::groupUrl($row->group), '/') . '/my_posted_content' : self::PROFILE_URL,
                'find' => true, 'depth' => $kind === 'group' ? self::groupDepth($row) : self::profileDepth($uid, $row->sharedAt), 'postUrl' => (string) $row->postUrl,
            ]);
        }

        return [
            'task' => $task,
            'wait' => 60,
            'message' => $row->permalink ? 'Reading the numbers of a ' . ($kind === 'group' ? 'group post' : 'post on your profile')
                : 'Looking for a ' . ($kind === 'group' ? 'post in ' . ($row->group->name ?: 'a group') : 'share on your profile') . ' by its words, to read its numbers',
        ];
    }

    /** Posts or shares with no link of their own whose read is due (they wait for FIND_AGENT). */
    private static function findsWaiting(StudioShareSetting $s, Carbon $now): bool
    {
        $uid = (int) $s->usersId;

        return StudioProfilePostReads::findsWaiting($uid, $now)
            || StudioProfileShare::active()->forUser($uid)->where('status', 'shared')->whereNull('permalink')->where('nextMetricsAt', '<=', $now)->exists()
            || (self::live($s)['enabled'] && StudioGroupShare::active()->forUser($uid)->where('status', 'published')->whereNull('permalink')->where('nextMetricsAt', '<=', $now)->exists());
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    /** Task ids the extension may report: test, a profile share's number, gv-/gs-/gc-/gf-/gj-N, pm-gN / pm-pN / pm-tN (a profile post's numbers, 2026-12-30), pp-/rp-N (scheduled posts, 2026-12-09), tp-N (TikTok, 2026-12-26), gp-N (a post in a Facebook group, 2027-01-02). */
    public static function validTaskId($taskId): bool
    {
        if (! is_scalar($taskId) || is_bool($taskId)) {
            return false;
        }
        $id = (string) $taskId;

        return $id === 'test' || ctype_digit($id) || (bool) preg_match('/^(gv|gs|gc|gf|gj)-\d{1,18}$/', $id) || (bool) preg_match('/^pm-[gpt]\d{1,18}$/', $id)
            || StudioExtensionPosts::ownsTaskId($id) // pp-/rp-/tp-/gp-N: the scheduled posts the extension makes
            || FbFriends::ownsTaskId($id) // fs-/fl-/fa-/fc-/fx-/fm-N: the friend finder (2026-12-17)
            || FbMarketplace::ownsTaskId($id) // ms-/mt-/mi-/ml-N: the Marketplace manager (2026-12-23)
            || FbComments::ownsTaskId($id); // ca-/cp-/cr-/iv-N: the Comments manager and Invite people (2026-12-29)
    }

    /**
     * How a step went: {taskId, ok, error: {code, message}, result: {...}}.
     * Returns the message to show (null when the step is unknown).
     */
    public static function report(StudioShareSetting $s, $taskId, bool $ok, array $error, array $result): ?string
    {
        $id = (string) $taskId;
        try {
            if (Cache::get(self::key($s, 'busy')) === $id) {
                Cache::forget(self::key($s, 'busy'));
            }
        } catch (\Throwable $e) {
            report($e);
        }
        if ($id === 'test' || ctype_digit($id)) {
            return StudioProfileShares::report($s, $taskId, $ok, $error, $result);
        }
        if (StudioExtensionPosts::ownsTaskId($id)) {
            return StudioExtensionPosts::report($s, $id, $ok, $error, $result);
        }
        // 2026-12-23: the Marketplace manager (its own tables: it works without Facebook Groups)
        if (FbMarketplace::ownsTaskId($id)) {
            $code = mb_substr((string) ($error['code'] ?? ''), 0, 40);
            $said = trim(mb_substr((string) ($error['message'] ?? ''), 0, 400));
            if (in_array($code, ['logged_out', 'challenge'], true)) {
                $s->forceFill(['agentState' => $code, 'agentMessage' => mb_substr($said, 0, 255)])->save();
            } elseif ($ok) {
                $s->forceFill(['agentState' => 'ok', 'agentMessage' => null])->save();
            }

            return FbMarketplace::report($s, $id, $ok, $code, $said, $result);
        }
        // 2026-12-29: the Comments manager and Invite people (their own tables)
        if (FbComments::ownsTaskId($id)) {
            $code = mb_substr((string) ($error['code'] ?? ''), 0, 40);
            $said = trim(mb_substr((string) ($error['message'] ?? ''), 0, 400));
            if (in_array($code, ['logged_out', 'challenge'], true)) {
                $s->forceFill(['agentState' => $code, 'agentMessage' => mb_substr($said, 0, 255)])->save();
            } elseif ($ok) {
                $s->forceFill(['agentState' => 'ok', 'agentMessage' => null])->save();
            }

            return FbComments::report($s, $id, $ok, $code, $said, $result);
        }
        if (! self::installed()) {
            return null;
        }
        $code = mb_substr((string) ($error['code'] ?? ''), 0, 40);
        $said = trim(mb_substr((string) ($error['message'] ?? ''), 0, 400));
        if (in_array($code, ['logged_out', 'challenge'], true)) {
            $s->forceFill(['agentState' => $code, 'agentMessage' => mb_substr($said, 0, 255)])->save();
        } elseif ($ok) {
            $s->forceFill(['agentState' => 'ok', 'agentMessage' => null])->save();
        }
        $uid = (int) $s->usersId;
        if (preg_match('/^gv-(\d+)$/', $id, $m)) {
            $g = StudioFbGroup::active()->forUser($uid)->find((int) $m[1]);

            return $g ? self::reportVerify($g, $ok, $code, $said, $result) : null;
        }
        if (preg_match('/^(gs|gc)-(\d+)$/', $id, $m)) {
            $share = StudioGroupShare::active()->forUser($uid)->find((int) $m[2]);
            if (! $share) {
                return null;
            }
            $message = $m[1] === 'gs' ? self::reportShare($s, $share, $ok, $code, $said, $result) : self::reportCheck($s, $share, $ok, $code, $said, $result);
            // 2026-12-15: a result changed, so the groups' scores and standings are worked out again
            StudioGroupRank::afterResult($uid);

            return $message;
        }
        if (preg_match('/^(gf|gj)-\d+$/', $id)) {
            return StudioGroupFinder::report($s, $id, $ok, $code, $said, $result);
        }
        if (FbFriends::ownsTaskId($id)) {
            return FbFriends::report($s, $id, $ok, $code, $said, $result);
        }
        if (preg_match('/^pm-t(\d+)$/', $id, $m)) {
            $t = StudioPostTarget::active()->forUser($uid)->where('platform', StudioProfilePostReads::PLATFORM)->find((int) $m[1]);

            return $t ? StudioProfilePostReads::report($s, $t, $ok, $code, $said, $result) : null;
        }
        if (preg_match('/^pm-([gp])(\d+)$/', $id, $m)) {
            $row = $m[1] === 'g' ? StudioGroupShare::active()->forUser($uid)->find((int) $m[2]) : StudioProfileShare::active()->forUser($uid)->find((int) $m[2]);
            if (! $row) {
                return null;
            }
            $message = self::reportMetrics($s, $row, $ok, $code, $said, $result);
            if ($row instanceof StudioGroupShare) {
                StudioGroupRank::afterResult($uid); // new numbers (or the post is gone)
            }

            return $message;
        }

        return null;
    }

    private static function reportVerify(StudioFbGroup $g, bool $ok, string $code, string $said, array $result): string
    {
        $now = self::now();
        if (! $ok && $code !== 'not_member') {
            $g->forceFill(['checkedAt' => $now, 'checkError' => mb_substr($said !== '' ? $said : 'The extension could not check this group.', 0, 500)])->save();

            return $said !== '' ? $said : 'The group could not be checked.';
        }
        $member = $ok && ! empty($result['member']);
        $requested = $ok && ! $member && ! empty($result['requested']);
        $fill = ['membership' => $member ? 'member' : ($requested ? 'requested' : 'not_member'), 'checkedAt' => $now, 'checkError' => null];
        $name = is_string($result['name'] ?? null) ? trim($result['name']) : '';
        if ($name !== '' && trim((string) $g->name) === '') {
            $fill['name'] = mb_substr($name, 0, 190);
        }
        if (in_array($result['privacy'] ?? null, ['public', 'private'], true)) {
            $fill['privacy'] = $result['privacy'];
        }
        if (isset($result['memberCount']) && is_numeric($result['memberCount'])) {
            $fill['memberCount'] = max(0, min(4000000000, (int) $result['memberCount']));
        }
        if (isset($result['needsApproval']) && is_bool($result['needsApproval'])) {
            $fill['needsApproval'] = $result['needsApproval'];
        }
        if ($member && ($result['canPost'] ?? null) === false) {
            $fill['status'] = 'paused';
            $fill['checkError'] = 'Facebook shows you no box to post in this group (posting may be off, or only for its admins). It is paused: resume it once you can post there.';
        }
        $g->forceFill($fill)->save();
        if ($fill['membership'] !== 'member' || ($fill['status'] ?? null) === 'paused') {
            self::skipPlanned($g, $fill['membership'] !== 'member' ? 'Your Facebook is not a member of this group.' : 'The group was paused: Facebook shows no box to post in it.');
        }
        // a group the extension found or asked to join: joined, still waiting, or unjoinable after 30 days
        $joinNote = StudioGroupFinder::afterVerify($g, $now);
        if ($joinNote) {
            return $joinNote;
        }

        return $member ? (($fill['status'] ?? null) === 'paused' ? 'You are a member, but cannot post there; the group is paused.' : 'You are a member of this group.')
            : ($requested ? 'Your request to join is waiting for the group\'s admins.' : 'You are not a member of this group, so nothing is shared there.');
    }

    /** Planned shares of $g that have not gone out are skipped (the group was removed, paused or left). */
    public static function skipPlanned(StudioFbGroup $g, string $why): int
    {
        return StudioGroupShare::active()->where('groupId', $g->id)->whereIn('status', ['writing', 'review', 'ready'])
            ->update(['status' => 'skipped', 'lastError' => mb_substr($why, 0, 500)]);
    }

    private static function reportShare(StudioShareSetting $s, StudioGroupShare $share, bool $ok, string $code, string $said, array $result): string
    {
        $now = self::now();
        $g = $share->group;
        $days = self::cfg($s)['metricsDays'];
        if ($ok) {
            if (StudioGroupRank::installed()) {
                $share->forceFill(['errorCode' => null]);
            }
            $pending = ! empty($result['pending']);
            $posted = array_key_exists('posted', $result) ? (bool) $result['posted'] : true;
            $permalink = self::permalink($result['permalink'] ?? null);
            $check = $now->copy()->addMinutes(random_int(30, 90));
            if ($pending) {
                $share->update(['status' => 'pending', 'sharedAt' => $now, 'permalink' => $permalink, 'nextCheckAt' => $check, 'lastError' => null]);
                if ($g) {
                    $g->forceFill(['needsApproval' => true])->save();
                }
                $message = 'Shared; it waits for the group\'s admins to approve it.';
            } elseif ($posted) {
                $share->update(['status' => 'published', 'sharedAt' => $now, 'publishedAt' => $now, 'permalink' => $permalink, 'lastError' => null,
                    // (2026-12-31) its numbers are read without its link too: the extension looks for it by its words
                    'nextCheckAt' => $permalink ? null : $check, 'nextMetricsAt' => $days ? $now->copy()->addDays($days[0]) : null]);
                if ($g && $g->needsApproval === null) {
                    $g->forceFill(['needsApproval' => false])->save();
                }
                $message = 'Shared to the group.';
            } else {
                $share->update(['status' => 'unsure', 'sharedAt' => $now, 'nextCheckAt' => $check,
                    'lastError' => 'The extension finished but could not tell if it was posted. It is looked for in the group soon.']);
                if ($g) {
                    $g->forceFill(['lastSharedAt' => $now])->save();
                }

                return 'Not sure it was posted; it is looked for in the group soon.';
            }
            if ($g) {
                $g->forceFill(['lastSharedAt' => $now, 'sharesCount' => (int) $g->sharesCount + 1])->save();
            }

            return $message;
        }

        $message = $said !== '' ? $said : 'The extension could not share it.';
        // 2026-12-15: why it failed (cannot_post counts against the group's score, StudioGroupRank)
        if (StudioGroupRank::installed()) {
            $share->forceFill(['errorCode' => $code !== '' ? $code : null]);
        }
        if ($code === 'not_member') {
            $share->update(['status' => 'failed', 'lastError' => mb_substr('Your Facebook is not a member of this group. ' . $message, 0, 500)]);
            if ($g) {
                $g->forceFill(['membership' => 'not_member', 'checkedAt' => $now, 'checkError' => null])->save();
                self::skipPlanned($g, 'Your Facebook is not a member of this group.');
            }
        } elseif ($code === 'cannot_post') {
            $share->update(['status' => 'failed', 'lastError' => mb_substr('Facebook did not let you post in this group. ' . $message, 0, 500)]);
            if ($g) {
                $g->forceFill(['status' => 'paused', 'checkError' => mb_substr('Facebook did not let you post here: ' . $message . ' The group is paused: resume it once you can post there.', 0, 500)])->save();
                self::skipPlanned($g, 'The group was paused: Facebook did not let you post in it.');
            }
        } elseif (in_array($code, self::SAFE_RETRY, true) && (int) $share->attempts < self::MAX_ATTEMPTS) {
            // nothing was posted: again later, inside the hours (the gaps still apply when it is handed out)
            $share->update(['status' => 'ready', 'dueAt' => StudioProfileShares::intoWindow($s, $now->copy()->addMinutes(random_int(60, 120))),
                'lastError' => mb_substr($message . ' Trying again later.', 0, 500)]);
        } elseif ($code === 'unsure') {
            $share->update(['status' => 'unsure', 'sharedAt' => $now, 'nextCheckAt' => $now->copy()->addMinutes(random_int(30, 90)), 'lastError' => mb_substr($message, 0, 500)]);
            if ($g) {
                $g->forceFill(['lastSharedAt' => $now])->save();
            }
        } else {
            // needs_you, fb_refused, or tried MAX_ATTEMPTS times: the admin's turn
            $share->update(['status' => 'failed', 'lastError' => mb_substr($message, 0, 500)]);
        }

        return $message;
    }

    private static function reportCheck(StudioShareSetting $s, StudioGroupShare $share, bool $ok, string $code, string $said, array $result): string
    {
        $now = self::now();
        $more = (int) $share->checks < self::MAX_CHECKS;
        $state = (string) ($result['state'] ?? '');
        if (! $ok || ! in_array($state, ['published', 'pending', 'declined', 'not_found'], true)) {
            $message = $said !== '' ? $said : 'The group could not be checked.';
            $share->update(['nextCheckAt' => $more ? StudioProfileShares::intoWindow($s, $now->copy()->addHours(2)) : null,
                'lastError' => mb_substr('Could not check the group: ' . $message, 0, 500)]);

            return $message;
        }
        $g = $share->group;
        $wasUnsure = $share->status === 'unsure';
        $permalink = self::permalink($result['permalink'] ?? null) ?: $share->permalink;
        $daily = $now->copy()->addDay();
        $stillWatch = $more && ($share->sharedAt ?: $share->startedAt ?: $now)->copy()->addDays(self::PENDING_DAYS)->gt($daily);
        if ($state === 'published') {
            $published = $share->publishedAt ?: $now;
            $days = self::cfg($s)['metricsDays'];
            $share->update([
                'status' => 'published', 'publishedAt' => $published, 'permalink' => $permalink, 'lastError' => null,
                'nextCheckAt' => $permalink ? null : ($stillWatch && (int) $share->checks < 3 ? $daily : null),
                'nextMetricsAt' => ! $share->nextMetricsAt && (int) $share->metricsReads === 0 && $days ? $published->copy()->addDays($days[0]) : $share->nextMetricsAt,
            ]);
            if ($g && $wasUnsure) {
                $g->forceFill(['lastSharedAt' => $share->sharedAt ?: $now, 'sharesCount' => (int) $g->sharesCount + 1])->save();
            }

            return 'It is in the group.';
        }
        if ($state === 'declined') {
            $share->update(['status' => 'declined', 'nextCheckAt' => null, 'lastError' => 'The group\'s admins declined it.']);

            return 'The group\'s admins declined it.';
        }
        if ($state === 'pending') {
            $share->update(['status' => 'pending', 'permalink' => $permalink, 'nextCheckAt' => $stillWatch ? $daily : null, 'lastError' => null]);
            if ($g) {
                $g->forceFill(['needsApproval' => true] + ($wasUnsure ? ['lastSharedAt' => $share->sharedAt ?: $now, 'sharesCount' => (int) $g->sharesCount + 1] : []))->save();
            }

            return $stillWatch ? 'Still waiting for the group\'s admins; checked again tomorrow.' : 'Still waiting for the group\'s admins after ' . self::PENDING_DAYS . ' days; it is no longer checked.';
        }
        // not_found: maybe not approved yet, maybe removed; looked for again tomorrow, for a week
        $share->update(['nextCheckAt' => $stillWatch ? $daily : null,
            'lastError' => $stillWatch ? 'Not found in your group posts yet; looked for again tomorrow.' : 'Not found in your group posts within ' . self::PENDING_DAYS . ' days.']);

        return 'Not found in the group yet.';
    }

    /** @param StudioGroupShare|StudioProfileShare $row */
    private static function reportMetrics(StudioShareSetting $s, $row, bool $ok, string $code, string $said, array $result): string
    {
        $now = self::now();
        $days = self::cfg($s)['metricsDays'] ?: [1];
        $base = ($row instanceof StudioGroupShare ? ($row->publishedAt ?: $row->sharedAt) : $row->sharedAt) ?: $now;
        // (2026-12-31) a share with no link of its own was looked for by its words: tried again on its
        // next read day, never after the last one ("Read again" asks for one more look)
        $lookedFor = ! $row->permalink;
        $nextDay = function () use ($days, $base, $now) {
            foreach ($days as $d) {
                if ($base->copy()->addDays($d)->gt($now->copy()->addHours(6))) {
                    return $base->copy()->addDays($d);
                }
            }

            return null;
        };
        if (! $ok) {
            $gone = in_array($code, ['not_found', 'post_missing'], true);
            // 2026-12-15: a group post that went up and is gone now counts against the group (StudioGroupRank)
            $removed = $gone && $row instanceof StudioGroupShare && $row->status === 'published' && StudioGroupRank::installed() ? ['removedAt' => $row->removedAt ?: $now] : [];
            $next = $gone ? null : ($lookedFor ? $nextDay() : StudioProfileShares::intoWindow($s, $now->copy()->addHours(6)));
            $row->update(['nextMetricsAt' => $next] + $removed);

            return $said !== '' ? $said : ($gone ? 'The post is gone.' : 'The numbers could not be read.');
        }
        $num = fn ($v) => is_numeric($v) ? max(0, (int) $v) : null;
        $read = ['reactions' => $num($result['reactions'] ?? null), 'comments' => $num($result['comments'] ?? null),
            'shares' => $num($result['shares'] ?? null), 'views' => $num($result['views'] ?? null)];
        $link = $lookedFor ? self::foundShareLink($row, $result['permalink'] ?? null) : null;
        if ($link) {
            // the next reads open the post itself; a group post found is no longer looked for in the group
            $row->update(['permalink' => $link] + ($row instanceof StudioGroupShare ? ['nextCheckAt' => null] : []));
        }
        if (count(array_filter($read, fn ($v) => $v !== null)) === 0) {
            // found, its numbers not shown there: read on its own page at the next turn
            $row->update(['nextMetricsAt' => $link ? $now : $nextDay()]);

            return $link ? 'Found it by its words; its numbers are read on its own page next.' : 'It was found, but its numbers did not show.';
        }
        $metrics = is_array($row->metrics) ? $row->metrics : [];
        $reads = (int) $row->metricsReads;
        // 2026-12-23: a read the admin asked for ("Read again") before the next of the days has come
        // updates the numbers and the comments; the day-by-day readings and the next read stay
        $extra = ! empty($metrics['asked']) && ! ($reads < count($days) && $base->copy()->addDays($days[$reads])->lte($now->copy()->addHour()));
        unset($metrics['asked']);
        if (! $extra) {
            // the latest of the days that has come (a late read counts for the day it caught up to)
            $done = min($reads, count($days) - 1);
            $idx = $done;
            foreach ($days as $i => $d) {
                if ($i >= $done && $base->copy()->addDays($d)->lte($now->copy()->addHour())) {
                    $idx = $i;
                }
            }
            $metrics['day'] = isset($metrics['day']) && is_array($metrics['day']) ? $metrics['day'] : [];
            $metrics['day'][(string) $days[$idx]] = $read + ['at' => $now->format('Y-m-d H:i:s')];
        }
        foreach ($read as $k => $v) {
            if ($v !== null || ! array_key_exists($k, $metrics)) {
                $metrics[$k] = $v;
            }
        }
        $metrics['readAt'] = $now->format('Y-m-d H:i:s');
        // 2026-12-23 (extension 1.11.0): the kinds of reactions, and when the comments and people were read
        $kinds = StudioShareEngagements::kinds($result['reactionKinds'] ?? null);
        if ($kinds) {
            $metrics['kinds'] = $kinds;
        }
        $details = StudioShareEngagements::hasDetails($result);
        if ($details) {
            $metrics['detailsAt'] = $now->format('Y-m-d H:i:s');
        }
        $row->update([
            'metrics' => $metrics,
            'metricsAt' => $now,
            'metricsReads' => $extra ? $reads : $idx + 1,
            'nextMetricsAt' => $extra ? (isset($days[$reads]) ? $base->copy()->addDays($days[$reads]) : null)
                : (isset($days[$idx + 1]) ? $base->copy()->addDays($days[$idx + 1]) : null),
        ]);

        $kept = '';
        if ($details) {
            try {
                [$c, $p] = StudioShareEngagements::keep((int) $row->usersId, $row instanceof StudioGroupShare ? 'group' : 'profile', (int) $row->id, $result, $now);
                $kept = ' ' . $c . ' comment' . ($c === 1 ? '' : 's') . ' and ' . $p . ' ' . ($p === 1 ? 'person' : 'people') . ' kept.';
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return 'Numbers read: ' . ($read['reactions'] ?? '–') . ' reactions, ' . ($read['comments'] ?? '–') . ' comments.' . $kept;
    }

    /**
     * 2026-12-23: "Read again": the share's numbers, comments and people are read at the extension's
     * next turn (within the sharing hours and the day's reads), whatever its 1-3-7 days say.
     * Returns false when it cannot be read (not in a group / on the profile, or no link to it and
     * (2026-12-31) too few words to look for it by).
     *
     * @param  StudioGroupShare|StudioProfileShare  $row
     */
    public static function askRead($row, ?Carbon $now = null): bool
    {
        $now = $now ?: self::now();
        $live = $row instanceof StudioGroupShare ? $row->status === 'published' : $row->status === 'shared';
        if (! $live || $row->removedAt || ! self::canRead($row)) {
            return false;
        }
        $metrics = is_array($row->metrics) ? $row->metrics : [];
        $metrics['asked'] = $now->format('Y-m-d H:i:s');
        $row->update(['metrics' => $metrics, 'nextMetricsAt' => $row->nextMetricsAt && $row->nextMetricsAt->lt($now) ? $row->nextMetricsAt : $now]);

        return true;
    }

    /**
     * Its numbers can be read: by its own link, or (2026-12-31) looked for by its words.
     *
     * @param  StudioGroupShare|StudioProfileShare  $row
     */
    public static function canRead($row): bool
    {
        return (bool) $row->permalink || self::findable($row instanceof StudioGroupShare ? $row->text : $row->caption);
    }

    // ------------------------------------------------------------------
    // The admin's buttons
    // ------------------------------------------------------------------

    /** approve | now | save (new words) | skip | rewrite | done | read (2026-12-23: its numbers and comments again). */
    public static function act(StudioGroupShare $share, StudioShareSetting $s, string $action, ?string $text = null): string
    {
        $now = self::now();
        $c = self::live($s);
        $label = mb_strtolower(StudioGroupShare::STATUSES[$share->status] ?? $share->status);
        switch ($action) {
            case 'save':
            case 'approve':
            case 'now':
                $words = trim((string) ($text ?? $share->text));
                if ($words === '') {
                    throw new RuntimeException('Write the words to share first.');
                }
                if (mb_strlen($words) > self::WORDS_MAX) {
                    throw new RuntimeException('Keep the words under 2,000 characters.');
                }
                if (! in_array($share->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true)) {
                    throw new RuntimeException('This share is ' . $label . '; it cannot be changed now.');
                }
                if ($action === 'save') {
                    $share->update(['text' => $words]);

                    return 'Words saved.';
                }
                $g = $share->group;
                if (! $g || $g->delete_status !== 'active') {
                    throw new RuntimeException('The group was removed from the list.');
                }
                if ($g->membership === 'not_member') {
                    throw new RuntimeException('Your Facebook is not a member of this group. Join it, press "Check now", then approve.');
                }
                if ($g->status !== 'active') {
                    throw new RuntimeException('The group is paused. Resume it first.');
                }
                // 2026-12-16: while a group campaign is on, only its shares go, and only while it runs
                $held = self::campaignHold($share, $c);
                if ($held) {
                    throw new RuntimeException($held);
                }
                if ($action === 'now') {
                    $due = $now;
                } elseif ($share->dueAt && $share->dueAt->gt($now) && $s->inWindow($share->dueAt)) {
                    $due = $share->dueAt;
                } else {
                    $due = self::slotSoon($s, $now, $c['minGap']);
                }
                // the same group again only after the gap
                $last = self::groupLastShared($g, $share->id);
                $moved = false;
                if ($last && self::nextAllowed($last, $c)->gt($due)) {
                    $due = self::slotSoon($s, $now, $c['minGap'], self::nextAllowed($last, $c));
                    $moved = true;
                }
                if ($share->errorCode === StudioGroupCampaigns::HELD) {
                    $share->forceFill(['errorCode' => null]); // taken back by a campaign, now the admin's again
                }
                $share->update(['text' => $words, 'status' => 'ready', 'dueAt' => $due, 'lastError' => null,
                    'attempts' => in_array($share->status, ['failed', 'unsure'], true) ? 0 : $share->attempts]);
                if ($moved) {
                    return 'Approved. This group had a share less than ' . $c['gapDays'] . ' days ago, so it goes around ' . $due->format('M j, g:i A') . '.';
                }

                return $action === 'now'
                    ? 'It goes at the extension\'s next turn: inside your sharing hours, at least ' . $c['minGap'] . ' minutes after the last share, and within today\'s ' . $c['dailyMax'] . ' group shares.'
                    : 'Approved. It shares around ' . $due->format('M j, g:i A') . '.';
            case 'skip':
                if ($share->status === 'sharing') {
                    throw new RuntimeException('It is being shared right now.');
                }
                if (in_array($share->status, ['pending', 'published', 'declined'], true)) {
                    throw new RuntimeException('It has already been shared to the group.');
                }
                $share->update(['status' => 'skipped']);

                return 'Skipped. It will not be shared.';
            case 'rewrite':
                if (in_array($share->status, ['sharing', 'pending', 'published', 'declined'], true)) {
                    throw new RuntimeException('It has already been shared.');
                }
                $share->update(['status' => 'writing', 'aiAttempts' => 0]);
                self::write($share->fresh(), $s);
                $share->refresh();
                if ($share->status === 'writing' || ($share->lastError && ! $share->text)) {
                    throw new RuntimeException($share->lastError ?: 'The AI could not write it. Try again.');
                }

                return 'New words written.';
            case 'read':
                if (! self::askRead($share, $now)) {
                    throw new RuntimeException($share->removedAt ? 'Facebook no longer shows this post in the group.' : 'Only a share that is in the group, with its link or words enough to find it by, can be read.');
                }

                return 'It is read again at the extension\'s next turn: its numbers, its comments and who reacted (inside your sharing hours, at most ' . self::READS_PER_DAY . ' reads a day).';
            case 'done':
                if (! in_array($share->status, ['unsure', 'failed'], true)) {
                    throw new RuntimeException('This share is ' . $label . '.');
                }
                $share->update(['status' => 'published', 'sharedAt' => $share->sharedAt ?: $now, 'publishedAt' => $share->publishedAt ?: $now, 'lastError' => null,
                    'nextCheckAt' => $share->permalink ? null : $now->copy()->addMinutes(random_int(30, 90))]);
                if ($g = $share->group) {
                    $g->forceFill(['lastSharedAt' => $share->sharedAt, 'sharesCount' => (int) $g->sharesCount + 1])->save();
                }
                StudioGroupRank::afterResult((int) $share->usersId);

                return 'Marked as in the group.';
        }

        throw new RuntimeException('Unknown action.');
    }

    // ------------------------------------------------------------------
    // For the page
    // ------------------------------------------------------------------

    /** Group shares waiting for the admin's OK (for a badge). */
    /**
     * Approval switched off: the admin's group shares waiting for an OK go out
     * as if approved (same time slot and group gap rules). One whose words the
     * AI could not write, or whose group cannot take it now, keeps waiting.
     */
    public static function approveWaiting(StudioShareSetting $s): int
    {
        if (! self::installed()) {
            return 0;
        }
        $n = 0;
        $waiting = StudioGroupShare::active()->forUser($s->usersId)->where('status', 'review')->whereNull('lastError')->with('group')->orderBy('dueAt')->get();
        foreach ($waiting as $share) {
            if (trim((string) $share->text) === '') {
                continue;
            }
            try {
                self::act($share, $s, 'approve');
                $n++;
            } catch (\Throwable $e) {
                // not a member, paused, or removed: it waits for the admin
            }
        }

        return $n;
    }

    public static function reviewCount(int $uid): int
    {
        return self::installed() ? StudioGroupShare::active()->forUser($uid)->whereIn('status', ['review', 'unsure'])->count() : 0;
    }

    public static function row(StudioGroupShare $share): array
    {
        $g = $share->group;
        $m = is_array($share->metrics) ? $share->metrics : [];

        return [
            'id' => $share->id,
            'groupId' => $share->groupId,
            'groupName' => $g ? ($g->name ?: 'Group ' . ($g->fbGroupId ?: $g->id)) : 'A removed group',
            'groupUrl' => $g ? self::groupUrl($g) : null,
            'brandId' => $share->brandId,
            'postId' => $share->postId,
            'excerpt' => $share->post ? $share->post->excerpt(90) : '',
            'status' => $share->status,
            'statusLabel' => StudioGroupShare::STATUSES[$share->status] ?? $share->status,
            'statusClass' => self::STATUS_CLASS[$share->status] ?? 'bg-secondary',
            'editable' => in_array($share->status, ['review', 'ready', 'failed', 'unsure', 'skipped'], true),
            'text' => (string) $share->text,
            'postUrl' => $share->postUrl,
            'permalink' => $share->permalink,
            'dueAt' => optional($share->dueAt)->format('M j, g:i A'),
            'sharedAt' => optional($share->sharedAt)->format('M j, g:i A'),
            'publishedAt' => optional($share->publishedAt)->format('M j, g:i A'),
            'lastError' => $share->lastError,
            'metrics' => ['reactions' => $m['reactions'] ?? null, 'comments' => $m['comments'] ?? null, 'shares' => $m['shares'] ?? null, 'views' => $m['views'] ?? null],
            'metricsAt' => optional($share->metricsAt)->format('M j, g:i A'),
            // 2026-12-23: the kinds of reactions, whether the comments were read, "Read again"
            'kinds' => isset($m['kinds']) && is_array($m['kinds']) ? $m['kinds'] : null,
            'detailsRead' => ! empty($m['detailsAt']),
            'readAsked' => ! empty($m['asked']),
            'canRead' => $share->status === 'published' && ! $share->removedAt && self::canRead($share),
            'removed' => (bool) $share->removedAt,
            // 2026-12-16: planned by a group campaign
            'campaignId' => $share->campaignId ? (int) $share->campaignId : null,
            'campaign' => $share->campaignId ? optional($share->campaign)->name : null,
        ];
    }
}
