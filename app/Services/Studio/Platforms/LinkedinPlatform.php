<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A LinkedIn member's own profile, through a self-serve developer app
 * ("Sign In with LinkedIn using OpenID Connect" + "Share on LinkedIn"). The
 * token lasts 60 days and a self-serve app gets no refresh token, so the
 * account has to be reconnected when it runs out.
 *
 * Videos go up in the byte ranges LinkedIn hands out, are finalized with
 * the parts' ETags, and the post is made once LinkedIn says the video is
 * AVAILABLE. Photos are uploaded and posted at once.
 *
 * Target options: `title` (the video or photo's title on the post).
 */
class LinkedinPlatform extends StudioPlatform
{
    public const AUTHORIZE_URL = 'https://www.linkedin.com/oauth/v2/authorization';

    public const TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';

    public const API = 'https://api.linkedin.com';

    public const SCOPES = 'openid profile w_member_social';

    public const VERSION = '202608';

    public function __construct(string $app = 'linkedin')
    {
        parent::__construct($app);
    }

    /**
     * LinkedIn's "little text format": these characters must be escaped or the
     * post is cut short there. Hashtags become LinkedIn hashtags. (Moved here
     * from the LinkedIn module's own posting, removed on 2026-12-02.)
     */
    public static function littleText(string $text): string
    {
        $text = str_replace("\r\n", "\n", $text);
        $escaped = preg_replace('/([\\\\|{}@\[\]()<>#*_~])/u', '\\\\$1', $text);

        return (string) preg_replace_callback('/(^|[\s(])\\\\#([\p{L}\p{N}_]+)/u', fn ($m) => $m[1] . '{hashtag|\\#|' . $m[2] . '}', (string) $escaped);
    }

    public function version(): string
    {
        return (string) StudioSetting::get('app.linkedin.version', self::VERSION);
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL . '?' . self::query([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'state' => $state,
            'scope' => self::SCOPES,
        ]);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();

        $res = $this->http()->asForm()->post(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirect,
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw $this->linkedinError($res, 'LinkedIn did not give a sign-in token');
        }
        $token = (string) $res->json('access_token');

        $me = $this->http()->withToken($token)->get(self::API . '/v2/userinfo');
        if (! $me->successful() || ! $me->json('sub')) {
            throw $this->linkedinError($me, 'LinkedIn did not say who signed in');
        }
        $name = (string) ($me->json('name') ?: trim($me->json('given_name') . ' ' . $me->json('family_name')));

        return [$this->candidate('linkedin', [
            'externalId' => (string) $me->json('sub'),
            'name' => $name !== '' ? $name : 'LinkedIn member',
            'avatarUrl' => $me->json('picture'),
            'accessToken' => $token,
            'tokenExpiresAt' => self::expiresIn(max(3600, (int) $res->json('expires_in', 5184000))),
            'scopes' => (string) $res->json('scope', self::SCOPES),
        ])];
    }

    /** No refresh tokens for a self-serve app: a sign-in that runs out has to be done again. */
    public function refreshIfNeeded(StudioAccount $a): void
    {
        if ($a->tokenExpiring(10)) {
            $this->signInEnded($a, 'The LinkedIn sign-in ran out (LinkedIn makes it last 60 days). Reconnect the account in Studio > Accounts, then retry.');
        }
    }

    public function publish(StudioPostTarget $t, StudioMedia $m): PublishResult
    {
        $token = $this->token($t->account);
        $owner = 'urn:li:person:' . $t->account->externalId;

        if ($m->kind === 'image') {
            $init = $this->rest($token)->post(self::API . '/rest/images?action=initializeUpload', ['initializeUploadRequest' => ['owner' => $owner]]);
            $upload = (string) $init->json('value.uploadUrl');
            $image = (string) $init->json('value.image');
            if (! $init->successful() || $upload === '' || $image === '') {
                throw $this->linkedinError($init, 'LinkedIn would not take the photo');
            }
            $size = $this->fileSize($m);
            $put = $this->http(self::UPLOAD_TIMEOUT)->withToken($token)->withBody($this->bytes($m, 0, $size), (string) ($m->mime ?: 'image/jpeg'))->put($upload);
            if (! $put->successful()) {
                throw $this->linkedinError($put, 'The photo failed to upload to LinkedIn');
            }
            $urn = $this->post($t, $token, $owner, $image);

            return PublishResult::done($urn, self::postUrl($urn));
        }

        $size = $this->fileSize($m);
        $init = $this->rest($token)->post(self::API . '/rest/videos?action=initializeUpload', ['initializeUploadRequest' => [
            'owner' => $owner,
            'fileSizeBytes' => $size,
            'uploadCaptions' => false,
            'uploadThumbnail' => false,
        ]]);
        $video = (string) $init->json('value.video');
        $instructions = (array) $init->json('value.uploadInstructions', []);
        if (! $init->successful() || $video === '' || $instructions === []) {
            throw $this->linkedinError($init, 'LinkedIn would not start the video upload');
        }

        $etags = [];
        foreach ($instructions as $i => $part) {
            $first = (int) data_get($part, 'firstByte', 0);
            $last = (int) data_get($part, 'lastByte', $size - 1);
            $put = $this->http(self::UPLOAD_TIMEOUT)->withToken($token)
                ->withBody($this->bytes($m, $first, $last - $first + 1), 'application/octet-stream')
                ->put((string) data_get($part, 'uploadUrl'));
            $etag = (string) $put->header('etag');
            if (! $put->successful() || $etag === '') {
                throw $this->linkedinError($put, 'The video failed to upload to LinkedIn (part ' . ($i + 1) . ' of ' . count($instructions) . ')');
            }
            $etags[] = $etag;
            $this->stillWorking($t);
        }

        $fin = $this->rest($token)->post(self::API . '/rest/videos?action=finalizeUpload', ['finalizeUploadRequest' => [
            'video' => $video,
            'uploadToken' => (string) $init->json('value.uploadToken', ''),
            'uploadedPartIds' => $etags,
        ]]);
        if (! $fin->successful()) {
            throw $this->linkedinError($fin, 'LinkedIn took the video but would not finish it');
        }

        return PublishResult::processing(['step' => 'li_video', 'video' => $video, 'author' => $owner], 20);
    }

    public function check(StudioPostTarget $t): PublishResult
    {
        $state = (array) $t->processing;
        $video = (string) ($state['video'] ?? '');
        if ($video === '') {
            throw new RuntimeException('The Studio lost track of this LinkedIn video. Check the profile, then retry if it is not there.');
        }
        $token = $this->token($t->account);

        $res = $this->rest($token)->get(self::API . '/rest/videos/' . rawurlencode($video));
        if (! $res->successful()) {
            throw $this->linkedinError($res, 'LinkedIn did not say how the video is doing');
        }
        $status = (string) $res->json('status');
        if ($status === 'PROCESSING_FAILED') {
            $why = (string) $res->json('processingFailureReason', '');

            throw new RuntimeException('LinkedIn could not process the video' . ($why !== '' ? ' (' . $why . ')' : '')
                . '. LinkedIn takes MP4 videos of 3 s to 30 min and up to 5 GB; fix it and retry.');
        }
        if ($status !== 'AVAILABLE') {
            return PublishResult::processing($state, 20);
        }

        $urn = $this->post($t, $token, (string) (($state['author'] ?? null) ?: 'urn:li:person:' . $t->account->externalId), $video);

        return PublishResult::done($urn, self::postUrl($urn));
    }

    // ------------------------------------------------------------------

    /** Makes the post itself; returns its urn (urn:li:share:... or urn:li:ugcPost:...). */
    private function post(StudioPostTarget $t, string $token, string $author, string $mediaUrn): string
    {
        $media = ['id' => $mediaUrn];
        $title = trim((string) $this->option($t, 'title', ''));
        if ($title !== '') {
            $media = ['title' => mb_substr($title, 0, 200)] + $media;
        }
        $res = $this->rest($token)->post(self::API . '/rest/posts', [
            'author' => $author,
            'commentary' => self::littleText($t->captionText()),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'content' => ['media' => $media],
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ]);
        if ($res->status() !== 201 && ! $res->successful()) {
            throw $this->linkedinError($res, 'LinkedIn refused the post');
        }
        $urn = (string) ($res->header('x-restli-id') ?: $res->header('x-linkedin-id') ?: $res->json('id'));
        if ($urn === '') {
            throw new RuntimeException('LinkedIn accepted the post but did not say its id. Check the profile before retrying.');
        }

        return $urn;
    }

    private static function postUrl(string $urn): string
    {
        return 'https://www.linkedin.com/feed/update/' . $urn . '/';
    }

    private function rest(string $token)
    {
        return $this->http()->withToken($token)
            ->withHeaders(['LinkedIn-Version' => $this->version(), 'X-Restli-Protocol-Version' => '2.0.0'])
            ->acceptJson()->asJson();
    }

    private function linkedinError(Response $res, string $what): RuntimeException
    {
        $message = (string) ($res->json('message') ?: $res->json('error_description') ?: (is_string($res->json('error')) ? $res->json('error') : '') ?: self::snippet($res->body()));
        $kind = 0;
        $hint = '';
        if ($res->status() >= 500 || $res->status() === 429) {
            $kind = self::RETRY;
        } elseif ($res->status() === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The LinkedIn sign-in was refused: reconnect the account in Studio > Accounts.';
        } elseif (str_contains($message, 'NONEXISTENT_VERSION') || str_contains($message, 'VERSION_MISSING')) {
            $hint = ' LinkedIn no longer takes API version ' . $this->version() . ': save a month from the past year (e.g. '
                . self::now()->subMonths(3)->format('Ym') . ') as the LinkedIn API version in Studio > Settings.';
        }

        return new RuntimeException($what . ' (' . $res->status() . ($message !== '' ? ': ' . $message : '') . ').' . $hint, $kind);
    }
}
