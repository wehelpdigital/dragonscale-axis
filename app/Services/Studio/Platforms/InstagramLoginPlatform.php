<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * An Instagram professional account (Creator or Business) with no Facebook
 * Page (2026-12-09: John Tugare's own account, switched to Creator), through
 * Meta's "Instagram API with Instagram Login": the admin signs in on
 * instagram.com with the Instagram app ID/secret of the Meta app's
 * Instagram use case, and everything goes to graph.instagram.com with that
 * account's own token. Saved as platform "instagram" with meta.app =
 * "instagram", so StudioPlatforms::forAccount() posts it here and not
 * through MetaPlatform.
 *
 * The token lasts 60 days and is renewed (ig_refresh_token) once it is a day
 * old and has fewer than RENEW_DAYS days left; one Meta refuses ends the
 * sign-in. Photos (JPEG only) and Reels are pulled by Instagram from a
 * signed link to the file (video_url / image_url: Instagram's resumable
 * upload is only for apps on Facebook Login), then published once the
 * container is FINISHED.
 *
 * Numbers: followers, following and posts with the posting token; the day's
 * views, reach and interactions, and a post's views, reach, saves and shares,
 * need instagram_business_manage_insights (asked for when Settings' "read
 * views and reach" is on).
 *
 * Target options: `shareToFeed` (Reels, default true).
 */
class InstagramLoginPlatform extends StudioPlatform implements ReadsAccountStats, ReadsPostMetrics
{
    // 2026-12-14: several photos make a carousel (the same calls on graph.instagram.com)
    use InstagramCarousel;

    public const AUTHORIZE_URL = 'https://www.instagram.com/oauth/authorize';

    public const TOKEN_URL = 'https://api.instagram.com/oauth/access_token';

    public const GRAPH = 'https://graph.instagram.com';

    public const SCOPES = 'instagram_business_basic,instagram_business_content_publish';

    public const INSIGHT_SCOPE = 'instagram_business_manage_insights';

    /** Renew the token when it has fewer than this many days left (and is at least a day old). */
    public const RENEW_DAYS = 10;

    /** Graph error codes for "too many calls / temporarily down": worth another try. */
    private const TRANSIENT_CODES = [1, 2, 4, 17, 32, 341, 613];

    private const PROFESSIONAL = ['BUSINESS', 'MEDIA_CREATOR', 'CREATOR'];

    private const IG_MIN_SECONDS = 3;

    private const IG_MAX_BYTES = 300 * 1024 * 1024;

    public function __construct(string $app = 'instagram')
    {
        parent::__construct($app);
    }

    /** Same Graph API versions as Facebook's (Settings > Meta > API version, else MetaPlatform's). */
    public function version(): string
    {
        return (string) (StudioSetting::get('app.instagram.version') ?: StudioSetting::get('app.meta.version') ?: MetaPlatform::VERSION);
    }

    /**
     * Views and reach are asked for when Settings says so: the Instagram app's
     * own switch (app.instagram.insights) when it was ever saved, else the Meta
     * app's "read views and reach" (app.meta.insights).
     */
    public static function insightsOn(): bool
    {
        $own = StudioSetting::get('app.instagram.insights');

        return (bool) ($own !== null && $own !== '' ? $own : StudioSetting::get('app.meta.insights'));
    }

    public static function scopes(): string
    {
        return self::SCOPES . (self::insightsOn() ? ',' . self::INSIGHT_SCOPE : '');
    }

    private function graph(): string
    {
        return self::GRAPH . '/' . $this->version();
    }

    /**
     * Instagram's sign-in page answers a wrong app ID only with "Invalid
     * platform app", so the two mix-ups that cause it are caught first: the
     * Meta App ID saved instead of the Instagram app ID, or something that is
     * not an ID at all.
     */
    public function checkApp(): void
    {
        $this->requireConfigured();
        $where = ' In your Meta app open Instagram > API setup with Instagram login > 3. Set up Instagram business login > Business login settings,'
            . ' and copy the Instagram app ID and Instagram app secret from there. Save them on the Instagram card under Platform apps, then press Connect again.';
        $id = trim($this->clientId());
        if (! ctype_digit($id)) {
            throw new RuntimeException('The saved Instagram app ID (' . mb_substr($id, 0, 40) . ') is not an app ID: it is a long number.' . $where);
        }
        if ($id === trim((string) StudioSetting::get('app.meta.id', ''))) {
            throw new RuntimeException('The saved Instagram app ID is the Meta App ID. Instagram\'s own login has an ID of its own.' . $where);
        }
    }

    /**
     * 2026-12-09: Instagram's own sign-in, once it asks for the password
     * (force_reauth), often ends on the Instagram feed instead of coming back
     * (the user: "after i login ... it does not go back to axis"). So by default
     * the account already signed in on instagram.com in this browser is used:
     * Instagram only asks to Allow, and comes back. freshLogin() (Settings'
     * "another account" link) still asks for the password.
     */
    private bool $fresh = false;

    public function freshLogin(): static
    {
        $this->fresh = true;

        return $this;
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL . '?' . self::query(array_filter([
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => self::scopes(),
            'state' => $state,
            'force_reauth' => $this->fresh ? 'true' : null,
        ], fn ($v) => $v !== null));
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();
        // Instagram adds "#_" after the code; it is not part of it
        $code = preg_replace('/#_?$/', '', $code);

        $short = $this->http()->asForm()->post(self::TOKEN_URL, [
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirect,
            'code' => $code,
        ]);
        $first = (array) ($short->json('data.0') ?: $short->json() ?: []);
        if (! $short->successful() || empty($first['access_token'])) {
            throw $this->igError($short, 'Instagram did not give a sign-in token');
        }
        $permissions = $first['permissions'] ?? null;
        $permissions = is_array($permissions) ? implode(',', $permissions) : (string) $permissions;
        if ($permissions !== '' && ! str_contains($permissions, 'instagram_business_content_publish')) {
            throw new RuntimeException('Instagram signed you in, but posting was switched off on its permission screen. Press Connect again and leave "content publishing" on.');
        }

        // The sign-in token lasts an hour; the long-lived one 60 days (and is renewed).
        $long = $this->http()->get(self::GRAPH . '/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => $this->clientSecret(),
            'access_token' => (string) $first['access_token'],
        ]);
        if (! $long->successful() || ! $long->json('access_token')) {
            throw $this->igError($long, 'Instagram would not turn the sign-in into a lasting one');
        }
        $token = (string) $long->json('access_token');

        $me = $this->http()->get($this->graph() . '/me', [
            'fields' => 'user_id,username,name,profile_picture_url,account_type',
            'access_token' => $token,
        ]);
        $user = (array) ($me->json('data.0') ?: $me->json() ?: []);
        if (! $me->successful() || (empty($user['user_id']) && empty($user['id']))) {
            throw $this->igError($me, 'Instagram did not say which account signed in');
        }
        $type = strtoupper((string) ($user['account_type'] ?? ''));
        if ($type !== '' && ! in_array($type, self::PROFESSIONAL, true)) {
            throw new RuntimeException('@' . ($user['username'] ?? 'this account') . ' is a personal Instagram account, and Instagram lets apps post only to professional ones.'
                . ' In the Instagram app open Settings > Account type and tools > Switch to professional account, pick Creator, then press Connect again.');
        }

        // user_id is the professional account's id, the one the publishing calls take (id is only app-scoped)
        $igId = (string) (($user['user_id'] ?? '') ?: ($first['user_id'] ?? '') ?: $user['id']);
        $username = (string) ($user['username'] ?? '');

        return [$this->candidate('instagram', [
            'externalId' => $igId,
            'name' => (string) (($user['name'] ?? '') ?: ($username ?: 'Instagram account')),
            'username' => $username !== '' ? $username : null,
            'avatarUrl' => $user['profile_picture_url'] ?? null,
            'profileUrl' => $username !== '' ? 'https://www.instagram.com/' . $username : null,
            'accessToken' => $token,
            'tokenExpiresAt' => self::expiresIn(max(3600, (int) $long->json('expires_in', 5184000))),
            'scopes' => $permissions !== '' ? $permissions : self::scopes(),
            'meta' => array_filter([
                'app' => 'instagram',
                'accountType' => $type !== '' ? $type : null,
                'scopedId' => isset($user['id']) ? (string) $user['id'] : null,
                'tokenAt' => self::now()->getTimestamp(),
            ]),
        ])];
    }

    /**
     * Renews the 60-day token once it is a day old (Instagram refuses a
     * younger one) and has fewer than RENEW_DAYS days left. A token that has
     * run out, or one Instagram will not renew, ends the sign-in.
     */
    public function refreshIfNeeded(StudioAccount $a): void
    {
        if (! $a->tokenExpiresAt) {
            return;
        }
        if ($a->tokenExpiring(0)) {
            $this->signInEnded($a, 'The Instagram sign-in ran out (Instagram makes it last 60 days unless it is renewed). Reconnect the account in Studio > Settings, then retry.');
        }
        if (! $a->tokenExpiring(self::RENEW_DAYS * 24 * 60)) {
            return;
        }
        $issued = (int) (((array) $a->meta)['tokenAt'] ?? 0);
        $issuedAt = $issued > 0 ? Carbon::createFromTimestamp($issued, 'Asia/Manila') : $a->connectedAt;
        if ($issuedAt && $issuedAt->gt(self::now()->subDay())) {
            return;
        }

        try {
            $res = $this->http()->get(self::GRAPH . '/refresh_access_token', ['grant_type' => 'ig_refresh_token', 'access_token' => $this->token($a)]);
        } catch (ConnectionException $e) {
            if ($a->tokenExpiring(10)) {
                throw new RuntimeException('Could not reach Instagram to renew the sign-in; trying again shortly.', self::RETRY);
            }

            return;
        }
        if ($res->successful() && $res->json('access_token')) {
            $this->saveTokens($a, [
                'accessToken' => (string) $res->json('access_token'),
                'tokenExpiresAt' => self::expiresIn(max(3600, (int) $res->json('expires_in', 5184000))),
                'meta' => array_merge((array) $a->meta, ['tokenAt' => self::now()->getTimestamp()]),
            ]);

            return;
        }
        $error = $this->igError($res, 'Instagram would not renew the sign-in');
        if ($error->getCode() === self::RETRY) {
            if ($a->tokenExpiring(10)) {
                throw $error;
            }

            return;
        }
        $this->signInEnded($a, $error->getMessage() . ' Reconnect the account in Studio > Settings, then retry.');
    }

    // ------------------------------------------------------------------
    // Posting

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        $a = $t->account;
        $token = $this->token($a);
        $igId = (string) $a->externalId;
        $caption = $t->captionText();
        $files = self::files($t, $m);
        if ($files === [] && $t->linkData()) {
            throw self::noLinkPosts();
        }
        if ($files === []) {
            throw self::noWordsOnly();
        }
        if (count($files) > 1) {
            return $this->startCarousel($t, $files, $igId, $token);
        }
        $m = $files[0];

        if ($m->kind === 'image') {
            if (! $this->isJpeg($m)) {
                throw new RuntimeException('Instagram only takes JPEG photos through its API, and this one is ' . ($m->mime ?: 'not a JPEG')
                    . '. Export the photo as a JPEG (.jpg) and schedule it again.');
            }
            $res = $this->http()->asForm()->post($this->graph() . '/' . $igId . '/media', [
                'image_url' => $m->publicUrl(),
                'caption' => $caption,
                'access_token' => $token,
            ]);
            $container = (string) $res->json('id');
            if (! $res->successful() || $container === '') {
                throw $this->igError($res, 'Instagram would not take the photo');
            }

            return PublishResult::processing(['step' => 'ig_container', 'containerId' => $container, 'igUserId' => $igId], 10);
        }

        $size = $this->fileSize($m);
        if ($size > self::IG_MAX_BYTES) {
            throw new RuntimeException('Instagram takes videos of up to 300 MB; this one is ' . round($size / 1048576) . ' MB. Export it at a lower quality and retry.');
        }
        $seconds = self::seconds($m);
        if ($seconds !== null && $seconds < self::IG_MIN_SECONDS) {
            throw new RuntimeException('Instagram Reels must be at least 3 seconds long; this video is ' . round($seconds, 1) . ' s.');
        }

        // a signed link Instagram downloads the video from (it is good for 6 hours)
        $res = $this->http()->asForm()->post($this->graph() . '/' . $igId . '/media', [
            'media_type' => 'REELS',
            'video_url' => $m->publicUrl(),
            'caption' => $caption,
            'share_to_feed' => $this->flag($t, 'shareToFeed', true) ? 'true' : 'false',
            'access_token' => $token,
        ] + self::coverOffset($m));
        $container = (string) $res->json('id');
        if (! $res->successful() || $container === '') {
            throw $this->igError($res, 'Instagram would not start the Reel');
        }

        return PublishResult::processing(['step' => 'ig_container', 'containerId' => $container, 'igUserId' => $igId], 30);
    }

    /** Instagram fetches and works on the file; once the container is FINISHED it is published. */
    public function check(StudioPostTarget $t): PublishResult
    {
        $state = (array) $t->processing;
        if (($state['step'] ?? '') === 'ig_items') {
            return $this->checkCarouselItems($t, $state, $this->token($t->account));
        }
        $container = (string) ($state['containerId'] ?? '');
        if (($state['step'] ?? '') !== 'ig_container' || $container === '') {
            throw new RuntimeException('The Studio lost track of what Instagram was doing with this post. Check the account, then retry if it is not there.');
        }
        $token = $this->token($t->account);
        $igId = (string) (($state['igUserId'] ?? null) ?: $t->account->externalId);

        $res = $this->http()->get($this->graph() . '/' . $container, ['fields' => 'status_code,status', 'access_token' => $token]);
        if (! $res->successful()) {
            throw $this->igError($res, 'Instagram did not say how the upload is doing');
        }
        $code = strtoupper((string) $res->json('status_code'));
        if ($code === 'ERROR' || $code === 'EXPIRED') {
            $why = (string) $res->json('status', '');

            throw new RuntimeException('Instagram could not use the file (' . $code . ($why !== '' ? ': ' . $why : '')
                . '). Reels must be MP4 (H.264 + AAC), 3 s to 15 min and up to 300 MB, photos JPEG; fix the file and retry.');
        }
        if ($code === 'PUBLISHED') {
            // an earlier check published it but was cut off before saving
            return PublishResult::done($container, $t->account->profileUrl);
        }
        if ($code !== 'FINISHED') {
            return PublishResult::processing($state, 30);
        }

        $pub = $this->http()->asForm()->post($this->graph() . '/' . $igId . '/media_publish', ['creation_id' => $container, 'access_token' => $token]);
        $mediaId = (string) $pub->json('id');
        if (! $pub->successful() || $mediaId === '') {
            // 9007 / 2207027: "media is not ready yet"; ask again shortly
            if ((int) $pub->json('error.code') === 9007 || (int) $pub->json('error.error_subcode') === 2207027) {
                return PublishResult::processing($state, 30);
            }

            throw $this->igError($pub, 'Instagram would not publish the post');
        }

        try {
            $link = $this->http()->get($this->graph() . '/' . $mediaId, ['fields' => 'permalink', 'access_token' => $token]);
            $url = $link->successful() ? (string) $link->json('permalink', '') : '';
        } catch (ConnectionException $e) {
            $url = '';
        }

        return PublishResult::done($mediaId, $url !== '' ? $url : $t->account->profileUrl);
    }

    // ------------------------------------------------------------------
    // Numbers

    public function accountStats(StudioAccount $a): array
    {
        $token = $this->token($a);
        $igId = (string) $a->externalId;
        $res = $this->http()->get($this->graph() . '/' . $igId, ['fields' => 'followers_count,follows_count,media_count', 'access_token' => $token]);
        if (! $res->successful()) {
            throw $this->igError($res, 'Instagram did not give the account\'s numbers');
        }
        $v = array_filter([
            'followers' => self::count($res->json('followers_count')),
            'following' => self::count($res->json('follows_count')),
            'posts' => self::count($res->json('media_count')),
        ], fn ($n) => $n !== null);
        if (! $this->mayReadInsights($a)) {
            return [$v, 'Daily views, reach and interactions: switch on "Read views and reach" in Studio > Settings, then reconnect this Instagram account.'];
        }

        $today = self::now()->startOfDay();
        $yesterday = $today->copy()->subDay();
        [$day, $refused] = $this->insights($this->graph() . '/' . $igId . '/insights', ['views', 'reach', 'total_interactions'],
            ['period' => 'day', 'metric_type' => 'total_value', 'since' => $yesterday->getTimestamp(), 'until' => $today->getTimestamp()], $token);
        $v += array_filter([
            'dayViews' => $day['views'] ?? null,
            'dayReach' => $day['reach'] ?? null,
            'dayEngagements' => $day['total_interactions'] ?? null,
        ], fn ($n) => $n !== null);
        if (isset($v['dayViews']) || isset($v['dayReach']) || isset($v['dayEngagements'])) {
            $v['insightsDate'] = $yesterday->toDateString();
        }

        return [$v, $refused ? 'Instagram would not give the daily views (' . $refused . '). Reconnect so it gets instagram_business_manage_insights (Meta gives some only from 100 followers).' : null];
    }

    public function postMetrics(StudioPostTarget $t): array
    {
        $id = trim((string) $t->externalId);
        if ($id === '' || ! ctype_digit($id)) {
            return [[], 'Instagram gave no post id the Studio can read numbers for.'];
        }
        $a = $t->account;
        $token = $this->token($a);
        $res = $this->http()->get($this->graph() . '/' . $id, ['fields' => 'like_count,comments_count,shares_count,saved_count,total_views_count,media_product_type', 'access_token' => $token]);
        if (! $res->successful() && (int) $res->json('error.code') === 100) {
            // a version without the April 2026 fields
            $res = $this->http()->get($this->graph() . '/' . $id, ['fields' => 'like_count,comments_count,media_product_type', 'access_token' => $token]);
        }
        if (! $res->successful()) {
            throw $this->igError($res, 'Instagram did not give the post\'s numbers');
        }
        $m = [
            'likes' => self::count($res->json('like_count')),
            'comments' => self::count($res->json('comments_count')),
            'shares' => self::count($res->json('shares_count')),
            'saves' => self::count($res->json('saved_count')),
            'views' => self::count($res->json('total_views_count')),
        ];
        if (! $this->mayReadInsights($a)) {
            return [array_filter($m, fn ($n) => $n !== null), 'Reach (and photo views): switch on "Read views and reach" in Studio > Settings, then reconnect this Instagram account.'];
        }

        $ins = $this->http()->get($this->graph() . '/' . $id . '/insights', ['metric' => 'views,reach,saved,shares', 'access_token' => $token]);
        if (! $ins->successful()) {
            return [array_filter($m, fn ($n) => $n !== null), 'Instagram would not give reach (' . $ins->status() . ': ' . mb_substr((string) $ins->json('error.message', ''), 0, 120)
                . '). Reconnect so it gets instagram_business_manage_insights.'];
        }
        $v = self::values($ins);
        $m['reach'] = $v['reach'] ?? null;
        foreach (['views' => 'views', 'saves' => 'saved', 'shares' => 'shares'] as $key => $metric) {
            $n = $v[$metric] ?? null;
            if ($n !== null && ($m[$key] === null || $n > $m[$key])) {
                $m[$key] = $n;
            }
        }

        return [array_filter($m, fn ($n) => $n !== null), null];
    }

    // ------------------------------------------------------------------

    /** The account's sign-in has the insights permission (or, when Instagram did not say, Settings asks for it). */
    private function mayReadInsights(StudioAccount $a): bool
    {
        $scopes = (string) $a->scopes;

        return $scopes !== '' ? str_contains($scopes, self::INSIGHT_SCOPE) : self::insightsOn();
    }

    /**
     * The day's insights, {metric: value}: all at once, else one by one (Meta
     * refuses the whole call when one metric is unknown to it).
     *
     * @return array{0: array<string, int|null>, 1: ?string}
     */
    private function insights(string $url, array $metrics, array $params, string $token): array
    {
        $ask = fn (array $names) => $this->http()->get($url, $params + ['metric' => implode(',', $names), 'access_token' => $token]);
        $res = $ask($metrics);
        if ($res->successful()) {
            return [self::values($res), null];
        }
        if ($res->status() === 401 || (int) $res->json('error.code') === 190) {
            throw $this->igError($res, 'Instagram did not give the daily views');
        }
        $out = [];
        $refused = null;
        foreach ($metrics as $m) {
            $one = $ask([$m]);
            if ($one->successful()) {
                $out += self::values($one);
            } else {
                $refused = $refused ?? ($one->status() . ': ' . mb_substr((string) ($one->json('error.message') ?: ''), 0, 120));
            }
        }

        return [$out, $out === [] ? $refused : null];
    }

    /** {name: value} from an /insights answer: a day's last value, or a total_value's total. */
    private static function values(Response $res): array
    {
        $out = [];
        foreach ((array) $res->json('data', []) as $row) {
            $values = (array) ($row['values'] ?? []);
            $value = $values !== [] ? data_get(end($values), 'value') : data_get($row, 'total_value.value');
            if (is_array($value)) {
                $value = array_sum(array_filter($value, 'is_numeric'));
            }
            $out[(string) ($row['name'] ?? '')] = self::count($value);
        }

        return $out;
    }

    private static function count($v): ?int
    {
        return is_numeric($v) ? max(0, (int) $v) : null;
    }

    private function isJpeg(StudioMedia $m): bool
    {
        $mime = strtolower((string) $m->mime);
        if ($mime !== '') {
            return in_array($mime, ['image/jpeg', 'image/jpg', 'image/pjpeg'], true);
        }

        return in_array($m->extension(), ['jpg', 'jpeg'], true);
    }

    /**
     * Instagram's errors come two ways: the sign-in's {error_type, code,
     * error_message} and the Graph API's {error: {code, message}}.
     */
    /** For InstagramCarousel. */
    private function carouselError(Response $res, string $what): RuntimeException
    {
        return $this->igError($res, $what);
    }

    private function igError(Response $res, string $what): RuntimeException
    {
        $code = (int) ($res->json('error.code') ?: $res->json('code'));
        $message = trim((string) ($res->json('error.error_user_msg') ?: $res->json('error.message') ?: $res->json('error_message')
            ?: (is_string($res->json('error')) ? ($res->json('error_description') ?: $res->json('error')) : '') ?: self::snippet($res->body())));
        $kind = 0;
        $hint = '';
        if ($res->status() >= 500 || $res->status() === 429 || in_array($code, self::TRANSIENT_CODES, true) || $res->json('error.is_transient') === true) {
            $kind = self::RETRY;
        } elseif ($code === 190 || $res->status() === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The Instagram sign-in for this account has expired or was taken back: reconnect it in Studio > Settings.';
        } elseif ($code === 10 || ($code >= 200 && $code < 300)) {
            $hint = ' The account did not give the Studio permission for this: reconnect it and allow everything Instagram asks for.';
        } elseif (stripos($message, 'platform app') !== false || stripos($message, 'redirect') !== false) {
            $hint = ' Check the Instagram app ID/secret and that the redirect address is in Business login settings > OAuth redirect URIs.';
        }

        return new RuntimeException($what . ' (' . $res->status() . ($message !== '' ? ': ' . $message : '') . ').' . $hint, $kind);
    }
}
