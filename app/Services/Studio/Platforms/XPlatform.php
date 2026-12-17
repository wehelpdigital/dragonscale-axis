<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Services\Studio\StudioLinks;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * X (Twitter) accounts, through an OAuth 2.0 app with PKCE (the controller
 * keeps the verifier between the redirect and the callback). Access tokens
 * last 2 hours; offline.access gives a refresh token, and each renewal may
 * hand back a new one, which replaces the old.
 *
 * Media goes up with the v2 chunked upload (initialize, append pieces of up
 * to 5 MB, finalize), the video is processed, then the post is made. X
 * charges per post (about $0.015 each) from prepaid credits.
 */
class XPlatform extends StudioPlatform
{
    public const AUTHORIZE_URL = 'https://x.com/i/oauth2/authorize';

    public const API = 'https://api.x.com/2';

    public const SCOPES = 'tweet.read tweet.write users.read media.write offline.access';

    /** Bytes per append: X takes up to 5 MB. */
    public const CHUNK_BYTES = 4 * 1024 * 1024;

    public static int $chunkBytes = self::CHUNK_BYTES;

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** X takes photos of up to 5 MB. */
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(string $app = 'x')
    {
        parent::__construct($app);
    }

    public function usesPkce(): bool
    {
        return true;
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();
        if ($codeChallenge === null || $codeChallenge === '') {
            throw new RuntimeException('Signing in with X needs a PKCE code challenge.');
        }

        return self::AUTHORIZE_URL . '?' . self::query([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'state' => $state,
            'scope' => self::SCOPES,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ]);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();
        if ($verifier === null || $verifier === '') {
            throw new RuntimeException('The X sign-in lost its PKCE verifier (the session ran out?). Start connecting again.');
        }

        $res = $this->tokenRequest([
            'code' => $code,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
            'client_id' => $this->clientId(),
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw $this->xError($res, 'X did not give a sign-in token');
        }
        $token = (string) $res->json('access_token');

        $me = $this->http()->withToken($token)->get(self::API . '/users/me', ['user.fields' => 'profile_image_url']);
        if (! $me->successful() || ! $me->json('data.id')) {
            throw $this->xError($me, 'X did not say who signed in');
        }
        $username = (string) $me->json('data.username', '');

        return [$this->candidate('x', [
            'externalId' => (string) $me->json('data.id'),
            'name' => (string) ($me->json('data.name') ?: $username),
            'username' => $username !== '' ? $username : null,
            'avatarUrl' => $me->json('data.profile_image_url'),
            'profileUrl' => $username !== '' ? 'https://x.com/' . $username : null,
            'accessToken' => $token,
            'refreshToken' => $res->json('refresh_token') ?: null,
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 7200)),
            'scopes' => (string) $res->json('scope', self::SCOPES),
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
        if ($refresh === '') {
            $this->signInEnded($a, 'The X sign-in ran out and X gave no way to renew it. Reconnect the account in Studio > Accounts, then retry.');
        }

        $res = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $this->clientId()]);
        if ($res->serverError() || $res->status() === 429) {
            throw new RuntimeException('X could not renew the sign-in just now (' . $res->status() . ').', self::RETRY);
        }
        if (! $res->successful() || ! $res->json('access_token')) {
            $this->signInEnded($a, 'X would not renew the sign-in (' . $this->problem($res) . '). Reconnect the account in Studio > Accounts, then retry.');
        }

        $fields = [
            'accessToken' => (string) $res->json('access_token'),
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 7200)),
        ];
        if ($res->json('refresh_token')) {
            $fields['refreshToken'] = (string) $res->json('refresh_token');
        }
        $this->saveTokens($a, $fields);
    }

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        $token = $this->token($t->account);
        $files = self::files($t, $m);
        if ($files === []) {
            // words only (2026-12-14): POST /2/tweets takes text with no media (https://docs.x.com/x-api/posts/create-post)
            return $this->tweet($t, $token, []);
        }
        if (count($files) > 1) {
            // 2026-12-14: several photos in one post (up to config images; X's docs allow more)
            self::photosOnly($files, (int) config('studio.platforms.x.images', 4), 'X');
            $ids = [];
            foreach ($files as $f) {
                $ids[] = $this->uploadPhoto($token, $f);
                $this->stillWorking($t);
            }

            return $this->tweet($t, $token, $ids);
        }
        $m = $files[0];
        $mime = strtolower((string) $m->mime);

        if ($m->kind === 'image') {
            $res = $this->photoUpload($token, $m);

            return $this->afterProcessing($t, $token, (string) $res->json('data.id'), (array) $res->json('data.processing_info', []));
        }
        $type = in_array($mime, ['video/mp4', 'video/quicktime'], true) ? $mime : 'video/mp4';
        $category = 'tweet_video';

        $size = $this->fileSize($m);
        $init = $this->http()->withToken($token)->acceptJson()->asJson()->post(self::API . '/media/upload/initialize', [
            'media_type' => $type,
            'total_bytes' => $size,
            'media_category' => $category,
        ]);
        $mediaId = (string) $init->json('data.id');
        if (! $init->successful() || $mediaId === '') {
            throw $this->xError($init, 'X would not start the upload');
        }

        foreach (self::pieces($size, static::$chunkBytes) as $i => [$offset, $length]) {
            $res = $this->http(self::UPLOAD_TIMEOUT)->withToken($token)->acceptJson()
                ->attach('media', $this->bytes($m, $offset, $length), 'media.' . $m->extension())
                ->post(self::API . '/media/upload/' . $mediaId . '/append', ['segment_index' => (string) $i]);
            if (! $res->successful()) {
                throw $this->xError($res, 'The video failed to upload to X');
            }
            $this->stillWorking($t);
        }

        $fin = $this->http()->withToken($token)->acceptJson()->send('POST', self::API . '/media/upload/' . $mediaId . '/finalize');
        if (! $fin->successful()) {
            throw $this->xError($fin, 'X took the file but would not finish it');
        }

        return $this->afterProcessing($t, $token, $mediaId, (array) $fin->json('data.processing_info', []));
    }

    public function check(StudioPostTarget $t): PublishResult
    {
        $mediaId = (string) (((array) $t->processing)['mediaId'] ?? '');
        if ($mediaId === '') {
            throw new RuntimeException('The Studio lost track of this X upload. Check the account, then retry if it is not there.');
        }
        $token = $this->token($t->account);

        $res = $this->http()->withToken($token)->acceptJson()->get(self::API . '/media/upload', ['command' => 'STATUS', 'media_id' => $mediaId]);
        if (! $res->successful()) {
            throw $this->xError($res, 'X did not say how the video is doing');
        }

        return $this->afterProcessing($t, $token, $mediaId, (array) $res->json('data.processing_info', []));
    }

    // ------------------------------------------------------------------

    /** A photo goes up in one request (POST /2/media/upload), as X's docs say for images. */
    private function photoUpload(string $token, StudioMedia $m): Response
    {
        $mime = strtolower((string) $m->mime);
        if (! in_array($mime, self::IMAGE_TYPES, true)) {
            throw new RuntimeException('X takes JPEG, PNG or WebP photos; this one is ' . ($mime ?: 'of an unknown type') . '. Export it as a JPEG and retry.');
        }
        $size = $this->fileSize($m);
        if ($size > self::IMAGE_MAX_BYTES) {
            throw new RuntimeException('X takes photos of up to 5 MB; this one is ' . round($size / 1048576, 1) . ' MB. Export it as a JPEG and retry.');
        }
        $res = $this->http(self::UPLOAD_TIMEOUT)->withToken($token)->acceptJson()
            ->attach('media', $this->bytes($m, 0, $size), 'media.' . $m->extension(), ['Content-Type' => $mime])
            ->post(self::API . '/media/upload', ['media_category' => 'tweet_image', 'media_type' => $mime]);
        if (! $res->successful() || (string) $res->json('data.id') === '') {
            throw $this->xError($res, 'The photo failed to upload to X');
        }

        return $res;
    }

    /** One of several photos: uploaded, and ready (a photo is never processed for long). */
    private function uploadPhoto(string $token, StudioMedia $m): string
    {
        $res = $this->photoUpload($token, $m);
        if (strtolower((string) $res->json('data.processing_info.state', 'succeeded')) === 'failed') {
            throw new RuntimeException('X could not use the photo "' . $m->name . '". Export it as a JPEG and retry.');
        }

        return (string) $res->json('data.id');
    }

    /** Whether the words carry one of these addresses already. */
    private static function hasAddress(string $text, array $links): bool
    {
        foreach (StudioLinks::findUrls($text) as [$url]) {
            foreach (array_filter($links) as $link) {
                if (StudioLinks::sameAddress($url, $link)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The post itself, with the words and these media ids (none = words only). */
    private function tweet(StudioPostTarget $t, string $token, array $mediaIds): PublishResult
    {
        $body = $mediaIds ? ['media' => ['media_ids' => array_values($mediaIds)]] : [];
        $text = $t->captionText();
        // a link post (2026-12-18): X draws the card from the address in the words
        $link = $mediaIds ? null : StudioLinks::linkFor($t);
        if ($link !== null && ! self::hasAddress($text, [$link, (string) ($t->linkData()['url'] ?? '')])) {
            $text = trim($text . "\n\n" . $link);
        }
        if ($text !== '') {
            $body = ['text' => $text] + $body;
        }
        $res = $this->http()->withToken($token)->acceptJson()->asJson()->post(self::API . '/tweets', $body);
        $id = (string) $res->json('data.id');
        if (! $res->successful() || $id === '') {
            throw $this->xError($res, 'X refused the post');
        }

        return PublishResult::done($id, 'https://x.com/i/status/' . $id);
    }

    /** Posts once X has the media ready; otherwise says when to look again. */
    private function afterProcessing(StudioPostTarget $t, string $token, string $mediaId, array $info): PublishResult
    {
        $state = strtolower((string) ($info['state'] ?? 'succeeded'));
        if ($state === 'failed') {
            $why = (string) (data_get($info, 'error.message') ?: data_get($info, 'error.name') ?: 'no reason given');

            throw new RuntimeException('X could not process the video (' . $why . '). X takes MP4 (H.264 + AAC) videos of up to 140 s; fix it and retry.');
        }
        if ($state !== 'succeeded') {
            return PublishResult::processing(['step' => 'x_media', 'mediaId' => $mediaId], (int) ($info['check_after_secs'] ?? 5));
        }

        return $this->tweet($t, $token, [$mediaId]);
    }

    private function tokenRequest(array $form): Response
    {
        return $this->http()->asForm()
            ->withHeaders(['Authorization' => 'Basic ' . base64_encode($this->clientId() . ':' . $this->clientSecret())])
            ->post(self::API . '/oauth2/token', $form);
    }

    private function problem(Response $res): string
    {
        $message = (string) ($res->json('detail') ?: $res->json('errors.0.message') ?: $res->json('error_description') ?: $res->json('title')
            ?: (is_string($res->json('error')) ? $res->json('error') : '') ?: self::snippet($res->body()));

        return $res->status() . ($message !== '' ? ': ' . $message : '');
    }

    private function xError(Response $res, string $what): RuntimeException
    {
        $said = strtolower($res->body());
        if ($res->status() === 402 || str_contains($said, 'usage-capped')
            || ($res->status() === 403 && (str_contains($said, 'credit') || str_contains($said, 'client-not-enrolled') || str_contains($said, 'client-forbidden')))) {
            // not worth retrying: nothing changes until credits are added (or the spending limit resets)
            return new RuntimeException($what . ': the X developer account has no credits left, or reached its spending limit (' . $this->problem($res)
                . '). X charges per post (about $0.015, $0.20 with a link): add credits, or raise the spending limit, at console.x.com, then retry.');
        }
        $kind = 0;
        $hint = '';
        if ($res->status() >= 500 || $res->status() === 429) {
            $kind = self::RETRY;
        } elseif ($res->status() === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The X sign-in was refused: reconnect the account in Studio > Accounts.';
        }

        return new RuntimeException($what . ' (' . $this->problem($res) . ').' . $hint, $kind);
    }
}
