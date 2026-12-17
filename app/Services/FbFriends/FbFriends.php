<?php

namespace App\Services\FbFriends;

use App\Models\FbfIndustry;
use App\Models\FbfLog;
use App\Models\FbfPerson;
use App\Models\FbfScan;
use App\Models\FbfSelfStat;
use App\Models\FbfSetting;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioText;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Friend finder (2026-12-17): John Tugare's own Facebook profile befriends
 * active, well-followed people (mostly influencers) in the fields the companies are in,
 * found in the Facebook groups he joined for each company, one industry at a time.
 * Everything on Facebook is done by the "DS AXIS Facebook Sharer" extension (1.8.0+)
 * in his own signed-in Chrome, one step at a time in a background tab, like a person;
 * StudioGroupShares::next asks here when it has nothing else to hand out.
 *
 *   friend_scan    fs-<scanId>    a group's recent posts and comments: who is active
 *   friend_look    fl-<personId>  a person's profile: followers, friends, creator, bio,
 *                                 work, recent posts and how they do, already friends?
 *   (the AI scores the people read: influence + fit with the industry, FbFriendScore)
 *   friend_add     fa-<personId>  "Add friend" on the profile of a person scored high enough
 *   friend_check   fc-<personId>  a sent request: accepted, still waiting, or gone
 *   friend_cancel  fx-<personId>  "Cancel request" when no answer came in cancelAfterDays
 *                                 (and the oldest first when pendingMax wait)
 *   friend_self    fm-<userId>    the admin's own profile once a day: followers and friends
 *
 * The pace is FbFriendPace's. A Facebook limit ("You can't use this feature right now",
 * "temporarily blocked", ...) on any step pauses it all for 3–5 days.
 */
class FbFriends
{
    /** The extension version that knows the friend steps. */
    public const MIN_AGENT = '1.8.0';

    /** A step handed out and never reported is given up after this. */
    public const STEP_MINUTES = 15;

    public const MAX_ATTEMPTS = 3;

    /** A group is read again after this many days. */
    public const SCAN_AGAIN_DAYS = 5;

    /** People still to read, score or ask in the industry below this: another group is read. */
    public const POOL_LOW = 20;

    /** New people kept from one group read at most. */
    public const ADD_PER_SCAN = 40;

    /** While pendingMax requests wait, ones older than this are cancelled first. */
    public const EARLY_CANCEL_DAYS = 5;

    /** Paused this many hours (random in between) after Facebook shows a limit. */
    public const PAUSE_HOURS = [72, 120];

    /** What the extension reports when Facebook shows a limit (fb_limit) or a checkpoint (challenge): everything stops for PAUSE_HOURS. */
    public const STOP_CODES = ['fb_limit', 'challenge'];

    /** Failures where nothing was pressed (or nothing could be read): tried again later. */
    public const SAFE_RETRY = ['logged_out', 'challenge', 'no_tab', 'page_not_loaded', 'extension_error', 'timeout', 'timeout_before_post', 'bad_task'];

    /** Facebook profile addresses that are not a person. */
    private const NOT_PEOPLE = ['groups', 'pages', 'page', 'pg', 'events', 'watch', 'reel', 'reels', 'photo', 'photos', 'photo.php', 'hashtag', 'stories',
        'story.php', 'marketplace', 'gaming', 'help', 'settings', 'notifications', 'messages', 'friends', 'bookmarks', 'search', 'login', 'policies',
        'privacy', 'ads', 'business', 'me', 'sharer', 'sharer.php', 'share', 'permalink.php', 'l.php', 'home.php', 'video', 'videos', 'live',
        'fundraisers', 'saved', 'memories', 'plugins', 'dialog', 'about', 'careers', 'legal', 'terms', 'recover', 'checkpoint', 'composer', 'media',
        'public', 'places', 'offers', 'jobs', 'games', 'lite', 'mobile', 'latest', 'feeds', 'story', 'notes', 'apps', 'developers', 'campaign',
        'profile.php', 'people', 'watchparty', 'commerce', 'shops', 'instantgames', 'messenger', 'onthisday', 'privacy_center', 'reg', 'r.php'];

    /** Who to look for, by company, until the admin writes their own words. */
    public const LOOK_FOR = [
        'aneeio' => 'Agriculture and farming in the Philippines: farmers with a following, agri-business owners, agronomists, farm and agri content creators, cooperative and agri-tech leaders.',
        'touristguideph' => 'Travel and tourism in the Philippines: travel bloggers and vloggers, resort and hotel owners, tour operators, local travel content creators.',
        'dragonscalegames' => 'Gaming in the Philippines: game streamers, gaming content creators, board and strategy game community leaders, esports and indie game developers.',
        'fridaytechtambayan' => 'Technology in the Philippines: developers, tech founders, IT professionals, tech educators and tech content creators.',
        'johntugare' => 'Business and entrepreneurship in the Philippines: founders, business owners, marketers, business coaches and business content creators.',
    ];

    private static bool $installed = false;

