<?php

namespace App\Services\Studio;

use App\Models\StudioAccount;
use App\Models\StudioAccountStat;
use App\Models\StudioSetting;
use App\Services\Studio\Platforms\MetaPlatform;
use App\Services\Studio\Platforms\StudioPlatform;
use App\Services\Studio\Platforms\StudioPlatforms;
use App\Services\Studio\Platforms\TiktokPlatform;
use App\Services\Studio\Platforms\XPlatform;
use App\Services\Studio\Platforms\YoutubePlatform;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Studio > Page growth (2026-12-09): each connected account's numbers, read
 * once a day by studio:run (after READ_AFTER, Manila time, so yesterday is a
 * full day on the platform too) and kept a row a day (studio_account_stats).
 * What each platform gives (checked against the docs on 2026-12-09):
 *
 *   Facebook   followers_count and fan_count (Page likes) with the Page token;
 *              the day's views, reach and engagements (page_media_view,
 *              page_total_media_view_unique, page_post_engagements) need
 *              read_insights (Settings > Meta > "read views and reach")
 *   Instagram  followers_count, follows_count, media_count; the day's views,
 *              reach and interactions need instagram_manage_insights (same
 *              switch; Meta gives some only from 100 followers)
 *   YouTube    subscribers (unless hidden), all-time views, videos
 *   TikTok     followers, likes received, videos: needs user.info.stats on
 *              the TikTok app and in the sign-in (not asked for by default)
 *   X          followers, following, posts (each read costs X credits; once
 *              a day)
 *   LinkedIn   no follower count for a personal profile through Studio's sign-in
 *              (memberFollowersCount needs r_member_profileAnalytics, a Community
 *              Management API permission for approved apps): since 2026-12-14 the
 *              LinkedIn module's extension (1.8.0) reads it once a day and writes
 *              today's row itself (LinkedinMyStats); read() shows its latest count
 *   Facebook   (2026-12-31) the profile's followers: no API either; the Sharer extension
 *   profile    reads them on the profile once a day (friend_self) and writes today's row
 *              itself (StudioProfileFollowers); read() shows today's count
 */
final class StudioAccountStats
{
    /** Read after this Manila time each day. */
    public const READ_AFTER = '06:00';

    /** Tries a day for an account whose numbers could not be read. */
    public const MAX_ATTEMPTS = 3;

    /** "Read now" leaves an X account read within this many hours alone (reads cost credits). */
    public const X_MIN_HOURS = 12;

    public const PLATFORMS = ['facebook', 'fbprofile', 'instagram', 'youtube', 'tiktok', 'linkedin', 'linkedin_page', 'pinterest']; // X off since 2026-12-09

    private const TIMEOUT = 30;

