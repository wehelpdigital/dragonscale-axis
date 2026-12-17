<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\StudioLinks;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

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
 *
 * Since 2026-12-14 a post may have words only (no `content`) or 2 to 20 photos
 * (a MultiImage post: each photo through the Images API, then
 * content.multiImage.images[{id}],
 * https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/multiimage-post-api;
 * text-only: https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/posts-api).
 *
 * A link post (2026-12-18) is an article post: content.article {source, title,
 * description, thumbnail}. The Posts API does not read the page itself ("Article"
 * posts, https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/posts-api),
 * so the title, words and picture come from the link's preview (StudioLinkPreview),
 * the picture uploaded through the Images API; a picture that cannot be fetched
 * leaves the card without one, never the post undone.
 *
 * LinkedinPagesPlatform (2026-12-09) posts the same way for company Pages:
 * it overrides owner(), place(), scopes(), connect() and refreshIfNeeded().
 */
class LinkedinPlatform extends StudioPlatform
{
    public const AUTHORIZE_URL = 'https://www.linkedin.com/oauth/v2/authorization';

    public const TOKEN_URL = 'https://www.linkedin.com/oauth/v2/accessToken';

    public const API = 'https://api.linkedin.com';

    public const SCOPES = 'openid profile w_member_social';

    /** LinkedIn's API version (a month); each one is live for about a year. 202611 runs to November 2027. */
    public const VERSION = '202611';

    /** LinkedIn takes JPG, PNG and GIF photos of up to this many pixels. */
    public const MAX_PIXELS = 36152320;

    /** A link post's preview picture: the most fetched, and how long it may take (2026-12-18). */
    public const THUMB_MAX_BYTES = 8 * 1024 * 1024;

    public const THUMB_TIMEOUT = 15;

    /** How a link's picture host is looked up (tests set it; the real lookup otherwise). */
    public static $resolveHost = null;

    /** Checks of a video LinkedIn will not describe (a share-only token may not read it back) before giving up. */
    public const BLIND_TRIES = 30;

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

