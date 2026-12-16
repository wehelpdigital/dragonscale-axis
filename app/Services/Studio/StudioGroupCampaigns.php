<?php

namespace App\Services\Studio;

use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioGroupCampaign;
use App\Models\StudioGroupShare;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Models\StudioShortLink;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Group campaigns (2026-12-16). The user: "a new feature where we only target
 * sharing a post to groups (with selection to which group it is or auto select
 * based on the data of the previous posts history), so that we can focus only
 * (as a different feature) to post on these specific groups. when this feature
 * is turned on, the feature to share in groups in the regular studio should be
 * turned off to avoid conflict with FB security ... launch a campaign focusing
 * only on active groups to make them see the posts more often in these groups".
 *
 * A campaign is one company's: its Facebook Page posts shared into a few of its
 * groups, more often than the regular group sharing does, by the same Sharer
 * extension and the same steps (StudioGroupShares: the AI's words, the share,
 * the approval checks, the numbers), each share marked with campaignId.
 *
 *   groups   pick: the groups the admin ticked; auto: the best autoCount by their
 *            results so far (StudioGroupRank: "always" groups, then top groups,
 *            then mixed, then groups being tested that had a post go up, then the
 *            rest being tested, then low interaction), worked out again each day.
 *            Never: a paused group, one not joined, unjoinable, set to "never",
 *            or rested (unless "always").
 *   posts    newest: the company's Page posts from the last postDays (not those
 *            the composer said "No groups" for); pick: the posts the admin
 *            picked (any from the last PICK_DAYS), first picked first.
 *   pace     dailyMax shares a day; the same group again after gapDays whole days
 *            (shared Monday, gap 2: Wednesday); the groups take turns, the one
 *            shared longest ago first; a group never gets the same post twice
 *            (it waits for a new one). The sharing hours and the minutes between
 *            any two shares still hold.
 *   on       running or paused. While one is on, the regular group sharing is off
 *            (nothing planned, planned shares skipped, the composer's group
 *            choices wait); membership checks, approval checks and number reads
 *            go on. One campaign on at a time. It ends by itself on endsAt.
 *
 * Shares the campaign took back (paused, ended, edited, or the regular ones it
 * skipped when it started) are "skipped" with errorCode HELD, so they never
 * count as a group having had a post: they are planned again when they fit.
 */
class StudioGroupCampaigns
{
    public const AUTO_DEFAULT = 5;

    public const AUTO_MAX = 30;

    public const GROUPS_MAX = 50;

    public const POST_DAYS_DEFAULT = 14;

    public const POST_DAYS_MAX = 60;

    /** Page posts this recent can be picked. */
    public const PICK_DAYS = 90;

    public const PICK_MAX = 30;

    public const DAILY_DEFAULT = 3;

    public const DAILY_MAX = 10;

    public const GAP_DEFAULT = 2;

    public const GAP_MAX = 30;

    public const BRIEF_MAX = 600;

    /** errorCode of a share the campaign took back (not the admin): planned again later. */
    public const HELD = 'campaign_held';

    private static bool $installed = false;

    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = StudioGroupRank::installed() && Schema::hasTable('studio_group_campaigns')
                && Schema::hasColumn('studio_group_shares', 'campaignId');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** The admin's campaign that is on (running or paused), or null. */
    public static function on(int $uid): ?StudioGroupCampaign
    {
        if (! self::installed()) {
            return null;
        }

        return StudioGroupCampaign::active()->forUser($uid)->on()->orderByDesc('id')->first();
    }

    // ------------------------------------------------------------------
    // Every minute (studio:run, through StudioGroupShares::run)
    // ------------------------------------------------------------------

