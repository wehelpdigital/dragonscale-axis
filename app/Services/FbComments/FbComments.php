<?php

namespace App\Services\FbComments;

use App\Models\FbcComment;
use App\Models\FbcInvite;
use App\Models\FbcLog;
use App\Models\FbcSetting;
use App\Models\FbfSetting;
use App\Models\StudioShareSetting;
use App\Services\Studio\StudioGroupShares;
use App\Services\Studio\StudioVoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook > Comments manager (2026-12-29). The user: "in this page -
 * https://www.facebook.com/professional_dashboard/engagement/comments_manager/ i want to have a
 * new module scraping it then AI automatically creates a taglish reply (based on me) and i can just
 * approve it or edit the writeup and approve to comment it (extension also comments it) and once
 * done, it will go to done tab. if i customize the comments ... AI should also put it in my
 * personal writeup db ... note that ai should read first the comment and post it is replying ...
 * ai will smartly decide when to comment it to avoid being flagged for automation."
 *
 * Through the Sharer extension (comments.js, 1.19.0), one step at a time in the extension's queue
 * (StudioGroupShares::pick, after the Marketplace manager):
 *   ca-<usersId>    fc_list    the Comments manager: the comments on the admin's posts (and its words, for the AI)
 *   cp-<commentId>  fc_thread  a comment's post: the post's words and the comments under it (one read per post)
 *   cr-<commentId>  fc_reply   the approved reply written under the comment (Reply, the words, Enter)
 *   iv-<usersId>    fi_invite  the professional dashboard's Invite people page (FbcInvites)
 *
 * A comment goes new → context (its post read) → drafting (FbcAi::draft, from `fb:comments`) → review
 * (To approve) → queued (approved) → replying → done. The day's pace (how many, how far apart, in
 * which spells of the day) is planned by the AI each morning from what the account did the days
 * before (FbcPace); a limit message from Facebook pauses everything for days.
 */
final class FbComments
{
    /** The extension that has comments.js. */
    public const MIN_AGENT = '1.19.0';

    public const MANAGER_URL = 'https://www.facebook.com/professional_dashboard/engagement/comments_manager/';

    /** A step handed out and not reported in this long is given back. */
    public const STEP_MINUTES = 12;

    /** Tries of a reply before it is "Could not reply"; of a post read before the AI writes from the comment alone. */
    public const REPLY_TRIES = 2;

    public const CONTEXT_TRIES = 3;

    /** Comments one read of the Comments manager sends on to the AI at most; older ones on the first read stay aside. */
    public const NEW_PER_READ = 40;

    public const FIRST_READ_DAYS = 7;

    /** Post reads (fc_thread) an hour at most, and the breath after any other step of the extension (seconds). */
    public const POST_READS_PER_HOUR = 12;

    public const BREATH = 90;

    /** Paused this many hours (at random in between) after Facebook's limit message. */
    public const PAUSE_HOURS = [48, 96];

    public const DEFAULTS = [
        // read the Comments manager and have the AI write the replies (they wait for your OK)
        'enabled' => false,
        // the hours anything is done (Manila); the day's plan picks spells inside them
        'dayStart' => 8,
        'dayEnd' => 22,
        // minutes between two reads of the Comments manager (about: each one at random ±40%)
        'readEvery' => 45,
        // replies: the most a day, the gap between two (minutes) and the most in an hour; the day's plan stays within them
        'repliesPerDay' => 30,
        'gapMin' => 4,
        'gapMax' => 15,
        'perHour' => 6,
        // what the AI should know when it answers: who you are, what you offer, what never to say
        'about' => '',
        // the AI plans the day's pace (else the rules do)
        'aiPace' => true,
        // Invite people (FbcInvites): on or off, the most a day, the most a visit, and friend requests there too
        'invites' => false,
        'invitesPerDay' => 25,
        'perVisit' => 5,
        'addFriends' => true,
        'friendsPerDay' => 5,
    ];

    private static ?bool $installed = null;

