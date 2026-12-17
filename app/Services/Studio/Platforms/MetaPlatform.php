<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\StudioLinks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Facebook Pages and Instagram professional accounts, through one Meta app
 * and the Graph API. One sign-in lists every Page the admin manages and the
 * Instagram account linked to each; both post with the Page's token (a Page
 * token from a long-lived user token does not expire).
 *
 * Videos go up with Meta's resumable upload (rupload.facebook.com) in pieces
 * read from storage; photos and regular Facebook videos are pulled by Meta
 * from a signed link to the file.
 *
 * Target options: facebook `as` (reel | video, default reel), `title` (regular
 * video); instagram `shareToFeed` (default true).
 *
 * Since 2026-12-14 a post may have no file (a Page post with words only;
 * Instagram refuses it) or several photos (a Page post with the photos attached;
 * an Instagram carousel, InstagramCarousel).
 */
class MetaPlatform extends StudioPlatform
{
    use InstagramCarousel;

    public const VERSION = 'v27.0';

    public const SCOPES = 'pages_show_list,pages_read_engagement,pages_manage_posts,instagram_basic,instagram_content_publish,business_management';

    /** Asked for too when Settings' "read views and reach" is on (studio setting app.meta.insights). */
    public const INSIGHT_SCOPES = 'read_insights,instagram_manage_insights';

    /** Bytes per rupload request. */
    public const PIECE_BYTES = 20 * 1024 * 1024;

    public static int $pieceBytes = self::PIECE_BYTES;

    /** Graph error codes for "too many calls / temporarily down": worth another try. */
    private const TRANSIENT_CODES = [1, 2, 4, 17, 32, 341, 613];

    private const REEL_SECONDS = [3, 90];

    private const IG_MIN_SECONDS = 3;

    private const IG_MAX_BYTES = 300 * 1024 * 1024;

    public function __construct(string $app = 'meta')
    {
        parent::__construct($app);
    }

    /** The sign-in's permissions: posting, plus views and reach when Settings asks for them. */
    public static function scopes(): string
    {
        return self::SCOPES . (StudioSetting::get('app.meta.insights') ? ',' . self::INSIGHT_SCOPES : '');
    }

    public function version(): string
    {
        return (string) StudioSetting::get('app.meta.version', self::VERSION);
    }

    private function graph(): string
    {
        return 'https://graph.facebook.com/' . $this->version();
    }

    /**
     * A Facebook Login for Business configuration ID (Settings, optional). Apps
     * made with a Page use case sign in through Login for Business, which
     * prefers a configuration (its permissions and assets) over the scope list.
     */
    public function configId(): string
    {
        return trim((string) StudioSetting::get('app.meta.configId', ''));
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();
        $params = [
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'state' => $state,
            'response_type' => 'code',
        ];
        $params += $this->configId() !== ''
            ? ['config_id' => $this->configId(), 'override_default_response_type' => 'true']
            : ['scope' => self::scopes()];

        return 'https://www.facebook.com/' . $this->version() . '/dialog/oauth?' . self::query($params);
    }

