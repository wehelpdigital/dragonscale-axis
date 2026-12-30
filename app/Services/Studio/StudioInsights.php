<?php

namespace App\Services\Studio;

use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\Platforms\MetaPlatform;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\Platforms\TiktokPlatform;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Each published post's numbers, read back from its platform: views, reach,
 * likes, comments, shares and saves (whatever the platform gives), kept on
 * studio_post_targets.metrics. studio:run reads them often while a post is
 * new and less as it ages (X less still: every read costs credits), for 60
 * days. What each platform needs (checked against the docs on 2026-12-02):
 *
 *   Facebook   likes (reactions), comments, shares with the Page token;
 *              views and reach need read_insights (Settings > Meta > "read
 *              views and reach"; without it Meta answers with no data).
 *              2026-12-30: a photo or words post's reactions and comments
 *              need pages_read_user_content, which the app does not ask
 *              for: they come from its insights then (see facebook())
 *   Facebook profile (fbprofile): no API; the Sharer extension reads them
 *              on Facebook (StudioProfilePostReads)
 *   Instagram  likes, comments, shares, saves and video views with the
 *              posting token; reach (and photo views) need
 *              instagram_manage_insights (the same switch)
 *   YouTube    views, likes, comments (youtube.readonly, 1 quota unit)
 *   TikTok     views, likes, comments, shares: video.list (Settings >
 *              TikTok > "read TikTok stats"); private posts have none
 *   X          views, likes, replies, reposts + quotes, bookmarks
 *              ($0.005 a read)
 *   LinkedIn   no API for a member's own post stats: the LinkedIn module's
 *              extension reads them from the profile (linkedin_posts)
 */
class StudioInsights
{
    /** Posts older than this are no longer read. */
    public const DAYS = 60;

    public const KEYS = ['views', 'reach', 'likes', 'comments', 'shares', 'saves'];

    private const TIMEOUT = 30;

    public static function installed(): bool
    {
        try {
            return Schema::hasColumn('studio_post_targets', 'metrics');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** likes + comments + shares + saves */
    public static function engagements(array $m): int
    {
        return (int) ($m['likes'] ?? 0) + (int) ($m['comments'] ?? 0) + (int) ($m['shares'] ?? 0) + (int) ($m['saves'] ?? 0);
    }

    /** A target's numbers for the screens, or null when nothing was read yet. */
    public static function summary(StudioPostTarget $t): ?array
    {
        if (! self::installed()) {
            return null;
        }
        $m = is_array($t->metrics) ? $t->metrics : [];
        if ($m === [] && ! $t->metricsNote) {
            return null;
        }
        $out = [];
        foreach (self::KEYS as $k) {
            $out[$k] = isset($m[$k]) ? (int) $m[$k] : null;
        }
        $out['engagements'] = self::engagements($m);
        $out['at'] = $t->metricsAt ? $t->metricsAt->diffForHumans() : null;
        $out['note'] = $t->metricsNote;

        return $out;
    }

    /** Every minute (studio:run): the targets whose numbers are due. */
    public static function refreshDue(int $limit = 8): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = self::now();
        $targets = StudioPostTarget::active()->with(['account', 'post'])
            ->where('status', 'published')->whereNotNull('externalId')
            // 2026-12-30: the profile's posts are read by the extension (StudioProfilePostReads)
            ->where('platform', '!=', StudioProfilePostReads::PLATFORM)
            ->where('publishedAt', '>=', $now->copy()->subDays(self::DAYS))
            ->where(fn ($q) => $q->whereNull('metricsNextAt')->orWhere('metricsNextAt', '<=', $now))
            ->orderByRaw('case when metricsNextAt is null then 0 else 1 end')->orderBy('metricsNextAt')
            ->limit($limit)->get();
        foreach ($targets as $t) {
            self::refresh($t);
        }

        return $targets->count();
    }

    /**
     * "Refresh stats now": the admin's posts of the last $days, not read in the last 15 minutes (X: a day).
     * The profile's posts are not read here: StudioProfilePostReads::ask() hands them to the extension.
     */
    public static function refreshNow(int $userId, int $days = 30, int $limit = 30): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = self::now();
        $targets = StudioPostTarget::active()->forUser($userId)->with(['account', 'post'])
            ->where('status', 'published')->whereNotNull('externalId')
            ->where('platform', '!=', StudioProfilePostReads::PLATFORM)
            ->where('publishedAt', '>=', $now->copy()->subDays(min($days, self::DAYS)))
            ->where(function ($q) use ($now) {
                $q->whereNull('metricsAt')
                    ->orWhere(fn ($q) => $q->where('platform', '!=', 'x')->where('metricsAt', '<', $now->copy()->subMinutes(15)))
                    ->orWhere(fn ($q) => $q->where('platform', 'x')->where('metricsAt', '<', $now->copy()->subDay()));
            })
            ->orderByDesc('publishedAt')->limit($limit)->get();
        foreach ($targets as $t) {
            self::refresh($t);
        }

        return $targets->count();
    }

    /** Reads one target's numbers and saves them (or why they could not be read). */
    public static function refresh(StudioPostTarget $t): void
    {
        $now = self::now();
        try {
            [$metrics, $note] = self::read($t);
            $old = is_array($t->metrics) ? $t->metrics : [];
            $t->forceFill([
                // a number the platform stopped giving keeps its last value (2026-12-30: it was dropped)
                'metrics' => array_merge($old, array_filter($metrics, fn ($v) => $v !== null)),
                'metricsAt' => $now,
                'metricsNote' => $note ? mb_substr($note, 0, 300) : null,
                'metricsNextAt' => self::nextAt($t),
            ])->save();
        } catch (RuntimeException $e) {
            $t->forceFill([
                'metricsNote' => mb_substr($e->getMessage(), 0, 300),
                'metricsNextAt' => $now->copy()->addMinutes($e->getCode() === StudioPlatform::RETRY ? 30 : 12 * 60),
            ])->save();
        } catch (\Throwable $e) {
            report($e);
            $t->forceFill(['metricsNote' => 'The numbers could not be read (the error is in the server log).', 'metricsNextAt' => $now->copy()->addHours(12)])->save();
        }
    }

    /** Often while the post is new, less as it ages; X (paid reads) about four times in all. */
    public static function nextAt(StudioPostTarget $t): Carbon
    {
        $now = self::now();
        $hours = $t->publishedAt ? $t->publishedAt->diffInHours($now, true) : 0;
        if ($t->platform === 'x') {
            return $now->copy()->addHours($hours < 24 * 7 ? 48 : 24 * 10);
        }

        return $now->copy()->addHours(match (true) {
            $hours < 24 => 3,
            $hours < 24 * 7 => 12,
            $hours < 24 * 30 => 48,
            default => 24 * 7,
        });
    }

    /** [metrics, note] from the target's platform. */
    public static function read(StudioPostTarget $t): array
    {
        $id = trim((string) $t->externalId);
        if ($id === '') {
            return [[], 'The platform gave no post id to read numbers for.'];
        }
        // 2026-12-09: Pinterest, LinkedIn Pages, Instagram login... read their own numbers.
        $acc = $t->account;
        if ($acc && $acc->delete_status === 'active') {
            $driver = StudioPlatforms::forAccount($acc);
            if ($driver instanceof \App\Services\Studio\Platforms\ReadsPostMetrics) {
                $driver->refreshIfNeeded($acc);
                $acc->refresh();

                return $driver->postMetrics($t);
            }
        }
        if ($t->platform === StudioProfilePostReads::PLATFORM) {
            return [[], StudioProfilePostReads::address($t) ? StudioProfilePostReads::WAITING : StudioProfilePostReads::NO_LINK];
        }
        if (StudioPlatforms::viaExtension((string) $t->platform) || ($acc && StudioPlatforms::viaExtensionAccount($acc))) { // 2026-12-26: TikTok through the extension
            return [[], 'Posted by the Chrome extension: this platform gives Studio no numbers.'];
        }
        if ($t->platform === 'linkedin') {
            return self::linkedin($t);
        }
        $a = $t->account;
        if (! $a || $a->delete_status !== 'active') {
            return [[], 'The account this went out on is no longer connected.'];
        }
        if (in_array($t->platform, ['youtube', 'tiktok', 'x'], true)) {
            StudioPlatforms::forPlatform($t->platform)->refreshIfNeeded($a);
            $a->refresh();
        }
        $token = (string) $a->accessToken;
        if ($token === '') {
            throw new RuntimeException('The saved sign-in cannot be read: reconnect the account in Studio > Settings.', StudioPlatform::SIGNED_OUT);
        }

        return match ($t->platform) {
            'facebook' => self::facebook($id, $token),
            'instagram' => self::instagram($id, $token),
            'youtube' => self::youtube($id, $token),
            'tiktok' => self::tiktok($id, $token, (string) $a->scopes),
            'x' => self::x($id, $token),
            default => [[], 'This platform gives no numbers.'],
        };
    }

    // ------------------------------------------------------------------

    private static function http()
    {
        return Http::timeout(self::TIMEOUT)->connectTimeout(15);
    }

    private static function graph(): string
    {
        return 'https://graph.facebook.com/' . (StudioSetting::get('app.meta.version') ?: MetaPlatform::VERSION) . '/';
    }

    public static function metaInsightsOn(): bool
    {
        return (bool) StudioSetting::get('app.meta.insights');
    }

    private static function graphError(Response $res, string $what): RuntimeException
    {
        $code = (int) $res->json('error.code');
        $message = trim((string) ($res->json('error.error_user_msg') ?: $res->json('error.message') ?: mb_substr($res->body(), 0, 160)));
        $kind = ($res->status() >= 500 || $res->status() === 429 || in_array($code, [1, 2, 4, 17, 32, 341, 613], true)) ? StudioPlatform::RETRY
            : (($code === 190 || $res->status() === 401) ? StudioPlatform::SIGNED_OUT : 0);
        $hint = $kind === StudioPlatform::SIGNED_OUT ? ' Reconnect the account in Studio > Settings.' : '';

        return new RuntimeException($what . ' (' . $res->status() . ($message !== '' ? ': ' . $message : '') . ').' . $hint, $kind);
    }

    /** {name: value} from an /insights answer (a value may be a number or a {key: n} breakdown). */
    private static function insightValues(Response $res): array
    {
        $out = [];
        foreach ((array) $res->json('data', []) as $row) {
            $value = data_get($row, 'values.0.value', data_get($row, 'total_value.value'));
            $out[(string) ($row['name'] ?? '')] = $value;
        }

        return $out;
    }

    private static function int($v): ?int
    {
        if (is_numeric($v)) {
            return max(0, (int) $v);
        }
        if (is_array($v)) {
            return max(0, (int) array_sum(array_filter($v, 'is_numeric')));
        }

        return null;
    }

    /** Meta's "this needs a permission the sign-in does not have" (#10, #200-#299). */
    private static function lacksPermission(Response $res): bool
    {
        $code = (int) $res->json('error.code');

        return $code === 10 || ($code >= 200 && $code <= 299);
    }

    /**
     * A Page post (PAGEID_POSTID: photos, words, links) or a video/Reel (its video id).
     *
     * 2026-12-30: a Page post's reactions and comments need pages_read_user_content (Meta: "(#10)
     * This endpoint requires the 'pages_read_user_content' permission"), which the app does not ask
     * for, so these posts had no numbers at all, not even their views. Without it the post's shares
     * are still read, its views and reach from its insights, its reactions from
     * post_reactions_by_type_total and its comments from post_activity_by_action_type (the
     * comments people made on it, as Facebook counts them for its insights).
     */
    private static function facebook(string $id, string $token): array
    {
        $isPost = str_contains($id, '_');
        $tries = $isPost
            ? ['shares,reactions.summary(total_count).limit(0),comments.summary(total_count).limit(0)', 'shares']
            : ['likes.summary(true).limit(0),comments.summary(true).limit(0)'];
        foreach ($tries as $fields) {
            $res = self::http()->get(self::graph() . $id, ['fields' => $fields, 'access_token' => $token]);
            if ($res->successful() || ! self::lacksPermission($res)) {
                break;
            }
        }
        if (! $res->successful()) {
            throw self::graphError($res, 'Facebook did not give the post\'s numbers');
        }
        $full = $fields === $tries[0];
        $m = [
            'likes' => $full ? self::int($res->json($isPost ? 'reactions.summary.total_count' : 'likes.summary.total_count')) : null,
            'comments' => $full ? self::int($res->json('comments.summary.total_count')) : null,
            // a post nobody shared has no "shares" at all
            'shares' => $isPost ? (int) $res->json('shares.count', 0) : null,
        ];
        if (! self::metaInsightsOn()) {
            return [$m, $full ? 'Views and reach: switch on "Read views and reach" for the Meta app in Studio > Settings, then reconnect.'
                : 'Reactions, comments, views and reach: switch on "Read views and reach" for the Meta app in Studio > Settings, then reconnect.'];
        }
        $metrics = $isPost ? 'post_media_view,post_total_media_view_unique' : 'blue_reels_play_count,post_video_social_actions';
        $ins = self::http()->get(self::graph() . $id . ($isPost ? '/insights' : '/video_insights'), ['metric' => $metrics, 'period' => 'lifetime', 'access_token' => $token]);
        $v = $ins->successful() ? self::insightValues($ins) : [];
        if ($isPost) {
            $m['views'] = self::int($v['post_media_view'] ?? null);
            $m['reach'] = self::int($v['post_total_media_view_unique'] ?? null);
            if (! $full) {
                // asked for on their own, so a metric Meta retires cannot take the views with it
                $more = self::http()->get(self::graph() . $id . '/insights', ['metric' => 'post_reactions_by_type_total,post_activity_by_action_type', 'period' => 'lifetime', 'access_token' => $token]);
                $mv = $more->successful() ? self::insightValues($more) : [];
                // an empty breakdown ([]) is none yet
                $m['likes'] = array_key_exists('post_reactions_by_type_total', $mv) ? self::int($mv['post_reactions_by_type_total'] ?? []) : null;
                $acts = $mv['post_activity_by_action_type'] ?? null;
                $m['comments'] = is_array($acts) ? self::int($acts['comment'] ?? 0) : null;
            }
        } else {
            $m['views'] = self::int($v['blue_reels_play_count'] ?? null);
            $social = $v['post_video_social_actions'] ?? null;
            if (is_array($social)) {
                $m['shares'] = self::int($social['share'] ?? $social['SHARE'] ?? null);
            } elseif (is_numeric($social) && $m['comments'] !== null) {
                $m['shares'] = max(0, (int) $social - (int) $m['comments']);
            }
            if ($m['views'] === null) {
                // a regular (not Reel) video
                $plain = self::http()->get(self::graph() . $id . '/video_insights', ['metric' => 'total_video_views', 'period' => 'lifetime', 'access_token' => $token]);
                $m['views'] = $plain->successful() ? self::int(self::insightValues($plain)['total_video_views'] ?? null) : null;
            }
        }
        $note = null;
        if ($m['views'] === null && ! $ins->successful()) {
            $note = 'Facebook would not give views (' . $ins->status() . '). Reconnect the account so it gets read_insights.';
        } elseif ($m['views'] === null) {
            $note = 'Facebook gave no views yet (the sign-in may lack read_insights: reconnect it).';
        } elseif (! $full) {
            $note = 'Reactions and comments come from the post\'s insights: the Meta app has no pages_read_user_content permission to count them on the post.';
        }

        return [$m, $note];
    }

    private static function instagram(string $id, string $token): array
    {
        $res = self::http()->get(self::graph() . $id, ['fields' => 'like_count,comments_count,shares_count,saved_count,total_views_count,media_product_type', 'access_token' => $token]);
        if (! $res->successful() && (int) $res->json('error.code') === 100) {
            // an older Graph version without the April 2026 fields
            $res = self::http()->get(self::graph() . $id, ['fields' => 'like_count,comments_count,media_product_type', 'access_token' => $token]);
        }
        if (! $res->successful()) {
            throw self::graphError($res, 'Instagram did not give the post\'s numbers');
        }
        $m = [
            'likes' => self::int($res->json('like_count')),
            'comments' => self::int($res->json('comments_count')),
            'shares' => self::int($res->json('shares_count')),
            'saves' => self::int($res->json('saved_count')),
            'views' => self::int($res->json('total_views_count')),
        ];
        if (! self::metaInsightsOn()) {
            return [$m, 'Reach (and photo views): switch on "Read views and reach" for the Meta app in Studio > Settings, then reconnect.'];
        }
        $ins = self::http()->get(self::graph() . $id . '/insights', ['metric' => 'reach,views', 'access_token' => $token]);
        if (! $ins->successful()) {
            return [$m, 'Instagram would not give reach (' . $ins->status() . ': ' . mb_substr((string) $ins->json('error.message', ''), 0, 120) . '). Reconnect so it gets instagram_manage_insights.'];
        }
        $v = self::insightValues($ins);
        $m['reach'] = self::int($v['reach'] ?? null);
        $views = self::int($v['views'] ?? null);
        if ($views !== null && ($m['views'] === null || $views > $m['views'])) {
            $m['views'] = $views;
        }

        return [$m, null];
    }

    private static function youtube(string $id, string $token): array
    {
        $res = self::http()->withToken($token)->get('https://www.googleapis.com/youtube/v3/videos', ['part' => 'statistics', 'id' => $id]);
        if (! $res->successful()) {
            $status = $res->status();
            throw new RuntimeException('YouTube did not give the video\'s numbers (' . $status . ': ' . mb_substr((string) $res->json('error.message', ''), 0, 160) . ').',
                $status >= 500 || $status === 429 ? StudioPlatform::RETRY : ($status === 401 ? StudioPlatform::SIGNED_OUT : 0));
        }
        $s = (array) $res->json('items.0.statistics', []);
        if ($s === []) {
            return [[], 'YouTube does not show this video any more (deleted or made private).'];
        }

        return [[
            'views' => self::int($s['viewCount'] ?? null),
            'likes' => self::int($s['likeCount'] ?? null),
            'comments' => self::int($s['commentCount'] ?? null),
        ], null];
    }

    private static function tiktok(string $id, string $token, string $scopes): array
    {
        if (! str_contains($scopes, TiktokPlatform::STATS_SCOPE)) {
            return [[], 'TikTok numbers need its video.list permission: switch on "Read TikTok stats" in Studio > Settings > Platform apps > TikTok, then reconnect.'];
        }
        if (! ctype_digit($id)) {
            return [[], 'TikTok gives no numbers for private ("Only me") videos.'];
        }
        $res = self::http()->withToken($token)->acceptJson()
            ->withBody((string) json_encode(['filters' => ['video_ids' => [$id]]]), 'application/json; charset=UTF-8')
            ->post('https://open.tiktokapis.com/v2/video/query/?fields=id,view_count,like_count,comment_count,share_count');
        $code = (string) $res->json('error.code', 'ok');
        if (! $res->successful() || ($code !== '' && $code !== 'ok')) {
            $status = $res->status();
            throw new RuntimeException('TikTok did not give the video\'s numbers (' . $status . ' ' . $code . ': ' . mb_substr((string) $res->json('error.message', ''), 0, 160) . ').',
                $status >= 500 || $status === 429 ? StudioPlatform::RETRY : ($status === 401 || $code === 'access_token_invalid' ? StudioPlatform::SIGNED_OUT : 0));
        }
        $v = (array) $res->json('data.videos.0', []);
        if ($v === []) {
            return [[], 'TikTok does not show this video (it may still be private, under review or deleted).'];
        }

        return [[
            'views' => self::int($v['view_count'] ?? null),
            'likes' => self::int($v['like_count'] ?? null),
            'comments' => self::int($v['comment_count'] ?? null),
            'shares' => self::int($v['share_count'] ?? null),
        ], null];
    }

    private static function x(string $id, string $token): array
    {
        $get = fn (string $param) => self::http()->withToken($token)->acceptJson()->get('https://api.x.com/2/tweets', ['ids' => $id, $param => 'public_metrics']);
        $res = $get('tweet.fields');
        if ($res->status() === 400 && str_contains($res->body(), 'tweet.fields')) {
            // the newer name for the same thing
            $res = $get('post.fields');
        }
        if (! $res->successful()) {
            $status = $res->status();
            $said = (string) ($res->json('detail') ?: $res->json('title') ?: $res->json('errors.0.message') ?: '');
            throw new RuntimeException('X did not give the post\'s numbers (' . $status . ($said !== '' ? ': ' . mb_substr($said, 0, 160) : '') . ').'
                . ($status === 402 || stripos($said, 'credit') !== false ? ' Reading costs X credits: add credits in the X console.' : ''),
                $status >= 500 || $status === 429 ? StudioPlatform::RETRY : ($status === 401 ? StudioPlatform::SIGNED_OUT : 0));
        }
        $p = (array) $res->json('data.0.public_metrics', []);
        if ($p === []) {
            return [[], 'X does not show this post any more.'];
        }

        return [[
            'views' => self::int($p['impression_count'] ?? null),
            'likes' => self::int($p['like_count'] ?? null),
            'comments' => self::int($p['reply_count'] ?? null),
            'shares' => self::int(($p['repost_count'] ?? $p['retweet_count'] ?? 0) + ($p['quote_count'] ?? 0)),
            'saves' => self::int($p['bookmark_count'] ?? null),
        ], null];
    }

    /**
     * LinkedIn has no API for the stats of a member's own post. The LinkedIn
     * module's extension reads them from the profile (linkedin_posts): the
     * post with the same words, published within half a day.
     */
    private static function linkedin(StudioPostTarget $t): array
    {
        $none = 'LinkedIn gives apps no numbers for posts on a personal profile. The LinkedIn module\'s Chrome extension reads them from your profile; this post has not been seen there yet.';
        if (! Schema::hasTable('linkedin_posts') || ! $t->publishedAt || ! $t->post) {
            return [[], $none];
        }
        $want = self::words($t->captionText());
        $rows = \App\Models\LinkedinPost::query()->where('usersId', $t->post->usersId)->where('delete_status', 'active')
            ->whereBetween('publishedAt', [$t->publishedAt->copy()->subHours(12), $t->publishedAt->copy()->addHours(12)])->get();
        $match = $rows->first(fn ($p) => $want !== '' && str_starts_with(self::words((string) $p->body), mb_substr($want, 0, 40)))
            ?? ($rows->count() === 1 && $want === '' ? $rows->first() : null);
        if (! $match || ! $match->statsSyncedAt) {
            return [[], $none];
        }

        return [[
            'views' => $match->impressionsCount !== null ? (int) $match->impressionsCount : null,
            'likes' => (int) $match->reactionsCount,
            'comments' => (int) $match->commentsCount,
            'shares' => (int) $match->repostsCount,
        ], null];
    }

    /** Lower-case letters and digits only, for comparing two copies of a caption. */
    private static function words(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }
}