    /** Ends the campaigns whose day has come, then plans today's shares of the running ones. */
    public static function run(): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = self::now();
        self::endDue($now);
        $made = 0;
        foreach (StudioGroupCampaign::active()->where('status', 'running')->orderBy('id')->get() as $camp) {
            $s = StudioShareSetting::active()->forUser($camp->usersId)->whereNotNull('agentTokenHash')->first();
            if (! $s) {
                continue;
            }
            try {
                $made += self::planFor($camp, $s, $now);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $made;
    }

    public static function endDue(?Carbon $now = null): int
    {
        $now = $now ?: self::now();
        $n = 0;
        foreach (StudioGroupCampaign::active()->on()->whereNotNull('endsAt')->where('endsAt', '<=', $now)->get() as $camp) {
            self::end($camp, 'it reached its end day');
            $n++;
        }

        return $n;
    }

    /** Today's shares of a running campaign: its groups in turn, each the next post it has not had. */
    public static function planFor(StudioGroupCampaign $camp, StudioShareSetting $s, ?Carbon $now = null): int
    {
        $now = $now ?: self::now();
        if ($camp->status !== 'running') {
            return 0;
        }
        [, $end] = $s->window($now);
        if ($now->gte($end->copy()->subMinutes(15))) {
            return 0; // today's hours are over: tomorrow's shares are planned after midnight
        }
        $uid = (int) $camp->usersId;
        $dayStart = $now->copy()->startOfDay();
        $dayEnd = $dayStart->copy()->addDay();
        $mine = fn () => StudioGroupShare::active()->forUser($uid);

        // the day's limit counts every group share today and words from earlier days still waiting for the admin's OK
        $today = $mine()->where('status', '!=', 'skipped')->where('dueAt', '>=', $dayStart)->where('dueAt', '<', $dayEnd)->count();
        $waiting = $mine()->whereIn('status', ['writing', 'review'])->where('dueAt', '<', $dayStart)->count();
        $room = max(1, (int) $camp->dailyMax) - $today - $waiting;
        if ($room <= 0) {
            return 0;
        }
        StudioGroupRank::ensureFresh($uid, $now);
        $groups = self::groups($camp, $now);
        $posts = self::posts($camp, $now);
        if ($groups->isEmpty() || $posts->isEmpty()) {
            return 0;
        }
        $keys = StudioGroupShares::groupKeys($uid);
        $had = self::had($uid, $posts->pluck('id')->all(), $keys);
        // whole days: a group shared on Monday with a gap of 2 is free again on Wednesday
        $recent = StudioGroupShares::recentKeys($uid, $dayStart->copy()->subDays(max(1, (int) $camp->gapDays) - 1), $keys);
        $todayTargets = $mine()->where('status', '!=', 'skipped')->where('dueAt', '>=', $dayStart)->where('dueAt', '<', $dayEnd)->pluck('targetId')->all();
        $taken = StudioGroupShares::takenTimes($uid, $dayStart, $dayEnd);
        $minGap = StudioGroupShares::cfg($s)['minGap'];

        $made = 0;
        foreach ($groups as $g) {
            if ($room <= 0) {
                break;
            }
            $key = StudioGroupShares::fbKey($g);
            if (isset($recent[$key])) {
                continue;
            }
            $list = $posts->reject(fn ($t) => isset($had[$key . ':' . $t->id]))->values();
            if ($list->isEmpty()) {
                continue; // it has had every post: it waits for a new one
            }
            // the first post it has not had, one another group is not getting today when there is one
            $pick = $list->first(fn ($t) => ! in_array($t->id, $todayTargets, true)) ?: $list->first();
            $due = StudioGroupShares::slot($s, $now, $taken, $minGap);
            if (! $due) {
                break; // no room left in today's hours
            }
            StudioGroupShare::create([
                'usersId' => $uid,
                'brandId' => (int) $camp->brandId,
                'groupId' => $g->id,
                'postId' => $pick->post->id,
                'targetId' => $pick->id,
                'postUrl' => mb_substr((string) $pick->externalUrl, 0, 500),
                'status' => 'writing',
                'dueAt' => $due,
                'campaignId' => $camp->id,
                'delete_status' => 'active',
            ]);
            $taken[] = $due;
            $recent[$key] = true;
            $had[$key . ':' . $pick->id] = true;
            $todayTargets[] = $pick->id;
            $room--;
            $made++;
        }

        return $made;
    }

    /** "fbKey:targetId" => true for every post a group has had (or has planned); shares the campaign took back do not count. */
    private static function had(int $uid, array $targetIds, array $keys): array
    {
        if (! $targetIds) {
            return [];
        }
        $out = [];
        $rows = StudioGroupShare::active()->forUser($uid)->whereIn('targetId', $targetIds)
            ->where(fn ($q) => $q->where('status', '!=', 'skipped')->orWhereNull('errorCode')->orWhere('errorCode', '!=', self::HELD))
            ->get(['groupId', 'targetId']);
        foreach ($rows as $r) {
            $out[($keys[$r->groupId] ?? 'row' . $r->groupId) . ':' . $r->targetId] = true;
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Which groups, which posts
    // ------------------------------------------------------------------

    /** Why $g cannot take a campaign share now, or null when it can. */
    public static function blocked(StudioFbGroup $g, ?Carbon $now = null): ?string
    {
        $now = $now ?: self::now();
        if ($g->delete_status !== 'active') {
            return 'Removed from the FB Groups list';
        }
        if ($g->status !== 'active') {
            return 'Paused on the FB Groups page';
        }
        if ($g->joinStatus === 'unjoinable') {
            return 'Unjoinable';
        }
        if ($g->membership !== 'member') {
            return match ($g->membership) {
                'not_member' => 'Not joined',
                'requested' => 'Join requested',
                default => 'Membership not checked yet',
            };
        }
        $mode = $g->rankMode ?: 'auto';
        if ($mode === 'never') {
            return 'Set to "Never share"';
        }
        if ($mode !== 'always' && $g->restedUntil && $g->restedUntil->gt($now)) {
            return 'Rested until ' . $g->restedUntil->copy()->timezone('Asia/Manila')->format('M j') . ' (' . StudioGroupRank::restShort($g->restReason) . ')';
        }

        return null;
    }

    /** Where a group stands for "auto": lower comes first. */
    public static function tier(StudioFbGroup $g): int
    {
        if (($g->rankMode ?: 'auto') === 'always') {
            return 0;
        }
        $st = is_array($g->rankStats) ? $g->rankStats : [];

        return match ($g->rankStanding) {
            'top' => 1,
            'mixed' => 2,
            'low' => 5,
            default => (int) ($st['live'] ?? 0) > 0 ? 3 : 4, // being tested: one that had a post go up first
        };
    }

    /** The company's groups that can take a share now, best first (the "auto" order). */
    private static function ranked(int $uid, int $brandId, Carbon $now): Collection
    {
        return StudioFbGroup::active()->forUser($uid)->where('brandId', $brandId)->get()
            ->filter(fn ($g) => self::blocked($g, $now) === null)
            ->sort(fn ($a, $b) => [self::tier($a), -(float) $a->rankScore, $a->id] <=> [self::tier($b), -(float) $b->rankScore, $b->id])
            ->values();
    }

    /** The campaign's groups (before the turns): auto: the best autoCount; pick: the ticked ones that can take a share. */
    public static function chosen(StudioGroupCampaign $camp, ?Carbon $now = null): Collection
    {
        $now = $now ?: self::now();
        $uid = (int) $camp->usersId;
        if ($camp->groupMode === 'pick') {
            $ids = $camp->groupIdList();

            return $ids ? StudioFbGroup::active()->forUser($uid)->where('brandId', $camp->brandId)->whereIn('id', $ids)->get()
                ->filter(fn ($g) => self::blocked($g, $now) === null)->values() : collect();
        }

        return self::ranked($uid, (int) $camp->brandId, $now)->take(max(1, min(self::AUTO_MAX, (int) $camp->autoCount)))->values();
    }

    /** The order the planner tries the groups in: the one shared longest ago first (never shared: first), then the best score. */
    public static function groups(StudioGroupCampaign $camp, ?Carbon $now = null): Collection
    {
        return self::chosen($camp, $now)
            ->sort(fn ($a, $b) => [(int) optional($a->lastSharedAt)->getTimestamp(), -(float) $a->rankScore, $a->id]
                <=> [(int) optional($b->lastSharedAt)->getTimestamp(), -(float) $b->rankScore, $b->id])
            ->values();
    }

    /** The company's published Facebook Page posts (studio_post_targets), newest first. */
    private static function pagePosts(int $uid, int $brandId, ?Carbon $since = null, ?array $ids = null): Collection
    {
        return StudioPostTarget::active()->forUser($uid)->with(['post.media', 'post.brand'])
            ->where('platform', 'facebook')->where('status', 'published')->whereNotNull('externalUrl')
            ->when($since, fn ($q) => $q->where('publishedAt', '>=', $since))
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?: [0]))
            ->orderByDesc('publishedAt')->orderByDesc('id')->limit(200)->get()
            ->filter(fn ($t) => $t->post && $t->post->delete_status === 'active' && (int) $t->post->brandId === $brandId)
            ->values();
    }

    /** The campaign's posts, in the order they are given out. */
    public static function posts(StudioGroupCampaign $camp, ?Carbon $now = null): Collection
    {
        $now = $now ?: self::now();
        $uid = (int) $camp->usersId;
        if ($camp->postMode === 'pick') {
            $ids = $camp->targetIdList();
            $order = array_flip($ids);

            return self::pagePosts($uid, (int) $camp->brandId, null, $ids)->sortBy(fn ($t) => $order[$t->id] ?? 999)->values();
        }
        $days = max(1, min(self::POST_DAYS_MAX, (int) ($camp->postDays ?: self::POST_DAYS_DEFAULT)));

        // the posts the composer said "No groups" for stay out (a post picked here is the admin's say)
        return self::pagePosts($uid, (int) $camp->brandId, $now->copy()->subDays($days))
            ->reject(fn ($t) => StudioGroupShares::groupChoice($t) === 'none')->values();
    }

    /** The Page posts the editor offers to pick: the company's from the last PICK_DAYS. */
    public static function pickable(int $uid, int $brandId, ?Carbon $now = null): Collection
    {
        $now = $now ?: self::now();

        return self::pagePosts($uid, $brandId, $now->copy()->subDays(self::PICK_DAYS))->take(80)->values();
    }

    // ------------------------------------------------------------------
    // Starting, pausing, ending
    // ------------------------------------------------------------------

    /** Planned (not yet shared) shares are taken back: skipped with HELD, so they are planned again when they fit. */
    private static function hold($query, string $why): int
    {
        return $query->whereIn('status', ['writing', 'review', 'ready'])
            ->update(['status' => 'skipped', 'errorCode' => self::HELD, 'lastError' => mb_substr($why, 0, 500)]);
    }

    public static function start(StudioGroupCampaign $camp): string
    {
        $now = self::now();
        if (! in_array($camp->status, ['draft', 'paused'], true)) {
            throw new RuntimeException($camp->status === 'running' ? 'It is already running.' : 'An ended campaign cannot start again. Copy it to run it again.');
        }
        $other = StudioGroupCampaign::active()->forUser($camp->usersId)->on()->where('id', '!=', $camp->id)->first();
        if ($other) {
            throw new RuntimeException('"' . $other->name . '" is ' . mb_strtolower(StudioGroupCampaign::STATUSES[$other->status]) . '. One campaign at a time: end it first.');
        }
        if ($camp->endsAt && $camp->endsAt->lte($now)) {
            throw new RuntimeException('Its end day has passed. Pick a later end day, or none.');
        }
        $resumed = $camp->status === 'paused';
        $camp->update(['status' => 'running', 'startedAt' => $camp->startedAt ?: $now, 'pausedAt' => null]);
        // the regular group sharing is off from now: what it planned is skipped
        $regular = self::hold(StudioGroupShare::active()->forUser($camp->usersId)->whereNull('campaignId'),
            'Skipped: the group campaign "' . $camp->name . '" is on, and the regular group sharing is off until it ends.');

        $s = StudioShareSetting::active()->forUser($camp->usersId)->first();
        $planned = $s && $s->paired() ? self::planFor($camp, $s, $now) : 0;
        $groups = self::chosen($camp, $now)->count();
        $posts = self::posts($camp, $now)->count();

        $msg = ($resumed ? 'Resumed.' : 'Started.') . ' The regular group sharing is off until this campaign ends'
            . ($regular ? ' (its ' . $regular . ' planned share' . ($regular === 1 ? ' was' : 's were') . ' skipped)' : '') . '.';
        if (! $s || ! $s->paired()) {
            return $msg . ' The Sharer extension is not set up yet (Studio > Settings): nothing is shared until it is.';
        }
        if (! $groups) {
            return $msg . ' None of its groups can take a share now (see the groups list): nothing is planned until one can.';
        }
        if (! $posts) {
            return $msg . ' It has no Page posts to share yet: nothing is planned until there is one.';
        }

        return $msg . ($planned ? ' ' . $planned . ' share' . ($planned === 1 ? ' is' : 's are') . ' planned for today.' : ' Its next shares are planned within today\'s limit and hours, or tomorrow.');
    }

    public static function pause(StudioGroupCampaign $camp): string
    {
        if ($camp->status !== 'running') {
            throw new RuntimeException('Only a running campaign can be paused.');
        }
        $camp->update(['status' => 'paused', 'pausedAt' => self::now()]);
        $n = self::hold(StudioGroupShare::active()->where('campaignId', $camp->id), 'The campaign was paused; it is planned again when you resume.');

        return 'Paused' . ($n ? ': its ' . $n . ' planned share' . ($n === 1 ? ' was' : 's were') . ' taken back' : '') . '. The regular group sharing stays off until the campaign ends.';
    }

    public static function end(StudioGroupCampaign $camp, ?string $why = null): string
    {
        if (! $camp->isOn()) {
            throw new RuntimeException('Only a running or paused campaign can be ended.');
        }
        $camp->update(['status' => 'ended', 'endedAt' => self::now(), 'pausedAt' => null]);
        self::hold(StudioGroupShare::active()->where('campaignId', $camp->id), 'The campaign ended' . ($why ? ' (' . rtrim($why, '.') . ')' : '') . '.');

        return 'Ended. The regular group sharing is back on (if it is switched on on the FB Groups page).';
    }

    /** A new draft with the same choices. */
    public static function copy(StudioGroupCampaign $camp): StudioGroupCampaign
    {
        $name = $camp->name;
        $name = preg_match('/\(again( \d+)?\)$/', $name) ? $name : mb_substr($name, 0, 110) . ' (again)';

        return StudioGroupCampaign::create([
            'usersId' => $camp->usersId, 'brandId' => $camp->brandId, 'name' => $name, 'status' => 'draft',
            'groupMode' => $camp->groupMode, 'groupIds' => $camp->groupIdList(), 'autoCount' => $camp->autoCount,
            'postMode' => $camp->postMode, 'targetIds' => $camp->targetIdList(), 'postDays' => $camp->postDays,
            'dailyMax' => $camp->dailyMax, 'gapDays' => $camp->gapDays, 'brief' => $camp->brief, 'delete_status' => 'active',
        ]);
    }

    /** After the admin changed an "on" campaign: planned shares that no longer fit are taken back; a running one plans again. */
    public static function afterEdit(StudioGroupCampaign $camp): int
    {
        if (! $camp->isOn()) {
            return 0;
        }
        $now = self::now();
        $groups = self::chosen($camp, $now)->pluck('id')->all();
        $posts = self::posts($camp, $now)->pluck('id')->all();
        $n = self::hold(StudioGroupShare::active()->where('campaignId', $camp->id)
            ->where(fn ($q) => $q->whereNotIn('groupId', $groups ?: [0])->orWhereNotIn('targetId', $posts ?: [0])),
            'Taken back: no longer in the campaign after your changes.');
        if ($camp->status === 'running') {
            $s = StudioShareSetting::active()->forUser($camp->usersId)->first();
            if ($s && $s->paired()) {
                self::planFor($camp, $s, $now);
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------
    // For the page
    // ------------------------------------------------------------------

    /** The campaign's numbers: shares by how they went, and what the ones in the groups got. */
    public static function stats(StudioGroupCampaign $camp): array
    {
        $shares = StudioGroupShare::active()->where('campaignId', $camp->id)->get(['id', 'status', 'metrics', 'groupId']);
        $count = fn (array $st) => $shares->whereIn('status', $st)->count();
        $live = $shares->where('status', 'published');
        $measured = $live->filter(fn ($x) => is_array($x->metrics) && (isset($x->metrics['reactions']) || isset($x->metrics['comments'])));
        $sum = fn (string $k) => (int) $measured->sum(fn ($x) => (int) ($x->metrics[$k] ?? 0));
        $clicks = $shares->isEmpty() ? 0 : (int) StudioShortLink::whereIn('groupShareId', $shares->pluck('id'))->sum('clicks');

        return [
            'planned' => $count(['writing', 'review', 'ready']),
            'review' => $count(['review']),
            'sharing' => $count(['sharing']),
            'published' => $live->count(),
            'pending' => $count(['pending']),
            'declined' => $count(['declined']),
            'failed' => $count(['failed', 'unsure']),
            'shared' => $count(['pending', 'published', 'declined', 'unsure']),
            'groups' => $shares->whereIn('status', ['pending', 'published', 'declined', 'unsure'])->pluck('groupId')->unique()->count(),
            'measured' => $measured->count(),
            'reactions' => $sum('reactions'),
            'comments' => $sum('comments'),
            'reshares' => $sum('shares'),
            'clicks' => $clicks,
        ];
    }

    /** One campaign for the page's lists. */
    public static function view(StudioGroupCampaign $camp): array
    {
        $fmt = fn ($d) => $d ? $d->copy()->timezone('Asia/Manila')->format('M j, Y') : null;

        return [
            'id' => $camp->id,
            'name' => $camp->name,
            'brandId' => (int) $camp->brandId,
            'brandName' => optional($camp->brand)->name ?? 'A removed company',
            'status' => $camp->status,
            'statusLabel' => StudioGroupCampaign::STATUSES[$camp->status] ?? $camp->status,
            'statusClass' => StudioGroupCampaign::STATUS_CLASS[$camp->status] ?? 'bg-secondary',
            'groupMode' => $camp->groupMode,
            'groupIds' => $camp->groupIdList(),
            'autoCount' => (int) $camp->autoCount,
            'postMode' => $camp->postMode,
            'targetIds' => $camp->targetIdList(),
            'postDays' => (int) $camp->postDays,
            'dailyMax' => (int) $camp->dailyMax,
            'gapDays' => (int) $camp->gapDays,
            'brief' => (string) $camp->brief,
            'endsOn' => $camp->endsAt ? $camp->endsAt->copy()->timezone('Asia/Manila')->format('Y-m-d') : null,
            'endsText' => $fmt($camp->endsAt),
            'startedText' => $fmt($camp->startedAt),
            'pausedText' => $fmt($camp->pausedAt),
            'endedText' => $fmt($camp->endedAt),
            'createdText' => $fmt($camp->created_at),
            'stats' => self::stats($camp),
        ];
    }

    /** Everything the page shows for one campaign: its groups (and why one is left out), its posts, its shares. */
    public static function detail(StudioGroupCampaign $camp, ?Carbon $now = null): array
    {
        $now = $now ?: self::now();
        $uid = (int) $camp->usersId;
        $chosen = self::chosen($camp, $now);
        $chosenIds = $chosen->pluck('id')->all();
        $keys = StudioGroupShares::groupKeys($uid);
        $posts = self::posts($camp, $now);
        $had = self::had($uid, $posts->pluck('id')->all(), $keys);
        $shares = StudioGroupShare::active()->where('campaignId', $camp->id)->get(['id', 'groupId', 'targetId', 'status', 'dueAt', 'metrics']);
        $byGroup = $shares->groupBy('groupId');

        // pick: every ticked group (with why one is left out); auto: the groups it chose today
        $list = $camp->groupMode === 'pick'
            ? StudioFbGroup::forUser($uid)->whereIn('id', $camp->groupIdList() ?: [0])->get()
            : $chosen;
        $groups = $list->map(function (StudioFbGroup $g) use ($now, $chosenIds, $byGroup, $posts, $had, $keys) {
            $mine = $byGroup->get($g->id, collect());
            $key = $keys[$g->id] ?? 'row' . $g->id;
            $left = $posts->reject(fn ($t) => isset($had[$key . ':' . $t->id]))->count();
            $next = $mine->whereIn('status', ['writing', 'review', 'ready'])->sortBy('dueAt')->first();
            $measured = $mine->where('status', 'published')->filter(fn ($x) => is_array($x->metrics) && (isset($x->metrics['reactions']) || isset($x->metrics['comments'])));
            $why = in_array($g->id, $chosenIds, true) ? null : (self::blocked($g, $now) ?? 'Not in the campaign');

            return [
                'id' => $g->id,
                'name' => $g->name ?: 'Group ' . ($g->fbGroupId ?: $g->id),
                'url' => StudioGroupShares::groupUrl($g),
                'members' => $g->memberCount,
                'needsApproval' => $g->needsApproval,
                'rank' => StudioGroupRank::view($g, $now),
                'in' => $why === null,
                'why' => $why,
                'postsLeft' => $left,
                'shared' => $mine->whereIn('status', ['pending', 'published', 'declined', 'unsure'])->count(),
                'published' => $mine->where('status', 'published')->count(),
                'pending' => $mine->where('status', 'pending')->count(),
                'declined' => $mine->where('status', 'declined')->count(),
                'interactions' => $measured->isEmpty() ? null : (int) $measured->sum(fn ($x) => (int) ($x->metrics['reactions'] ?? 0) + (int) ($x->metrics['comments'] ?? 0) + (int) ($x->metrics['shares'] ?? 0)),
                'lastSharedAt' => optional($g->lastSharedAt)->format('M j'),
                'nextAt' => $next ? optional($next->dueAt)->format('M j, g:i A') : null,
            ];
        })->sortBy(fn ($r) => [$r['in'] ? 0 : 1, $r['rank']['rank'] ?? 999])->values();

        $byTarget = $shares->groupBy('targetId');
        $postRows = $posts->map(function (StudioPostTarget $t) use ($byTarget) {
            $mine = $byTarget->get($t->id, collect());
            $m = $t->post->media;

            return [
                'id' => $t->id,
                'excerpt' => $t->post->excerpt(110),
                'thumb' => $m ? $m->thumbUrl() : null,
                'kind' => $m ? $m->kind : null,
                'url' => $t->externalUrl,
                'publishedAt' => optional($t->publishedAt)->format('M j, Y'),
                'shared' => $mine->whereIn('status', ['pending', 'published', 'declined', 'unsure'])->count(),
                'published' => $mine->where('status', 'published')->count(),
            ];
        })->values();

        $order = ['review' => 0, 'unsure' => 1, 'failed' => 2, 'writing' => 3, 'ready' => 4, 'sharing' => 5, 'pending' => 6, 'published' => 7, 'declined' => 8, 'skipped' => 9];
        $queue = StudioGroupShare::active()->where('campaignId', $camp->id)->with(['group', 'post', 'campaign'])
            ->orderByDesc('id')->limit(200)->get()
            ->sortBy(fn ($x) => sprintf('%02d-%s', $order[$x->status] ?? 99, in_array($x->status, ['writing', 'review', 'ready', 'sharing'], true) ? optional($x->dueAt)->format('YmdHis') : (99999999999999 - (int) optional($x->sharedAt ?: $x->updated_at)->format('YmdHis'))))
            ->map(fn ($x) => StudioGroupShares::row($x))->values();

        return self::view($camp) + ['groups' => $groups, 'posts' => $postRows, 'queue' => $queue];
    }

    /** What the editor offers for a company: its groups (with their standing) and the Page posts that can be picked. */
    public static function options(int $uid, StudioBrand $brand, ?Carbon $now = null): array
    {
        $now = $now ?: self::now();
        $groups = StudioFbGroup::active()->forUser($uid)->where('brandId', $brand->id)->get()
            ->sort(fn ($a, $b) => [self::blocked($a, $now) === null ? 0 : 1, self::tier($a), -(float) $a->rankScore, $a->id]
                <=> [self::blocked($b, $now) === null ? 0 : 1, self::tier($b), -(float) $b->rankScore, $b->id])
            ->map(fn (StudioFbGroup $g) => [
                'id' => $g->id,
                'name' => $g->name ?: 'Group ' . ($g->fbGroupId ?: $g->id),
                'members' => $g->memberCount,
                'blocked' => self::blocked($g, $now),
                'rank' => StudioGroupRank::view($g, $now),
            ])->values();
        $posts = self::pickable($uid, $brand->id, $now)->map(fn (StudioPostTarget $t) => [
            'id' => $t->id,
            'excerpt' => $t->post->excerpt(110),
            'thumb' => $t->post->media ? $t->post->media->thumbUrl() : null,
            'kind' => $t->post->media ? $t->post->media->kind : null,
            'url' => $t->externalUrl,
            'publishedAt' => optional($t->publishedAt)->format('M j, Y'),
            'noGroups' => StudioGroupShares::groupChoice($t) === 'none',
        ])->values();

        return ['groups' => $groups, 'posts' => $posts];
    }
}