    /**
     * Facebook's sign-in page answers a wrong App ID only with "This content
     * isn't available", so the pair is tried first with an app token request.
     * Only a clear refusal stops the sign-in: Facebook being slow or busy lets
     * it go ahead.
     */
    public function checkApp(): void
    {
        $this->requireConfigured();
        try {
            $res = $this->http(15)->get($this->graph() . '/oauth/access_token', [
                'client_id' => $this->clientId(),
                'client_secret' => $this->clientSecret(),
                'grant_type' => 'client_credentials',
            ]);
        } catch (ConnectionException $e) {
            return;
        }
        if ($res->successful()) {
            return;
        }
        $code = (int) $res->json('error.code');
        $said = trim((string) $res->json('error.message'));
        $copy = ' In your Meta app open App settings > Basic and copy the App ID and App Secret from there (not the "Instagram app ID" of the Instagram use case, and not a Business or Page ID). Save them under Platform apps below, then press Connect again.';
        if ($code === 101) {
            throw new RuntimeException('Facebook does not know the saved App ID (' . $this->clientId() . ').' . $copy);
        }
        if (stripos($said, 'client secret') !== false) {
            throw new RuntimeException('The saved App Secret does not belong to App ID ' . $this->clientId() . '.' . $copy);
        }
        if ($res->status() >= 500 || $res->status() === 429 || in_array($code, self::TRANSIENT_CODES, true)) {
            return;
        }

        throw new RuntimeException('Facebook refused the saved Meta app (' . $res->status() . ($said !== '' ? ': ' . $said : '') . ').' . $copy);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();

        $short = $this->http()->get($this->graph() . '/oauth/access_token', [
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'client_secret' => $this->clientSecret(),
            'code' => $code,
        ]);
        if (! $short->successful() || ! $short->json('access_token')) {
            throw $this->graphError($short, 'Facebook did not give a sign-in token');
        }

        // The short-lived user token lasts an hour; Page tokens taken from a
        // long-lived one never run out.
        $long = $this->http()->get($this->graph() . '/oauth/access_token', [
            'grant_type' => 'fb_exchange_token',
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'fb_exchange_token' => (string) $short->json('access_token'),
        ]);
        if (! $long->successful() || ! $long->json('access_token')) {
            throw $this->graphError($long, 'Facebook would not turn the sign-in into a lasting one');
        }
        $userToken = (string) $long->json('access_token');

        $pages = [];
        $res = $this->http()->get($this->graph() . '/me/accounts', [
            'fields' => 'id,name,access_token,picture{url},instagram_business_account{id,username,name,profile_picture_url}',
            'limit' => 100,
            'access_token' => $userToken,
        ]);
        for ($round = 0; $round < 10; $round++) {
            if (! $res->successful()) {
                throw $this->graphError($res, 'Facebook did not list your Pages');
            }
            foreach ((array) $res->json('data', []) as $page) {
                $pages[] = (array) $page;
            }
            $next = (string) $res->json('paging.next', '');
            if ($next === '') {
                break;
            }
            $res = $this->http()->get($next);
        }

        $out = [];
        foreach ($pages as $page) {
            $pageId = (string) ($page['id'] ?? '');
            $pageToken = (string) ($page['access_token'] ?? '');
            if ($pageId === '' || $pageToken === '') {
                continue;
            }
            $pageName = (string) ($page['name'] ?? $pageId);
            $out[] = $this->candidate('facebook', [
                'externalId' => $pageId,
                'name' => $pageName,
                'avatarUrl' => data_get($page, 'picture.data.url'),
                'profileUrl' => 'https://www.facebook.com/' . $pageId,
                'accessToken' => $pageToken,
                'scopes' => self::scopes(),
                'meta' => ['pageId' => $pageId],
            ]);

            $ig = (array) ($page['instagram_business_account'] ?? []);
            if (! empty($ig['id'])) {
                $username = (string) ($ig['username'] ?? '');
                $out[] = $this->candidate('instagram', [
                    'externalId' => (string) $ig['id'],
                    'name' => (string) (($ig['name'] ?? '') ?: ($username ?: $pageName)),
                    'username' => $username ?: null,
                    'avatarUrl' => $ig['profile_picture_url'] ?? null,
                    'profileUrl' => $username !== '' ? 'https://www.instagram.com/' . $username : null,
                    'accessToken' => $pageToken,
                    'scopes' => self::scopes(),
                    'meta' => ['pageId' => $pageId, 'pageName' => $pageName],
                ]);
            }
        }

        if ($out === []) {
            throw new RuntimeException('Facebook signed you in but gave no Page. When Facebook asks, pick the Pages (and Instagram accounts) to share, and make sure you are an admin of them; then connect again.');
        }

        return $out;
    }

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        $files = self::files($t, $m);
        if ($t->platform === 'instagram') {
            if ($files === [] && $t->linkData()) {
                throw self::noLinkPosts();
            }
            if ($files === []) {
                throw self::noWordsOnly();
            }
            if (count($files) > 1) {
                return $this->startCarousel($t, $files, (string) $t->account->externalId, $this->token($t->account));
            }

            return $this->publishInstagram($t, $files[0]);
        }
        if ($files === []) {
            return $this->publishFacebookWords($t);
        }
        if (count($files) > 1) {
            return $this->publishFacebookAlbum($t, $files);
        }