    public static function installed(): bool
    {
        if (self::$installed !== null) {
            return self::$installed;
        }
        try {
            return self::$installed = Schema::hasTable('fbc_settings') && Schema::hasTable('fbc_comments') && Schema::hasTable('fbc_invites') && Schema::hasTable('fbc_log');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Tests: forget what was looked up. */
    public static function forget(): void
    {
        self::$installed = null;
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    // ==================== settings ====================

    public static function row(int $uid): FbcSetting
    {
        return FbcSetting::firstOrCreate(['usersId' => $uid], ['values' => self::DEFAULTS, 'delete_status' => 'active']);
    }

    public static function settings(int $uid): array
    {
        $row = self::installed() ? FbcSetting::where('usersId', $uid)->first() : null;
        $v = array_merge(self::DEFAULTS, array_intersect_key((array) ($row->values ?? []), self::DEFAULTS));
        foreach (['enabled', 'aiPace', 'invites', 'addFriends'] as $k) {
            $v[$k] = (bool) $v[$k];
        }
        $v['dayStart'] = max(5, min(20, (int) $v['dayStart']));
        $v['dayEnd'] = max($v['dayStart'] + 3, min(24, (int) $v['dayEnd']));
        $v['readEvery'] = max(15, min(360, (int) $v['readEvery']));
        $v['repliesPerDay'] = max(1, min(FbcPace::HARD['replies'], (int) $v['repliesPerDay']));
        $v['gapMin'] = max(2, min(120, (int) $v['gapMin']));
        $v['gapMax'] = max($v['gapMin'] + 1, min(240, (int) $v['gapMax']));
        $v['perHour'] = max(1, min(FbcPace::HARD['perHour'], (int) $v['perHour']));
        $v['about'] = mb_substr(trim((string) $v['about']), 0, 2000);
        $v['invitesPerDay'] = max(1, min(FbcPace::HARD['invites'], (int) $v['invitesPerDay']));
        $v['perVisit'] = max(1, min(10, (int) $v['perVisit']));
        $v['friendsPerDay'] = max(0, min(FbcPace::HARD['friends'], (int) $v['friendsPerDay']));

        return $v;
    }

    public static function saveSettings(int $uid, array $values): array
    {
        $row = self::row($uid);
        $before = self::settings($uid);
        $row->values = array_merge((array) ($row->values ?? []), $before, array_intersect_key($values, self::DEFAULTS));
        $row->save();
        $after = self::settings($uid);
        // new numbers or hours: today's plan is made again within them
        foreach (['dayStart', 'dayEnd', 'repliesPerDay', 'gapMin', 'gapMax', 'perHour', 'invitesPerDay', 'perVisit', 'addFriends', 'friendsPerDay', 'aiPace', 'invites'] as $k) {
            if ($before[$k] !== $after[$k]) {
                $row->forceFill(['plan' => null, 'planDate' => null])->save();
                break;
            }
        }
        if (! $before['enabled'] && $after['enabled']) {
            $row->forceFill(['readAsked' => true])->save();
            self::log($uid, 'on', 'The Comments manager was switched on: Facebook\'s Comments manager is read at the extension\'s next step.');
        }

        return $after;
    }

    public static function inHours(array $c, Carbon $now): bool
    {
        $h = $now->copy()->timezone('Asia/Manila')->hour;

        return $h >= $c['dayStart'] && $h < $c['dayEnd'];
    }

    public static function nextOpen(array $c, Carbon $now): Carbon
    {
        $local = $now->copy()->timezone('Asia/Manila');
        if (self::inHours($c, $local)) {
            return $local;
        }
        $open = $local->copy()->startOfDay()->addHours($c['dayStart']);

        return $local->hour >= $c['dayEnd'] ? $open->addDay() : $open;
    }

    public static function log(int $uid, string $kind, string $message, ?int $commentId = null): void
    {
        try {
            FbcLog::create(['usersId' => $uid, 'kind' => mb_substr($kind, 0, 20), 'message' => mb_substr($message, 0, 500), 'commentId' => $commentId]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Replies waiting for your OK (the sidebar's number). */
    public static function toApproveCount(int $uid): int
    {
        if (! self::installed()) {
            return 0;
        }
        try {
            return (int) Cache::remember('fbc-to-approve:' . $uid, 60, fn () => FbcComment::active()->forUser($uid)->where('status', 'review')->count());
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function forgetCount(int $uid): void
    {
        Cache::forget('fbc-to-approve:' . $uid);
    }

    public static function agentCan(?StudioShareSetting $ss): bool
    {
        return $ss !== null && version_compare((string) ($ss->agentVersion ?: '0'), self::MIN_AGENT, '>=');
    }

    /**
     * Who the admin is on Facebook, so their own comments and replies are told apart: the address
     * and name the Friend finder read from their profile (friend_self), else the ones the Comments
     * manager learned. {key, name}, either may be null.
     */
    public static function me(int $uid): array
    {
        $key = null;
        $name = null;
        try {
            if (Schema::hasTable('fbf_settings')) {
                $fs = FbfSetting::where('usersId', $uid)->first();
                $key = $fs?->selfKey ?: null;
                $name = $fs?->selfName ?: null;
            }
        } catch (\Throwable $e) {
            // not known
        }
        $v = (array) (FbcSetting::where('usersId', $uid)->first()?->values ?? []);

        return ['key' => $key ?: ($v['meKey'] ?? null), 'name' => $name ?: ($v['meName'] ?? null)];
    }

    /** The admin's own comment (by their address or their exact name). */
    public static function isMe(array $me, ?string $key, ?string $name): bool
    {
        if ($me['key'] && $key && mb_strtolower((string) $me['key']) === mb_strtolower($key)) {
            return true;
        }

        return $me['name'] && $name && mb_strtolower(trim((string) $me['name'])) === mb_strtolower(trim($name));
    }

    // ==================== addresses ====================

    /** A Facebook address kept as it is, only https://www.facebook.com (null when it is not Facebook's). */
    public static function fbUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        $p = parse_url($url);
        if (! $p || ! preg_match('/(^|\.)facebook\.com$/i', (string) ($p['host'] ?? ''))) {
            return null;
        }

        return mb_substr('https://www.facebook.com' . ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''), 0, 600);
    }

    /**
     * Which post an address is of, the same for the post's own address and a comment's (its
     * comment_id dropped): story_fbid / fbid / v, else the path. Null for no address.
     */
    public static function postKeyOf(?string $url): ?string
    {
        $url = self::fbUrl($url);
        if ($url === null) {
            return null;
        }
        $p = parse_url($url);
        parse_str((string) ($p['query'] ?? ''), $q);
        foreach (['story_fbid', 'fbid', 'v'] as $k) {
            if (! empty($q[$k]) && is_string($q[$k])) {
                return substr(sha1($k . ':' . $q[$k]), 0, 20);
            }
        }
        $path = strtolower(rtrim((string) ($p['path'] ?? ''), '/'));
        if ($path === '' || $path === '/professional_dashboard/engagement/comments_manager') {
            return null;
        }

        return substr(sha1('path:' . $path), 0, 20);
    }

    /** About how many hours ago Facebook's short time says ("5m", "2 h", "3d", "1w", "Yesterday", "December 5"); null when it cannot tell. */
    public static function hoursAgo(?string $when, Carbon $now): ?float
    {
        $w = mb_strtolower(trim((string) $when));
        if ($w === '') {
            return null;
        }
        if (preg_match('/^(just now|now|ngayon lang|ngayon)$/u', $w)) {
            return 0.0;
        }
        if (preg_match('/^(yesterday|kahapon)/u', $w)) {
            return 24.0;
        }
        if (preg_match('/^(\d+)\s*(s|sec|secs|second|seconds|segundo)\b/u', $w, $m)) {
            return 0.0;
        }
        if (preg_match('/^(\d+)\s*(m|min|mins|minute|minutes|minuto)\b/u', $w, $m)) {
            return (int) $m[1] / 60;
        }
        if (preg_match('/^(\d+)\s*(h|hr|hrs|hour|hours|oras)\b/u', $w, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/^(\d+)\s*(d|day|days|araw)\b/u', $w, $m)) {
            return (int) $m[1] * 24.0;
        }
        if (preg_match('/^(\d+)\s*(w|wk|wks|week|weeks|linggo)\b/u', $w, $m)) {
            return (int) $m[1] * 168.0;
        }
        if (preg_match('/^(\d+)\s*(y|yr|yrs|year|years|taon)\b/u', $w, $m)) {
            return (int) $m[1] * 8760.0;
        }
        if (preg_match('/^(a|an|one|isang)\s+(minute|hour|day|week|year)/u', $w, $m)) {
            return ['minute' => 0.02, 'hour' => 1.0, 'day' => 24.0, 'week' => 168.0, 'year' => 8760.0][$m[2]];
        }
        try {
            $clean = (string) preg_replace('/\s+at\s+.*$/u', '', $w);
            $d = Carbon::parse($clean, 'Asia/Manila');
            if ($d->gt($now)) {
                $d->subYear();
            }

            return max(0.0, $now->diffInMinutes($d, true) / 60);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ==================== the extension's steps ====================

    public static function ownsTaskId(string $id): bool
    {
        return (bool) preg_match('/^(ca|cp|cr|iv)-\d{1,18}$/', $id);
    }

    /** Something for the extension: the manager or the invites are on, a reply waits, or a read was asked for. */
    public static function hasWork(StudioShareSetting $ss): bool
    {
        if (! self::installed()) {
            return false;
        }
        try {
            $uid = (int) $ss->usersId;
            $c = self::settings($uid);
            $row = FbcSetting::where('usersId', $uid)->first();

            return $c['enabled'] || $c['invites'] || ($row && $row->readAsked)
                || FbcComment::active()->forUser($uid)->whereIn('status', ['queued', 'replying', 'context'])->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Steps handed out and never reported: given back. */
    public static function expireStale(int $uid, Carbon $now): void
    {
        $old = $now->copy()->subMinutes(self::STEP_MINUTES);
        foreach (FbcComment::active()->forUser($uid)->where('status', 'replying')->where('stepAt', '<', $old)->get() as $c) {
            // it may have gone: never written twice, the admin looks
            $c->forceFill(['status' => 'unsure', 'stepAt' => null, 'lastError' => 'The extension started writing the reply and never said how it went. Look under the comment on Facebook: if your reply is there, press "It is there"; if not, "Try again".'])->save();
            self::forgetCount($uid);
        }
        FbcComment::active()->forUser($uid)->whereNotNull('contextStepAt')->where('contextStepAt', '<', $old)->update(['contextStepAt' => null]);
        $row = FbcSetting::where('usersId', $uid)->first();
        if ($row && $row->readStepAt && $row->readStepAt->lt($old)) {
            $row->forceFill(['readStepAt' => null, 'nextReadAt' => $now->copy()->addMinutes(random_int(5, 15))])->save();
        }
        if ($row && $row->inviteStepAt && $row->inviteStepAt->lt($old)) {
            $row->forceFill(['inviteStepAt' => null, 'nextInviteAt' => $now->copy()->addMinutes(random_int(30, 90))])->save();
        }
    }

    /** A step of these is going (handed out, not reported, not stale). */
    public static function going(int $uid, Carbon $now): bool
    {
        $since = $now->copy()->subMinutes(self::STEP_MINUTES);
        $row = FbcSetting::where('usersId', $uid)->first();

        return FbcComment::active()->forUser($uid)->where('status', 'replying')->where('stepAt', '>=', $since)->exists()
            || FbcComment::active()->forUser($uid)->whereNotNull('contextStepAt')->where('contextStepAt', '>=', $since)->exists()
            || ($row && $row->readStepAt && $row->readStepAt->gte($since))
            || ($row && $row->inviteStepAt && $row->inviteStepAt->gte($since));
    }

    private static function none(): array
    {
        return ['task' => null, 'wait' => 900, 'message' => null];
    }

    public static function held(int $seconds, string $message): array
    {
        return ['task' => null, 'wait' => max(60, min(900, $seconds)), 'message' => $message, 'held' => true];
    }

    /**
     * The next step: {task, wait, message, held?}. Order: a reply that may go now > a post to read
     * for a comment > the Comments manager when its time came (or it was asked for) > a visit to
     * Invite people. Replies and invites keep the day's plan (FbcPace); reads keep the hours.
     */
    public static function nextTask(StudioShareSetting $ss, Carbon $now): array
    {
        if (! self::hasWork($ss)) {
            return self::none();
        }
        if (! self::agentCan($ss)) {
            return self::held(900, 'Download the extension again (Studio > Settings) and reload it: version ' . self::MIN_AGENT . ' is needed for the Comments manager and Invite people.');
        }
        $uid = (int) $ss->usersId;
        $c = self::settings($uid);
        $row = self::row($uid);
        if ($row->pausedUntil && $row->pausedUntil->gt($now)) {
            return self::held((int) $now->diffInSeconds($row->pausedUntil), 'The Comments manager and Invite people are paused until ' . $row->pausedUntil->copy()->timezone('Asia/Manila')->format('M j, g:i A')
                . ($row->pauseReason ? ': ' . $row->pauseReason : '.'));
        }
        self::expireStale($uid, $now);
        if (self::going($uid, $now)) {
            return ['task' => null, 'wait' => 60, 'message' => 'A Comments manager step is still going.'];
        }
        $asked = (bool) $row->readAsked;
        if (! self::inHours($c, $now) && ! $asked) {
            $open = self::nextOpen($c, $now);

            return self::held((int) $now->diffInSeconds($open), 'The Comments manager and Invite people work ' . $c['dayStart'] . ':00–' . $c['dayEnd'] . ':00 (Manila).');
        }
        // a breath after any other step of the extension, like a person going from one thing to the next
        $last = (int) Cache::get(StudioGroupShares::key($ss, 'last'), 0);
        if ($last && $last > $now->getTimestamp() - self::BREATH) {
            return ['task' => null, 'wait' => 60, 'message' => 'Next Comments manager step in a minute or two.'];
        }

        $plan = FbcPace::today($row, $c, $now);
        $waits = [];
        foreach (self::inHours($c, $now) ? ['replyTask', 'contextTask', 'readTask', 'inviteTask'] : ['readTask'] as $step) {
            $r = $step === 'inviteTask' ? FbcInvites::task($uid, $c, $row, $plan, $now) : self::$step($uid, $c, $row, $plan, $now);
            if ($r['task']) {
                return $r;
            }
            if ($r['message'] !== null) {
                $waits[] = $r;
            }
        }
        $best = null;
        foreach ($waits as $w) {
            if ($best === null || $w['wait'] < $best['wait']) {
                $best = $w;
            }
        }

        return $best ?? self::none();
    }

    /** The oldest approved reply, when the day's plan lets one go now. */
    private static function replyTask(int $uid, array $c, FbcSetting $row, array $plan, Carbon $now): array
    {
        $next = FbcComment::active()->forUser($uid)->where('status', 'queued')->orderBy('approvedAt')->orderBy('id')->first();
        if (! $next) {
            return self::none();
        }
        $when = FbcPace::replyAt($row, $c, $plan, $now);
        if ($when === null) {
            return self::held(900, 'Today\'s ' . (int) $plan['replies'] . ' replies are done (the day\'s plan); the approved ones go tomorrow.');
        }
        if ($when->gt($now)) {
            return self::held((int) $now->diffInSeconds($when), 'Next reply around ' . $when->format('g:i A') . ' (the day\'s pace).');
        }
        $next->forceFill(['status' => 'replying', 'stepAt' => $now, 'tries' => min(255, $next->tries + 1), 'lastError' => null])->save();
        // under the comment on its post; from the Comments manager itself when it has no address or was not found there
        $own = $next->commentUrl ?: $next->postUrl;
        $manager = $next->replyVia === 'manager' || ! $own;

        return ['task' => [
            'id' => 'cr-' . $next->id,
            'type' => 'fc_reply',
            'url' => $manager ? self::MANAGER_URL : $own,
            'via' => $manager ? 'manager' : 'post',
            'me' => self::me($uid),
            'commentId' => $next->fbCommentId,
            'name' => (string) $next->authorName,
            'authorKey' => $next->authorKey,
            'words' => mb_substr((string) $next->text, 0, 500),
            'reply' => (string) $next->reply,
            'again' => $next->tries > 1,
        ], 'wait' => 60, 'message' => 'Replying to ' . ($next->authorName ?: 'a comment') . '.'];
    }

    /** A comment whose post is not read yet: its post is read once (with the comments under it), for every comment on it. */
    private static function contextTask(int $uid, array $c, FbcSetting $row, array $plan, Carbon $now): array
    {
        $next = FbcComment::active()->forUser($uid)->where('status', 'context')->whereNull('contextStepAt')
            ->where('contextTries', '<', self::CONTEXT_TRIES)->orderBy('id')->first();
        if (! $next) {
            return self::none();
        }
        $hour = (int) Cache::get('fbc-post-reads:' . $uid . ':' . $now->format('YmdH'), 0);
        if ($hour >= self::POST_READS_PER_HOUR) {
            return self::held(60 * (60 - (int) $now->minute) + 60, 'This hour\'s ' . self::POST_READS_PER_HOUR . ' post reads are done; more next hour.');
        }
        Cache::put('fbc-post-reads:' . $uid . ':' . $now->format('YmdH'), $hour + 1, $now->copy()->addHours(2));
        $next->forceFill(['contextStepAt' => $now, 'contextTries' => min(255, $next->contextTries + 1)])->save();

        return ['task' => [
            'id' => 'cp-' . $next->id,
            'type' => 'fc_thread',
            'url' => $next->commentUrl ?: $next->postUrl,
            'me' => self::me($uid),
            'commentId' => $next->fbCommentId,
            'name' => (string) $next->authorName,
            'words' => mb_substr((string) $next->text, 0, 500),
        ], 'wait' => 60, 'message' => 'Reading the post ' . ($next->authorName ?: 'someone') . ' commented on.'];
    }

    /** The Comments manager, when its time came or a read was asked for (outside the hours too). */
    private static function readTask(int $uid, array $c, FbcSetting $row, array $plan, Carbon $now): array
    {
        $asked = (bool) $row->readAsked;
        if (! $c['enabled'] && ! $asked) {
            return self::none();
        }
        if (! $asked && $row->nextReadAt && $row->nextReadAt->gt($now)) {
            return ['task' => null, 'wait' => max(60, min(900, (int) $now->diffInSeconds($row->nextReadAt))), 'message' => 'Next look at the Comments manager around ' . $row->nextReadAt->copy()->timezone('Asia/Manila')->format('g:i A') . '.'];
        }
        $row->forceFill(['readStepAt' => $now])->save();

        return ['task' => [
            'id' => 'ca-' . $uid,
            'type' => 'fc_list',
            'url' => self::MANAGER_URL,
            'max' => 60,
            'me' => self::me($uid),
            'first' => $row->lastReadAt === null,
        ], 'wait' => 60, 'message' => 'Reading the Comments manager.'];
    }

    // ==================== how a step went ====================

    /** How a step went; the message to show, or null when DS AXIS no longer has it. */
    public static function report(StudioShareSetting $ss, string $id, bool $ok, string $code, string $said, array $result): ?string
    {
        if (! self::installed() || ! preg_match('/^(ca|cp|cr|iv)-(\d+)$/', $id, $m)) {
            return null;
        }
        $uid = (int) $ss->usersId;
        $now = self::now();
        $row = self::row($uid);
        if (in_array($code, ['fb_limit', 'challenge'], true)) {
            self::pause($row, $now, $said, $code);
        }
        if ($m[1] === 'iv') {
            return (int) $m[2] === $uid ? FbcInvites::report($row, $ok, $code, $said, $result, $now) : null;
        }
        if ($m[1] === 'ca') {
            if ((int) $m[2] !== $uid) {
                return null;
            }

            return self::reportList($row, $ok, $code, $said, $result, $now);
        }
        $comment = FbcComment::active()->forUser($uid)->find((int) $m[2]);
        if (! $comment) {
            return null;
        }
        self::forgetCount($uid);

        return $m[1] === 'cp' ? self::reportThread($comment, $ok, $code, $said, $result, $now) : self::reportReply($row, $comment, $ok, $code, $said, $result, $now);
    }

    /** Facebook's limit message (or a security check): nothing for two to four days. */
    public static function pause(FbcSetting $row, Carbon $now, string $said, string $code = 'fb_limit'): void
    {
        $until = $now->copy()->addHours(random_int(self::PAUSE_HOURS[0], self::PAUSE_HOURS[1]));
        $what = $code === 'challenge' ? 'a security check' : (trim($said) !== '' ? '"' . mb_substr(trim($said), 0, 200) . '"' : 'a limit');
        $row->forceFill(['pausedUntil' => $until, 'plan' => null, 'planDate' => null,
            'pauseReason' => 'Facebook showed ' . $what . ' on ' . $now->format('M j, g:i A') . '. Nothing is done until then.'])->save();
        self::log((int) $row->usersId, 'limit', 'Facebook showed ' . $what . '. Paused until ' . $until->format('M j, g:i A') . '.');
    }

    private static function reportList(FbcSetting $row, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $uid = (int) $row->usersId;
        $c = self::settings($uid);
        $every = $c['readEvery'];
        $row->forceFill(['readStepAt' => null, 'readAsked' => false,
            'nextReadAt' => $now->copy()->addMinutes(max(10, (int) round($every * (random_int(60, 140) / 100))))->addSeconds(random_int(0, 59))])->save();
        if (! $ok) {
            $note = $said !== '' ? $said : 'The Comments manager could not be read' . ($code !== '' ? ' (' . $code . ')' : '') . '.';
            $row->forceFill(['lastReadNote' => mb_substr($note, 0, 500)])->save();
            self::log($uid, 'error', 'Comments manager: ' . $note);

            return $note;
        }
        $first = $row->lastReadAt === null;
        $list = array_values(array_filter((array) ($result['comments'] ?? []), 'is_array'));
        $taken = self::takeComments($uid, $list, $now, $first);
        $words = trim(mb_substr((string) ($result['words'] ?? ''), 0, 40000));
        $v = (array) $row->values;
        // the page's words for the AI (fb:comments), when no comment could be picked out of them
        if ($list === [] && $words !== '') {
            $v['pageWords'] = $words;
            $v['pageWordsAt'] = $now->format('Y-m-d H:i:s');
            $v['pageWordsFirst'] = $first;
        } else {
            unset($v['pageWords'], $v['pageWordsAt'], $v['pageWordsFirst']);
        }
        $note = count($list) . ' comment' . (count($list) === 1 ? '' : 's') . ' read' . ($taken['new'] ? ', ' . $taken['new'] . ' new' : ', none new')
            . ($taken['aside'] ? ' (' . $taken['aside'] . ' older ones left aside)' : '') . ($list === [] && $words !== '' ? '; the AI reads the page\'s words' : '') . '.';
        $row->forceFill(['values' => $v, 'lastReadAt' => $now, 'lastReadNote' => $note])->save();
        if ($taken['new'] || $first) {
            self::log($uid, 'read', 'Comments manager: ' . $note);
        }

        return 'Comments manager: ' . $note;
    }

    /**
     * Comments read on the Comments manager (or by the AI from its words) kept: once each, the
     * admin's own left out; a new one waits for its post to be read, or for the AI when the post
     * is known already. On the first read, comments older than FIRST_READ_DAYS stay aside.
     * @return array{new: int, aside: int}
     */
    public static function takeComments(int $uid, array $list, Carbon $now, bool $first): array
    {
        $new = 0;
        $aside = 0;
        $me = self::me($uid);
        foreach (array_slice($list, 0, 200) as $r) {
            $one = fn ($k, $n) => mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', (string) ($r[$k] ?? ''))), 0, $n);
            if (! empty($r['mine']) || self::isMe($me, $one('key', 80) ?: null, $one('name', 190) ?: null)) {
                continue;
            }
            $text = trim(mb_substr((string) ($r['text'] ?? ''), 0, 3000));
            $name = $one('name', 190);
            $media = ! empty($r['media']);
            if ($name === '' || ($text === '' && ! $media)) {
                continue;
            }
            $fbId = preg_match('/^\d{3,30}(_\d{3,30})?$/', (string) ($r['id'] ?? '')) ? (string) $r['id'] : null;
            $commentUrl = self::fbUrl($r['link'] ?? null);
            $postUrl = self::fbUrl($r['postUrl'] ?? null) ?? $commentUrl;
            $postKey = self::postKeyOf($postUrl) ?? self::postKeyOf($commentUrl);
            $authorKey = $one('key', 80) ?: null;
            $key = $fbId ? 'c' . $fbId : 'h' . substr(sha1(mb_strtolower(($authorKey ?: $name) . '|' . preg_replace('/\s+/u', ' ', $text) . '|' . ($postKey ?? ''))), 0, 40);
            $have = FbcComment::where('usersId', $uid)->where('commentKey', $key)->first();
            if ($have) {
                $fill = array_filter(['whenText' => $one('when', 60) ?: null, 'commentUrl' => $have->commentUrl ?: $commentUrl, 'postUrl' => $have->postUrl ?: $postUrl,
                    'postKey' => $have->postKey ?: $postKey], fn ($x) => $x !== null);
                // (you answered it on Facebook meanwhile: it needs no reply here)
                if (! empty($r['answered']) && in_array($have->status, ['new', 'context', 'drafting', 'review'], true)) {
                    $fill['status'] = 'answered';
                    self::log($uid, 'answered', ($have->authorName ?: 'A comment') . ': you had answered it on Facebook.', (int) $have->id);
                }
                $have->forceFill($fill)->save();
                continue;
            }
            $hours = self::hoursAgo($r['when'] ?? null, $now);
            $old = $first && $hours !== null && $hours > self::FIRST_READ_DAYS * 24;
            $status = ! empty($r['answered']) ? 'answered' : ($old || $new >= self::NEW_PER_READ ? 'skipped' : 'context');
            $postText = trim(mb_substr((string) ($r['postText'] ?? ''), 0, 6000));
            // the post was read already for another comment on it: no need to open it again
            $known = $postKey ? FbcComment::active()->forUser($uid)->where('postKey', $postKey)->whereNotNull('contextAt')->orderByDesc('contextAt')->first() : null;
            if ($status === 'context' && ($known || (! $commentUrl && ! $postUrl))) {
                $status = 'drafting';
            }
            FbcComment::create([
                'usersId' => $uid, 'commentKey' => $key, 'fbCommentId' => $fbId, 'commentUrl' => $commentUrl, 'postUrl' => $postUrl, 'postKey' => $postKey,
                'postText' => $known?->postText ?? ($postText !== '' ? $postText : null), 'postAuthor' => $known?->postAuthor ?? ($one('postAuthor', 190) ?: null),
                'contextAt' => $known ? $now : null,
                'authorName' => $name, 'authorKey' => $authorKey, 'authorUrl' => self::fbUrl($r['url'] ?? null), 'text' => $text !== '' ? $text : null, 'hasMedia' => $media,
                'whenText' => $one('when', 60) ?: null, 'foundAt' => $now, 'status' => $status,
                'skippedAt' => $status === 'skipped' ? $now : null,
                'lastError' => $status === 'skipped' ? ($old ? 'From before the Comments manager started (older than ' . self::FIRST_READ_DAYS . ' days).' : 'More new comments than one read takes (' . self::NEW_PER_READ . ').') : null,
                'delete_status' => 'active',
            ]);
            if ($status === 'skipped') {
                $aside++;
            } elseif ($status !== 'answered') {
                $new++;
            }
        }
        self::forgetCount($uid);

        return ['new' => $new, 'aside' => $aside];
    }

    private static function reportThread(FbcComment $comment, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $uid = (int) $comment->usersId;
        $comment->forceFill(['contextStepAt' => null])->save();
        if (! $ok) {
            if (in_array($code, ['not_found', 'post_gone'], true) || $comment->contextTries >= self::CONTEXT_TRIES) {
                // the AI writes from the comment alone
                $comment->forceFill(['status' => 'drafting', 'lastError' => 'Its post could not be read (' . ($said !== '' ? mb_substr($said, 0, 200) : $code) . '); the AI answers from the comment alone.'])->save();
            }

            return $said !== '' ? $said : 'The post could not be read.';
        }
        $post = (array) ($result['post'] ?? []);
        $postText = trim(mb_substr((string) ($post['text'] ?? ''), 0, 6000));
        $author = mb_substr(trim((string) ($post['author'] ?? '')), 0, 190) ?: null;
        $thread = [];
        foreach (array_slice(array_values(array_filter((array) ($result['comments'] ?? []), 'is_array')), 0, 30) as $x) {
            $thread[] = ['name' => mb_substr(trim((string) ($x['name'] ?? '')), 0, 120), 'text' => mb_substr(trim((string) ($x['text'] ?? '')), 0, 600),
                'mine' => ! empty($x['mine']), 'reply' => ! empty($x['reply']), 'id' => preg_match('/^\d{3,30}$/', (string) ($x['id'] ?? '')) ? (string) $x['id'] : null];
        }
        $postUrl = self::fbUrl($post['url'] ?? null);
        $postKey = $comment->postKey ?: self::postKeyOf($postUrl);
        // the same post's other comments waiting for it get it too
        $same = $postKey ? FbcComment::active()->forUser($uid)->where('postKey', $postKey)->whereIn('status', ['context', 'drafting', 'review'])->get() : collect([$comment]);
        if (! $same->contains('id', $comment->id)) {
            $same->push($comment);
        }
        foreach ($same as $c) {
            $fill = ['postText' => $postText !== '' ? $postText : $c->postText, 'postAuthor' => $author ?? $c->postAuthor, 'thread' => $thread, 'contextAt' => $now,
                'postUrl' => $c->postUrl ?: $postUrl, 'postKey' => $c->postKey ?: $postKey];
            if ($c->status === 'context') {
                $fill['status'] = 'drafting';
            }
            $c->forceFill($fill)->save();
        }
        // the extension saw your reply under this comment already
        if (! empty($result['answered']) && in_array($comment->fresh()->status, ['drafting', 'review'], true)) {
            $comment->forceFill(['status' => 'answered'])->save();
            self::log($uid, 'answered', ($comment->authorName ?: 'A comment') . ': you had answered it on Facebook already.', (int) $comment->id);

            return 'You had answered ' . ($comment->authorName ?: 'this comment') . ' on Facebook already.';
        }

        return 'Read the post ' . ($comment->authorName ?: 'someone') . ' commented on' . ($postText !== '' ? '' : ' (its words did not show)') . '.';
    }

    private static function reportReply(FbcSetting $row, FbcComment $comment, bool $ok, string $code, string $said, array $result, Carbon $now): string
    {
        $uid = (int) $comment->usersId;
        $c = self::settings($uid);
        if ($ok) {
            $state = (string) ($result['state'] ?? 'replied');
            $comment->forceFill(['status' => 'done', 'stepAt' => null, 'repliedAt' => $now, 'lastError' => null,
                'replyUrl' => self::fbUrl($result['replyUrl'] ?? null)])->save();
            FbcPace::afterReply($row, $c, FbcPace::today($row, $c, $now), $now);
            $text = $state === 'already' ? 'Your reply to ' . ($comment->authorName ?: 'the comment') . ' was there already (from an earlier try).' : 'Replied to ' . ($comment->authorName ?: 'a comment') . '.';
            self::log($uid, 'replied', $text, (int) $comment->id);

            return $text;
        }
        $message = $said !== '' ? mb_substr($said, 0, 400) : 'The reply could not be written' . ($code !== '' ? ' (' . $code . ')' : '') . '.';
        // Send was pressed before it stopped (a limit after it, say): it may have gone, so never again by itself
        if ($code !== 'unsure' && ! empty($result['pressed'])) {
            $code = 'unsure';
            $message .= ' Send had been pressed: look under the comment on Facebook.';
        }
        if ($code === 'unsure') {
            $comment->forceFill(['status' => 'unsure', 'stepAt' => null, 'lastError' => $message])->save();
        } elseif (in_array($code, ['not_found', 'post_gone', 'no_reply_box'], true) && $comment->replyVia !== 'manager' && $comment->tries < self::REPLY_TRIES + 1) {
            // not found under its post: the next try is from the Comments manager itself
            $comment->forceFill(['status' => 'queued', 'stepAt' => null, 'replyVia' => 'manager', 'lastError' => $message . ' It is tried again from the Comments manager.'])->save();
            $row->forceFill(['nextReplyAt' => $now->copy()->addMinutes(random_int(6, 15))])->save();
        } elseif (in_array($code, ['not_found', 'post_gone', 'no_reply_box'], true) && $comment->tries >= self::REPLY_TRIES) {
            $comment->forceFill(['status' => 'failed', 'stepAt' => null, 'lastError' => $message])->save();
        } elseif (in_array($code, ['fb_limit', 'challenge', 'logged_out'], true) || $comment->tries < self::REPLY_TRIES) {
            // back in line: it goes once the pause (or the sign-in) is over
            $comment->forceFill(['status' => 'queued', 'stepAt' => null, 'lastError' => $message])->save();
            $row->forceFill(['nextReplyAt' => $now->copy()->addMinutes(random_int(10, 25))])->save();
        } else {
            $comment->forceFill(['status' => 'failed', 'stepAt' => null, 'lastError' => $message])->save();
        }
        self::log($uid, 'error', 'Reply to ' . ($comment->authorName ?: 'a comment') . ': ' . $message, (int) $comment->id);

        return $message;
    }

    // ==================== what the admin does ====================

    /**
     * Approve a reply (as it is, or with your own words): it waits for its time. Words that differ
     * from the AI's (or written with no AI words) are kept in Studio > My writing with the comment
     * they answer, so the AI learns how you answer people.
     */
    public static function approve(FbcComment $c, string $reply): array
    {
        $reply = StudioVoice::tidy($reply);
        if ($reply === '') {
            throw new \RuntimeException('Write the reply first.');
        }
        if (mb_strlen($reply) > 2000) {
            throw new \RuntimeException('A reply can be 2,000 letters at most.');
        }
        if (! in_array($c->status, ['new', 'context', 'review', 'drafting', 'failed', 'skipped', 'unsure'], true)) {
            throw new \RuntimeException(in_array($c->status, ['queued', 'replying'], true) ? 'It is approved already.' : 'It was replied to already.');
        }
        $edited = $c->draft === null || ! self::sameWords((string) $c->draft, $reply);
        $c->forceFill(['reply' => $reply, 'edited' => $edited, 'status' => 'queued', 'approvedAt' => self::now(), 'skippedAt' => null, 'lastError' => null,
            'tries' => $c->status === 'unsure' ? $c->tries : 0, 'replyVia' => $c->status === 'unsure' ? $c->replyVia : null])->save();
        $learned = $edited ? StudioVoice::addComment((int) $c->usersId, $reply, (int) $c->id, self::contextFor($c)) : false;
        self::forgetCount((int) $c->usersId);
        self::log((int) $c->usersId, 'approved', 'Reply to ' . ($c->authorName ?: 'a comment') . ' approved' . ($edited ? ' with your words' : '') . '.', (int) $c->id);

        return ['learned' => $learned, 'edited' => $edited];
    }

    /** What a reply answered, kept beside it in My writing: the post (shortened) and the comment. */
    public static function contextFor(FbcComment $c): string
    {
        $post = trim((string) $c->postText);

        return trim(($post !== '' ? 'Post: ' . mb_substr($post, 0, 600) . (mb_strlen($post) > 600 ? ' […]' : '') . "\n" : '')
            . 'Comment by ' . ($c->firstName() ?: 'someone') . ': ' . ($c->text ? mb_substr((string) $c->text, 0, 800) : '(a photo or sticker)'));
    }

    /** The same words, spaces and capitals left out. */
    public static function sameWords(string $a, string $b): bool
    {
        $n = fn ($s) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));

        return $n($a) === $n($b);
    }

    public static function skip(FbcComment $c): void
    {
        if (in_array($c->status, ['replying', 'done'], true)) {
            throw new \RuntimeException($c->status === 'done' ? 'It was replied to already.' : 'It is being written on Facebook now.');
        }
        $c->forceFill(['status' => 'skipped', 'skippedAt' => self::now(), 'stepAt' => null])->save();
        self::forgetCount((int) $c->usersId);
    }

    /** Back to To approve: an approved reply that has not gone yet, or a skipped one. */
    public static function back(FbcComment $c): void
    {
        if (! in_array($c->status, ['queued', 'skipped', 'failed', 'unsure'], true)) {
            throw new \RuntimeException($c->status === 'replying' ? 'It is being written on Facebook now.' : 'It cannot go back to To approve.');
        }
        $c->forceFill(['status' => $c->draft !== null || $c->reply !== null ? 'review' : 'drafting', 'draft' => $c->draft ?? $c->reply, 'approvedAt' => null, 'skippedAt' => null, 'stepAt' => null])->save();
        self::forgetCount((int) $c->usersId);
    }

    /** "It is there": a reply that may have gone, seen on Facebook. */
    public static function confirmDone(FbcComment $c): void
    {
        if (! in_array($c->status, ['unsure', 'failed'], true)) {
            throw new \RuntimeException('Only a reply that may have gone can be marked as there.');
        }
        $c->forceFill(['status' => 'done', 'repliedAt' => self::now(), 'stepAt' => null, 'lastError' => null])->save();
        self::forgetCount((int) $c->usersId);
    }

    /** Write again: the AI writes a new reply, with your note when given. */
    public static function rewrite(FbcComment $c, ?string $note): void
    {
        if (in_array($c->status, ['replying', 'done'], true)) {
            throw new \RuntimeException($c->status === 'done' ? 'It was replied to already.' : 'It is being written on Facebook now.');
        }
        $c->forceFill(['status' => 'drafting', 'aiNote' => trim((string) $note) !== '' ? mb_substr(trim((string) $note), 0, 400) : null, 'draftTries' => 0, 'lastError' => null,
            'approvedAt' => null, 'skippedAt' => null])->save();
        self::forgetCount((int) $c->usersId);
    }

    /** "Read the Comments manager now": at the extension's next step, outside the hours too. */
    public static function readNow(int $uid): void
    {
        self::row($uid)->forceFill(['readAsked' => true])->save();
    }

    // ==================== the AI's part (fb:comments) ====================

    /**
     * Every minute: the replies waiting for the AI written (a few at a time), the Comments manager's words
     * read by the AI when the extension could not pick a comment out of them, and today's pace planned.
     * @return array{drafted: int, read: int, planned: int}
     */
    public static function run(Carbon $now, int $max = 6): array
    {
        $out = ['drafted' => 0, 'read' => 0, 'planned' => 0];
        if (! self::installed()) {
            return $out;
        }
        foreach (FbcSetting::active()->get() as $row) {
            $uid = (int) $row->usersId;
            try {
                self::expireStale($uid, $now);
                $c = self::settings($uid);
                if (! empty($row->values['pageWords'])) {
                    $out['read'] += FbcAi::readPageFor($row, $now);
                }
                if (($c['enabled'] || $c['invites']) && FbcPace::planWithAi($row->fresh(), $c, $now)) {
                    $out['planned']++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
        foreach (FbcComment::active()->where('status', 'drafting')->where('draftTries', '<', 3)->orderBy('id')->limit($max)->get() as $comment) {
            try {
                if (FbcAi::draftFor($comment, $now)) {
                    $out['drafted']++;
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $out;
    }

    /** Numbers for the page. */
    public static function counts(int $uid): array
    {
        $by = FbcComment::active()->forUser($uid)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $tabs = [];
        foreach (FbcComment::TABS as $tab => $statuses) {
            $tabs[$tab] = array_sum(array_intersect_key($by, array_flip($statuses)));
        }

        return ['tabs' => $tabs, 'by' => $by];
    }

    /** Invites: today's and every time (for the page). */
    public static function inviteCounts(int $uid, Carbon $now): array
    {
        $start = $now->copy()->startOfDay();
        $q = fn () => FbcInvite::active()->forUser($uid)->where('state', 'done');

        return [
            'invitesToday' => $q()->where('kind', 'invite')->where('doneAt', '>=', $start)->count(),
            'friendsToday' => $q()->where('kind', 'friend')->where('doneAt', '>=', $start)->count(),
            'invites' => $q()->where('kind', 'invite')->count(),
            'friends' => $q()->where('kind', 'friend')->count(),
        ];
    }
}