        return (string) preg_replace_callback('/(^|[\s(])\\\\#((?:[\p{L}\p{N}]|\\\\_)+)/u', fn ($m) => $m[1] . '{hashtag|\\#|' . $m[2] . '}', (string) $escaped);
    }

    public function version(): string
    {
        return (string) StudioSetting::get('app.linkedin.version', self::VERSION);
    }

    /** The permissions the sign-in asks for. */
    public function scopes(): string
    {
        return self::SCOPES;
    }

    /** Who a post and its photo or video belong to: the member who signed in (a Page for LinkedinPagesPlatform). */
    protected function owner(StudioAccount $a): string
    {
        return 'urn:li:person:' . $a->externalId;
    }

    /** Where the admin looks for the post in an error message: "profile" (a Page for LinkedinPagesPlatform). */
    protected function place(): string
    {
        return 'profile';
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL . '?' . self::query([
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'state' => $state,
            'scope' => $this->scopes(),
        ]);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $res = $this->exchangeCode($code, $redirect);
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

    /** Trades the callback's code for LinkedIn's token answer (access_token, expires_in, scope; refresh_token for approved apps). */
    protected function exchangeCode(string $code, string $redirect): Response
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

        return $res;
    }

    /** No refresh tokens for a self-serve app: a sign-in that runs out has to be done again. */
    public function refreshIfNeeded(StudioAccount $a): void
    {
        if ($a->tokenExpiring(10)) {
            $this->signInEnded($a, 'The LinkedIn sign-in ran out (LinkedIn makes it last 60 days). Reconnect the account in Studio > Accounts, then retry.');
        }
    }

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        $token = $this->token($t->account);
        $owner = $this->owner($t->account);
        $files = self::files($t, $m);

        if ($files === [] && ($link = $t->linkData()) && ($source = StudioLinks::linkFor($t))) {
            // a link post (2026-12-18): an article with the link's title, words and picture
            $urn = $this->send($t, $token, $owner, ['article' => $this->article($t, $token, $owner, $link, $source)]);

            return PublishResult::done($urn, self::postUrl($urn));
        }
        if ($files === []) {
            // words only (2026-12-14): a post with no content
            $urn = $this->send($t, $token, $owner, null);

            return PublishResult::done($urn, self::postUrl($urn));
        }
        if (count($files) > 1) {
            // 2026-12-14: a MultiImage post (2 to 20 photos)
            self::photosOnly($files, (int) config('studio.platforms.' . $t->platform . '.images', 20), 'LinkedIn');
            $images = [];
            foreach ($files as $i => $f) {
                $images[] = ['id' => $this->uploadPhoto($token, $owner, $f, ' (photo ' . ($i + 1) . ' of ' . count($files) . ')')];
                $this->stillWorking($t);
            }
            $urn = $this->send($t, $token, $owner, ['multiImage' => ['images' => $images]]);

            return PublishResult::done($urn, self::postUrl($urn));
        }
        $m = $files[0];

        if ($m->kind === 'image') {
            $image = $this->uploadPhoto($token, $owner, $m);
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
            // no Authorization header here: LinkedIn's docs say the video upload call must not carry the token
            $put = $this->http(self::UPLOAD_TIMEOUT)
                ->withBody($this->bytes($m, $first, $last - $first + 1), 'application/octet-stream')
                ->put((string) data_get($part, 'uploadUrl'));
            $etag = trim((string) $put->header('etag'), '" ');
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

        return PublishResult::processing(['step' => 'li_video', 'video' => $video, 'author' => $owner, 'finalizedAt' => self::now()->getTimestamp()], 20);
    }

    public function check(StudioPostTarget $t): PublishResult
    {
        $state = (array) $t->processing;
        $video = (string) ($state['video'] ?? '');
        if ($video === '') {
            throw new RuntimeException('The Studio lost track of this LinkedIn video. Check the ' . $this->place() . ', then retry if it is not there.');
        }
        $token = $this->token($t->account);

        $res = $this->rest($token)->get(self::API . '/rest/videos/' . rawurlencode($video));
        if ($res->status() === 403) {
            // A token with only w_member_social may not read the video back:
            // post it once LinkedIn has had time to process it, and again while
            // LinkedIn says it is not ready yet.
            return $this->postWhenReady($t, $token, $state, $video);
        }
        if (! $res->successful()) {
            throw $this->linkedinError($res, 'LinkedIn did not say how the video is doing');
        }
        $status = (string) $res->json('status');
        if ($status === 'PROCESSING_FAILED') {
            $why = (string) $res->json('processingFailureReason', '');

            throw new RuntimeException('LinkedIn could not process the video' . ($why !== '' ? ' (' . $why . ')' : '')
                . '. LinkedIn takes MP4 videos of 3 s to 30 min and up to 500 MB; fix it and retry.');
        }
        if ($status !== 'AVAILABLE') {
            return PublishResult::processing($state, 20);
        }

        $urn = $this->post($t, $token, (string) (($state['author'] ?? null) ?: $this->owner($t->account)), $video);

        return PublishResult::done($urn, self::postUrl($urn));
    }

    // ------------------------------------------------------------------

    /** The video's post when LinkedIn will not say how the video is doing. */
    private function postWhenReady(StudioPostTarget $t, string $token, array $state, string $video): PublishResult
    {
        $since = (int) ($state['finalizedAt'] ?? 0);
        if ($since > 0 && self::now()->getTimestamp() - $since < 60) {
            return PublishResult::processing($state, 30);
        }
        $tries = (int) ($state['blindTries'] ?? 0);
        try {
            $urn = $this->post($t, $token, (string) (($state['author'] ?? null) ?: $this->owner($t->account)), $video);
        } catch (RuntimeException $e) {
            $notYet = $e->getCode() !== self::SIGNED_OUT
                && preg_match('/process|not\s+(yet\s+)?(ready|available)|WAITING_UPLOAD|MEDIA_ASSET|AVAILABLE|upload/i', $e->getMessage());
            if ($notYet && $tries < self::BLIND_TRIES) {
                return PublishResult::processing(['blindTries' => $tries + 1] + $state, 30);
            }
            throw $e;
        }

        return PublishResult::done($urn, self::postUrl($urn));
    }

    /**
     * The photo as LinkedIn takes it: JPG, PNG or GIF. Anything else (a WebP
     * from the AI or an upload) is turned into a PNG, keeping see-through parts.
     *
     * @return array{0: string, 1: string} bytes and type
     */
    protected function photo(StudioMedia $m): array
    {
        return $this->asImage($this->bytes($m, 0, $this->fileSize($m)), (string) $m->mime);
    }

    /** Picture bytes as LinkedIn takes them (JPG, PNG or GIF; others turned into a PNG): [bytes, type]. */
    protected function asImage(string $bytes, string $mime): array
    {
        $info = @getimagesizefromstring($bytes);
        $mime = strtolower((string) (($info['mime'] ?? null) ?: strtok($mime, ';')));
        if ($info && $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new RuntimeException('LinkedIn takes photos of up to 36 million pixels; this one is ' . $info[0] . ' x ' . $info[1] . '. Make it smaller and retry.');
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return [$bytes, $mime];
        }
        $img = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if (! $img) {
            throw new RuntimeException('LinkedIn takes only JPG, PNG and GIF photos, and this ' . ($mime ?: 'file') . ' could not be turned into one here. Export it as PNG or JPG and retry.');
        }
        imagesavealpha($img, true);
        ob_start();
        imagepng($img, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return [$png, 'image/png'];
    }

    /** A photo through the Images API; returns its urn (urn:li:image:...). */
    protected function uploadPhoto(string $token, string $owner, StudioMedia $m, string $which = ''): string
    {
        return $this->uploadImage($token, $owner, fn () => $this->photo($m), $which);
    }

    /** Picture bytes ($picture() → [bytes, type]) through the Images API; returns its urn. */
    protected function uploadImage(string $token, string $owner, callable $picture, string $which = ''): string
    {
        $init = $this->rest($token)->post(self::API . '/rest/images?action=initializeUpload', ['initializeUploadRequest' => ['owner' => $owner]]);
        $upload = (string) $init->json('value.uploadUrl');
        $image = (string) $init->json('value.image');
        if (! $init->successful() || $upload === '' || $image === '') {
            throw $this->linkedinError($init, 'LinkedIn would not take the photo' . $which);
        }
        [$bytes, $mime] = $picture();
        $put = $this->http(self::UPLOAD_TIMEOUT)->withToken($token)->withBody($bytes, $mime)->put($upload);
        if (! $put->successful()) {
            throw $this->linkedinError($put, 'The photo failed to upload to LinkedIn' . $which);
        }

        return $image;
    }

    /**
     * A link post's article (2026-12-18): source = the link as it goes out, title (LinkedIn
     * needs one: the preview's, else the site's name, else the host), description when the
     * preview has words, thumbnail = the preview picture uploaded (left out when it cannot be).
     */
    protected function article(StudioPostTarget $t, string $token, string $owner, array $link, string $source): array
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) ($link['title'] ?? '')));
        if ($title === '') {
            $title = trim((string) ($link['site'] ?? '')) ?: (string) preg_replace('/^www\./i', '', (string) parse_url($source, PHP_URL_HOST));
        }
        $article = ['source' => $source, 'title' => mb_substr($title, 0, 200)];
        $about = trim((string) preg_replace('/\s+/u', ' ', (string) ($link['description'] ?? '')));
        if ($about !== '') {
            $article['description'] = mb_strlen($about) > 250 ? rtrim(mb_substr($about, 0, 249)) . '…' : $about;
        }
        $picture = trim((string) ($link['image'] ?? ''));
        if ($picture !== '') {
            try {
                // fetched first: LinkedIn is asked for an upload only once there is a picture to send
                $image = $this->asImage(...$this->fetchPicture($picture));
                $article['thumbnail'] = $this->uploadImage($token, $owner, fn () => $image, ' (the link\'s picture)');
            } catch (Throwable $e) {
                Log::warning('Studio LinkedIn: the link post went out without its picture', ['targetId' => $t->id, 'image' => mb_substr($picture, 0, 300), 'error' => $e->getMessage()]);
            }
        }

        return $article;
    }

    /**
     * A link's preview picture from its own site: [bytes, type]. Only a public http(s)
     * address (never this server's own network: the address comes from someone else's
     * page), at most THUMB_MAX_BYTES, a few redirects that stay public.
     */
    protected function fetchPicture(string $url): array
    {
        self::publicAddress($url);
        $res = Http::timeout(self::THUMB_TIMEOUT)->withOptions([
            'allow_redirects' => ['max' => 3, 'protocols' => ['http', 'https'], 'on_redirect' => function ($request, $response, $uri) {
                self::publicAddress((string) $uri);
            }],
        ])->withHeaders(['Accept' => 'image/*'])->get($url);
        if (! $res->successful()) {
            throw new RuntimeException('The link\'s picture answered ' . $res->status() . '.');
        }
        $bytes = (string) $res->body();
        if ($bytes === '' || strlen($bytes) > self::THUMB_MAX_BYTES) {
            throw new RuntimeException('The link\'s picture is empty or too big.');
        }
        if (! @getimagesizefromstring($bytes)) {
            throw new RuntimeException('The link\'s picture is not a picture.');
        }

        return [$bytes, (string) $res->header('Content-Type')];
    }

    /** Throws unless the address is http(s) on a host that is not a private, local or reserved one. */
    public static function publicAddress(string $url): void
    {
        $p = parse_url($url);
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if (! $p || ! in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || $host === '') {
            throw new RuntimeException('The link\'s picture has no web address.');
        }
        if ($host === 'localhost' || preg_match('/\.(localhost|local|internal|lan|home)$/', $host)) {
            throw new RuntimeException('The link\'s picture is on a private address.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (array) ((self::$resolveHost ?? 'gethostbynamel')($host) ?: []);
        if ($ips === []) {
            throw new RuntimeException('The link\'s picture host was not found.');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('The link\'s picture is on a private address.');
            }
        }
    }

    /** Makes the post with one photo or video; returns its urn (urn:li:share:... or urn:li:ugcPost:...). */
    protected function post(StudioPostTarget $t, string $token, string $author, string $mediaUrn): string
    {
        $media = ['id' => $mediaUrn];
        $title = trim((string) $this->option($t, 'title', ''));
        if ($title !== '') {
            $media = ['title' => mb_substr($title, 0, 200)] + $media;
        }

        return $this->send($t, $token, $author, ['media' => $media]);
    }

    /** Makes the post: $content null = words only, ['media' => ...], ['multiImage' => ...] or ['article' => ...]; returns its urn. */
    protected function send(StudioPostTarget $t, string $token, string $author, ?array $content): string
    {
        $body = [
            'author' => $author,
            'commentary' => self::littleText($t->captionText()),
            'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
        ];
        if ($content !== null) {
            $body['content'] = $content;
        }
        $res = $this->rest($token)->post(self::API . '/rest/posts', $body + [
            'lifecycleState' => 'PUBLISHED',
            'isReshareDisabledByAuthor' => false,
        ]);
        if ($res->status() !== 201 && ! $res->successful()) {
            throw $this->linkedinError($res, 'LinkedIn refused the post');
        }
        $urn = (string) ($res->header('x-restli-id') ?: $res->header('x-linkedin-id') ?: $res->json('id'));
        if ($urn === '') {
            throw new RuntimeException('LinkedIn accepted the post but did not say its id. Check the ' . $this->place() . ' before retrying.');
        }

        return $urn;
    }

    protected static function postUrl(string $urn): string
    {
        return 'https://www.linkedin.com/feed/update/' . $urn . '/';
    }

    protected function rest(string $token)
    {
        return $this->http()->withToken($token)
            ->withHeaders(['LinkedIn-Version' => $this->version(), 'X-Restli-Protocol-Version' => '2.0.0'])
            ->acceptJson()->asJson();
    }

    /** More to say about a refusal (LinkedinPagesPlatform: the Page role). */
    protected function refusalHint(Response $res): string
    {
        return '';
    }

    protected function linkedinError(Response $res, string $what): RuntimeException
    {
        $message = (string) ($res->json('message') ?: $res->json('error_description') ?: (is_string($res->json('error')) ? $res->json('error') : '') ?: self::snippet($res->body()));
        $kind = 0;
        $hint = '';
        if ($res->status() >= 500 || $res->status() === 429) {
            $kind = self::RETRY;
        } elseif ($res->status() === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The LinkedIn sign-in was refused: reconnect the account in Studio > Accounts.';
        } elseif ($res->status() === 426 || in_array((string) $res->json('code'), ['NONEXISTENT_VERSION', 'VERSION_MISSING'], true)
            || str_contains($message, 'NONEXISTENT_VERSION')) {
            // LinkedIn makes no December version
            $month = self::now()->subMonths(3);
            if ($month->month === 12) {
                $month = $month->subMonth();
            }
            $hint = ' LinkedIn no longer takes API version ' . $this->version() . ': save a newer month (e.g. '
                . $month->format('Ym') . ') as the LinkedIn API version in Studio > Settings, or leave the box empty.';
        } else {
            $hint = $this->refusalHint($res);
        }

        return new RuntimeException($what . ' (' . $res->status() . ($message !== '' ? ': ' . $message : '') . ').' . $hint, $kind);
    }
}