    public static function installed(): bool
    {
        try {
            return Schema::hasTable('studio_account_stats');
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function now(): Carbon
    {
        return Carbon::now('Asia/Manila');
    }

    /** Every minute (studio:run): the accounts not read yet today (or due a retry). Returns how many were read. */
    public static function snapshotDue(int $limit = 3): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = self::now();
        [$h, $m] = array_map('intval', explode(':', self::READ_AFTER));
        if ($now->lt($now->copy()->setTime($h, $m))) {
            return 0;
        }
        $today = $now->toDateString();
        $rows = StudioAccountStat::whereDate('statDate', $today)->get()->keyBy('accountId');
        $read = 0;
        foreach (self::accounts() as $a) {
            if ($read >= $limit) {
                break;
            }
            $row = $rows->get($a->id);
            if ($row && ($row->hasNumbers() || $row->attempts >= self::MAX_ATTEMPTS || ($row->nextTryAt && $row->nextTryAt->gt($now)))) {
                continue;
            }
            self::snapshot($a);
            $read++;
        }

        return $read;
    }

    /** "Read now" on Page growth: every account (of a company) again; returns how many were read. */
    public static function readNow(?int $brandId = null, int $limit = 20): int
    {
        if (! self::installed()) {
            return 0;
        }
        $now = self::now();
        $read = 0;
        foreach (self::accounts($brandId) as $a) {
            if ($read >= $limit) {
                break;
            }
            if ($a->platform === 'x') {
                $last = StudioAccountStat::where('accountId', $a->id)->whereNotNull('readAt')->orderByDesc('readAt')->value('readAt');
                if ($last && Carbon::parse($last, 'Asia/Manila')->gt($now->copy()->subHours(self::X_MIN_HOURS))) {
                    continue;
                }
            }
            self::snapshot($a);
            $read++;
        }

        return $read;
    }

    /** @return \Illuminate\Support\Collection<int, StudioAccount> */
    public static function accounts(?int $brandId = null)
    {
        // only the platforms each company posts to (2026-12-09: per company; X is off)
        return StudioAccount::active()->whereIn('platform', self::PLATFORMS)
            ->when($brandId, fn ($q) => $q->where('brandId', $brandId))
            ->with('brand')
            ->orderBy('brandId')->orderBy('platform')->orderBy('id')->get()
            ->filter(fn (StudioAccount $a) => ! $a->brand || $a->brand->usesPlatform((string) $a->platform))->values();
    }

    /** Reads one account's numbers into today's row (a number the platform did not give keeps today's earlier value). */
    public static function snapshot(StudioAccount $a): StudioAccountStat
    {
        $now = self::now();
        $today = $now->toDateString();
        $row = StudioAccountStat::where('accountId', $a->id)->whereDate('statDate', $today)->first()
            ?? new StudioAccountStat(['accountId' => $a->id, 'statDate' => $today]);
        $row->fill(['usersId' => $a->usersId, 'brandId' => $a->brandId, 'platform' => $a->platform, 'delete_status' => 'active']);
        try {
            [$values, $note] = self::read($a);
            foreach ($values as $k => $v) {
                if ($v !== null || ! $row->exists) {
                    $row->{$k} = $v;
                }
            }
            $row->note = $note ? mb_substr($note, 0, 300) : null;
            $row->readAt = $now;
            $row->nextTryAt = null;
            // the platform answered but gives this account no numbers (LinkedIn, TikTok without the permission): not asked again today
            $row->attempts = $row->hasNumbers() ? 0 : self::MAX_ATTEMPTS;
        } catch (RuntimeException $e) {
            $row->note = mb_substr($e->getMessage(), 0, 300);
            $row->attempts = (int) $row->attempts + 1;
            $row->nextTryAt = $now->copy()->addMinutes($e->getCode() === StudioPlatform::RETRY ? 30 : 180);
        } catch (\Throwable $e) {
            report($e);
            $row->note = 'The numbers could not be read (the error is in the server log).';
            $row->attempts = (int) $row->attempts + 1;
            $row->nextTryAt = $now->copy()->addHours(3);
        }
        $row->save();

        return $row;
    }

    /**
     * [values, note] from the account's platform: values keyed by the row's
     * columns (followers, pageLikes, following, posts, totalViews,
     * insightsDate, dayViews, dayReach, dayEngagements).
     */
    public static function read(StudioAccount $a): array
    {
        if ($a->status === 'expired' && ! StudioPlatforms::viaExtensionAccount($a)) {
            throw new RuntimeException('The sign-in has ended: reconnect the account in Studio > Settings.', StudioPlatform::SIGNED_OUT);
        }
        // 2026-12-09: Pinterest, LinkedIn Pages, Instagram login... read their own numbers.
        $driver = StudioPlatforms::forAccount($a);
        if ($driver instanceof \App\Services\Studio\Platforms\ReadsAccountStats) {
            $driver->refreshIfNeeded($a);
            $a->refresh();

            return $driver->accountStats($a);
        }
        if ($a->platform === StudioProfileFollowers::PLATFORM) {
            // 2026-12-31: the Sharer extension reads the profile's followers once a day
            return StudioProfileFollowers::forStudio($a, self::now());
        }
        if (StudioPlatforms::viaExtensionAccount($a)) { // 2026-12-26: a TikTok account added through the extension too
            return [[], 'Posted by the Chrome extension: this platform gives Studio no numbers.'];
        }
        if ($a->platform === 'linkedin') {
            // The LinkedIn module's extension reads the profile's followers once a day (2026-12-14).
            return \App\Services\Linkedin\LinkedinMyStats::forStudio($a, self::now());
        }
        if ($a->status === 'expired') {
            throw new RuntimeException('The sign-in has ended: reconnect the account in Studio > Settings.', StudioPlatform::SIGNED_OUT);
        }
        if (in_array($a->platform, ['youtube', 'tiktok', 'x'], true)) {
            StudioPlatforms::forAccount($a)->refreshIfNeeded($a);
            $a->refresh();
        }
        $token = (string) $a->accessToken;
        if ($token === '') {
            throw new RuntimeException('The saved sign-in cannot be read: reconnect the account in Studio > Settings.', StudioPlatform::SIGNED_OUT);
        }

        return match ($a->platform) {
            'facebook' => self::facebook($a, $token),
            'instagram' => self::instagram($a, $token),
            'youtube' => self::youtube($a, $token),
            'tiktok' => self::tiktok($token, (string) $a->scopes),
            'x' => self::x($a, $token),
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

    /** Yesterday, Manila time: [date, since (unix), until (unix)]. */
    private static function yesterday(): array
    {
        $today = self::now()->startOfDay();
        $y = $today->copy()->subDay();

        return [$y->toDateString(), $y->getTimestamp(), $today->getTimestamp()];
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

    private static function graphError(Response $res, string $what): RuntimeException
    {
        $code = (int) $res->json('error.code');
        $message = trim((string) ($res->json('error.error_user_msg') ?: $res->json('error.message') ?: mb_substr($res->body(), 0, 160)));
        $kind = ($res->status() >= 500 || $res->status() === 429 || in_array($code, [1, 2, 4, 17, 32, 341, 613], true)) ? StudioPlatform::RETRY
            : (($code === 190 || $res->status() === 401) ? StudioPlatform::SIGNED_OUT : 0);

        return new RuntimeException($what . ' (' . $res->status() . ($message !== '' ? ': ' . $message : '') . ').'
            . ($kind === StudioPlatform::SIGNED_OUT ? ' Reconnect the account in Studio > Settings.' : ''), $kind);
    }

    /**
     * The day's insights, {metric: value}: all at once, else one by one (Meta
     * refuses the whole call when one metric is unknown to it). The value of a
     * daily metric is its last day; a total_value metric's total.
     *
     * @return array{0: array<string, int|null>, 1: ?string}
     */
    private static function insights(string $url, array $metrics, array $params, string $token): array
    {
        $ask = fn (array $names) => self::http()->get($url, $params + ['metric' => implode(',', $names), 'access_token' => $token]);
        $parse = function (Response $res): array {
            $out = [];
            foreach ((array) $res->json('data', []) as $row) {
                $values = (array) ($row['values'] ?? []);
                $value = $values !== [] ? data_get(end($values), 'value') : data_get($row, 'total_value.value');
                $out[(string) ($row['name'] ?? '')] = self::int($value);
            }

            return $out;
        };
        $res = $ask($metrics);
        if ($res->successful()) {
            return [$parse($res), null];
        }
        $out = [];
        $refused = null;
        foreach ($metrics as $m) {
            $one = $ask([$m]);
            if ($one->successful()) {
                $out += $parse($one);
            } else {
                $refused = $refused ?? ($one->status() . ': ' . mb_substr((string) ($one->json('error.message') ?: ''), 0, 120));
            }
        }

        return [$out, $out === [] ? $refused : null];
    }

    private static function facebook(StudioAccount $a, string $token): array
    {
        $page = (string) ((($a->meta ?? [])['pageId'] ?? null) ?: $a->externalId);
        $res = self::http()->get(self::graph() . $page, ['fields' => 'followers_count,fan_count', 'access_token' => $token]);
        if (! $res->successful() && (int) $res->json('error.code') === 100) {
            $res = self::http()->get(self::graph() . $page, ['fields' => 'followers_count', 'access_token' => $token]);
        }
        if (! $res->successful()) {
            throw self::graphError($res, 'Facebook did not give the Page\'s numbers');
        }
        $v = ['followers' => self::int($res->json('followers_count')), 'pageLikes' => self::int($res->json('fan_count'))];
        if (! StudioInsights::metaInsightsOn()) {
            return [$v, 'Daily views, reach and engagements: switch on "Read views and reach" for the Meta app in Studio > Settings, then reconnect.'];
        }
        [$date, $since, $until] = self::yesterday();
        [$day, $refused] = self::insights(self::graph() . $page . '/insights', ['page_media_view', 'page_total_media_view_unique', 'page_post_engagements'],
            ['period' => 'day', 'since' => $since, 'until' => $until], $token);
        $v += ['insightsDate' => $date, 'dayViews' => $day['page_media_view'] ?? null, 'dayReach' => $day['page_total_media_view_unique'] ?? null,
            'dayEngagements' => $day['page_post_engagements'] ?? null];

        return [$v, $refused ? 'Facebook would not give the Page\'s daily views (' . $refused . '). Reconnect the account so it gets read_insights.' : null];
    }

    private static function instagram(StudioAccount $a, string $token): array
    {
        $res = self::http()->get(self::graph() . $a->externalId, ['fields' => 'followers_count,follows_count,media_count', 'access_token' => $token]);
        if (! $res->successful()) {
            throw self::graphError($res, 'Instagram did not give the account\'s numbers');
        }
        $v = ['followers' => self::int($res->json('followers_count')), 'following' => self::int($res->json('follows_count')), 'posts' => self::int($res->json('media_count'))];
        if (! StudioInsights::metaInsightsOn()) {
            return [$v, 'Daily views, reach and interactions: switch on "Read views and reach" for the Meta app in Studio > Settings, then reconnect.'];
        }
        [$date, $since, $until] = self::yesterday();
        [$day, $refused] = self::insights(self::graph() . $a->externalId . '/insights', ['views', 'reach', 'total_interactions'],
            ['period' => 'day', 'metric_type' => 'total_value', 'since' => $since, 'until' => $until], $token);
        $v += ['insightsDate' => $date, 'dayViews' => $day['views'] ?? null, 'dayReach' => $day['reach'] ?? null, 'dayEngagements' => $day['total_interactions'] ?? null];

        return [$v, $refused ? 'Instagram would not give the daily views (' . $refused . '). Reconnect so it gets instagram_manage_insights.' : null];
    }

    private static function youtube(StudioAccount $a, string $token): array
    {
        $res = self::http()->withToken($token)->get(YoutubePlatform::API . '/channels', ['part' => 'statistics', 'id' => $a->externalId]);
        if (! $res->successful()) {
            $status = $res->status();
            throw new RuntimeException('YouTube did not give the channel\'s numbers (' . $status . ': ' . mb_substr((string) $res->json('error.message', ''), 0, 160) . ').',
                $status >= 500 || $status === 429 ? StudioPlatform::RETRY : ($status === 401 ? StudioPlatform::SIGNED_OUT : 0));
        }
        $s = (array) $res->json('items.0.statistics', []);
        if ($s === []) {
            return [[], 'YouTube does not show this channel.'];
        }
        $hidden = ! empty($s['hiddenSubscriberCount']);

        return [[
            'followers' => $hidden ? null : self::int($s['subscriberCount'] ?? null),
            'totalViews' => self::int($s['viewCount'] ?? null),
            'posts' => self::int($s['videoCount'] ?? null),
        ], $hidden ? 'The channel hides its subscriber count, so YouTube does not give it.' : null];
    }

    private static function tiktok(string $token, string $scopes): array
    {
        if (! str_contains($scopes, 'user.info.stats')) {
            return [[], 'TikTok gives followers and likes only with its user.info.stats permission: add it to your TikTok app (Login Kit), then reconnect the account.'];
        }
        $res = self::http()->withToken($token)->get(TiktokPlatform::API . '/user/info/', ['fields' => 'follower_count,following_count,likes_count,video_count']);
        $code = (string) $res->json('error.code', 'ok');
        if (! $res->successful() || ($code !== '' && $code !== 'ok')) {
            $status = $res->status();
            throw new RuntimeException('TikTok did not give the account\'s numbers (' . $status . ' ' . $code . ': ' . mb_substr((string) $res->json('error.message', ''), 0, 160) . ').',
                $status >= 500 || $status === 429 ? StudioPlatform::RETRY : ($status === 401 || $code === 'access_token_invalid' ? StudioPlatform::SIGNED_OUT : 0));
        }
        $u = (array) $res->json('data.user', []);

        return [[
            'followers' => self::int($u['follower_count'] ?? null),
            'following' => self::int($u['following_count'] ?? null),
            'pageLikes' => self::int($u['likes_count'] ?? null),
            'posts' => self::int($u['video_count'] ?? null),
        ], null];
    }

    private static function x(StudioAccount $a, string $token): array
    {
        $id = trim((string) $a->externalId);
        $res = self::http()->withToken($token)->acceptJson()->get(XPlatform::API . '/users/' . (ctype_digit($id) ? $id : 'me'), ['user.fields' => 'public_metrics']);
        if (! $res->successful()) {
            $status = $res->status();
            $said = (string) ($res->json('detail') ?: $res->json('title') ?: $res->json('errors.0.message') ?: '');
            throw new RuntimeException('X did not give the account\'s numbers (' . $status . ($said !== '' ? ': ' . mb_substr($said, 0, 160) : '') . ').'
                . ($status === 402 || stripos($said, 'credit') !== false ? ' Reading costs X credits: add credits in the X console.' : ''),
                $status >= 500 || $status === 429 ? StudioPlatform::RETRY : ($status === 401 ? StudioPlatform::SIGNED_OUT : 0));
        }
        $p = (array) $res->json('data.public_metrics', []);

        return [[
            'followers' => self::int($p['followers_count'] ?? null),
            'following' => self::int($p['following_count'] ?? null),
            'posts' => self::int($p['tweet_count'] ?? $p['post_count'] ?? null),
        ], $p === [] ? 'X gave no numbers for this account.' : null];
    }
}