        return $this->publishFacebook($t, $files[0]);
    }

    public function check(StudioPostTarget $t): PublishResult
    {
        $state = (array) $t->processing;

        return match ($state['step'] ?? '') {
            'fb_reel' => $this->checkReel($t, $state),
            'ig_items' => $this->checkCarouselItems($t, $state, $this->token($t->account)),
            'ig_container' => $this->checkContainer($t, $state),
            default => throw new RuntimeException('The Studio lost track of what Facebook was doing with this post. Check the Page, then retry if it is not there.'),
        };
    }

    // ------------------------------------------------------------------
    // Facebook Page

    private function pageOf(StudioPostTarget $t): string
    {
        $a = $t->account;

        return (string) ((($a->meta ?? [])['pageId'] ?? null) ?: $a->externalId);
    }

    /**
     * A Page post with words only (2026-12-14): POST /{page-id}/feed with the
     * message; Facebook answers its id, PAGEID_POSTID
     * (https://developers.facebook.com/docs/pages-api/posts).
     * A link post (2026-12-18): the same call with `link` (the real address,
     * StudioLinks::linkFor), from which Facebook draws the link's preview card
     * (a YouTube address plays in the feed); the message may be left out.
     */
    private function publishFacebookWords(StudioPostTarget $t): PublishResult
    {
        $link = StudioLinks::linkFor($t);
        $message = $t->captionText();
        $form = ['access_token' => $this->token($t->account)];
        if ($message !== '' || ! $link) {
            $form = ['message' => $message] + $form;
        }
        if ($link) {
            $form = ['link' => $link] + $form;
        }
        $res = $this->http()->asForm()->post($this->graph() . '/' . $this->pageOf($t) . '/feed', $form);
        $id = (string) $res->json('id');
        if (! $res->successful() || $id === '') {
            throw $this->graphError($res, $link ? 'Facebook would not post the link' : 'Facebook would not post the words');
        }

        return PublishResult::done($id, 'https://www.facebook.com/' . $id);
    }

    /**
     * Several photos in one Page post (2026-12-14), as Meta's Page Photos reference
     * says ("Uploading an unpublished photo",
     * https://developers.facebook.com/docs/graph-api/reference/page/photos): each photo
     * up with published=false (Facebook keeps it about a day), then one feed post
     * with the message and attached_media[i] = {"media_fbid": id}
     * (https://developers.facebook.com/docs/graph-api/reference/page/feed).
     */
    private function publishFacebookAlbum(StudioPostTarget $t, array $files): PublishResult
    {
        self::photosOnly($files, (int) config('studio.platforms.facebook.images', 10), 'Facebook');
        $token = $this->token($t->account);
        $page = $this->pageOf($t);
        $attached = [];
        foreach ($files as $i => $f) {
            $res = $this->http()->asForm()->post($this->graph() . '/' . $page . '/photos', [
                'url' => $f->publicUrl(),
                'published' => 'false',
                'access_token' => $token,
            ]);
            $id = (string) $res->json('id');
            if (! $res->successful() || $id === '') {
                throw $this->graphError($res, 'Facebook would not take photo ' . ($i + 1) . ' of ' . count($files));
            }
            $attached[] = json_encode(['media_fbid' => $id]);
            $this->stillWorking($t);
        }
        $res = $this->http()->asForm()->post($this->graph() . '/' . $page . '/feed', [
            'message' => $t->captionText(),
            'attached_media' => $attached,
            'access_token' => $token,
        ]);
        $id = (string) $res->json('id');
        if (! $res->successful() || $id === '') {
            throw $this->graphError($res, 'Facebook took the photos but would not post them');
        }

        return PublishResult::done($id, 'https://www.facebook.com/' . $id);
    }

    private function publishFacebook(StudioPostTarget $t, StudioMedia $m): PublishResult
    {
        $a = $t->account;
        $token = $this->token($a);
        $page = $this->pageOf($t);
        $caption = $t->captionText();

        if ($m->kind === 'image') {
            $res = $this->http()->asForm()->post($this->graph() . '/' . $page . '/photos', [
                'url' => $m->publicUrl(),
                'caption' => $caption,
                'access_token' => $token,
            ]);
            $id = (string) ($res->json('post_id') ?: $res->json('id'));
            if (! $res->successful() || $id === '') {
                throw $this->graphError($res, 'Facebook would not post the photo');
            }

            return PublishResult::done($id, 'https://www.facebook.com/' . $id);
        }

        if ($this->option($t, 'as', 'reel') === 'video') {
            $res = $this->http(self::UPLOAD_TIMEOUT)->asForm()->post('https://graph-video.facebook.com/' . $this->version() . '/' . $page . '/videos', [
                'file_url' => $m->publicUrl(),
                'title' => mb_substr((string) $this->option($t, 'title', ''), 0, 255),
                'description' => $caption,
                'access_token' => $token,
            ]);
            $id = (string) $res->json('id');
            if (! $res->successful() || $id === '') {
                throw $this->graphError($res, 'Facebook would not take the video');
            }

            return PublishResult::done($id, 'https://www.facebook.com/' . $id);
        }

        $seconds = self::seconds($m);
        if ($seconds !== null && ($seconds < self::REEL_SECONDS[0] || $seconds > self::REEL_SECONDS[1])) {
            throw new RuntimeException('Facebook Reels must be ' . self::REEL_SECONDS[0] . ' to ' . self::REEL_SECONDS[1] . ' seconds long; this video is '
                . round($seconds) . ' s. Trim it, or set this Page to post it as a regular video.');
        }

        $start = $this->http()->asForm()->post($this->graph() . '/' . $page . '/video_reels', [
            'upload_phase' => 'start',
            'access_token' => $token,
        ]);
        $videoId = (string) $start->json('video_id');
        if (! $start->successful() || $videoId === '') {
            throw $this->graphError($start, 'Facebook would not start the Reel upload');
        }
        $uploadUrl = (string) ($start->json('upload_url') ?: 'https://rupload.facebook.com/video-upload/' . $this->version() . '/' . $videoId);
        $this->rupload($t, $uploadUrl, $token, $m, 'Facebook');

        $finish = $this->http()->asForm()->post($this->graph() . '/' . $page . '/video_reels', [
            'upload_phase' => 'finish',
            'video_id' => $videoId,
            'video_state' => 'PUBLISHED',
            'description' => $caption,
            'access_token' => $token,
        ]);
        if (! $finish->successful() || $finish->json('success') === false) {
            throw $this->graphError($finish, 'Facebook took the Reel but would not publish it');
        }

        return PublishResult::processing(['step' => 'fb_reel', 'videoId' => $videoId, 'pageId' => $page], 30);
    }

    private function checkReel(StudioPostTarget $t, array $state): PublishResult
    {
        $videoId = (string) ($state['videoId'] ?? '');
        $res = $this->http()->get($this->graph() . '/' . $videoId, [
            'fields' => 'status,permalink_url',
            'access_token' => $this->token($t->account),
        ]);
        if (! $res->successful()) {
            throw $this->graphError($res, 'Facebook did not say how the Reel is doing');
        }
        $video = (string) $res->json('status.video_status');
        $uploading = (string) $res->json('status.uploading_phase.status');
        $publishing = (string) $res->json('status.publishing_phase.status');
        $processing = (string) $res->json('status.processing_phase.status');

        // 2026-12-09 (the user: "the reels did not post in fb"): Facebook puts a phase's problem in its
        // `error` object (processing_phase.error.message "Resolution too low..."), often while
        // video_status still says "processing"; only `errors` lists were read, so such a Reel sat on
        // "Processing" for two hours and then failed without Facebook's reason.
        $why = self::reelErrors((array) $res->json('status', []));
        if ($why !== [] || in_array($video, ['error', 'upload_failed', 'expired'], true)
            || in_array('error', [$uploading, $processing, $publishing], true)
            || (string) $res->json('status.publishing_phase.publish_status') === 'error') {
            $what = match ($video) {
                'upload_failed' => 'the upload did not finish',
                'expired' => 'the upload expired before it was published',
                default => $video !== '' && $video !== 'error' ? 'it stopped while ' . $video : 'it failed',
            };

            throw new RuntimeException('Facebook could not publish the Reel: ' . ($why !== [] ? implode('; ', $why) : $what)
                . '. Reels must be 9:16 MP4s of 3 to 90 seconds, at least 540×960, 24 to 60 fps; fix the video if it says so, then press Retry.');
        }

        // Meta's Reels guide writes both "complete" and "completed"
        if (in_array($publishing, ['complete', 'completed'], true)
            || (string) $res->json('status.publishing_phase.publish_status') === 'published'
            || ($video === 'ready' && $publishing === '')) {
            $link = (string) $res->json('permalink_url', '');
            if ($link !== '' && str_starts_with($link, '/')) {
                $link = 'https://www.facebook.com' . $link;
            }

            return PublishResult::done($videoId, $link !== '' ? $link : 'https://www.facebook.com/reel/' . $videoId);
        }

        return PublishResult::processing($state, 30);
    }

    /**
     * What Facebook says went wrong with a Reel, from its status: each phase's
     * `errors` list and `error` object (message, else code), once each.
     */
    private static function reelErrors(array $status): array
    {
        $why = [];
        foreach (['uploading_phase', 'processing_phase', 'publishing_phase'] as $phase) {
            $p = (array) ($status[$phase] ?? []);
            $errors = array_merge(array_values((array) ($p['errors'] ?? [])), isset($p['error']) ? [$p['error']] : []);
            foreach ($errors as $error) {
                $text = is_array($error) ? (string) (data_get($error, 'message') ?: data_get($error, 'error_user_msg') ?: data_get($error, 'code')) : (string) $error;
                if (trim($text) !== '') {
                    $why[] = trim($text);
                }
            }
        }

        return array_values(array_unique($why));
    }

    // ------------------------------------------------------------------
    // Instagram

    private function publishInstagram(StudioPostTarget $t, StudioMedia $m): PublishResult
    {
        $a = $t->account;
        $token = $this->token($a);
        $igUser = (string) $a->externalId;
        $caption = $t->captionText();

        if ($m->kind === 'image') {
            if (! $this->isJpeg($m)) {
                throw new RuntimeException('Instagram only takes JPEG photos through its API, and this one is ' . ($m->mime ?: 'not a JPEG')
                    . '. Export the photo as a JPEG (.jpg) and schedule it again.');
            }
            $res = $this->http()->asForm()->post($this->graph() . '/' . $igUser . '/media', [
                'image_url' => $m->publicUrl(),
                'caption' => $caption,
                'access_token' => $token,
            ]);
            $container = (string) $res->json('id');
            if (! $res->successful() || $container === '') {
                throw $this->graphError($res, 'Instagram would not take the photo');
            }

            return PublishResult::processing(['step' => 'ig_container', 'containerId' => $container, 'igUserId' => $igUser], 10);
        }

        $size = $this->fileSize($m);
        if ($size > self::IG_MAX_BYTES) {
            throw new RuntimeException('Instagram takes videos of up to 300 MB; this one is ' . round($size / 1048576) . ' MB. Export it at a lower quality and retry.');
        }
        $seconds = self::seconds($m);
        if ($seconds !== null && $seconds < self::IG_MIN_SECONDS) {
            throw new RuntimeException('Instagram Reels must be at least 3 seconds long; this video is ' . round($seconds, 1) . ' s.');
        }

        $res = $this->http()->asForm()->post($this->graph() . '/' . $igUser . '/media', [
            'media_type' => 'REELS',
            'caption' => $caption,
            'share_to_feed' => $this->flag($t, 'shareToFeed', true) ? 'true' : 'false',
            'upload_type' => 'resumable',
            'access_token' => $token,
        ] + self::coverOffset($m));
        $container = (string) $res->json('id');
        if (! $res->successful() || $container === '') {
            throw $this->graphError($res, 'Instagram would not start the Reel');
        }
        $uploadUrl = (string) ($res->json('uri') ?: 'https://rupload.facebook.com/ig-api-upload/' . $this->version() . '/' . $container);
        $this->rupload($t, $uploadUrl, $token, $m, 'Instagram');

        return PublishResult::processing(['step' => 'ig_container', 'containerId' => $container, 'igUserId' => $igUser], 30);
    }

    /** Instagram works on the file after the upload; once it is FINISHED the container is published. */
    private function checkContainer(StudioPostTarget $t, array $state): PublishResult
    {
        $token = $this->token($t->account);
        $container = (string) ($state['containerId'] ?? '');
        $igUser = (string) (($state['igUserId'] ?? null) ?: $t->account->externalId);

        $res = $this->http()->get($this->graph() . '/' . $container, ['fields' => 'status_code,status', 'access_token' => $token]);
        if (! $res->successful()) {
            throw $this->graphError($res, 'Instagram did not say how the upload is doing');
        }
        $code = strtoupper((string) $res->json('status_code'));

        if ($code === 'ERROR' || $code === 'EXPIRED') {
            $why = (string) $res->json('status', '');

            throw new RuntimeException('Instagram could not use the file (' . $code . ($why !== '' ? ': ' . $why : '')
                . '). Reels must be MP4 (H.264 + AAC), 3 s to 15 min and up to 300 MB; fix the file and retry.');
        }
        if ($code === 'PUBLISHED') {
            // An earlier check published it but was cut off before saving.
            return PublishResult::done($container, $t->account->profileUrl);
        }
        if ($code !== 'FINISHED') {
            return PublishResult::processing($state, 30);
        }

        $pub = $this->http()->asForm()->post($this->graph() . '/' . $igUser . '/media_publish', ['creation_id' => $container, 'access_token' => $token]);
        $mediaId = (string) $pub->json('id');
        if (! $pub->successful() || $mediaId === '') {
            // 9007 / 2207027: "media is not ready yet"; ask again shortly.
            if ((int) $pub->json('error.code') === 9007 || (int) $pub->json('error.error_subcode') === 2207027) {
                return PublishResult::processing($state, 30);
            }

            throw $this->graphError($pub, 'Instagram would not publish the post');
        }

        $link = $this->http()->get($this->graph() . '/' . $mediaId, ['fields' => 'permalink', 'access_token' => $token]);

        return PublishResult::done($mediaId, $link->successful() ? (string) $link->json('permalink', '') : null);
    }

    // ------------------------------------------------------------------

    /** Sends the stored video to a rupload URL in pieces, each saying where it starts. */
    private function rupload(StudioPostTarget $t, string $url, string $token, StudioMedia $m, string $who): void
    {
        $size = $this->fileSize($m);
        foreach (self::pieces($size, static::$pieceBytes) as [$offset, $length]) {
            $res = $this->http(self::UPLOAD_TIMEOUT)
                ->withHeaders(['Authorization' => 'OAuth ' . $token, 'offset' => (string) $offset, 'file_size' => (string) $size])
                ->withBody($this->bytes($m, $offset, $length), 'application/octet-stream')
                ->post($url);
            if (! $res->successful() || $res->json('success') === false) {
                throw $this->graphError($res, 'The video failed to upload to ' . $who);
            }
            $this->stillWorking($t);
        }
    }

    private function isJpeg(StudioMedia $m): bool
    {
        $mime = strtolower((string) $m->mime);
        if ($mime !== '') {
            return in_array($mime, ['image/jpeg', 'image/jpg', 'image/pjpeg'], true);
        }

        return in_array($m->extension(), ['jpg', 'jpeg'], true);
    }

    /** For InstagramCarousel. */
    private function carouselError(Response $res, string $what): RuntimeException
    {
        return $this->graphError($res, $what);
    }

    private function graphError(Response $res, string $what): RuntimeException
    {
        $code = (int) $res->json('error.code');
        $message = trim((string) ($res->json('error.error_user_msg') ?: $res->json('error.message') ?: $res->json('debug_info.message') ?: self::snippet($res->body())));
        $kind = 0;
        $hint = '';
        if ($res->status() >= 500 || $res->status() === 429 || in_array($code, self::TRANSIENT_CODES, true) || $res->json('error.is_transient') === true) {
            $kind = self::RETRY;
        } elseif ($code === 190 || $res->status() === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The Facebook sign-in for this account has expired or was taken back: reconnect it in Studio > Accounts.';
        } elseif ($code === 10 || ($code >= 200 && $code < 300)) {
            $hint = ' The account did not give the Studio permission for this: reconnect it and allow everything Facebook asks for.';
        }

        return new RuntimeException($what . ' (' . $res->status() . ($message !== '' ? ': ' . $message : '') . ').' . $hint, $kind);
    }
}
