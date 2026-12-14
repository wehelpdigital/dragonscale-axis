<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * TikTok accounts, through TikTok's Content Posting API. Access tokens last
 * 2 hours; the refresh token lasts 180 days and is replaced on every renewal
 * (the new one must be saved, the old one stops working).
 *
 * Every post asks creator_info first: TikTok requires the privacy chosen to
 * be one it offers that account right now. An app TikTok has not audited
 * yet may only post SELF_ONLY (private) videos. Photos need a verified
 * website domain, so only videos go out from here.
 *
 * Target options: `mode` (direct | inbox, default direct: inbox sends it to
 * the creator's TikTok inbox to finish there), `privacy` (required for
 * direct: one of creator_info's privacy_level_options), `disableComment`,
 * `disableDuet`, `disableStitch`, `aiGenerated`.
 */
class TiktokPlatform extends StudioPlatform
{
    public const AUTHORIZE_URL = 'https://www.tiktok.com/v2/auth/authorize/';

    public const API = 'https://open.tiktokapis.com/v2';

    public const SCOPES = 'user.info.basic,video.publish,video.upload';

    /** Asked for too when Settings' "read TikTok stats" is on (app.tiktok.stats): view/like counts of public videos. */
    public const STATS_SCOPE = 'video.list';

    public static function scopes(): string
    {
        return self::SCOPES . (\App\Models\StudioSetting::get('app.tiktok.stats') ? ',' . self::STATS_SCOPE : '');
    }

    /** Bytes per chunk: TikTok takes 5 to 64 MB (the last one up to 128 MB). */
    public const CHUNK_BYTES = 10 * 1024 * 1024;

    public static int $chunkBytes = self::CHUNK_BYTES;

    public function __construct(string $app = 'tiktok')
    {
        parent::__construct($app);
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL . '?' . self::query([
            'client_key' => $this->clientId(),
            'scope' => self::scopes(),
            'response_type' => 'code',
            'redirect_uri' => $redirect,
            'state' => $state,
        ]);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();

        $res = $this->http()->asForm()->post(self::API . '/oauth/token/', [
            'client_key' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirect,
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw $this->tiktokError($res, 'TikTok did not give a sign-in token');
        }
        $token = (string) $res->json('access_token');
        // The admin can switch permissions off on TikTok's consent screen: without posting, the account is no use here.
        $granted = array_filter(array_map('trim', explode(',', (string) $res->json('scope', ''))));
        if ($granted !== [] && ! array_intersect(['video.publish', 'video.upload'], $granted)) {
            throw new RuntimeException('TikTok signed you in but posting was switched off. Press Connect again and leave every permission TikTok asks for switched on.');
        }

        $me = $this->http()->withToken($token)->get(self::API . '/user/info/', ['fields' => 'open_id,union_id,avatar_url,display_name']);
        if (! $me->successful() || ! $this->ok($me)) {
            throw $this->tiktokError($me, 'TikTok did not say who signed in');
        }
        $user = (array) $me->json('data.user', []);
        $openId = (string) (($user['open_id'] ?? null) ?: $res->json('open_id'));
        if ($openId === '') {
            throw new RuntimeException('TikTok signed you in but did not say which account it is. Try connecting again.');
        }

        return [$this->candidate('tiktok', [
            'externalId' => $openId,
            'name' => (string) (($user['display_name'] ?? '') ?: 'TikTok account'),
            'avatarUrl' => $user['avatar_url'] ?? null,
            'accessToken' => $token,
            'refreshToken' => $res->json('refresh_token') ?: null,
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 7200)),
            'refreshExpiresAt' => self::expiresIn($res->json('refresh_expires_in', 0)),
            'scopes' => (string) $res->json('scope', self::scopes()),
            'meta' => array_filter(['unionId' => $user['union_id'] ?? null]),
        ])];
    }

    public function refreshIfNeeded(StudioAccount $a): void
    {
        if (! $a->tokenExpiring(10)) {
            return;
        }
        $this->requireConfigured();
        $this->renewAlone($a, fn () => $this->renew($a));
    }

    private function renew(StudioAccount $a): void
    {
        $refresh = (string) $a->refreshToken;
        if ($refresh === '' || ($a->refreshExpiresAt && $a->refreshExpiresAt->isPast())) {
            $this->signInEnded($a, 'The TikTok sign-in ran out (TikTok makes it last 180 days). Reconnect the account in Studio > Accounts, then retry.');
        }

        $res = $this->http()->asForm()->post(self::API . '/oauth/token/', [
            'client_key' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
        ]);
        if ($res->serverError() || $res->status() === 429) {
            throw new RuntimeException('TikTok could not renew the sign-in just now (' . $res->status() . ').', self::RETRY);
        }
        if (! $res->successful() || ! $res->json('access_token')) {
            $this->signInEnded($a, 'TikTok would not renew the sign-in (' . $this->problem($res) . '). Reconnect the account in Studio > Accounts, then retry.');
        }

        // The refresh token rotates: the old one is dead from now on.
        $fields = [
            'accessToken' => (string) $res->json('access_token'),
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 7200)),
        ];
        if ($res->json('refresh_token')) {
            $fields['refreshToken'] = (string) $res->json('refresh_token');
            $fields['refreshExpiresAt'] = self::expiresIn($res->json('refresh_expires_in', 0)) ?? $a->refreshExpiresAt;
        }
        $this->saveTokens($a, $fields);
    }

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        // Photo posts stay off (2026-12-14 check): TikTok takes photos only by PULL_FROM_URL from a verified
        // domain or URL prefix, never as an upload
        // (https://developers.tiktok.com/doc/content-posting-api-reference-photo-post).
        if (! $m) {
            throw new RuntimeException('TikTok needs a video: it does not take a post with words only. Add a video, or take TikTok off this post.');
        }
        $files = self::files($t, $m);
        if (count($files) > 1) {
            throw new RuntimeException('TikTok takes one video per post from the Studio, not several files. Give TikTok its own video, or take it off this post.');
        }
        $m = $files[0];
        if ($m->kind !== 'video') {
            throw new RuntimeException('TikTok photo posts cannot go out from the Studio (TikTok only takes photos from a verified website domain). Post a video, or add the photo in the TikTok app.');
        }
        $a = $t->account;
        $token = $this->token($a);

        $mode = strtolower((string) $this->option($t, 'mode', 'direct'));
        if (! in_array($mode, ['direct', 'inbox'], true)) {
            throw new RuntimeException('TikTok posting mode must be "direct" or "inbox" (it is "' . $mode . '").');
        }

        $creator = $this->api($token)->withBody('{}', 'application/json; charset=UTF-8')->post(self::API . '/post/publish/creator_info/query/');
        if (! $creator->successful() || ! $this->ok($creator)) {
            throw $this->tiktokError($creator, 'TikTok would not let this account post right now');
        }
        $username = (string) $creator->json('data.creator_username', '');
        if ($username !== '' && $username !== (string) $a->username) {
            $a->forceFill(['username' => mb_substr($username, 0, 150), 'profileUrl' => 'https://www.tiktok.com/@' . $username])->save();
        }

        $postInfo = null;
        if ($mode === 'direct') {
            $allowed = array_values(array_map('strval', (array) $creator->json('data.privacy_level_options', [])));
            $privacy = strtoupper(trim((string) $this->option($t, 'privacy', '')));
            if ($privacy === '' || ! in_array($privacy, $allowed, true)) {
                throw new RuntimeException('Choose who can see this TikTok: ' . ($allowed !== [] ? implode(', ', $allowed) : 'TikTok offered no choice')
                    . ($privacy !== '' ? ' ("' . $privacy . '" is not one of them for this account)' : '')
                    . '. An app TikTok has not audited yet can only post SELF_ONLY (private) videos.');
            }
            $max = (int) $creator->json('data.max_video_post_duration_sec', 0);
            $seconds = self::seconds($m);
            if ($max > 0 && $seconds !== null && $seconds > $max) {
                throw new RuntimeException('This TikTok account can post videos of up to ' . $max . ' s; this one is ' . round($seconds) . ' s. Trim it and retry.');
            }
            $postInfo = [
                'title' => self::utf16Cut($t->captionText(), 2200),
                'privacy_level' => $privacy,
                'disable_comment' => $this->flag($t, 'disableComment', false),
                'disable_duet' => $this->flag($t, 'disableDuet', false),
                'disable_stitch' => $this->flag($t, 'disableStitch', false),
                'brand_content_toggle' => false,
                'brand_organic_toggle' => false,
                'is_aigc' => $this->flag($t, 'aiGenerated', false),
            ];
            // a reel made from a design: the cover is the frame with everything in (studio-reel.js)
            $cover = self::coverMs($m);
            if ($cover > 0) {
                $postInfo['video_cover_timestamp_ms'] = $cover;
            }
        }

        $size = $this->fileSize($m);
        [$chunkSize, $count] = self::chunkPlan($size, static::$chunkBytes);
        $body = ['source_info' => [
            'source' => 'FILE_UPLOAD',
            'video_size' => $size,
            'chunk_size' => $chunkSize,
            'total_chunk_count' => $count,
        ]];
        if ($postInfo !== null) {
            $body = ['post_info' => $postInfo] + $body;
        }

        $init = $this->postJson($token, self::API . ($mode === 'direct' ? '/post/publish/video/init/' : '/post/publish/inbox/video/init/'), $body);
        $publishId = (string) $init->json('data.publish_id');
        $uploadUrl = (string) $init->json('data.upload_url');
        if (! $init->successful() || ! $this->ok($init) || $publishId === '' || $uploadUrl === '') {
            throw $this->tiktokError($init, 'TikTok would not start the upload');
        }

        // TikTok takes MP4, MOV and WebM, and wants the upload to say which
        $type = strtolower(trim((string) strtok((string) $m->mime, ';')));
        $type = in_array($type, ['video/mp4', 'video/quicktime', 'video/webm'], true) ? $type : 'video/mp4';
        for ($i = 0; $i < $count; $i++) {
            $first = $i * $chunkSize;
            $length = $i === $count - 1 ? $size - $first : $chunkSize;
            $put = $this->http(self::UPLOAD_TIMEOUT)
                ->withHeaders(['Content-Range' => 'bytes ' . $first . '-' . ($first + $length - 1) . '/' . $size])
                ->withBody($this->bytes($m, $first, $length), $type)
                ->put($uploadUrl);
            if (! in_array($put->status(), [200, 201, 206], true)) {
                throw new RuntimeException('The video failed to upload to TikTok (part ' . ($i + 1) . ' of ' . $count . ', ' . $this->problem($put) . ').', $put->serverError() ? self::RETRY : 0);
            }
            $this->stillWorking($t);
        }

        return PublishResult::processing(['step' => 'tiktok', 'publishId' => $publishId, 'mode' => $mode, 'username' => $username ?: $a->username], 15);
    }

    /**
     * What TikTok lets this account post right now. TikTok's content
     * guidelines ask the composer to show the creator's nickname and only the
     * privacy choices this returns (with none picked in advance).
     */
    public function creatorInfo(StudioAccount $a): array
    {
        $this->refreshIfNeeded($a);
        $res = $this->api($this->token($a))->withBody('{}', 'application/json; charset=UTF-8')->post(self::API . '/post/publish/creator_info/query/');
        if (! $res->successful() || ! $this->ok($res)) {
            throw $this->tiktokError($res, 'TikTok would not say what this account may post');
        }

        return [
            'nickname' => (string) $res->json('data.creator_nickname', ''),
            'username' => (string) $res->json('data.creator_username', ''),
            'avatar' => (string) $res->json('data.creator_avatar_url', ''),
            'privacy' => array_values(array_map('strval', (array) $res->json('data.privacy_level_options', []))),
            'commentDisabled' => (bool) $res->json('data.comment_disabled', false),
            'duetDisabled' => (bool) $res->json('data.duet_disabled', false),
            'stitchDisabled' => (bool) $res->json('data.stitch_disabled', false),
            'maxSeconds' => (int) $res->json('data.max_video_post_duration_sec', 0),
        ];
    }

    public function check(StudioPostTarget $t): PublishResult
    {
        $state = (array) $t->processing;
        $publishId = (string) ($state['publishId'] ?? '');
        if ($publishId === '') {
            throw new RuntimeException('The Studio lost track of this TikTok upload. Check the TikTok account, then retry if it is not there.');
        }

        $res = $this->postJson($this->token($t->account), self::API . '/post/publish/status/fetch/', ['publish_id' => $publishId]);
        if (! $res->successful() || ! $this->ok($res)) {
            throw $this->tiktokError($res, 'TikTok did not say how the upload is doing');
        }
        $status = (string) $res->json('data.status');

        if ($status === 'PUBLISH_COMPLETE' || $status === 'SEND_TO_USER_INBOX') {
            // (sic: TikTok's own spelling) empty for a private post
            $ids = array_values((array) $res->json('data.publicaly_available_post_id', []));
            $postId = (string) ($ids[0] ?? '');
            $username = (string) (($state['username'] ?? null) ?: $t->account->username);
            $url = ($postId !== '' && $username !== '') ? 'https://www.tiktok.com/@' . ltrim($username, '@') . '/video/' . $postId : null;

            return PublishResult::done($postId !== '' ? $postId : $publishId, $url);
        }
        if ($status === 'FAILED') {
            $reason = (string) $res->json('data.fail_reason', 'no reason given');

            throw new RuntimeException('TikTok could not post the video (' . str_replace('_', ' ', $reason) . ').' . self::failHint($reason));
        }

        return PublishResult::processing($state, 15);
    }

    // ------------------------------------------------------------------

    /**
     * [chunk_size, total_chunk_count] as TikTok counts them: a file up to one
     * chunk goes whole; otherwise floor(size / chunk) chunks, the last one
     * taking the remainder.
     */
    public static function chunkPlan(int $size, int $chunk): array
    {
        $chunk = max(1, $chunk);
        if ($size <= $chunk) {
            return [$size, 1];
        }

        return [$chunk, intdiv($size, $chunk)];
    }

    private function api(string $token)
    {
        return $this->http()->withToken($token)->acceptJson()->asJson();
    }

    /** A JSON request as TikTok's docs write it (Content-Type: application/json; charset=UTF-8). */
    private function postJson(string $token, string $url, array $body): Response
    {
        return $this->api($token)
            ->withBody((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=UTF-8')
            ->post($url);
    }

    /** At most $max UTF-16 units (how TikTok counts a title), never splitting an emoji. */
    public static function utf16Cut(string $text, int $max): string
    {
        $units = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        if (strlen($units) <= $max * 2) {
            return $text;
        }
        $units = substr($units, 0, $max * 2);
        $last = unpack('v', substr($units, -2))[1];
        if ($last >= 0xD800 && $last <= 0xDBFF) {
            $units = substr($units, 0, -2);
        }

        return mb_convert_encoding($units, 'UTF-8', 'UTF-16LE');
    }

    /** TikTok answers {"error": {"code": "ok"}} when all went well. */
    private function ok(Response $res): bool
    {
        $code = $res->json('error.code');

        return $code === null || $code === 'ok';
    }

    private function problem(Response $res): string
    {
        $code = (string) ($res->json('error.code') ?: (is_string($res->json('error')) ? $res->json('error') : ''));
        $message = (string) ($res->json('error.message') ?: $res->json('error_description') ?: ($code === '' ? self::snippet($res->body()) : ''));

        return $res->status() . ($code !== '' && $code !== 'ok' ? ' ' . $code : '') . ($message !== '' ? ': ' . $message : '');
    }

    private function tiktokError(Response $res, string $what): RuntimeException
    {
        $code = (string) $res->json('error.code', '');
        $kind = 0;
        $hint = '';
        if ($res->status() >= 500 || $res->status() === 429 || in_array($code, ['rate_limit_exceeded', 'internal_error'], true)) {
            $kind = self::RETRY;
        } elseif ($res->status() === 401 || in_array($code, ['access_token_invalid', 'scope_not_authorized', 'scope_permission_missed'], true)) {
            $kind = self::SIGNED_OUT;
            $hint = ' Reconnect the TikTok account in Studio > Accounts (and allow every permission TikTok asks for).';
        } elseif ($code === 'unaudited_client_can_only_post_to_private_accounts') {
            $hint = ' Until TikTok audits the app, the TikTok account itself must be private (TikTok app > Settings and privacy > Privacy > Private account), and the video must be "Only me" (SELF_ONLY).';
        } elseif ($code === 'privacy_level_option_mismatch') {
            $hint = ' Pick one of the privacy choices TikTok offers this account (until TikTok audits the app: "Only me", SELF_ONLY).';
        } elseif (str_starts_with($code, 'spam_risk') || $code === 'reached_active_user_cap') {
            $hint = ' TikTok is limiting posts from this account or app for now; try again later.';
        }

        return new RuntimeException($what . ' (' . $this->problem($res) . ').' . $hint, $kind);
    }

    private static function failHint(string $reason): string
    {
        return match (true) {
            str_contains($reason, 'check_failed') => ' The video does not meet TikTok\'s rules (MP4/H.264, 3 s to 10 min, at least 360 px, 23 to 60 fps). Fix it and retry.',
            str_starts_with($reason, 'spam_risk') => ' TikTok is limiting posts from this account for now; try again later.',
            $reason === 'auth_removed' => ' The account took the Studio\'s access back: reconnect it.',
            default => ' Check the TikTok app, then retry.',
        };
    }
}
