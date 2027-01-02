<?php

namespace App\Services\Studio;

use App\Models\StudioAccount;
use App\Models\StudioBrand;
use App\Models\StudioFbGroup;
use App\Models\StudioMedia;
use App\Models\StudioPost;
use App\Models\StudioPostTarget;
use App\Models\StudioShareSetting;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Scheduled Studio posts on the admin's own Facebook PROFILE and on REDDIT
 * (2026-12-09), posted by the "DS AXIS Facebook Sharer" Chrome extension in
 * the admin's signed-in Chrome: neither has a usable API (Meta removed profile
 * posting in 2018; Reddit's API needs Reddit's own approval).
 *
 *   ExtensionPlatform::publish()  the target becomes "processing" with
 *                                 processing = {via: extension, step: waiting}
 *   dueTask()      the extension's next step (StudioGroupShares::pick, right
 *                  after the "still going" checks): the oldest waiting target,
 *                  as profile_post (pp-<targetId>) or reddit_post (rp-<id>);
 *                  step "leased" until it reports, never two at once
 *   report()       posted (its link) → step done, and the publisher marks it
 *                  published at once; failures before anything was pressed →
 *                  waiting again (at most MAX_TRIES hand-outs); "unsure" (Post was
 *                  pressed, no clear answer) and refusals → failed, never posted
 *                  again on its own (the admin presses Retry, and the extension then
 *                  looks whether the post is already there before posting: lookFirst())
 *   expireStale()  a hand-out with no report after LEASE_MINUTES: waiting once more
 *                  (the extension first looks whether the post is already there),
 *                  then failed "unsure"
 *
 * The time is the admin's choice, so the sharing hours do not hold these back;
 * only GAP_MINUTES after the extension's last step. A target nobody posted within
 * WAIT_HOURS fails (StudioPublisher::checkTarget, overdueMessage()).
 *
 * Reddit bans brand accounts that spam: redditHold() refuses a post within the
 * account's gapDays (default 7) of another post to the same subreddit, or a third
 * Reddit post in one day for the company; checked when the post is scheduled (the
 * Scheduler) and again when it is due (publish, and before it is handed out).
 *
 * Since 2026-12-14 a post may have words only or several photos
 * (StudioPostTarget::mediaIdList()): on the profile a words-only post or several
 * photos in one post; on Reddit a text post, or a gallery (several pictures) that
 * falls back to the first picture alone when the gallery form cannot be used
 * (processing.single). Those new kinds go only to extension NEW_KINDS_AGENT
 * (1.6.0) or newer; one photo or one video still goes to MIN_AGENT. Since 2026-12-24 a profile
 * post may have photos and videos together (shape "mixed"): only MIXED_AGENT (1.17.0) takes it.
 *
 * Since 2026-12-15 every Reddit post goes on www.reddit.com's submit page
 * (REDDIT_AGENT, 1.7.0): Reddit closed old.reddit.com, where 1.4–1.6 posted (sign-in
 * only from about July 2026, then only for accounts that used it in the six months
 * before; others get "forbidden"). old.reddit's address still rides along as the
 * task's fallbackUrl, used by the extension only when the new page could not be used
 * and old.reddit still lets the account in.
 *
 * Since 2026-12-18 a post may be a link post (StudioPost::linkData(), no file): the task
 * carries `link` (the real address, StudioLinks::linkFor) — on the profile with textOnly,
 * the extension pasting the address at the bottom so Facebook draws its card; on Reddit kind
 * "link" on the submit page's "Link" tab. Those wait for LINK_AGENT (1.9.0).
 *
 * Since 2026-12-26 TIKTOK too (the user: "allow user to upload to tiktok as a separate platform"): a TikTok
 * account added "through the extension" on Studio > Settings (meta {via: extension, app: extension, username};
 * StudioPlatforms::forAccount() posts it with ExtensionPlatform, while a TikTok account signed in through
 * TikTok's API keeps its API, which needs an audited developer app to post publicly). The extension posts one
 * video on tiktok.com's TikTok Studio upload page (tiktok_post, tp-<targetId>; TIKTOK_AGENT, 1.18.0), with the
 * caption, who can watch it, comments / Duet / Stitch and the AI-made label. It cannot look for an earlier try's
 * video, so a Retry after "unsure" asks the admin to look first.
 *
 * Since 2027-01-02 FACEBOOK GROUPS too (Veterinary Dentistry's Group Poster, the owner: "using extension, have
 * an option to auto post or schedule a post to an FB group that is selected"): a company's destination "Facebook
 * group" (platform fbgroup, one account per group, its address in profileUrl) is posted in the group's own
 * "Write something..." box like a profile post (group_post, gp-<targetId>; GROUP_POST_AGENT, 1.22.0): words,
 * photos, a video or a link. The profile signed in to Facebook in Chrome must be a member; a group that holds
 * posts for its admins says so (result.pending: published, with a note). A lost try is never looked for in the
 * group (a post waiting for the admins does not show there), so the admin looks before Retry.
 *
 * State lives in studio_post_targets.processing (json), studio_accounts.meta and
 * the cache (the last step's time): no tables of its own.
 */
class StudioExtensionPosts
{
    /** The platforms it posts: every fbprofile and reddit account, and TikTok accounts added through it (2026-12-26; posts()). */
    public const PLATFORMS = ['fbprofile', 'reddit', 'tiktok', 'fbgroup'];

    /** The Facebook platforms (the same post box: the profile's "What's on your mind?", a group's "Write something..."). */
    public const FACEBOOK = ['fbprofile', 'fbgroup'];

    /**
     * The extension version that knows profile_post and reddit_post; 1.4.1
     * (2026-12-09) keeps a post's lines, blank lines and emoji in Facebook's
     * editor (1.4.0 ran the lines together); 1.5.0 (the same day) gets a video
     * through the reel editor Facebook opens for it (1.4 waited for the video
     * in the post box, then closed the tab). Older ones wait.
     */
    public const MIN_AGENT = '1.5.0';

    /**
     * 2026-12-14: the version that posts words only and several photos on the profile,
     * and Reddit galleries. Only those posts wait for it; older ones keep going.
     */
    public const NEW_KINDS_AGENT = '1.6.0';

    /**
     * 2026-12-15: the version that posts to Reddit on www.reddit.com. Reddit closed
     * old.reddit.com, where older versions posted ("forbidden"), so every Reddit post
     * waits for it; the profile's posts do not.
     */
    public const REDDIT_AGENT = '1.7.0';

    /**
     * 2026-12-17: the version that sees a video in Facebook's newer post box (/post/create
     * shows it as a still with "Edit video" / "Remove video"; 1.7.0 looked for a <video>,
     * waited 2 minutes and gave up). A video on the profile waits for it; the rest do not.
     * 2026-12-18: 1.9.1, which keeps its tab awake: Chrome loads no video in a tab that was never
     * on screen, so Facebook's video box never finished opening and each try failed.
     */
    public const PROFILE_VIDEO_AGENT = '1.9.1';

    /**
     * 2026-12-18: the version that posts a link post (the link's preview card, no file): on the
     * profile it puts the address at the bottom and waits for Facebook to draw the card; on
     * Reddit it is a link post (the "Link" tab). Only link posts wait for it.
     */
    public const LINK_AGENT = '1.9.0';

    /**
     * 2026-12-24 (the user: "allow combination of image and video when creating a post"): the
     * version that posts photos and videos together on the profile (all of them through the post
     * box's file input, then waits while the videos upload). Only those posts wait for it.
     */
    public const MIXED_AGENT = '1.17.0';

    /**
     * 2026-12-26: the version that posts a video on TikTok (tiktok.js, TikTok Studio's upload page).
     * Only TikTok posts wait for it.
     */
    public const TIKTOK_AGENT = '1.18.0';

    /** 2027-01-02: the version that posts in a Facebook group (group_post). Every group post waits for it. */
    public const GROUP_POST_AGENT = '1.22.0';

    /** TikTok's "who can watch" (the option privacy, the API's names) → the extension's words. */
    public const TIKTOK_WHO = ['PUBLIC_TO_EVERYONE' => 'everyone', 'MUTUAL_FOLLOW_FRIENDS' => 'friends', 'FOLLOWER_OF_CREATOR' => 'friends', 'SELF_ONLY' => 'self'];

    /** Most pictures the extension posts in one post (Facebook's post box, a Reddit gallery). */
    public const MAX_PHOTOS = ['fbprofile' => 10, 'reddit' => 20, 'fbgroup' => 10];

    /** A gallery that failed with one of these (nothing was pressed) goes as one picture next time. */
    public const GALLERY_FALLBACK = ['no_form', 'no_file_input', 'upload_not_shown', 'gallery_off'];

    /** How often the publisher looks at a waiting target itself (the extension's report settles it at once). */
    public const CHECK_SECONDS = 300;

    /** A hand-out with no report after this is "lost". */
    public const LEASE_MINUTES = 20;

    /** Hand-outs at most for failures before anything was pressed. */
    public const MAX_TRIES = 3;

    /** A post the extension has not posted this long after its time fails (Chrome may be closed). */
    public const WAIT_HOURS = 12;

    /** After the extension's last step (any kind), before a post goes. */
    public const GAP_MINUTES = 5;

    public const MAX_VIDEO_BYTES = 200 * 1024 * 1024;

    public const MAX_IMAGE_BYTES = 20 * 1024 * 1024;

    /** The video limit in use (tests make it small). */
    public static int $maxVideoBytes = self::MAX_VIDEO_BYTES;

    /** Reddit posts a day per company, and the default days between two posts to one subreddit. */
    public const REDDIT_DAILY_MAX = 2;

    public const REDDIT_GAP_DAYS = 7;

    public const TITLE_MAX = 300;

    public const NOTES_MAX = 500;

    public const FLAIR_MAX = 64;

    /** Failures where nothing was posted: handed out again later (at most MAX_TRIES in all). */
    public const SAFE_RETRY = ['logged_out', 'challenge', 'no_tab', 'page_not_loaded', 'no_composer', 'no_file_input', 'upload_not_shown',
        'timeout_before_post', 'extension_error', 'no_media', 'rate_limited', 'no_form'];

    /** The end of every "it may have gone out" message. */
    private const TWICE = 'so it does not go out twice.';

    /** How the extension says it could not look for an earlier try's post (facebook.js, reddit.js). */
    private const COULD_NOT_LOOK = 'An earlier try may have posted this';

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    // ------------------------------------------------------------------
    // The target's state (processing json)
    // ------------------------------------------------------------------

    /** A target posted by the extension and queued for it (its processing says so). */
    public static function isTarget(StudioPostTarget $t): bool
    {
        return in_array((string) $t->platform, self::PLATFORMS, true) && (((array) $t->processing)['via'] ?? null) === 'extension';
    }

    /**
     * A target the extension posts (queued or not): a Facebook profile or Reddit one, or a TikTok one whose
     * account was added through the extension (2026-12-26; a TikTok API account's targets are not).
     */
    public static function posts(StudioPostTarget $t): bool
    {
        $platform = (string) $t->platform;
        if (! in_array($platform, self::PLATFORMS, true)) {
            return false;
        }
        if ($platform !== 'tiktok' || self::isTarget($t)) {
            return true;
        }
        $a = $t->account;

        return $a && StudioPlatforms::viaExtensionAccount($a);
    }

    /**
     * What ExtensionPlatform::publish() leaves on a new target (the publisher adds "since").
     * $look (2026-12-18): a Retry of a post an earlier try may have posted: looked for first (task.again).
     */
    public static function queuedState(bool $look = false): array
    {
        return ['via' => 'extension', 'step' => 'waiting', 'queuedAt' => self::now()->format('Y-m-d H:i:s'), 'tries' => 0, 'lost' => 0]
            + ($look ? ['again' => true] : []);
    }

    /**
     * Whether a Retry of this failed target must first look if the post is already there (2026-12-18):
     * Post was pressed with no clear answer ("unsure"), or a hand-out never reported. Not when it has too
     * few words to look for, nor when the last try stopped because the extension could not look: the admin
     * was asked to look then, so their Retry posts it.
     */
    public static function lookFirst(StudioPostTarget $t): bool
    {
        if (! in_array((string) $t->platform, self::PLATFORMS, true) || ! self::canLook($t)) {
            return false;
        }
        $p = (array) $t->processing;
        $said = (string) $t->lastError . ' ' . (string) ($p['reason'] ?? '');
        if (str_contains($said, self::COULD_NOT_LOOK)) {
            return false;
        }

        return ($p['lastCode'] ?? '') === 'unsure' || (int) ($p['lost'] ?? 0) > 0 || ! empty($p['again']) || ! empty($p['lookFirst'])
            || ($p['step'] ?? '') === 'leased' || str_contains($said, self::TWICE);
    }

    /** Enough words for the extension to find the post by (facebook.js matchKeyOf: 8 letters in a row of words, links aside). */
    private static function canLook(StudioPostTarget $t): bool
    {
        if ($t->platform === 'tiktok' || $t->platform === 'fbgroup') {
            // 2026-12-26: the extension cannot find an earlier try's TikTok video; 2027-01-02: nor a group post
            // that waits for the group's admins (it is not in the group yet): the admin looks
            return false;
        }
        if ($t->platform !== 'fbprofile') {
            return true; // Reddit: looked for by its title in the account's own list
        }
        foreach (preg_split('#https?://\S+|www\.\S+#iu', $t->captionText()) ?: [] as $part) {
            if (mb_strlen(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $part))) >= 8) {
                return true;
            }
        }

        return false;
    }

    /** What the last try said (shown on the post while it waits), or null. */
    public static function note(StudioPostTarget $t): ?string
    {
        $note = trim((string) (((array) $t->processing)['note'] ?? ''));

        return $note !== '' ? $note : null;
    }

    /**
     * True when Studio stops waiting: WAIT_HOURS after its time and nobody is posting
     * it (waiting, or a hand-out that went quiet). A post being posted right now is left alone.
     */
    public static function overdue(StudioPostTarget $t, Carbon $now): bool
    {
        $p = (array) $t->processing;
        $since = self::time($p['since'] ?? ($p['queuedAt'] ?? null)) ?? ($t->updated_at ? $t->updated_at->copy()->timezone('Asia/Manila') : $now);
        if ($since->gt($now->copy()->subHours(self::WAIT_HOURS))) {
            return false;
        }
        $step = (string) ($p['step'] ?? 'waiting');
        if ($step === 'waiting') {
            return true;
        }
        if ($step === 'leased') {
            $leased = self::time($p['leasedAt'] ?? null);

            return ! $leased || $leased->lte($now->copy()->subMinutes(self::LEASE_MINUTES));
        }

        return false;
    }

    public static function overdueMessage(StudioPostTarget $t): string
    {
        $p = (array) $t->processing;
        if (($p['step'] ?? '') === 'leased') {
            return self::unsureReason($t, 'The extension started posting this but never said how it went.');
        }
        $a = $t->account;
        $fb = self::isFacebook($t);
        $tt = $t->platform === 'tiktok';
        $note = self::note($t);
        $signedIn = $fb ? 'Facebook' : ($tt ? 'TikTok' . ($a && self::username($a) !== '' ? ' as @' . self::username($a) : '')
            : 'Reddit' . ($a && self::username($a) !== '' ? ' as u/' . self::username($a) : ''));

        return 'The Chrome extension did not post this ' . self::onWhere($t)
            . ' within ' . self::WAIT_HOURS . ' hours of its time, so Studio stopped waiting.'
            . ($note ? ' (' . rtrim($note, '.') . '.)' : '')
            . ' Check that Chrome is open with the DS AXIS Facebook Sharer extension connected (its key from Studio > Settings, version '
            . self::agentFor($t) . ' or newer) and signed in to ' . $signedIn
            . ', then press Retry.';
    }

    // ------------------------------------------------------------------
    // Before it is queued (ExtensionPlatform::publish)
    // ------------------------------------------------------------------

    /**
     * Throws (plain words, what to do) when the post cannot go this way. $m is the first
     * file, null for words only; all of them are the target's files (2026-12-14).
     */
    public static function checkFits(StudioPostTarget $t, ?StudioMedia $m): void
    {
        $a = $t->account;
        if (! $a) {
            throw new RuntimeException('The account this was going to was removed. Add it again in Studio > Settings and add it to the post.');
        }
        $files = StudioPlatform::files($t, $m);
        if ($t->platform === 'tiktok') {
            // 2026-12-26: one video on TikTok Studio's upload page
            if (count($files) !== 1 || $files[0]->kind !== 'video') {
                throw new RuntimeException('TikTok takes one video a post. Edit the post and pick one video for TikTok (or post the videos as reels in parts), then press Retry.');
            }
            if (self::username($a) === '') {
                throw new RuntimeException('Add the TikTok username for this account in Studio > Settings (the account signed in to TikTok in your Chrome), then press Retry.');
            }
            self::checkSize($files[0], self::$maxVideoBytes, 'on TikTok');

            return;
        }
        if ($t->platform === 'fbgroup' && ! StudioFbGroup::cleanUrl((string) $a->profileUrl)) {
            throw new RuntimeException('The group "' . $a->name . '" has no Facebook group address. Add it again in Studio > Settings with its address (facebook.com/groups/...), then press Retry.');
        }
        if (count($files) > 1) {
            $max = self::MAX_PHOTOS[$t->platform] ?? 1;
            $video = false;
            foreach ($files as $f) {
                if ($f->kind !== 'image') {
                    $video = true;
                    // 2026-12-24: photos and videos together on the profile (Facebook's post box takes both); a Reddit gallery takes pictures only
                    if (! self::isFacebook($t)) {
                        throw new RuntimeException('A post with several files can only have photos on Reddit: a video goes out on its own. Edit the post and pick its photos for Reddit in step 4 (Finish for each).');
                    }
                }
            }
            if (count($files) > $max) {
                throw new RuntimeException('The Chrome extension posts at most ' . $max . ($video ? ' photos and videos' : ' photos') . ' in one post; this one has ' . count($files) . '. Take some off and press Retry.');
            }
        }
        if (self::isFacebook($t)) {
            if ($files === [] && trim($t->captionText()) === '' && ! $t->linkData()) {
                throw new RuntimeException('This post has no photo, no video and no words. Write the words (or add a photo) and press Retry.');
            }
            foreach ($files as $f) {
                if (! in_array($f->kind, ['image', 'video'], true)) {
                    throw new RuntimeException('Only photos or a video can be posted ' . self::onWhere($t) . '.');
                }
                self::checkSize($f, $f->kind === 'video' ? self::$maxVideoBytes : self::MAX_IMAGE_BYTES, self::onWhere($t));
            }

            return;
        }
        if ($t->platform !== 'reddit') {
            throw new RuntimeException('The Chrome extension cannot post to "' . $t->platform . '".');
        }
        if (self::username($a) === '') {
            throw new RuntimeException('Add the Reddit username for ' . self::where($a) . ' in Studio > Settings (the account signed in to Reddit in your Chrome), then press Retry.');
        }
        if (self::redditTitle($t) === '') {
            throw new RuntimeException('Reddit needs a title: give this post a Reddit title (or a caption whose first line can be the title), then press Retry.');
        }
        // words only (2026-12-14): a text post, whatever the subreddit is set to
        if (self::postAs($a) === 'image' && $files !== []) {
            foreach ($files as $f) {
                if ($f->kind !== 'image') {
                    throw new RuntimeException('Only a picture can be posted to ' . self::where($a) . ' (or set it to text posts in Studio > Settings).');
                }
                self::checkSize($f, self::MAX_IMAGE_BYTES, 'to Reddit');
            }
        }
    }

    /**
     * How the extension posts this target (2026-12-14): fbprofile words|one|photos|mixed
     * (mixed, 2026-12-24: photos and videos together);
     * reddit text|image|gallery (a gallery that already failed goes as one image);
     * link (2026-12-18) on either: a link post, no file.
     */
    public static function shape(StudioPostTarget $t): string
    {
        $ids = $t->mediaIdList();
        $n = count($ids);
        if ($t->platform === 'tiktok') {
            return 'video';
        }
        if ($n === 0 && $t->linkData()) {
            return 'link';
        }
        if (self::isFacebook($t)) {
            if ($n > 1) {
                return StudioMedia::query()->whereIn('id', $ids)->where('kind', 'video')->exists() ? 'mixed' : 'photos';
            }

            return $n === 0 ? 'words' : 'one';
        }
        $a = $t->account;
        if ($n === 0 || ! $a || self::postAs($a) !== 'image') {
            return 'text';
        }

        return $n > 1 && empty(((array) $t->processing)['single']) ? 'gallery' : 'image';
    }

    /**
     * The extension version this target needs: LINK_AGENT for a link post (2026-12-18),
     * REDDIT_AGENT for any other Reddit post (2026-12-15),
     * PROFILE_VIDEO_AGENT for a video on the profile (2026-12-17), NEW_KINDS_AGENT for words
     * only / several photos on the profile, MIXED_AGENT for photos and videos together on the
     * profile (2026-12-24), else MIN_AGENT.
     */
    public static function agentFor(StudioPostTarget $t): string
    {
        if ($t->platform === 'tiktok') {
            return self::TIKTOK_AGENT;
        }
        if ($t->platform === 'fbgroup') {
            return self::GROUP_POST_AGENT; // 2027-01-02: newer than every other kind's version
        }
        $shape = self::shape($t);
        // 2026-12-18: a link post, on the profile or on Reddit
        if ($shape === 'link') {
            return self::LINK_AGENT;
        }
        if ($t->platform === 'reddit') {
            return self::REDDIT_AGENT;
        }
        if ($shape === 'mixed') {
            return self::MIXED_AGENT;
        }
        if (self::profileVideo($t)) {
            return self::PROFILE_VIDEO_AGENT;
        }

        return in_array($shape, ['words', 'photos', 'gallery'], true) ? self::NEW_KINDS_AGENT : self::MIN_AGENT;
    }

    /** A profile post of one video. */
    private static function profileVideo(StudioPostTarget $t): bool
    {
        if ($t->platform !== 'fbprofile' || self::shape($t) !== 'one') {
            return false;
        }

        return StudioMedia::query()->whereKey($t->mediaIdList()[0])->value('kind') === 'video';
    }

    /** Why a target waits for a newer extension, for a message ("to post ... "). */
    private static function needWords(StudioPostTarget $t): string
    {
        if ($t->platform === 'tiktok') {
            return 'to post videos ' . self::onWhere($t);
        }
        if ($t->platform === 'fbgroup') {
            return 'to post in Facebook groups';
        }
        if ($t->platform === 'reddit' && self::shape($t) !== 'link') {
            return 'to post ' . self::onWhere($t) . ' (Reddit closed old.reddit.com, where older versions posted)';
        }

        return 'to post ' . self::shapeWords($t) . ' ' . self::onWhere($t);
    }

    private static function checkSize(StudioMedia $m, int $max, string $where): void
    {
        $size = $m->path ? StudioStorage::size((string) $m->path) : 0;
        if ($size <= 0) {
            throw new RuntimeException('The file of this post is missing from storage (or is empty). Export it again, pick the new file and press Retry.');
        }
        if ($size > $max) {
            $kind = $m->kind === 'video' ? 'video' : 'picture';
            throw new RuntimeException('This ' . $kind . ' is ' . self::mb($size) . '; the Chrome extension posts ' . $kind . 's of up to ' . self::mb($max) . ' ' . $where
                . ($m->kind === 'video'
                    ? '. Press Optimize video in the post (Scheduler) to post a smaller copy, or export a shorter or smaller one (720p) and press Retry.'
                    : '. Export a smaller one and press Retry.'));
        }
    }

    private static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576, $bytes < 10 * 1048576 ? 1 : 0) . ' MB';
    }

    // ------------------------------------------------------------------
    // Reddit's safeguards
    // ------------------------------------------------------------------

    /**
     * For the Scheduler: why a post to $a's subreddit at $at would be refused (within the
     * account's gapDays of another post to that subreddit, or the company's third Reddit post
     * that day), or null when it may go. Counts the admin's Reddit targets that are scheduled,
     * publishing, processing or published; $exceptPostId's own targets do not count (a post
     * edited and saved again).
     */
    public static function redditHold(StudioAccount $a, Carbon $at, ?int $exceptPostId = null): ?string
    {
        if ($a->platform !== 'reddit') {
            return null;
        }
        $at = $at->copy()->timezone('Asia/Manila');
        $times = [];
        foreach (self::redditTargets((int) $a->usersId, $exceptPostId) as $t) {
            $time = self::when($t);
            if ($time && $t->account) {
                $times[] = [$time, $t->account];
            }
        }

        return self::holdFrom($a, $at, $times, false);
    }

    /**
     * When the post is due (publish, and again before it is handed out): the same rule,
     * counting what went out or is going out ahead of it (published, being posted, or
     * waiting since before it). Scheduled posts later on do not count: this one was first.
     */
    public static function runHold(StudioPostTarget $t, Carbon $now): ?string
    {
        $a = $t->account;
        if (! $a || $t->platform !== 'reddit') {
            return null;
        }
        $mine = self::queueKey($t, $now);
        $times = [];
        foreach (self::redditTargets((int) $a->usersId, null, $t->id) as $o) {
            if (! $o->account) {
                continue;
            }
            if ($o->status === 'published') {
                $time = $o->publishedAt ? $o->publishedAt->copy()->timezone('Asia/Manila') : null;
            } elseif ($o->status === 'publishing') {
                $time = $now->copy();
            } elseif ($o->status === 'processing') {
                $step = (string) (((array) $o->processing)['step'] ?? 'waiting');
                // one waiting since after this one goes after it (and is checked then)
                if ($step === 'waiting' && strcmp(self::queueKey($o, $now), $mine) > 0) {
                    continue;
                }
                $time = $now->copy();
            } else {
                continue; // scheduled for later
            }
            if ($time) {
                $times[] = [$time, $o->account];
            }
        }

        return self::holdFrom($a, $now->copy(), $times, true);
    }

    /** @param list<array{0: Carbon, 1: StudioAccount}> $times */
    private static function holdFrom(StudioAccount $a, Carbon $at, array $times, bool $now): ?string
    {
        $sub = mb_strtolower((string) $a->externalId);
        $gap = self::gapDays($a);
        $gapSeconds = $gap * 86400;
        $here = [];
        $sameDay = 0;
        foreach ($times as [$time, $acc]) {
            $time = $time->copy()->timezone('Asia/Manila');
            if ($acc->platform === 'reddit' && mb_strtolower((string) $acc->externalId) === $sub) {
                $here[] = $time;
            }
            if ((int) $acc->brandId === (int) $a->brandId && $time->format('Y-m-d') === $at->format('Y-m-d')) {
                $sameDay++;
            }
        }
        $near = array_values(array_filter($here, fn (Carbon $t) => abs($t->getTimestamp() - $at->getTimestamp()) < $gapSeconds));
        if ($near) {
            usort($near, fn (Carbon $x, Carbon $y) => abs($x->getTimestamp() - $at->getTimestamp()) <=> abs($y->getTimestamp() - $at->getTimestamp()));
            $closest = $near[0];
            // the first time from $at on that is $gap days from every post there
            $next = $at->copy();
            for ($i = 0; $i < 50; $i++) {
                $hit = null;
                foreach ($here as $t) {
                    if (abs($t->getTimestamp() - $next->getTimestamp()) < $gapSeconds) {
                        $hit = ! $hit || $t->gt($hit) ? $t : $hit;
                    }
                }
                if (! $hit) {
                    break;
                }
                $next = $hit->copy()->addDays($gap);
            }
            $rule = 'Studio keeps ' . $gap . ' day' . ($gap === 1 ? '' : 's') . ' between posts to the same subreddit, so Reddit does not take the account for a spammer';

            return $now
                ? 'Not posted: ' . self::where($a) . ' had a post on ' . $closest->format('M j, g:i A') . ' (' . $rule . '). Schedule it again for ' . $next->format('M j, g:i A') . ' or later, or post it to another subreddit.'
                : self::where($a) . ' already has a Reddit post on ' . $closest->format('M j, g:i A') . '. ' . $rule . ': pick ' . $next->format('M j, g:i A') . ' or later, or another subreddit.';
        }
        if ($sameDay >= self::REDDIT_DAILY_MAX) {
            $brand = optional($a->brand)->name ?: 'This company';
            $rule = 'at most ' . self::REDDIT_DAILY_MAX . ' a day, so Reddit does not take the account for a spammer';

            return $now
                ? 'Not posted: ' . $brand . ' already had ' . $sameDay . ' Reddit posts today (' . $rule . '). Schedule it again for another day.'
                : $brand . ' already has ' . $sameDay . ' Reddit posts on ' . $at->format('M j') . ' (' . $rule . '). Pick another day.';
        }

        return null;
    }

    /** The admin's Reddit targets that count: scheduled, publishing, processing (not failed) or published, of live posts. */
    private static function redditTargets(int $uid, ?int $exceptPostId = null, ?int $exceptTargetId = null): Collection
    {
        return StudioPostTarget::active()->forUser($uid)->where('platform', 'reddit')
            ->whereIn('status', ['scheduled', 'publishing', 'processing', 'published'])
            ->when($exceptPostId, fn ($q) => $q->where('postId', '!=', $exceptPostId))
            ->when($exceptTargetId, fn ($q) => $q->where('id', '!=', $exceptTargetId))
            ->with(['account', 'post'])->limit(1000)->get()
            ->filter(fn (StudioPostTarget $t) => $t->post && $t->post->delete_status === 'active' && ! in_array($t->post->status, ['draft', 'canceled'], true)
                && ! ($t->status === 'processing' && (((array) $t->processing)['step'] ?? '') === 'failed'))
            ->values();
    }

    /** When a target went out, goes out or is due. */
    private static function when(StudioPostTarget $t): ?Carbon
    {
        if ($t->status === 'published') {
            $at = $t->publishedAt ?: $t->scheduledAt;
        } elseif ($t->status === 'processing') {
            $p = (array) $t->processing;
            $at = self::time($p['queuedAt'] ?? ($p['since'] ?? null)) ?? $t->scheduledAt;
        } else {
            $at = $t->scheduledAt ?: optional($t->post)->scheduledAt;
        }

        return $at ? $at->copy()->timezone('Asia/Manila') : null;
    }

    /** Queue order: when it started waiting, then its id. */
    private static function queueKey(StudioPostTarget $t, Carbon $now): string
    {
        $q = (string) (((array) $t->processing)['queuedAt'] ?? '');

        return ($q !== '' ? $q : $now->format('Y-m-d H:i:s')) . '#' . str_pad((string) $t->id, 12, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------
    // The extension's queue (StudioGroupShares::pick)
    // ------------------------------------------------------------------

    public static function agentCan(StudioShareSetting $s): bool
    {
        return version_compare((string) ($s->agentVersion ?: '0'), self::MIN_AGENT, '>=');
    }

    /** One of the admin's posts is with the extension right now (handed out, not reported, not lost). */
    public static function going(int $uid, Carbon $now): bool
    {
        foreach (self::rows($uid) as $t) {
            $p = (array) $t->processing;
            $leased = self::time($p['leasedAt'] ?? null);
            if (($p['step'] ?? '') === 'leased' && $leased && $leased->gt($now->copy()->subMinutes(self::LEASE_MINUTES))) {
                return true;
            }
        }

        return false;
    }

    /** Hand-outs with no report after LEASE_MINUTES: waiting once more (looked for first), then failed "unsure". */
    public static function expireStale(StudioShareSetting $s, ?Carbon $now = null): void
    {
        $now = $now ?: self::now();
        foreach (self::rows((int) $s->usersId) as $t) {
            $p = (array) $t->processing;
            $leased = self::time($p['leasedAt'] ?? null);
            if (($p['step'] ?? '') !== 'leased' || ($leased && $leased->gt($now->copy()->subMinutes(self::LEASE_MINUTES)))) {
                continue;
            }
            $new = self::change($t, function (array $p) use ($t, $leased) {
                if (($p['step'] ?? '') !== 'leased') {
                    return null;
                }
                // (2026-12-26: never a TikTok video: the extension cannot look whether the lost try posted it)
                if ((int) ($p['lost'] ?? 0) < 1 && self::canLook($t)) {
                    return array_merge($p, ['step' => 'waiting', 'lost' => 1, 'again' => true, 'leasedAt' => null,
                        'note' => 'The extension took this' . ($leased ? ' at ' . $leased->format('g:i A') : '') . ' but never said how it went (Chrome may have closed). '
                            . 'Next time it first looks whether the post is already there, then tries once more.']);
                }

                return array_merge($p, ['step' => 'failed', 'reason' => self::unsureReason($t, 'The extension took this post ' . ((int) ($p['lost'] ?? 0) < 1 ? '' : 'twice ') . 'and never said how it went.')]);
            });
            if ($new && $new['step'] === 'failed') {
                self::finish($t);
            }
        }
    }

    /**
     * The next scheduled post for the extension, as {task, wait, message, held}: the oldest
     * waiting one that may go. Not held by the sharing hours (its time is the admin's choice);
     * GAP_MINUTES after the extension's last step ('block': nothing else goes meanwhile).
     */
    public static function dueTask(StudioShareSetting $s, ?Carbon $now = null): array
    {
        $now = $now ?: self::now();
        $waiting = self::rows((int) $s->usersId)
            ->filter(fn ($t) => (((array) $t->processing)['step'] ?? 'waiting') === 'waiting')
            ->sortBy(fn ($t) => self::queueKey($t, $now))->values();
        if ($waiting->isEmpty()) {
            return StudioGroupShares::none();
        }
        if (! self::agentCan($s)) {
            $what = self::platformWords($waiting->pluck('platform')->unique()->all());
            $message = 'Download the extension again (Studio > Settings) and reload it: version ' . self::MIN_AGENT . ' is needed to post on ' . $what . '.';
            foreach ($waiting as $t) {
                $note = 'Waiting: the extension in your Chrome is ' . ($s->agentVersion ? 'version ' . $s->agentVersion : 'an older version') . '. ' . $message;
                if (self::note($t) !== $note) {
                    self::change($t, fn (array $p) => ($p['step'] ?? '') === 'waiting' ? array_merge($p, ['note' => $note]) : null);
                }
            }

            return ['task' => null, 'wait' => 900, 'held' => true, 'message' => $message];
        }

        $later = null;
        $laterTarget = null;
        $held = null;
        foreach ($waiting as $t) {
            $post = $t->post;
            if (! $post || $post->delete_status !== 'active' || $post->status === 'canceled') {
                self::cancelNow($t, 'The post was canceled before the extension posted it.');
                continue;
            }
            $account = $t->account;
            if (! $account || $account->delete_status !== 'active') {
                self::fail($t, 'The account this was going to was removed. Add it again in Studio > Settings, add it to the post and press Retry.');
                continue;
            }
            $p = (array) $t->processing;
            $notBefore = self::time($p['notBefore'] ?? null);
            if ($notBefore && $notBefore->gt($now)) {
                if (! $later || $notBefore->lt($later)) {
                    [$later, $laterTarget] = [$notBefore, $t];
                }
                continue;
            }
            // 2026-12-14: words only, several photos and galleries need the newer extension; the rest go on
            // (2026-12-15: every Reddit post needs REDDIT_AGENT)
            $need = self::agentFor($t);
            if (version_compare((string) ($s->agentVersion ?: '0'), $need, '<')) {
                $held = 'Download the extension again (Studio > Settings) and reload it: version ' . $need . ' is needed ' . self::needWords($t) . '.';
                $note = 'Waiting: the extension in your Chrome is version ' . $s->agentVersion . '. ' . $held;
                if (self::note($t) !== $note) {
                    self::change($t, fn (array $p) => ($p['step'] ?? '') === 'waiting' ? array_merge($p, ['note' => $note]) : null);
                }
                continue;
            }
            if ($t->platform === 'reddit') {
                $hold = self::runHold($t, $now);
                if ($hold !== null) {
                    self::fail($t, $hold);
                    continue;
                }
            }
            $last = (int) Cache::get(StudioGroupShares::key($s, 'last'), 0);
            if ($last && $last + self::GAP_MINUTES * 60 > $now->getTimestamp()) {
                $at = Carbon::createFromTimestamp($last + self::GAP_MINUTES * 60, 'Asia/Manila');

                return StudioGroupShares::waitUntil($at, $now, 'A scheduled post ' . self::onWhere($t) . ' goes after ' . $at->format('g:i A')
                    . ' (a few minutes after the extension\'s last step).', true) + ['block' => true];
            }
            try {
                $task = self::task($t, $account, $post);
            } catch (RuntimeException $e) {
                self::fail($t, $e->getMessage());
                continue;
            }
            $new = self::change($t, fn (array $p) => ($p['step'] ?? '') === 'waiting'
                ? array_merge($p, ['step' => 'leased', 'leasedAt' => $now->format('Y-m-d H:i:s'), 'tries' => (int) ($p['tries'] ?? 0) + 1, 'notBefore' => null])
                : null);
            if (! $new) {
                continue;
            }
            $task['again'] = ! empty($new['again']);

            return ['task' => $task, 'wait' => 60, 'message' => 'Posting ' . (optional($post->brand)->name ? $post->brand->name . '\'s' : 'a') . ' scheduled post ' . self::onWhere($t)];
        }
        if ($later) {
            return StudioGroupShares::waitUntil($later, $now, 'Next try of a scheduled post ' . self::onWhere($laterTarget) . ' at ' . $later->format('g:i A') . '.');
        }
        if ($held !== null) {
            return ['task' => null, 'wait' => 900, 'held' => true, 'message' => $held];
        }

        return StudioGroupShares::none();
    }

    /** "words only" / "several photos" / "a gallery of photos" / "a photo or video", for a message. */
    private static function shapeWords(StudioPostTarget $t): string
    {
        return match (self::shape($t)) {
            'link' => 'a link post',
            'words' => 'a post with words only',
            'photos' => 'several photos in one post',
            'mixed' => 'photos and videos together in one post',
            'gallery' => 'a gallery of photos',
            default => self::profileVideo($t) ? 'a video (Facebook\'s newer post box)' : 'this post',
        };
    }

    /**
     * The step the extension runs (profile_post / reddit_post). Since 2026-12-14 every task
     * carries `media` (each file's mediaUrl, mediaKind, mime, fileName, sizeBytes, in order;
     * [] = words only) and, for older extensions, the first file's fields at the top as before;
     * a profile post with no file says `textOnly`; a Reddit gallery is kind "gallery" on
     * www.reddit.com's submit page.
     */
    private static function task(StudioPostTarget $t, StudioAccount $a, StudioPost $post): array
    {
        $t->setRelation('post', $post);
        try {
            $files = StudioPlatform::files($t);
        } catch (RuntimeException $e) {
            throw new RuntimeException('A photo or video of this post is no longer in the library. Pick it again (or another one) and press Retry.');
        }
        $media = array_map(fn (StudioMedia $m) => self::fileOf($m), $files);
        // a link post (2026-12-18): the real address, which Facebook / Reddit draw the card from
        $link = $files === [] ? StudioLinks::linkFor($t) : null;
        if (self::isFacebook($t)) {
            $task = $t->platform === 'fbgroup'
                // 2027-01-02: the group's own "Write something..." box (group_post, extension 1.22.0)
                ? ['id' => 'gp-' . $t->id, 'type' => 'group_post', 'url' => (string) StudioFbGroup::cleanUrl((string) $a->profileUrl), 'groupName' => (string) $a->name,
                    'caption' => $t->captionText(), 'again' => false, 'media' => $media]
                : ['id' => 'pp-' . $t->id, 'type' => 'profile_post', 'url' => 'https://www.facebook.com/me', 'caption' => $t->captionText(), 'again' => false, 'media' => $media];
            if ($files === []) {
                return $task + ['textOnly' => true] + ($link ? ['link' => $link] : []);
            }

            // 2026-12-24: photos and videos together: the biggest a file may be is a video's (the extension caps each photo at its own)
            $video = (bool) array_filter($files, fn (StudioMedia $m) => $m->kind === 'video');

            return $task + ['maxBytes' => $video ? self::$maxVideoBytes : self::MAX_IMAGE_BYTES] + $media[0];
        }
        if ($t->platform === 'tiktok') {
            // 2026-12-26: TikTok Studio's upload page: the video, its words, who can watch, comments / Duet / Stitch
            if (count($media) !== 1 || $files[0]->kind !== 'video') {
                throw new RuntimeException('TikTok takes one video a post. Edit the post and pick one video for TikTok, then press Retry.');
            }

            return ['id' => 'tp-' . $t->id, 'type' => 'tiktok_post', 'url' => 'https://www.tiktok.com/tiktokstudio/upload?from=webapp',
                'username' => self::username($a), 'caption' => self::tiktokCaption($t),
                'who' => self::TIKTOK_WHO[(string) $t->option('privacy', '')] ?? 'everyone',
                'comments' => ! $t->option('disableComment', false), 'duet' => ! $t->option('disableDuet', false), 'stitch' => ! $t->option('disableStitch', false),
                'aiGenerated' => (bool) $t->option('aiGenerated', false),
                'again' => false, 'media' => $media, 'maxBytes' => self::$maxVideoBytes] + $media[0];
        }
        $sub = (string) $a->externalId;
        $shape = self::shape($t);
        $kind = $shape === 'link' && $link ? 'link' : ($shape === 'text' || $shape === 'link' ? 'text' : ($shape === 'gallery' ? 'gallery' : 'image'));
        $body = self::redditBody($t);
        // 2026-12-15: www.reddit.com's submit page, on its "Text" or "Images & Video" tab (Reddit closed
        // old.reddit.com, where 1.4–1.6 posted); the account's own profile (u_<name>) has its own submit page there
        $base = stripos($sub, 'u_') === 0
            ? 'https://www.reddit.com/user/' . rawurlencode(substr($sub, 2))
            : 'https://www.reddit.com/r/' . rawurlencode($sub);
        $url = $base . '/submit/?type=' . (['text' => 'TEXT', 'link' => 'LINK'][$kind] ?? 'IMAGE');
        $task = ['id' => 'rp-' . $t->id, 'type' => 'reddit_post', 'url' => $url,
            // old.reddit's form: only when the new page cannot be used and old.reddit still lets the account in (no galleries there;
            // its plain /submit is the link form)
            'fallbackUrl' => $kind === 'gallery' ? null : 'https://old.reddit.com/r/' . rawurlencode($sub) . '/submit' . ($kind === 'text' ? '?selftext=true' : ''),
            'subreddit' => $sub, 'username' => self::username($a), 'title' => self::redditTitle($t), 'body' => $body, 'kind' => $kind,
            'flair' => self::flair($a),
            // picture and link posts: the words in the post's own text box when the page shows one, else its first comment
            'bodyAsComment' => $kind !== 'text' && $body !== '',
            'again' => false];
        if ($kind === 'link') {
            return $task + ['media' => [], 'link' => $link];
        }
        if ($kind === 'text') {
            return $task + ['media' => []];
        }
        if ($kind === 'image') {
            $media = array_slice($media, 0, 1);
        }

        return $task + ['media' => $media] + $media[0] + ['maxBytes' => self::MAX_IMAGE_BYTES];
    }

    /** One file as the extension downloads it. */
    private static function fileOf(StudioMedia $m): array
    {
        return [
            // a signed address of this server: the extension's worker downloads it (it may reach this server; Facebook's page may not)
            'mediaUrl' => $m->publicUrl(6),
            'mediaKind' => $m->kind,
            'mime' => (string) ($m->mime ?: 'application/octet-stream'),
            'fileName' => (Str::slug(pathinfo((string) $m->name, PATHINFO_FILENAME)) ?: 'post') . '.' . $m->extension(),
            'sizeBytes' => StudioStorage::size((string) $m->path) ?: (int) $m->sizeBytes,
        ];
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    /** Task ids this class answers for. */
    public static function ownsTaskId(string $id): bool
    {
        return (bool) preg_match('/^(pp|rp|tp|gp)-\d{1,18}$/', $id);
    }

    /**
     * How a profile_post / reddit_post went: {ok, error: {code, message}, result:
     * {permalink, already, commentError, retryMinutes, steps}}. The message to show,
     * or null when DS AXIS no longer has it.
     */
    public static function report(StudioShareSetting $s, string $id, bool $ok, array $error, array $result): ?string
    {
        if (! preg_match('/^(pp|rp|tp|gp)-(\d+)$/', $id, $m)) {
            return null;
        }
        $t = StudioPostTarget::active()->forUser($s->usersId)->whereIn('platform', self::PLATFORMS)->find((int) $m[2]);
        if (! $t || $t->platform !== ['pp' => 'fbprofile', 'rp' => 'reddit', 'tp' => 'tiktok', 'gp' => 'fbgroup'][$m[1]]) {
            return null;
        }
        if ($t->status === 'published') {
            return 'It was already marked as posted.';
        }
        if (! self::isTarget($t)) {
            return null;
        }
        $code = mb_substr((string) ($error['code'] ?? ''), 0, 40);
        $said = trim(mb_substr((string) ($error['message'] ?? ''), 0, 400));
        // only Facebook steps say how Facebook is (Reddit's signed-out is not Facebook's)
        if (self::isFacebook($t)) {
            if (in_array($code, ['logged_out', 'challenge'], true)) {
                $s->forceFill(['agentState' => $code, 'agentMessage' => mb_substr($said, 0, 255)])->save();
            } elseif ($ok) {
                $s->forceFill(['agentState' => 'ok', 'agentMessage' => null])->save();
            }
        }

        return $ok ? self::reportOk($t, $result) : self::reportFail($t, $code, $said, $result);
    }

    private static function reportOk(StudioPostTarget $t, array $result): string
    {
        $now = self::now();
        $fb = self::isFacebook($t);
        $group = $t->platform === 'fbgroup';
        $tt = $t->platform === 'tiktok';
        $a = $t->account;
        $url = $fb ? StudioGroupShares::permalink($result['permalink'] ?? null)
            : ($tt ? self::tiktokPermalink($result['permalink'] ?? null) : self::redditPermalink($result['permalink'] ?? null));
        $notes = [];
        if (! empty($result['already'])) {
            $notes[] = 'It was already there from an earlier try, so it was not posted again.';
        }
        $pending = $group && ! empty($result['pending']);
        if ($pending) {
            $notes[] = 'The group holds new posts for its admins: it shows there once they approve it.';
        }
        if (! $url) {
            $url = $group ? ($a ? StudioFbGroup::cleanUrl((string) $a->profileUrl) : null)
                : ($fb ? 'https://www.facebook.com/me' : ($tt ? ($a ? self::tiktokProfile($a) : null) : ($a ? (string) ($a->profileUrl ?: 'https://www.reddit.com/r/' . $a->externalId . '/') : null)));
            if (! $pending) {
                $notes[] = $tt
                    ? 'TikTok is still processing the video, so its own link was not there yet: it links to your TikTok profile.'
                    : 'The extension could not read the post\'s own link, so it links to ' . ($group ? 'the group' : ($fb ? 'your profile' : ($a ? self::where($a) : 'Reddit'))) . '.';
            }
        }
        if (! empty($result['commentError'])) {
            $notes[] = 'The words could not be added as its first comment: ' . mb_substr((string) $result['commentError'], 0, 160);
        }
        if (! $fb && ! empty(((array) $t->processing)['single']) && count($t->mediaIdList()) > 1) {
            $notes[] = 'Reddit\'s gallery form could not be used, so only the first picture went out.';
        }
        $externalId = self::externalIdOf((string) $url, $t);
        $fields = ['step' => 'done', 'externalId' => $externalId, 'url' => $url, 'postedAt' => $now->format('Y-m-d H:i:s'), 'note' => $notes ? implode(' ', $notes) : null];

        if ($t->status === 'processing') {
            self::change($t, fn (array $p) => array_merge($p, $fields));
            self::finish($t);
        } elseif ($t->status === 'failed') {
            // it went out after Studio stopped waiting (the 12 hours, or a hand-out that went quiet): it is posted
            $t->forceFill(['status' => 'published', 'externalId' => mb_substr($externalId, 0, 190), 'externalUrl' => $url ? mb_substr($url, 0, 500) : null,
                'publishedAt' => $now, 'processing' => null, 'nextCheckAt' => null, 'lastError' => null])->save();
            optional(StudioPost::find($t->postId))->refreshStatus();
        }

        return ($group ? 'Posted ' . self::onWhere($t) . '.' : ($fb ? 'Posted on your Facebook profile.' : ($tt ? 'Posted ' . self::onWhere($t) . '.' : 'Posted to ' . ($a ? self::where($a) : 'Reddit') . '.')))
            . ($notes ? ' ' . implode(' ', $notes) : '');
    }

    private static function reportFail(StudioPostTarget $t, string $code, string $said, array $result): string
    {
        $now = self::now();
        $a = $t->account;
        $message = $said !== '' ? $said : 'The extension could not post it.';
        if ($t->status !== 'processing') {
            return $message; // already settled (failed or canceled)
        }
        $p = (array) $t->processing;
        $tries = max(1, (int) ($p['tries'] ?? 1));
        if ($t->platform === 'reddit' && in_array($code, self::GALLERY_FALLBACK, true) && self::shape($t) === 'gallery') {
            // 2026-12-14: Reddit's gallery form could not be used (nothing was pressed): next time the first picture alone
            $at = $now->copy()->addMinutes(random_int(5, 10));
            $new = self::change($t, fn (array $p) => ($p['step'] ?? '') === 'done' ? null : array_merge($p, ['step' => 'waiting', 'leasedAt' => null, 'single' => true,
                'notBefore' => $at->format('Y-m-d H:i:s'), 'lastCode' => $code,
                'note' => mb_substr('Reddit\'s gallery form could not be used (' . rtrim($message, '.') . '). Posting the first picture instead at ' . $at->format('g:i A') . '.', 0, 470)]));
            if ($new) {
                return $message . ' Posting the first picture instead at ' . $at->format('g:i A') . '.';
            }
        }
        // Reddit / TikTok signed out or another account: the admin switches accounts, then presses Retry
        $safe = in_array($code, self::SAFE_RETRY, true) && ! (in_array($t->platform, ['reddit', 'tiktok'], true) && $code === 'logged_out');
        if ($safe && $tries < self::MAX_TRIES) {
            $minutes = $code === 'rate_limited' && is_numeric($result['retryMinutes'] ?? null)
                ? max(1, min(60, (int) $result['retryMinutes'])) + 2
                : random_int(10, 20);
            $at = $now->copy()->addMinutes($minutes);
            self::change($t, fn (array $p) => ($p['step'] ?? '') === 'done' ? null : array_merge($p, ['step' => 'waiting', 'leasedAt' => null,
                'notBefore' => $at->format('Y-m-d H:i:s'), 'lastCode' => $code,
                'note' => mb_substr('Last try: ' . rtrim($message, '.') . '. Trying again at ' . $at->format('g:i A') . '.', 0, 470)]));

            return $message . ' Trying again at ' . $at->format('g:i A') . '.';
        }
        if ($code === 'unsure') {
            $reason = self::unsureReason($t, $message);
        } elseif ($code === 'wrong_account' || (in_array($t->platform, ['reddit', 'tiktok'], true) && $code === 'logged_out')) {
            $reason = $said !== '' ? $said : ($t->platform === 'tiktok'
                ? 'Chrome is not signed in to TikTok as @' . ($a ? self::username($a) : '?') . ': sign in to that account on tiktok.com, then press Retry.'
                : 'Chrome is not signed in to Reddit as u/' . ($a ? self::username($a) : '?') . ': sign in to that account on reddit.com, then press Retry.');
        } elseif ($safe) {
            // (the extension's own words may already say what to do and to press Retry: not said twice)
            $reason = stripos($message, 'retry') !== false
                ? 'Tried ' . $tries . ' times. ' . $message
                : rtrim($message, '.') . ' (tried ' . $tries . ' times). Press Retry once it is fixed.';
        } else {
            $reason = $message . (stripos($message, 'retry') === false ? ' Press Retry to try again.' : '');
        }
        $new = self::change($t, fn (array $p) => ($p['step'] ?? '') === 'done' ? null
            : array_merge($p, ['step' => 'failed', 'reason' => mb_substr($reason, 0, 470), 'lastCode' => $code, 'leasedAt' => null]));
        if ($new) {
            self::finish($t);
        }

        return $reason;
    }

    private static function unsureReason(StudioPostTarget $t, string $why): string
    {
        $a = $t->account;
        $where = $t->platform === 'fbprofile' ? 'your Facebook profile'
            : ($t->platform === 'fbgroup' ? 'the Facebook group' . ($a ? ' "' . $a->name . '"' : '') : ($t->platform === 'tiktok' ? 'your TikTok profile' . ($a && self::username($a) !== '' ? ' (@' . self::username($a) . ')' : '') : ($a ? self::where($a) : 'Reddit')));

        $why = rtrim($why, '. ') . '. ';

        return self::canLook($t) && ! str_contains($why, self::COULD_NOT_LOOK)
            ? $why . 'If you see it on ' . $where . ', press "It went out". If not, press Retry: it looks there first, ' . self::TWICE
            : $why . 'Look at ' . $where . ' before pressing Retry, ' . self::TWICE;
    }

    /** A Reddit post address the extension found (www.reddit.com/r/<sub>/comments/<id>/...), or null. */
    public static function redditPermalink($value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (strlen($value) > 500 || ! preg_match('#^https://(?:www\.|old\.|new\.)?reddit\.com/((?:r|u|user)/[A-Za-z0-9_-]{2,40})/comments/([a-z0-9]{3,12})(?:/([A-Za-z0-9_%-]{0,200}))?#i', $value, $m)) {
            return null;
        }

        return 'https://www.reddit.com/' . $m[1] . '/comments/' . strtolower($m[2]) . '/' . (isset($m[3]) && $m[3] !== '' ? $m[3] . '/' : '');
    }

    /** A TikTok video address (www.tiktok.com/@name/video/<id>), or null (2026-12-26). */
    public static function tiktokPermalink($value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (strlen($value) > 500 || ! preg_match('#^https://(?:www\.|m\.)?tiktok\.com/@([A-Za-z0-9._]{1,30})/video/(\d{6,25})#i', $value, $m)) {
            return null;
        }

        return 'https://www.tiktok.com/@' . $m[1] . '/video/' . $m[2];
    }

    /** The account's TikTok profile address. */
    public static function tiktokProfile(StudioAccount $a): string
    {
        $user = self::username($a);

        return $user !== '' ? 'https://www.tiktok.com/@' . $user : (string) ($a->profileUrl ?: 'https://www.tiktok.com/');
    }

    /** A TikTok video's words: the caption as written (TikTok makes its hashtags links), at most 2,200 characters. */
    public static function tiktokCaption(StudioPostTarget $t): string
    {
        return mb_substr(trim($t->writtenCaption()), 0, 2200);
    }

    /** The platform's id for the post: Reddit's "t3_<id>", Facebook's post id, TikTok's video id, else "ext-<targetId>" (public since 2026-12-31: StudioProfilePostReads). */
    public static function externalIdOf(string $url, StudioPostTarget $t): string
    {
        if ($t->platform === 'tiktok') {
            return preg_match('#tiktok\.com/@[^/]+/video/(\d+)#i', $url, $m) ? $m[1] : 'ext-' . $t->id;
        }
        if (preg_match('#/comments/([a-z0-9]+)#i', $url, $m)) {
            return 't3_' . strtolower($m[1]);
        }
        if (preg_match('#(pfbid0?[0-9A-Za-z]{12,})#', $url, $m) || preg_match('#(?:/posts/|/permalink/|/videos/|/reel/|story_fbid=|[?&]fbid=|[?&]v=|multi_permalinks=)(\d{6,})#', $url, $m)) {
            return $m[1];
        }

        return 'ext-' . $t->id;
    }

    // ------------------------------------------------------------------
    // For the Scheduler and Settings (the lead's screens)
    // ------------------------------------------------------------------

    /**
     * Adds (or updates) a brand's account posted by the extension:
     *   fbprofile  "My Facebook profile" (externalId "me"; one per company)
     *   reddit     a subreddit, or the Reddit account's own profile (externalId "u_<username>"):
     *              input subreddit ("r/x", "/r/x", "x", "u/name" or a reddit.com address), username
     *              ("u/name" or "name": the account signed in to Reddit in Chrome), postAs image|text,
     *              gapDays 1-60 (default 7), flair (optional), notes (≤ 500: the subreddit's rules,
     *              for the AI that writes Reddit posts)
     * Throws InvalidArgumentException with words for the admin on bad input.
     */
    public static function addAccount(StudioBrand $b, string $platform, array $input, int $userId): StudioAccount
    {
        if ($platform === 'fbgroup') {
            // 2027-01-02: a Facebook group the company posts in (its address; its name as you call it)
            $url = StudioFbGroup::cleanUrl((string) ($input['groupUrl'] ?? ''));
            if (! $url) {
                throw new InvalidArgumentException('Paste the group\'s address, like https://www.facebook.com/groups/yourgroup/ (open the group in Facebook and copy it from the address bar).');
            }
            $id = (string) StudioFbGroup::idFromUrl($url);
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($input['groupName'] ?? '')));
            if (mb_strlen($name) > 120) {
                throw new InvalidArgumentException('Keep the group\'s name under 120 characters.');
            }

            return StudioPlatforms::saveAccount($b, ['platform' => 'fbgroup', 'externalId' => 'g_' . mb_strtolower($id), 'name' => $name !== '' ? $name : 'Facebook group ' . $id,
                'profileUrl' => $url, 'meta' => ['via' => 'extension', 'groupId' => $id]], $userId);
        }
        if ($platform === 'fbprofile') {
            return StudioPlatforms::saveAccount($b, ['platform' => 'fbprofile', 'externalId' => 'me', 'name' => 'My Facebook profile',
                'profileUrl' => 'https://www.facebook.com/me', 'meta' => ['via' => 'extension']], $userId);
        }
        if ($platform === 'tiktok') {
            // 2026-12-26: a TikTok account posted by the extension (meta.app extension: ExtensionPlatform posts it, not TikTok's API)
            $user = self::cleanTiktok((string) ($input['username'] ?? ''));
            if ($user === '') {
                throw new InvalidArgumentException('Type the TikTok username that is signed in to TikTok in your Chrome (like @yourname).');
            }
            if (! preg_match('/^[A-Za-z0-9._]{2,24}$/', $user)) {
                throw new InvalidArgumentException('"' . mb_substr($user, 0, 40) . '" does not look like a TikTok username: 2 to 24 letters, digits, "_" or ".".');
            }

            return StudioPlatforms::saveAccount($b, ['platform' => 'tiktok', 'externalId' => 'ext_' . strtolower($user), 'name' => '@' . $user,
                'username' => $user, 'profileUrl' => 'https://www.tiktok.com/@' . $user,
                'meta' => ['via' => 'extension', 'app' => 'extension', 'username' => $user]], $userId);
        }
        if ($platform !== 'reddit') {
            throw new InvalidArgumentException('Only "My Facebook profile", Facebook groups, Reddit and TikTok are added here; the other platforms connect with their own sign-in.');
        }
        $user = self::cleanUsername((string) ($input['username'] ?? ''));
        if ($user === '') {
            throw new InvalidArgumentException('Type the Reddit username that is signed in to Reddit in your Chrome (like u/yourname).');
        }
        if (! preg_match('/^[A-Za-z0-9_-]{3,20}$/', $user)) {
            throw new InvalidArgumentException('"' . mb_substr($user, 0, 40) . '" does not look like a Reddit username: 3 to 20 letters, digits, "_" or "-".');
        }
        $sub = self::cleanSubreddit((string) ($input['subreddit'] ?? ''));
        if ($sub === '') {
            throw new InvalidArgumentException('Type the subreddit to post to (like r/PHFarming), or u/' . $user . ' for your own Reddit profile.');
        }
        if (stripos($sub, 'u_') === 0) {
            $owner = substr($sub, 2);
            if (strcasecmp($owner, $user) !== 0) {
                throw new InvalidArgumentException('You can only post on your own Reddit profile: u/' . mb_substr($owner, 0, 40) . ' is not u/' . $user . '.');
            }
            $sub = 'u_' . $user;
        } elseif (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_]{1,20}$/', $sub)) {
            throw new InvalidArgumentException('"' . mb_substr($sub, 0, 40) . '" does not look like a subreddit name: 2 to 21 letters, digits or "_", no spaces (like r/PHFarming).');
        }
        $postAs = trim((string) ($input['postAs'] ?? ''));
        $postAs = $postAs === '' ? 'image' : $postAs;
        if (! in_array($postAs, ['image', 'text'], true)) {
            throw new InvalidArgumentException('Post as: pick "picture" or "text".');
        }
        $gap = $input['gapDays'] ?? null;
        if ($gap === null || $gap === '') {
            $gap = self::REDDIT_GAP_DAYS;
        } elseif (! is_numeric($gap) || (int) $gap != $gap || (int) $gap < 1 || (int) $gap > 60) {
            throw new InvalidArgumentException('Days between posts to this subreddit: a whole number from 1 to 60.');
        }
        $flair = trim((string) ($input['flair'] ?? ''));
        if (mb_strlen($flair) > self::FLAIR_MAX) {
            throw new InvalidArgumentException('Keep the flair under ' . self::FLAIR_MAX . ' characters (its name as the subreddit shows it).');
        }
        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > self::NOTES_MAX) {
            throw new InvalidArgumentException('Keep the notes under ' . self::NOTES_MAX . ' characters (the subreddit\'s rules, in short).');
        }
        // the same subreddit again (any case) is the same account
        $existing = StudioAccount::active()->where('brandId', $b->id)->where('platform', 'reddit')->get()
            ->first(fn (StudioAccount $a) => strcasecmp((string) $a->externalId, $sub) === 0);
        if ($existing) {
            $sub = (string) $existing->externalId;
        }
        $profile = stripos($sub, 'u_') === 0;

        return StudioPlatforms::saveAccount($b, [
            'platform' => 'reddit',
            'externalId' => $sub,
            'name' => $profile ? 'u/' . $user : 'r/' . $sub,
            'username' => $user,
            'profileUrl' => $profile ? 'https://www.reddit.com/user/' . $user . '/' : 'https://www.reddit.com/r/' . $sub . '/',
            'meta' => ['via' => 'extension', 'username' => $user, 'postAs' => $postAs, 'gapDays' => (int) $gap,
                'flair' => $flair !== '' ? $flair : null, 'notes' => $notes !== '' ? $notes : null],
        ], $userId);
    }

    /**
     * For the Scheduler (and Settings): what stands in the way of the extension posting on
     * $platform for this admin, or null when it is ready (set up, version MIN_AGENT or newer,
     * checked in within the hour).
     */
    public static function extensionNote(int $userId, string $platform, ?StudioPostTarget $t = null): ?string
    {
        if (! in_array($platform, self::PLATFORMS, true) || ($t && ! self::posts($t))) {
            return null;
        }
        $what = ['fbprofile' => 'your Facebook profile', 'tiktok' => 'TikTok', 'fbgroup' => 'Facebook groups'][$platform] ?? 'Reddit';
        $s = StudioShareSetting::active()->forUser($userId)->first();
        if (! $s || ! $s->paired()) {
            return 'Posts to ' . $what . ' go out through the DS AXIS Facebook Sharer extension in your Chrome. Set it up first: Studio > Settings > '
                . 'Share to my Facebook profile (make a key, download the extension, load it in Chrome and connect it with the key).';
        }
        if (! $s->agentVersion) {
            return 'The DS AXIS Facebook Sharer extension has not connected yet: load it in Chrome and connect it with its key (Studio > Settings).';
        }
        if (! self::agentCan($s)) {
            return 'Download the extension again (Studio > Settings) and reload it in Chrome: version ' . self::MIN_AGENT . ' is needed to post on ' . $what
                . ' (yours is ' . $s->agentVersion . ').';
        }
        // 2026-12-15: Reddit closed old.reddit.com: every Reddit post needs REDDIT_AGENT
        if ($platform === 'reddit' && ! $t && version_compare((string) $s->agentVersion, self::REDDIT_AGENT, '<')) {
            return 'Download the extension again (Studio > Settings) and reload it in Chrome: version ' . self::REDDIT_AGENT . ' is needed to post to Reddit'
                . ' (Reddit closed old.reddit.com, where older versions posted; yours is ' . $s->agentVersion . ').';
        }
        // 2026-12-26: TikTok needs TIKTOK_AGENT
        if ($platform === 'tiktok' && ! $t && version_compare((string) $s->agentVersion, self::TIKTOK_AGENT, '<')) {
            return 'Download the extension again (Studio > Settings) and reload it in Chrome: version ' . self::TIKTOK_AGENT . ' is needed to post on TikTok'
                . ' (yours is ' . $s->agentVersion . ').';
        }
        // 2027-01-02: Facebook groups need GROUP_POST_AGENT
        if ($platform === 'fbgroup' && ! $t && version_compare((string) $s->agentVersion, self::GROUP_POST_AGENT, '<')) {
            return 'Download the extension again (Studio > Settings) and reload it in Chrome: version ' . self::GROUP_POST_AGENT . ' is needed to post in Facebook groups'
                . ' (yours is ' . $s->agentVersion . ').';
        }
        // 2026-12-14: $t (optional): a post with words only / several photos needs NEW_KINDS_AGENT (a Reddit post REDDIT_AGENT)
        if ($t && version_compare((string) $s->agentVersion, self::agentFor($t), '<')) {
            return 'Download the extension again (Studio > Settings) and reload it in Chrome: version ' . self::agentFor($t) . ' is needed '
                . self::needWords($t) . ' (yours is ' . $s->agentVersion . ').';
        }
        if (! $s->agentSeenAt || $s->agentSeenAt->lt(self::now()->subHour())) {
            return 'The extension has not checked in since ' . ($s->agentSeenAt ? $s->agentSeenAt->format('M j, g:i A') : 'it was set up')
                . ': keep Chrome open around the post\'s time, signed in to ' . (['fbprofile' => 'Facebook', 'fbgroup' => 'Facebook', 'tiktok' => 'TikTok'][$platform] ?? 'Reddit')
                . '. A post waits up to ' . self::WAIT_HOURS . ' hours for it, then fails.';
        }

        return null;
    }

    /**
     * A waiting post taken back (the Scheduler's cancel/delete): canceled, never handed out.
     * False when the extension is posting it right now (or it is not waiting for it).
     */
    public static function cancel(StudioPostTarget $t): bool
    {
        if ($t->status !== 'processing' || ! self::isTarget($t)) {
            return false;
        }
        $done = self::change($t, fn (array $p) => ($p['step'] ?? 'waiting') === 'waiting' ? array_merge($p, ['step' => 'canceled']) : null);
        if (! $done) {
            return false;
        }
        self::cancelNow($t, null);

        return true;
    }

    /**
     * "It went out" (the admin finished a post in Chrome after the extension left it open
     * for them, e.g. a Reddit captcha): published, with its link when given.
     */
    public static function markPosted(StudioPostTarget $t, ?string $url = null): string
    {
        if (! self::posts($t) || ! in_array($t->status, ['processing', 'failed'], true)) {
            throw new RuntimeException('Only a Facebook profile, Facebook group, Reddit or TikTok (through the extension) post that is waiting or failed can be marked as posted.');
        }
        if ($t->status === 'processing' && (((array) $t->processing)['step'] ?? '') === 'leased') {
            throw new RuntimeException('The extension is posting it right now. Wait a minute.');
        }
        $fb = self::isFacebook($t);
        $tt = $t->platform === 'tiktok';
        $link = $url !== null && trim($url) !== '' ? ($fb ? StudioGroupShares::permalink($url) : ($tt ? self::tiktokPermalink($url) : self::redditPermalink($url))) : null;
        if ($url !== null && trim($url) !== '' && ! $link) {
            throw new RuntimeException($fb ? 'That is not a Facebook post address.'
                : ($tt ? 'That is not a TikTok video address (tiktok.com/@name/video/...).' : 'That is not a Reddit post address (it has /comments/ in it).'));
        }
        $a = $t->account;
        $link = $link ?: ($t->platform === 'fbgroup' ? ($a ? StudioFbGroup::cleanUrl((string) $a->profileUrl) : null)
            : ($fb ? 'https://www.facebook.com/me' : ($a ? ($tt ? self::tiktokProfile($a) : (string) $a->profileUrl) : null)));
        $t->forceFill(['status' => 'published', 'externalId' => mb_substr(self::externalIdOf((string) $link, $t), 0, 190), 'externalUrl' => $link,
            'publishedAt' => self::now(), 'processing' => null, 'nextCheckAt' => null, 'lastError' => null])->save();
        optional(StudioPost::find($t->postId))->refreshStatus();

        return 'Marked as posted.';
    }

    // ------------------------------------------------------------------
    // Reddit's words
    // ------------------------------------------------------------------

    /** The target option "title", else the caption's first line; no hashtags, at most TITLE_MAX characters. */
    public static function redditTitle(StudioPostTarget $t): string
    {
        $own = self::noTags((string) $t->option('title', ''));
        if ($own !== '') {
            return self::cutTitle($own)[0];
        }
        $first = self::splitCaption($t->writtenCaption())[0];
        if ($first === '' && $t->mediaIdList() === [] && ($link = $t->linkData())) {
            // a link post with no words (2026-12-18): the link's own title
            return self::cutTitle(self::noTags((string) ($link['title'] ?? '')))[0];
        }

        return $first;
    }

    /**
     * The post's text (markdown): the caption without its first line when that became the title
     * (the whole caption when the title is its own), no hashtags, line breaks kept. The caption as
     * written: Reddit's spam filter removes posts with redirecting short links, so Studio's tracked
     * links are not used here.
     */
    public static function redditBody(StudioPostTarget $t): string
    {
        $caption = $t->writtenCaption();
        $text = self::noTags((string) $t->option('title', '')) !== '' ? $caption : self::splitCaption($caption)[1];

        return self::markdown($text);
    }

    /** [title, rest]: the first line with words in it (cut at TITLE_MAX, the whole line then starts the rest). */
    private static function splitCaption(string $caption): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $caption) ?: [];
        while ($lines && self::noTags($lines[0]) === '') {
            array_shift($lines);
        }
        if (! $lines) {
            return ['', ''];
        }
        $first = self::noTags(array_shift($lines));
        [$title, $cut] = self::cutTitle($first);
        $rest = implode("\n", $lines);

        return [$title, $cut ? $first . "\n" . $rest : $rest];
    }

    /** [title, was it cut]. */
    private static function cutTitle(string $text): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= self::TITLE_MAX) {
            return [$text, false];
        }
        $cut = mb_substr($text, 0, self::TITLE_MAX - 1);
        $space = mb_strrpos($cut, ' ');

        return [rtrim($space !== false && $space > 200 ? mb_substr($cut, 0, $space) : $cut, " ,;:-") . '…', true];
    }

    private static function noTags(string $text): string
    {
        $text = (string) preg_replace('/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $text);

        return trim((string) preg_replace('/[ \t]{2,}/u', ' ', $text));
    }

    /** Hashtags out; a single line break kept as markdown's "two spaces + newline", paragraphs as blank lines. */
    private static function markdown(string $text): string
    {
        $lines = array_map(fn ($l) => self::noTags($l), preg_split('/\r\n|\r|\n/', $text) ?: []);
        $out = '';
        $blank = false;
        foreach ($lines as $line) {
            if ($line === '') {
                $blank = $out !== '';
                continue;
            }
            $out .= $out === '' ? $line : ($blank ? "\n\n" : "  \n") . $line;
            $blank = false;
        }

        return mb_substr(trim($out), 0, 10000);
    }

    // ------------------------------------------------------------------
    // Accounts
    // ------------------------------------------------------------------

    /** "r/PHFarming", or "u/name" for the account's own profile. */
    public static function where(StudioAccount $a): string
    {
        $sub = (string) $a->externalId;

        return stripos($sub, 'u_') === 0 ? 'u/' . substr($sub, 2) : 'r/' . $sub;
    }

    public static function username(StudioAccount $a): string
    {
        return trim((string) ((((array) $a->meta)['username'] ?? null) ?: $a->username));
    }

    public static function postAs(StudioAccount $a): string
    {
        return (((array) $a->meta)['postAs'] ?? 'image') === 'text' ? 'text' : 'image';
    }

    public static function gapDays(StudioAccount $a): int
    {
        $gap = ((array) $a->meta)['gapDays'] ?? null;

        return is_numeric($gap) ? max(1, min(60, (int) $gap)) : self::REDDIT_GAP_DAYS;
    }

    public static function flair(StudioAccount $a): ?string
    {
        $f = trim((string) (((array) $a->meta)['flair'] ?? ''));

        return $f !== '' ? mb_substr($f, 0, self::FLAIR_MAX) : null;
    }

    /** A subreddit as typed or pasted → its name, or "u_<name>" for a profile ("u/name"). */
    public static function cleanSubreddit(string $value): string
    {
        $v = trim($value);
        if (preg_match('~reddit\.com/(r|u|user)/([A-Za-z0-9_-]+)~i', $v, $m)) {
            $v = (strtolower($m[1]) === 'r' ? '' : 'u/') . $m[2];
        }
        $v = ltrim($v, '/ ');
        if (preg_match('~^(u|user)/(.+)$~i', $v, $m)) {
            return 'u_' . trim($m[2], "/ \t");
        }
        if (preg_match('~^r/(.+)$~i', $v, $m)) {
            $v = $m[1];
        }

        return trim($v, "/ \t");
    }

    /** A TikTok username as typed or pasted ("@name", "name", a tiktok.com/@name address) → "name". */
    public static function cleanTiktok(string $value): string
    {
        $v = trim($value);
        if (preg_match('~tiktok\.com/@([A-Za-z0-9._]+)~i', $v, $m)) {
            return $m[1];
        }

        return trim(ltrim($v, '/ @'), "/ \t");
    }

    public static function cleanUsername(string $value): string
    {
        $v = trim($value);
        if (preg_match('~reddit\.com/(?:u|user)/([A-Za-z0-9_-]+)~i', $v, $m)) {
            return $m[1];
        }
        $v = ltrim($v, '/ @');
        if (preg_match('~^(u|user)/(.+)$~i', $v, $m)) {
            $v = $m[2];
        }

        return trim($v, "/ \t");
    }

    // ------------------------------------------------------------------

    /** The admin's targets queued for the extension (processing, via extension). */
    private static function rows(int $uid): Collection
    {
        return StudioPostTarget::active()->forUser($uid)->where('status', 'processing')->whereIn('platform', self::PLATFORMS)
            ->with(['post.brand', 'account'])->orderBy('id')->limit(100)->get()
            ->filter(fn (StudioPostTarget $t) => self::isTarget($t))->values();
    }

    /**
     * Changes a queued target's state with $fn (its state → the new one, or null to leave it),
     * one change at a time per target, read fresh. Returns the new state, or null.
     */
    private static function change(StudioPostTarget $t, callable $fn): ?array
    {
        $run = function () use ($t, $fn) {
            $fresh = StudioPostTarget::find($t->id);
            if (! $fresh || $fresh->status !== 'processing' || ! self::isTarget($fresh)) {
                return null;
            }
            $new = $fn((array) $fresh->processing, $fresh);
            if ($new === null) {
                return null;
            }
            $fresh->forceFill(['processing' => $new])->save();
            $t->setRawAttributes($fresh->getAttributes(), true);

            return $new;
        };
        if (! Cache::getStore() instanceof LockProvider) {
            return $run();
        }
        try {
            return Cache::lock('studio-ext-post:' . $t->id, 15)->block(5, $run);
        } catch (LockTimeoutException $e) {
            return null;
        }
    }

    /** Failed with $reason (shown on the post; the admin presses Retry). */
    private static function fail(StudioPostTarget $t, string $reason): void
    {
        $new = self::change($t, fn (array $p) => in_array($p['step'] ?? '', ['done', 'leased'], true) ? null
            : array_merge($p, ['step' => 'failed', 'reason' => mb_substr($reason, 0, 470)]));
        if ($new) {
            self::finish($t);
        }
    }

    /** Lets the publisher settle the target now (published or failed), as its own check would. */
    private static function finish(StudioPostTarget $t): void
    {
        try {
            $fresh = StudioPostTarget::find($t->id);
            if ($fresh && $fresh->status === 'processing') {
                StudioPublisher::checkTarget($fresh);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function cancelNow(StudioPostTarget $t, ?string $why): void
    {
        StudioPostTarget::whereKey($t->id)->where('status', 'processing')
            ->update(['status' => 'canceled', 'processing' => null, 'nextCheckAt' => null, 'lastError' => $why, 'updated_at' => self::now()]);
        optional(StudioPost::find($t->postId))->refreshStatus();
    }

    /** "on your Facebook profile" / "to r/x". */
    private static function onWhere(?StudioPostTarget $t): string
    {
        if (! $t) {
            return '';
        }
        if ($t->platform === 'fbprofile') {
            return 'on your Facebook profile';
        }
        if ($t->platform === 'fbgroup') {
            return 'in the Facebook group' . ($t->account ? ' "' . $t->account->name . '"' : '');
        }
        if ($t->platform === 'tiktok') {
            return 'on TikTok' . ($t->account && self::username($t->account) !== '' ? ' (@' . self::username($t->account) . ')' : '');
        }

        return 'to ' . ($t->account ? self::where($t->account) : 'Reddit');
    }

    private static function platformWords(array $platforms): string
    {
        $words = [];
        if (in_array('fbprofile', $platforms, true)) {
            $words[] = 'your Facebook profile';
        }
        if (in_array('reddit', $platforms, true)) {
            $words[] = 'Reddit';
        }
        if (in_array('tiktok', $platforms, true)) {
            $words[] = 'TikTok';
        }
        if (in_array('fbgroup', $platforms, true)) {
            $words[] = 'Facebook groups';
        }

        return implode(' and ', $words) ?: 'your Facebook profile';
    }

    /** A Facebook profile or Facebook group target (the same post box, 2027-01-02). */
    public static function isFacebook(StudioPostTarget $t): bool
    {
        return in_array((string) $t->platform, self::FACEBOOK, true);
    }

    private static function time($value): ?Carbon
    {
        if (! $value) {
            return null;
        }
        try {
            return $value instanceof Carbon ? $value->copy()->timezone('Asia/Manila') : Carbon::parse((string) $value, 'Asia/Manila');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