    public static function installed(): bool
    {
        if (self::$installed) {
            return true;
        }
        try {
            return self::$installed = Schema::hasTable('fbf_people') && Schema::hasTable('fbf_settings') && Schema::hasTable('fbf_industries')
                && Schema::hasTable('fbf_scans') && Schema::hasTable('fbf_log') && Schema::hasTable('fbf_self_stats') && StudioGroupShares::installed();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Tests: forget what was looked up. */
    public static function forget(): void
    {
        self::$installed = false;
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    public static function settings(int $uid): FbfSetting
    {
        return FbfSetting::for($uid);
    }

    public static function agentCan(StudioShareSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::MIN_AGENT, '>=');
    }

    public static function log(int $uid, string $kind, string $message, ?int $personId = null): void
    {
        try {
            FbfLog::create(['usersId' => $uid, 'kind' => $kind, 'message' => mb_substr($message, 0, 500), 'personId' => $personId, 'at' => self::now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------------
    // Profile addresses
    // ------------------------------------------------------------------

    /** The person's key from a Facebook address: the numeric id, or the username in lower case; null when it is not a person's. */
    public static function keyOf(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('~^https?://~i', $url)) {
            $url = 'https://www.facebook.com/' . ltrim($url, '/');
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! preg_match('/(^|\.)facebook\.com$/', $host)) {
            return null;
        }
        $path = trim((string) ($parts['path'] ?? ''), '/');
        parse_str((string) ($parts['query'] ?? ''), $query);
        if (preg_match('~^groups/[^/]+/user/(\d{5,20})~', $path, $m)) {
            return $m[1];
        }
        if (strtolower($path) === 'profile.php') {
            $id = (string) ($query['id'] ?? '');

            return preg_match('/^\d{5,20}$/', $id) ? $id : null;
        }
        if (preg_match('~^people/[^/]+/(\d{5,20})~', $path, $m)) {
            return $m[1];
        }
        $first = strtolower(explode('/', $path)[0] ?? '');
        if ($first === '' || in_array($first, self::NOT_PEOPLE, true) || ! preg_match('/^[a-z0-9.]{5,50}$/', $first) || ! preg_match('/[a-z]/', $first)) {
            return null;
        }

        return $first;
    }

    /** A person's profile address from their key. */
    public static function profileUrl(string $key): string
    {
        return ctype_digit($key) ? 'https://www.facebook.com/profile.php?id=' . $key : 'https://www.facebook.com/' . $key;
    }

    // ------------------------------------------------------------------
    // Industries
    // ------------------------------------------------------------------

    /** The Facebook groups the admin joined for a company (the industry's pick of them, when it has one). */
    public static function groupsQuery(FbfIndustry $industry)
    {
        $q = StudioFbGroup::active()->forUser($industry->usersId)->where('brandId', $industry->brandId)
            ->where('membership', 'member')->where('status', '!=', 'removed');
        if (is_array($industry->groupIds) && $industry->groupIds) {
            $q->whereIn('id', array_map('intval', $industry->groupIds));
        }

        return $q;
    }

    /**
     * One industry per company that has joined groups (made the first time with
     * words for the AI); a company with none left is kept but has nothing to read.
     */
    public static function syncIndustries(int $uid): void
    {
        $have = FbfIndustry::active()->forUser($uid)->pluck('brandId')->filter()->map(fn ($v) => (int) $v)->all();
        $brands = StudioFbGroup::active()->forUser($uid)->where('membership', 'member')->where('status', '!=', 'removed')
            ->whereNotNull('brandId')->distinct()->pluck('brandId')->map(fn ($v) => (int) $v)->all();
        $order = (int) FbfIndustry::active()->forUser($uid)->max('sortOrder');
        foreach (StudioBrand::active()->whereIn('id', array_diff($brands, $have))->get() as $brand) {
            FbfIndustry::create([
                'usersId' => $uid, 'brandId' => $brand->id, 'name' => (string) $brand->name,
                'lookFor' => self::LOOK_FOR[$brand->brandKey] ?? trim('People with a following in the field of ' . $brand->name . '. ' . (string) $brand->description),
                'status' => 'active', 'sortOrder' => ++$order, 'delete_status' => 'active',
            ]);
        }
    }

    public static function industries(int $uid)
    {
        return FbfIndustry::active()->forUser($uid)->with('brand')->orderBy('sortOrder')->orderBy('id')->get();
    }

    /** The industry being worked on: the one picked, else the first that is on. */
    public static function current(FbfSetting $s): ?FbfIndustry
    {
        $uid = (int) $s->usersId;
        $now = $s->currentIndustryId ? FbfIndustry::active()->forUser($uid)->where('status', 'active')->find($s->currentIndustryId) : null;
        if ($now) {
            return $now;
        }
        $first = FbfIndustry::active()->forUser($uid)->where('status', 'active')->orderBy('sortOrder')->orderBy('id')->first();
        if ($first && (int) $s->currentIndustryId !== (int) $first->id) {
            $s->forceFill(['currentIndustryId' => $first->id])->save();
        }

        return $first;
    }

    /**
     * The next industry that is on and was not used up in the last SCAN_AGAIN_DAYS
     * (in the admin's order, after the current one). Null when none.
     */
    public static function rotate(FbfSetting $s, FbfIndustry $from, Carbon $now, string $why = ''): ?FbfIndustry
    {
        $from->forceFill(['poolDoneAt' => $now])->save();
        $list = FbfIndustry::active()->forUser($s->usersId)->where('status', 'active')->orderBy('sortOrder')->orderBy('id')->get();
        $i = $list->search(fn ($x) => (int) $x->id === (int) $from->id);
        $ordered = $i === false ? $list : $list->slice($i + 1)->concat($list->slice(0, $i + 1));
        foreach ($ordered as $next) {
            if ((int) $next->id === (int) $from->id) {
                continue;
            }
            if (! $next->poolDoneAt || $next->poolDoneAt->lt($now->copy()->subDays(self::SCAN_AGAIN_DAYS))) {
                $s->forceFill(['currentIndustryId' => $next->id])->save();
                $next->forceFill(['lastUsedAt' => $now])->save();
                self::log((int) $s->usersId, 'rotate', ($why !== '' ? $why : 'Everyone found for ' . $from->name . ' was read and scored') . '; on to ' . $next->name . '.');

                return $next;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------
    // The extension's queue (called from StudioGroupShares::next, after everything else)
    // ------------------------------------------------------------------

    public static function none(): array
    {
        return ['task' => null, 'wait' => null, 'message' => null];
    }

    private static function held(int $wait, string $message): array
    {
        return ['task' => null, 'wait' => max(60, min(900, $wait)), 'message' => $message, 'held' => true];
    }

    private static function until(Carbon $at, Carbon $now, string $message): array
    {
        return self::held((int) $now->diffInSeconds($at, false), $message);
    }

    /** Switched on (and installed): the extension may be asked for friend steps. */
    public static function hasWork(StudioShareSetting $ss): bool
    {
        if (! self::installed()) {
            return false;
        }
        try {
            return (bool) FbfSetting::forUser($ss->usersId)->where('enabled', true)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Steps handed out and never reported: given back (a request: "checking", its profile is looked at). */
    public static function expireStale(int $uid, Carbon $now): void
    {
        $old = $now->copy()->subMinutes(self::STEP_MINUTES);
        foreach (FbfPerson::active()->forUser($uid)->whereNotNull('stepAt')->where('stepAt', '<', $old)->get() as $p) {
            if ($p->status === 'requesting') {
                $p->forceFill(['status' => 'unsure', 'stepAt' => null, 'nextCheckAt' => $now->copy()->addMinutes(random_int(30, 120)),
                    'lastError' => 'The extension started the friend request but never said how it went; their profile is checked soon.'])->save();
            } elseif ($p->status === 'looking') {
                $p->forceFill(['status' => $p->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'found', 'stepAt' => null, 'lastError' => 'Reading the profile never finished.'])->save();
            } else {
                $p->forceFill(['stepAt' => null])->save();
            }
        }
        FbfScan::active()->forUser($uid)->where('status', 'scanning')->where('startedAt', '<', $old)
            ->update(['status' => 'failed', 'finishedAt' => $now, 'error' => 'The extension never said how reading the group went.']);
    }

    /** Is a friend step going now (handed out, not reported, not stale)? */
    public static function going(int $uid, Carbon $now): bool
    {
        $since = $now->copy()->subMinutes(self::STEP_MINUTES);

        return FbfPerson::active()->forUser($uid)->whereNotNull('stepAt')->where('stepAt', '>=', $since)->exists()
            || FbfScan::active()->forUser($uid)->where('status', 'scanning')->where('startedAt', '>=', $since)->exists();
    }

    /**
     * The next friend step: {task, wait, message, held?}. Order: a request to cancel >
     * a request to check > the admin's own numbers (once a day) > a friend request > a
     * profile to read > a group to read. Each kind within its daily count and the pace.
     */
    public static function nextTask(StudioShareSetting $ss, Carbon $now): array
    {
        if (! self::installed()) {
            return self::none();
        }
        $uid = (int) $ss->usersId;
        $s = self::settings($uid);
        $c = FbFriendPace::cfg($s);
        if (! $c['enabled']) {
            return self::none();
        }
        if (! self::agentCan($ss)) {
            return self::held(900, 'Download the extension again (Studio > Settings) and reload it: version ' . self::MIN_AGENT . ' is needed for the friend finder.');
        }
        if ($s->pausedUntil && $s->pausedUntil->gt($now)) {
            return self::until($s->pausedUntil, $now, 'The friend finder is paused until ' . $s->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A')
                . ($s->pauseReason ? ': ' . $s->pauseReason : '.'));
        }
        self::expireStale($uid, $now);
        if (Cache::add('fbf:sync:' . $uid, 1, 600)) {
            self::syncIndustries($uid); // groups joined since
        }
        if (self::going($uid, $now)) {
            return ['task' => null, 'wait' => 120, 'message' => 'A friend finder step is still going.'];
        }
        if (! FbFriendPace::inHours($c, $now)) {
            return self::until(FbFriendPace::nextStart($c, $now), $now, 'The friend finder works ' . $c['dayStart'] . '–' . $c['dayEnd'] . ' (Manila).');
        }
        if (FbFriendPace::isRestDay($uid, $c, $now)) {
            return self::until(FbFriendPace::nextStart($c, $now->copy()->addDay()->startOfDay()), $now, 'A rest day for the friend finder (a random day off, like a person). Back tomorrow.');
        }
        // a few minutes after any step of the extension, and after a share
        $last = (int) Cache::get(StudioGroupShares::key($ss, 'last'), 0);
        $left = $last + StudioGroupShares::READ_GAP_MINUTES * 60 - $now->getTimestamp();
        if ($last && $left > 0) {
            return self::held($left, 'Next friend finder step in a few minutes.');
        }
        $share = StudioGroupShares::lastShareAt($uid);
        if ($share && $share->gt($now->copy()->subMinutes(10))) {
            return self::until($share->copy()->addMinutes(10), $now, 'Next friend finder step a few minutes after the last share.');
        }

        $waits = [];
        $readAt = $s->nextReadAt ? $s->nextReadAt->copy()->timezone('Asia/Manila') : null;
        $readOk = ! $readAt || $readAt->lte($now);
        if (! $readOk) {
            $waits[] = self::until($readAt, $now, 'Next friend finder step around ' . $readAt->format('g:i A') . '.');
        }
        foreach (['cancelTask', 'checkTask', 'selfTask', 'requestTask', 'lookTask', 'scanTask'] as $step) {
            if ($step !== 'requestTask' && ! $readOk) {
                continue;
            }
            $r = self::$step($s, $c, $now);
            if ($r['task']) {
                return $r;
            }
            if ($r['message'] !== null) {
                $waits[] = $r;
            }
        }
        $held = array_filter($waits, fn ($w) => ! empty($w['held']));
        $best = null;
        foreach ($held ?: $waits as $w) {
            if ($best === null || (int) $w['wait'] < (int) $best['wait']) {
                $best = $w;
            }
        }

        return $best ?: ['task' => null, 'wait' => 900, 'message' => 'The friend finder has nothing to do now.'];
    }

    private static function personTask(FbfPerson $p, string $prefix, string $type, string $message): array
    {
        return [
            'task' => ['id' => $prefix . '-' . $p->id, 'type' => $type, 'url' => $p->profileUrl ?: self::profileUrl($p->fbKey), 'name' => (string) ($p->name ?? '')],
            'wait' => 60,
            'message' => $message,
        ];
    }

    /** friend_cancel: unanswered past cancelAfterDays; while pendingMax wait, the oldest past EARLY_CANCEL_DAYS. */
    private static function cancelTask(FbfSetting $s, array $c, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        // (a cancel that failed waits a day: checkedAt)
        $base = fn () => FbfPerson::active()->forUser($uid)->where('status', 'requested')
            ->where(fn ($q) => $q->whereNull('checkedAt')->orWhere('checkedAt', '<=', $now->copy()->subHours(20)))
            ->orderBy('requestedAt')->orderBy('id');
        $p = $base()->where('requestedAt', '<=', $now->copy()->subDays($c['cancelAfterDays']))->first();
        $why = 'no answer in ' . $c['cancelAfterDays'] . ' days';
        if (! $p && FbFriendPace::pending($uid) >= $c['pendingMax']) {
            $p = $base()->where('requestedAt', '<=', $now->copy()->subDays(self::EARLY_CANCEL_DAYS))->first();
            $why = $c['pendingMax'] . ' requests are waiting';
        }
        if (! $p) {
            return self::none();
        }
        if (FbFriendPace::checksToday($uid, $now) >= $c['checksPerDay']) {
            return self::held(900, 'Today\'s ' . $c['checksPerDay'] . ' checks and cancels are done; more tomorrow.');
        }
        $p->forceFill(['stepAt' => $now])->save();
        FbFriendPace::afterRead($s, $now);

        return self::personTask($p, 'fx', 'friend_cancel', 'Cancelling the friend request to ' . ($p->name ?: 'someone') . ' (' . $why . ')');
    }

    /** friend_check: a sent request whose check is due, or a request that never reported. */
    private static function checkTask(FbfSetting $s, array $c, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        $p = FbfPerson::active()->forUser($uid)->whereIn('status', ['requested', 'unsure'])->whereNotNull('nextCheckAt')
            ->where('nextCheckAt', '<=', $now)->orderBy('nextCheckAt')->orderBy('id')->first();
        if (! $p) {
            return self::none();
        }
        if (FbFriendPace::checksToday($uid, $now) >= $c['checksPerDay']) {
            return self::held(900, 'Today\'s ' . $c['checksPerDay'] . ' checks and cancels are done; more tomorrow.');
        }
        $p->forceFill(['stepAt' => $now])->save();
        FbFriendPace::afterRead($s, $now);

        return self::personTask($p, 'fc', 'friend_check', 'Checking the friend request to ' . ($p->name ?: 'someone'));
    }

    /** friend_self: the admin's own followers and friends, once a day. */
    private static function selfTask(FbfSetting $s, array $c, Carbon $now): array
    {
        if ($s->selfCheckedAt && $s->selfCheckedAt->gte($now->copy()->startOfDay())) {
            return self::none();
        }
        $s->forceFill(['selfCheckedAt' => $now])->save();
        FbFriendPace::afterRead($s, $now);

        return ['task' => ['id' => 'fm-' . $s->usersId, 'type' => 'friend_self', 'url' => 'https://www.facebook.com/me'], 'wait' => 60, 'message' => 'Reading your own followers and friends'];
    }

    /** friend_add: the highest scored person waiting in the current industry, within the day's number and the pace. */
    private static function requestTask(FbfSetting $s, array $c, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        $industry = self::current($s);
        if (! $industry) {
            return self::none();
        }
        $p = FbfPerson::active()->forUser($uid)->where('industryId', $industry->id)->where('status', 'queued')
            ->orderByDesc('score')->orderBy('id')->first();
        if (! $p) {
            return self::none();
        }
        $cap = FbFriendPace::todayCap($s, $c, $now);
        if (FbFriendPace::sentToday($uid, $now) >= $cap) {
            return self::held(900, 'Today\'s ' . $cap . ' friend request(s) are sent; more tomorrow.');
        }
        $pending = FbFriendPace::pending($uid);
        if ($pending >= $c['pendingMax']) {
            return self::held(900, $pending . ' friend requests are waiting for an answer; no new ones until some are answered or cancelled.');
        }
        $at = FbFriendPace::nextRequestAt($s, $c, $now);
        if ($now->lt($at)) {
            return self::until($at, $now, 'Next friend request around ' . $at->format('g:i A') . '.');
        }
        $p->forceFill(['status' => 'requesting', 'stepAt' => $now, 'attempts' => (int) $p->attempts + 1, 'lastError' => null])->save();
        FbFriendPace::afterRequest($s, $c, $now);
        $industry->forceFill(['lastUsedAt' => $now])->save();

        return self::personTask($p, 'fa', 'friend_add', 'Sending a friend request to ' . ($p->name ?: 'someone') . ' (score ' . (int) $p->score . ')');
    }

    /** People found but not read yet, enough of them to ask today and tomorrow. */
    private static function lookTask(FbfSetting $s, array $c, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        $industry = self::current($s);
        if (! $industry) {
            return self::none();
        }
        $queued = FbfPerson::active()->forUser($uid)->where('industryId', $industry->id)->whereIn('status', ['queued', 'looked'])->count();
        if ($queued >= max(10, FbFriendPace::todayCap($s, $c, $now) * 2)) {
            return self::none();
        }
        $p = FbfPerson::active()->forUser($uid)->where('industryId', $industry->id)->where('status', 'found')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->orderByRaw('(postsSeen * 2 + commentsSeen) desc')->orderByDesc('seenAt')->orderBy('id')->first();
        if (! $p) {
            return self::none();
        }
        if (FbFriendPace::looksToday($uid, $now) >= $c['looksPerDay']) {
            return self::held(900, 'Today\'s ' . $c['looksPerDay'] . ' profile reads are done; more tomorrow.');
        }
        $p->forceFill(['status' => 'looking', 'stepAt' => $now, 'attempts' => (int) $p->attempts + 1, 'lastError' => null])->save();
        FbFriendPace::afterRead($s, $now);

        return self::personTask($p, 'fl', 'friend_look', 'Reading the profile of ' . ($p->name ?: 'someone'));
    }

    /** friend_scan: the current industry's group read longest ago, when few people are left to read or ask. */
    private static function scanTask(FbfSetting $s, array $c, Carbon $now): array
    {
        $uid = (int) $s->usersId;
        $industry = self::current($s);
        if (! $industry) {
            return ['task' => null, 'wait' => 900, 'message' => 'Join some Facebook groups for a company (Studio > FB Groups) and switch an industry on.'];
        }
        $pool = FbfPerson::active()->forUser($uid)->where('industryId', $industry->id)->whereIn('status', ['found', 'looked', 'queued'])->count();
        if ($pool >= self::POOL_LOW) {
            return self::none();
        }
        $groups = self::groupsQuery($industry)->get(['id', 'name', 'url', 'fbGroupId']);
        $recent = FbfScan::active()->forUser($uid)->whereIn('groupId', $groups->pluck('id'))
            ->where('startedAt', '>=', $now->copy()->subDays(self::SCAN_AGAIN_DAYS))->pluck('groupId')->map(fn ($v) => (int) $v)->all();
        $lastRead = FbfScan::active()->forUser($uid)->whereIn('groupId', $groups->pluck('id'))->selectRaw('groupId, max(startedAt) as lastAt')
            ->groupBy('groupId')->pluck('lastAt', 'groupId')->all();
        $group = $groups->reject(fn ($g) => in_array((int) $g->id, $recent, true))
            ->sortBy(fn ($g) => (string) ($lastRead[$g->id] ?? '0000'))->first();
        if (! $group) {
            if ($pool > 0) {
                return self::none();
            }
            $next = self::rotate($s, $industry, $now, $groups->isEmpty()
                ? 'No joined Facebook groups for ' . $industry->name . ' (Studio > FB Groups)'
                : 'Everyone found in ' . $industry->name . '\'s groups was read and scored');
            if ($next) {
                return ['task' => null, 'wait' => 60, 'message' => 'On to the next industry: ' . $next->name . '.'];
            }

            return $groups->isEmpty()
                ? ['task' => null, 'wait' => 900, 'message' => 'No joined Facebook groups for ' . $industry->name . ' yet (Studio > FB Groups).']
                : ['task' => null, 'wait' => 900, 'message' => 'Every group of every industry was read in the last ' . self::SCAN_AGAIN_DAYS . ' days; they are read again after that.'];
        }
        if (FbFriendPace::scansToday($uid, $now) >= $c['scansPerDay']) {
            return self::held(900, 'Today\'s ' . $c['scansPerDay'] . ' group reads are done; more tomorrow.');
        }
        $scan = FbfScan::create(['usersId' => $uid, 'industryId' => $industry->id, 'groupId' => $group->id, 'status' => 'scanning', 'startedAt' => $now, 'delete_status' => 'active']);
        FbFriendPace::afterRead($s, $now);
        $url = StudioGroupShares::groupUrl($group);

        return [
            'task' => ['id' => 'fs-' . $scan->id, 'type' => 'friend_scan', 'url' => $url . (str_contains($url, '?') ? '&' : '?') . 'sorting_setting=CHRONOLOGICAL',
                'groupName' => (string) ($group->name ?? ''), 'max' => 80, 'scrolls' => random_int(6, 12)],
            'wait' => 60,
            'message' => 'Looking for active people in ' . ($group->name ?: 'a Facebook group'),
        ];
    }

    // ------------------------------------------------------------------
    // Reports from the extension
    // ------------------------------------------------------------------

    public static function ownsTaskId(string $id): bool
    {
        return (bool) preg_match('/^(fs|fl|fa|fc|fx|fm)-\d{1,18}$/', $id);
    }

    /** How a friend step went; the message to show, or null when DS AXIS no longer has it. */
    public static function report(StudioShareSetting $ss, string $id, bool $ok, string $code, string $said, array $result): ?string
    {
        if (! self::installed() || ! preg_match('/^(fs|fl|fa|fc|fx|fm)-(\d+)$/', $id, $m)) {
            return null;
        }
        $uid = (int) $ss->usersId;
        $s = self::settings($uid);
        $now = self::now();
        // a limit ("You can't use this feature right now", friend requests blocked) or a checkpoint: stop for days
        $limit = ! $ok && in_array($code, self::STOP_CODES, true);
        if ($limit) {
            self::pause($s, $now, $said);
        }
        if ($m[1] === 'fs') {
            $scan = FbfScan::active()->forUser($uid)->find((int) $m[2]);

            return $scan ? self::reportScan($s, $scan, $ok, $code, $said, $result, $now) : null;
        }
        if ($m[1] === 'fm') {
            return (int) $m[2] === $uid ? self::reportSelf($s, $ok, $said, $result, $now) : null;
        }
        $p = FbfPerson::active()->forUser($uid)->find((int) $m[2]);
        if (! $p) {
            return null;
        }
        $p->forceFill(['stepAt' => null])->save();

        return match ($m[1]) {
            'fl' => self::reportLook($s, $p, $ok, $code, $said, $result, $now),
            'fa' => self::reportAdd($s, $p, $ok, $code, $said, $result, $now),
            'fc' => self::reportCheck($s, $p, $ok, $code, $said, $result, $now),
            default => self::reportCancel($s, $p, $ok, $code, $said, $result, $now),
        };
    }

    /** Facebook showed a limit: nothing for 3–5 days, and the warm-up starts over after it. */
    public static function pause(FbfSetting $s, Carbon $now, string $said): void
    {
        $until = $now->copy()->addHours(random_int(self::PAUSE_HOURS[0], self::PAUSE_HOURS[1]));
        $what = trim($said) !== '' ? '"' . mb_substr(trim($said), 0, 200) . '"' : 'a limit';
        $s->forceFill([
            'pausedUntil' => $until, 'lastLimitAt' => $now, 'startedAt' => $until, 'nextRequestAt' => null,
            'pauseReason' => 'Facebook showed ' . $what . ' on ' . $now->format('M j, g:i A') . '. Nothing is done until then, and the warm-up starts over.',
        ])->save();
        self::log((int) $s->usersId, 'limit', 'Facebook showed ' . $what . '. Paused until ' . $until->format('M j, g:i A') . '.');
    }

    private static function failText(string $code, string $said, string $fallback): string
    {
        return mb_substr($said !== '' ? $said : ($code !== '' ? $fallback . ' (' . $code . ')' : $fallback), 0, 500);
    }

    private static function reportScan(FbfSetting $s, FbfScan $scan, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        if (! $ok) {
            $scan->forceFill(['status' => 'failed', 'finishedAt' => $now, 'error' => self::failText($code, $said, 'The group could not be read')])->save();

            return $said !== '' ? $said : 'The group could not be read.';
        }
        $uid = (int) $s->usersId;
        $seen = 0;
        $added = 0;
        foreach (array_slice((array) ($result['people'] ?? []), 0, 200) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = self::keyOf((string) ($row['url'] ?? '')) ?? self::keyOf((string) ($row['key'] ?? ''));
            if (! $key || $key === $s->selfKey) {
                continue;
            }
            $seen++;
            $posts = max(0, min(50, (int) ($row['posts'] ?? 0)));
            $comments = max(0, min(200, (int) ($row['comments'] ?? 0)));
            $text = mb_substr(trim((string) ($row['text'] ?? '')), 0, 300) ?: null;
            $have = FbfPerson::forUser($uid)->where('fbKey', $key)->first();
            if ($have) {
                if ($have->status === 'found' && $have->delete_status === 'active') {
                    $have->forceFill(['postsSeen' => min(500, $have->postsSeen + $posts), 'commentsSeen' => min(1000, $have->commentsSeen + $comments),
                        'seenAt' => $now, 'seenText' => $text ?? $have->seenText])->save();
                }
                continue;
            }
            if ($added >= self::ADD_PER_SCAN) {
                continue;
            }
            FbfPerson::create([
                'usersId' => $uid, 'industryId' => $scan->industryId, 'groupId' => $scan->groupId, 'fbKey' => $key,
                'profileUrl' => self::profileUrl($key), 'name' => mb_substr(trim((string) ($row['name'] ?? '')), 0, 190) ?: null,
                'postsSeen' => $posts, 'commentsSeen' => $comments, 'seenText' => $text, 'seenAt' => $now, 'status' => 'found', 'delete_status' => 'active',
            ]);
            $added++;
        }
        $scan->forceFill(['status' => 'done', 'finishedAt' => $now, 'peopleSeen' => min(65000, $seen), 'peopleAdded' => $added])->save();

        return 'Read the group: ' . $seen . ' active ' . ($seen === 1 ? 'person' : 'people') . ', ' . $added . ' new.';
    }

    private static function reportSelf(FbfSetting $s, bool $ok, string $said, array $result, Carbon $now): string
    {
        if (! $ok) {
            return $said !== '' ? $said : 'Your profile could not be read.';
        }
        $key = self::keyOf((string) ($result['url'] ?? ''));
        $s->forceFill(['selfKey' => $key ?? $s->selfKey, 'selfName' => mb_substr(trim((string) ($result['name'] ?? '')), 0, 190) ?: $s->selfName])->save();
        $followers = isset($result['followers']) && is_numeric($result['followers']) ? max(0, (int) $result['followers']) : null;
        $friends = isset($result['friends']) && is_numeric($result['friends']) ? max(0, (int) $result['friends']) : null;
        if ($followers !== null || $friends !== null) {
            FbfSelfStat::updateOrCreate(['usersId' => $s->usersId, 'day' => $now->format('Y-m-d')], ['followers' => $followers, 'friendsCount' => $friends]);
        }
        if ($key) {
            // never a candidate
            FbfPerson::active()->forUser($s->usersId)->where('fbKey', $key)->whereIn('status', ['found', 'looked', 'queued'])
                ->update(['status' => 'skipped', 'skipReason' => 'This is your own profile.']);
        }

        return 'Your profile: ' . ($followers !== null ? number_format($followers) . ' followers' : 'followers not shown') . ($friends !== null ? ', ' . number_format($friends) . ' friends' : '') . '.';
    }

    private static function reportLook(FbfSetting $s, FbfPerson $p, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        if (! $ok) {
            if ($code === 'profile_missing') {
                $p->forceFill(['status' => 'skipped', 'skipReason' => 'The profile is not available.', 'lastError' => null])->save();

                return 'The profile is not available.';
            }
            $p->forceFill(['status' => $p->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'found',
                'lastError' => self::failText($code, $said, 'The profile could not be read')])->save();

            return $said !== '' ? $said : 'The profile could not be read.';
        }
        $num = fn ($v) => is_numeric($v) ? max(0, (int) $v) : null;
        $posts = [];
        foreach (array_slice((array) ($result['posts'] ?? []), 0, 6) as $post) {
            if (is_array($post)) {
                $posts[] = ['text' => mb_substr(trim((string) ($post['text'] ?? '')), 0, 300), 'reactions' => $num($post['reactions'] ?? null),
                    'comments' => $num($post['comments'] ?? null), 'shares' => $num($post['shares'] ?? null)];
            }
        }
        $eng = null;
        if ($posts) {
            $eng = round(array_sum(array_map(fn ($x) => (int) $x['reactions'] + (int) $x['comments'] + (int) $x['shares'], $posts)) / count($posts), 1);
        }
        if (! empty($result['self'])) {
            $p->forceFill(['status' => 'skipped', 'skipReason' => 'This is your own profile.', 'lookedAt' => $now])->save();
            $s->forceFill(['selfKey' => $s->selfKey ?: $p->fbKey])->save();

            return 'That is your own profile: not asked.';
        }
        $relation = in_array($result['relation'] ?? null, ['none', 'friends', 'pending', 'incoming', 'follow_only'], true) ? $result['relation'] : 'none';
        $p->forceFill([
            'name' => mb_substr(trim((string) ($result['name'] ?? '')), 0, 190) ?: $p->name,
            'followers' => $num($result['followers'] ?? null), 'friendsCount' => $num($result['friends'] ?? null),
            'creator' => array_key_exists('creator', $result) ? (bool) $result['creator'] : null,
            'category' => mb_substr(trim((string) ($result['category'] ?? '')), 0, 120) ?: null,
            'bio' => mb_substr(trim((string) ($result['bio'] ?? '')), 0, 1000) ?: null,
            'work' => mb_substr(trim((string) ($result['work'] ?? '')), 0, 300) ?: null,
            'location' => mb_substr(trim((string) ($result['location'] ?? '')), 0, 190) ?: null,
            'recentPosts' => $posts ?: null, 'avgEngagement' => $eng, 'relation' => $relation, 'lookedAt' => $now, 'lastError' => null,
        ]);
        $c = FbFriendPace::cfg($s);
        $skip = match ($relation) {
            'friends' => 'Already your friend.',
            'pending' => 'A friend request to them is already waiting.',
            'incoming' => 'They sent you a friend request: answer it on Facebook.',
            'follow_only' => 'Only "Follow" shows (friend requests are off, or it is a Page).',
            default => null,
        };
        if (! $skip && $p->followers !== null && $p->followers < $c['minFollowers']) {
            $skip = number_format($p->followers) . ' followers (fewer than ' . number_format($c['minFollowers']) . ').';
        }
        if ($skip) {
            $p->forceFill(['status' => 'skipped', 'skipReason' => $skip])->save();

            return 'Read ' . ($p->name ?: 'the profile') . ': not asked (' . rtrim($skip, '.') . ').';
        }
        $p->forceFill(['status' => 'looked', 'skipReason' => null])->save();

        return 'Read ' . ($p->name ?: 'the profile') . ($p->followers !== null ? ': ' . number_format($p->followers) . ' followers' : '') . '; the AI scores them next.';
    }

    private static function reportAdd(FbfSetting $s, FbfPerson $p, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        if (! $ok) {
            $pressed = ! empty($result['pressed']);
            if ($code === 'unsure' || ($code === 'fb_limit' && $pressed)) {
                $p->forceFill(['status' => 'unsure', 'nextCheckAt' => $now->copy()->addHours($code === 'fb_limit' ? 80 : random_int(1, 3)), 'requestedAt' => $p->requestedAt ?? $now,
                    'lastError' => self::failText($code, $said, 'Add friend may have been pressed')])->save();

                return $said !== '' ? $said : 'Add friend may have been pressed; their profile is checked later.';
            }
            if ($code === 'profile_missing') {
                $p->forceFill(['status' => 'skipped', 'skipReason' => 'The profile is not available.'])->save();

                return 'The profile is not available.';
            }
            $stop = in_array($code, self::STOP_CODES, true);
            $back = $stop || ($p->attempts < self::MAX_ATTEMPTS && (in_array($code, self::SAFE_RETRY, true) || $code === 'no_button'));
            if ($stop) {
                $p->forceFill(['attempts' => max(0, (int) $p->attempts - 1)]);
            }
            $p->forceFill(['status' => $back ? 'queued' : 'failed', 'lastError' => self::failText($code, $said, 'The friend request could not be sent')])->save();

            return $said !== '' ? $said : 'The friend request could not be sent.';
        }
        $state = (string) ($result['state'] ?? 'requested');
        if (in_array($state, ['requested', 'already_pending'], true)) {
            $p->forceFill(['status' => 'requested', 'requestedAt' => $now, 'nextCheckAt' => $now->copy()->addDays(random_int(2, 4))->addMinutes(random_int(0, 600)),
                'checks' => 0, 'lastError' => null, 'relation' => 'pending'])->save();
            if (! $s->startedAt) {
                $s->forceFill(['startedAt' => $now])->save(); // the warm-up counts from the first request
            }

            return 'Friend request sent to ' . ($p->name ?: 'them') . '.';
        }
        $skip = match ($state) {
            'already_friends' => 'Already your friend.',
            'incoming' => 'They sent you a friend request: answer it on Facebook.',
            'follow_only' => 'Only "Follow" shows (friend requests are off, or it is a Page).',
            default => 'Facebook showed no "Add friend" button.',
        };
        $p->forceFill(['status' => 'skipped', 'skipReason' => $skip, 'relation' => $state === 'already_friends' ? 'friends' : $p->relation])->save();

        return ($p->name ?: 'They') . ': not asked (' . rtrim($skip, '.') . ').';
    }

    private static function reportCheck(FbfSetting $s, FbfPerson $p, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        if (! $ok) {
            if ($code === 'profile_missing') {
                $p->forceFill(['status' => 'declined', 'endedAt' => $now, 'checkedAt' => $now, 'skipReason' => 'The profile is not available any more.'])->save();

                return 'The profile is not available any more.';
            }
            $p->forceFill(['nextCheckAt' => $now->copy()->addHours(6), 'lastError' => self::failText($code, $said, 'The request could not be checked')])->save();

            return $said !== '' ? $said : 'The request could not be checked.';
        }
        $relation = (string) ($result['relation'] ?? 'none');
        $p->forceFill(['checkedAt' => $now, 'checks' => (int) $p->checks + 1, 'lastError' => null]);
        if (isset($result['followers']) && is_numeric($result['followers'])) {
            $p->followers = max(0, (int) $result['followers']);
        }
        if ($relation === 'friends') {
            $p->forceFill(['status' => 'accepted', 'acceptedAt' => $now, 'relation' => 'friends', 'nextCheckAt' => null])->save();

            return ($p->name ?: 'They') . ' accepted the friend request.';
        }
        if ($relation === 'pending') {
            $p->forceFill(['status' => 'requested', 'requestedAt' => $p->requestedAt ?? $now, 'relation' => 'pending',
                'nextCheckAt' => $now->copy()->addDays(random_int(3, 5))->addMinutes(random_int(0, 600))])->save();

            return 'The friend request to ' . ($p->name ?: 'them') . ' is still waiting.';
        }
        if ($p->status === 'unsure') {
            // the press never took: asked again later (a try already counted)
            $p->forceFill(['status' => $p->attempts >= self::MAX_ATTEMPTS ? 'failed' : 'queued', 'requestedAt' => null, 'nextCheckAt' => null, 'relation' => $relation])->save();

            return 'No friend request to ' . ($p->name ?: 'them') . ' was found; ' . ($p->status === 'queued' ? 'it is tried again later.' : 'given up.');
        }
        $p->forceFill(['status' => 'declined', 'endedAt' => $now, 'nextCheckAt' => null, 'relation' => $relation,
            'skipReason' => 'They declined or deleted the friend request.'])->save();

        return ($p->name ?: 'They') . ' declined or deleted the friend request.';
    }

    private static function reportCancel(FbfSetting $s, FbfPerson $p, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        if (! $ok) {
            if ($code === 'profile_missing') {
                $p->forceFill(['status' => 'declined', 'endedAt' => $now, 'skipReason' => 'The profile is not available any more.'])->save();

                return 'The profile is not available any more.';
            }
            $p->forceFill(['checkedAt' => $now, 'lastError' => self::failText($code, $said, 'The request could not be cancelled')])->save();

            return $said !== '' ? $said : 'The friend request could not be cancelled; tried again tomorrow.';
        }
        $state = (string) ($result['state'] ?? 'cancelled');
        if ($state === 'friends') {
            $p->forceFill(['status' => 'accepted', 'acceptedAt' => $now, 'relation' => 'friends', 'checkedAt' => $now, 'nextCheckAt' => null])->save();

            return ($p->name ?: 'They') . ' had accepted the friend request.';
        }
        if ($state === 'cancelled') {
            $p->forceFill(['status' => 'cancelled', 'cancelledAt' => $now, 'relation' => 'none', 'nextCheckAt' => null,
                'skipReason' => 'No answer in time: the request was cancelled.'])->save();

            return 'Cancelled the friend request to ' . ($p->name ?: 'them') . '.';
        }
        $p->forceFill(['status' => 'declined', 'endedAt' => $now, 'checkedAt' => $now, 'nextCheckAt' => null, 'relation' => 'none',
            'skipReason' => 'The request was gone (declined or deleted).'])->save();

        return 'The friend request to ' . ($p->name ?: 'them') . ' was already gone.';
    }
}
