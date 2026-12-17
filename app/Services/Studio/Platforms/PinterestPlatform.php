<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use App\Models\StudioSetting;
use App\Services\Studio\StudioLinks;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Pinterest boards, through a Pinterest developer app and API v5 (2026-12-09).
 *
 * One sign-in lists every board of the Pinterest account (owned boards and
 * group boards it collaborates on, secret and protected ones included); the
 * admin ticks the boards that belong to the company and each becomes one
 * account (externalId = board id). All of them share the Pinterest user's
 * tokens: the access token lasts 30 days, the refresh token 60 days and is
 * handed out anew on every renewal, so a renewal is done once per Pinterest
 * user and saved on every board of that user.
 *
 * Photos are pulled by Pinterest from a signed link to the file (like Meta).
 * Videos are registered (POST /media), sent to the upload address Pinterest
 * gives (an S3 form upload), and pinned once Pinterest says the media
 * "succeeded" (check()).
 *
 * Trial access: Pinterest's first access level. Pins made with it are
 * sandbox pins only the creator sees, and the sandbox has its own host
 * (api-sandbox.pinterest.com), its own tokens and its own boards, and makes
 * no video pins. Studio > Settings' "My app has Trial access" (StudioSetting
 * app.pinterest.sandbox) signs boards in there; each account remembers where
 * it was signed in (meta.sandbox) and keeps using that host.
 *
 * Target options: `title` (else the post's title, else the caption's first
 * line; 100 characters), `link` (the pin's destination; else the caption's
 * first link, else the company website), `alt` (alt text, 500 characters),
 * `coverAt` (video pins: the second of the video used as the cover, default 1).
 *
 * Since 2026-12-14 two to five photos make a carousel pin: media_source
 * {source_type: multiple_image_urls, items: [{url}], index: 0} (Pinterest API v5
 * pins/create, https://developers.pinterest.com/docs/api/v5/pins-create; the
 * OpenAPI spec at github.com/pinterest/api-description gives 2 to 5 items).
 * A pin needs a picture: a post with words only is refused.
 */
class PinterestPlatform extends StudioPlatform implements ReadsAccountStats, ReadsPostMetrics
{
    public const AUTHORIZE_URL = 'https://www.pinterest.com/oauth/';

    public const API = 'https://api.pinterest.com/v5';

    /** Trial access: the sandbox (its own tokens, boards and pins; no video pins). */
    public const SANDBOX_API = 'https://api-sandbox.pinterest.com/v5';

    /**
     * pins/create needs boards:read, boards:write, pins:read and pins:write;
     * the _secret ones list secret boards, pin to them and read those pins'
     * numbers; user_accounts:read gives the profile and its numbers.
     */
    public const SCOPES = 'user_accounts:read,boards:read,boards:read_secret,boards:write,pins:read,pins:read_secret,pins:write,pins:write_secret';

    public const TITLE_MAX = 100;

    public const DESCRIPTION_MAX = 500;

    public const ALT_MAX = 500;

    public const LINK_MAX = 2048;

    public const VIDEO_MIN_SECONDS = 4;

    public const VIDEO_MAX_BYTES = 2 * 1024 * 1024 * 1024;

    /** Boards per page (Pinterest's most). */
    public const BOARD_PAGE = 250;

    /** Pages of boards read at most: the sandbox can answer empty pages that still carry a bookmark. */
    public const BOARD_PAGES = 40;

    /** The board made in the sandbox when it has none (the sandbox does not show the boards made on pinterest.com). */
    public const SANDBOX_BOARD = 'Studio test pins';

    /** Pin numbers read for Studio > Results (the same names for photo and video pins). */
    public const METRICS = ['IMPRESSION', 'SAVE', 'PIN_CLICK', 'OUTBOUND_CLICK', 'TOTAL_COMMENTS', 'TOTAL_REACTIONS'];

    /** Bytes read from storage at a time while the video is made ready for its upload. */
    public const PIECE_BYTES = 8 * 1024 * 1024;

    public static int $pieceBytes = self::PIECE_BYTES;

    public function __construct(string $app = 'pinterest')
    {
        parent::__construct($app);
    }

    /** Settings' "My app has Trial access": new sign-ins go to Pinterest's sandbox. */
    public static function sandboxOn(): bool
    {
        return (bool) StudioSetting::get('app.pinterest.sandbox');
    }

    public static function host(bool $sandbox): string
    {
        return $sandbox ? self::SANDBOX_API : self::API;
    }

    /** The account was signed in through the sandbox (its token only works there). */
    public static function inSandbox(StudioAccount $a): bool
    {
        return ! empty(((array) $a->meta)['sandbox']);
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL . '?' . self::query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'state' => $state,
        ]);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();
        $sandbox = self::sandboxOn();
        $api = self::host($sandbox);

        $res = $this->tokenRequest($api, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirect,
            // apps made before 2025-09-25 only get the renewable 60-day refresh token when asked; newer ones always do
            'continuous_refresh' => 'true',
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw $this->pinError($res, 'Pinterest did not give a sign-in token', $sandbox);
        }
        $token = (string) $res->json('access_token');
        $scopes = (string) $res->json('scope', self::SCOPES);
        $granted = array_filter(array_map('trim', preg_split('/[\s,]+/', $scopes) ?: []));
        if ($granted !== [] && ! in_array('pins:write', $granted, true)) {
            throw new RuntimeException('Pinterest signed you in but did not allow making pins. Press Connect again and allow everything Pinterest asks for.');
        }

        $me = $this->call($token)->get($api . '/user_account');
        if (! $me->successful()) {
            throw $this->pinError($me, 'Pinterest did not say who signed in', $sandbox);
        }
        $username = trim((string) $me->json('username', ''));
        $userId = trim((string) $me->json('id', ''));

        $boards = $this->boards($token, $api, $sandbox);
        if ($boards === []) {
            if (! $sandbox) {
                throw new RuntimeException('Pinterest signed you in, but ' . ($username !== '' ? '@' . $username : 'the account') . ' has no boards yet. '
                    . 'Make a board on Pinterest first (your profile > Saved > + > Board), then press Connect again.');
            }
            $boards[] = $this->sandboxBoard($token, $api);
        }

        $fields = [
            'username' => $username !== '' ? $username : null,
            'avatarUrl' => ((string) $me->json('profile_image', '')) ?: null,
            'profileUrl' => $username !== '' ? 'https://www.pinterest.com/' . rawurlencode($username) . '/' : null,
            'accessToken' => $token,
            'refreshToken' => $res->json('refresh_token') ?: null,
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 2592000)),
            'refreshExpiresAt' => self::refreshEnds($res),
            'scopes' => $scopes,
        ];

        $out = [];
        foreach ($boards as $board) {
            $id = (string) ($board['id'] ?? '');
            $name = trim((string) ($board['name'] ?? '')) ?: 'Board ' . $id;
            $privacy = strtoupper((string) (($board['privacy'] ?? '') ?: 'PUBLIC'));
            $owner = trim((string) data_get($board, 'owner.username', ''));
            $out[] = $this->candidate('pinterest', $fields + [
                'externalId' => $id,
                'name' => $name,
                // every key set, so a reconnect overwrites what an earlier one saved (meta is merged)
                'meta' => [
                    'boardName' => $name,
                    'privacy' => $privacy,
                    'public' => $privacy === 'PUBLIC' && ! $sandbox,
                    'userId' => $userId !== '' ? $userId : null,
                    'sandbox' => $sandbox,
                    'boardOwner' => ($owner !== '' && strcasecmp($owner, $username) !== 0) ? $owner : null,
                    'note' => self::boardNote($privacy, $sandbox),
                ],
            ]);
        }

        return $out;
    }

    public function refreshIfNeeded(StudioAccount $a): void
    {
        if (! $a->tokenExpiring(10)) {
            return;
        }
        $this->requireConfigured();
        $this->renewOnce($a);
    }

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        $a = $t->account;
        $token = $this->token($a);
        $sandbox = self::inSandbox($a);
        $api = self::host($sandbox);
        $files = self::files($t, $m);
        if ($files === [] && ($link = $t->linkData())) {
            // a link post (2026-12-18): a pin of the link's preview picture that opens the link
            $picture = trim((string) ($link['image'] ?? ''));
            if ($picture === '' || ! self::isWebLink($picture)) {
                throw new RuntimeException('This link has no preview picture, and a Pinterest pin needs one. Take Pinterest off this post, or post a photo (the pin can link to the address).');
            }
            $pin = $this->pinFields($t);
            $pin['media_source'] = ['source_type' => 'image_url', 'url' => $picture];

            return $this->createPin($pin, $token, $api, $sandbox, 'Pinterest would not make the link\'s pin', false);
        }
        if ($files === []) {
            throw new RuntimeException('A Pinterest pin needs a photo or a video: it does not take a post with words only. Add a photo, or take Pinterest off this post.');
        }
        if (count($files) > 1) {
            self::photosOnly($files, min(5, (int) config('studio.platforms.pinterest.images', 5)), 'Pinterest');
            $pin = $this->pinFields($t);
            $pin['media_source'] = [
                'source_type' => 'multiple_image_urls',
                'items' => array_map(fn (StudioMedia $f) => ['url' => $f->publicUrl()], $files),
                'index' => 0,
            ];

            return $this->createPin($pin, $token, $api, $sandbox, 'Pinterest would not make the carousel pin', false);
        }
        $m = $files[0];

        if ($m->kind === 'image') {
            $pin = $this->pinFields($t);
            $pin['media_source'] = ['source_type' => 'image_url', 'url' => $m->publicUrl()];

            return $this->createPin($pin, $token, $api, $sandbox, 'Pinterest would not make the pin', false);
        }
        if ($m->kind !== 'video') {
            throw new RuntimeException('Pinterest takes a photo or a video (this file is ' . $m->kind . ').');
        }
        if ($sandbox) {
            throw new RuntimeException('Your Pinterest app has Trial access, and Pinterest\'s sandbox cannot make video pins. Post a photo to this board for now; '
                . 'once Pinterest gives the app Standard access, untick "My app has Trial access" for Pinterest in Studio > Settings and connect the board again.');
        }
        $seconds = self::seconds($m);
        if ($seconds !== null && $seconds < self::VIDEO_MIN_SECONDS) {
            throw new RuntimeException('Pinterest video pins must be at least ' . self::VIDEO_MIN_SECONDS . ' seconds long; this video is ' . round($seconds, 1) . ' s.');
        }
        $size = $this->fileSize($m);
        if ($size > self::VIDEO_MAX_BYTES) {
            throw new RuntimeException('Pinterest takes videos of up to 2 GB; this one is ' . round($size / 1073741824, 1) . ' GB. Export it at a lower quality and retry.');
        }
        $this->pinFields($t); // a wrong link stops it before anything is uploaded

        $reg = $this->call($token)->post($api . '/media', ['media_type' => 'video']);
        $mediaId = (string) $reg->json('media_id');
        $uploadUrl = (string) $reg->json('upload_url');
        if (! $reg->successful() || $mediaId === '' || $uploadUrl === '') {
            if ($reg->status() === 401) {
                throw $this->writeRefused($reg, 'Pinterest would not take the video', $token, $api, $sandbox, false);
            }
            throw $this->pinError($reg, 'Pinterest would not take the video', $sandbox);
        }
        $this->upload($t, $m, $uploadUrl, (array) $reg->json('upload_parameters', []));

        return PublishResult::processing(['step' => 'pin_video', 'mediaId' => $mediaId], 20);
    }

    /** Pinterest works on the uploaded video; once it "succeeded" the pin is made with it. */
    public function check(StudioPostTarget $t): PublishResult
    {
        $state = (array) $t->processing;
        $mediaId = (string) ($state['mediaId'] ?? '');
        if (($state['step'] ?? '') !== 'pin_video' || $mediaId === '') {
            throw new RuntimeException('The Studio lost track of this Pinterest video. Check the board on Pinterest, then retry if the pin is not there.');
        }
        $a = $t->account;
        $token = $this->token($a);
        $sandbox = self::inSandbox($a);
        $api = self::host($sandbox);

        $res = $this->call($token)->get($api . '/media/' . rawurlencode($mediaId));
        if (! $res->successful()) {
            throw $this->pinError($res, 'Pinterest did not say how the video is doing', $sandbox);
        }
        $status = strtolower((string) $res->json('status'));
        if ($status === 'failed') {
            throw new RuntimeException('Pinterest could not use the video (its processing failed). Pinterest takes MP4, MOV or M4V videos (H.264 or H.265) '
                . 'of 4 seconds to 15 minutes and up to 2 GB: export it again and retry.');
        }
        if ($status !== 'succeeded') {
            return PublishResult::processing($state, 20);
        }

        $pin = $this->pinFields($t);
        // one developer saw a 401 for a video pin sent without a cover: one is always given
        $pin['media_source'] = ['source_type' => 'video_id', 'media_id' => $mediaId, 'cover_image_key_frame_time' => $this->coverAt($t)];

        return $this->createPin($pin, $token, $api, $sandbox, 'Pinterest made the video ready but would not pin it', true);
    }

    // ------------------------------------------------------------------
    // Studio > Page growth and Studio > Results

    /** The board's followers and pins; the whole profile's followers and monthly views go in the note. */
    public function accountStats(StudioAccount $a): array
    {
        if (self::inSandbox($a)) {
            return [[], 'Connected in Pinterest\'s sandbox (Trial access), which gives no real numbers. Once the app has Standard access, untick "My app has Trial access" in Studio > Settings and connect the board again.'];
        }
        $token = $this->token($a);
        $res = $this->call($token)->get(self::API . '/boards/' . rawurlencode((string) $a->externalId));
        if (! $res->successful()) {
            throw $this->pinError($res, 'Pinterest did not give the board\'s numbers');
        }
        $numbers = array_filter([
            'followers' => self::count($res->json('follower_count')),
            'posts' => self::count($res->json('pin_count')),
        ], fn ($v) => $v !== null);

        // the profile's own numbers are a bonus: a refusal here leaves the board's numbers standing
        $note = null;
        $me = $this->call($token)->get(self::API . '/user_account');
        if ($me->successful()) {
            $parts = [];
            if (($n = self::count($me->json('follower_count'))) !== null) {
                $parts[] = number_format($n) . ' followers';
            }
            if (($n = self::count($me->json('monthly_views'))) !== null) {
                $parts[] = number_format($n) . ' monthly views';
            }
            $username = trim((string) $me->json('username', ''));
            if ($parts !== []) {
                $note = 'Whole profile' . ($username !== '' ? ' @' . $username : '') . ': ' . implode(', ', $parts) . ' (the numbers above are this board\'s).';
            }
        }

        return [$numbers, $note];
    }

    /** Views (impressions), saves, reactions and comments of the pin; clicks go in the note. */
    public function postMetrics(StudioPostTarget $t): array
    {
        $a = $t->account;
        if (! $a) {
            return [[], 'The board this went out on is no longer connected.'];
        }
        if (self::inSandbox($a)) {
            return [[], 'Pinterest gives no numbers for pins made in its sandbox (Trial access).'];
        }
        $id = trim((string) $t->externalId);
        if ($id === '') {
            return [[], 'Pinterest gave no pin id to read numbers for.'];
        }

        // Pinterest gives one pin's numbers for at most the last 90 days (UTC dates)
        $today = Carbon::now('UTC')->startOfDay();
        $earliest = $today->copy()->subDays(89);
        $published = $t->publishedAt ? $t->publishedAt->copy()->setTimezone('UTC')->startOfDay() : $earliest;
        $windowed = $published->lt($earliest);
        $start = $windowed ? $earliest : ($published->gt($today) ? $today : $published);

        $res = $this->call($this->token($a))->get(self::API . '/pins/' . rawurlencode($id) . '/analytics', [
            'start_date' => $start->toDateString(),
            'end_date' => $today->toDateString(),
            'metric_types' => implode(',', self::METRICS),
            'app_types' => 'ALL',
        ]);
        if (! $res->successful()) {
            $status = $res->status();
            if ($status === 429 || $status >= 500 || ($status === 401 && ! self::appNotSwitchedOn($res))) {
                throw $this->pinError($res, 'Pinterest did not give the pin\'s numbers');
            }
            if ($status === 404) {
                return [[], 'Pinterest no longer has this pin (it may have been deleted).'];
            }

            return [[], 'Pinterest would not give this pin\'s numbers (' . $this->problem($res) . ').'
                . ($status === 403 || self::trialSaid($res) ? ' An app with Trial access, or a sign-in without pins:read, gets no pin analytics: reconnect the board, or wait for Standard access.' : '')];
        }

        $body = (array) $res->json();
        $data = isset($body['summary_metrics']) || isset($body['lifetime_metrics']) ? $body : (array) ($body['all'] ?? (reset($body) ?: []));
        $summary = array_change_key_case((array) ($data['summary_metrics'] ?? []), CASE_UPPER);
        $lifetime = array_change_key_case((array) ($data['lifetime_metrics'] ?? []), CASE_UPPER);
        $daily = [];
        foreach ((array) ($data['daily_metrics'] ?? []) as $day) {
            foreach (array_change_key_case((array) data_get($day, 'metrics', []), CASE_UPPER) as $k => $v) {
                if (is_numeric($v)) {
                    $daily[$k] = ($daily[$k] ?? 0) + $v;
                }
            }
        }
        $windowValue = fn (string $k) => $summary[$k] ?? $daily[$k] ?? $lifetime[$k] ?? null;
        $lifetimeValue = fn (string $k) => $lifetime[$k] ?? $summary[$k] ?? $daily[$k] ?? null;

        $metrics = [
            'views' => self::count($windowValue('IMPRESSION')),
            'saves' => self::count($windowValue('SAVE')),
            'likes' => self::count($lifetimeValue('TOTAL_REACTIONS')),
            'comments' => self::count($lifetimeValue('TOTAL_COMMENTS')),
        ];
        $notes = [];
        if ($windowed) {
            // the 90-day window moves on: never let a number read earlier go down
            $old = (array) $t->metrics;
            foreach (['views', 'saves'] as $k) {
                if (isset($old[$k]) && is_numeric($old[$k]) && ($metrics[$k] === null || (int) $old[$k] > $metrics[$k])) {
                    $metrics[$k] = (int) $old[$k];
                }
            }
            $notes[] = 'Pinterest counts one pin\'s views and saves for the last 90 days only; the highest number read is kept.';
        }
        $clicks = [];
        if (($n = self::count($windowValue('PIN_CLICK'))) !== null) {
            $clicks[] = number_format($n) . ' pin ' . ($n === 1 ? 'click' : 'clicks');
        }
        if (($n = self::count($windowValue('OUTBOUND_CLICK'))) !== null) {
            $clicks[] = number_format($n) . ' link ' . ($n === 1 ? 'click' : 'clicks');
        }
        if ($clicks !== []) {
            $notes[] = 'Pinterest also counted ' . implode(' and ', $clicks) . '.';
        }

        return [array_filter($metrics, fn ($v) => $v !== null), $notes !== [] ? implode(' ', $notes) : null];
    }

    // ------------------------------------------------------------------
    // Sign-in

    /** Every board of the account, page by page (the sandbox can answer an empty page that still has a next one). */
    private function boards(string $token, string $api, bool $sandbox): array
    {
        $boards = [];
        $bookmark = '';
        for ($page = 0; $page < self::BOARD_PAGES; $page++) {
            $query = ['page_size' => self::BOARD_PAGE];
            if ($bookmark !== '') {
                $query['bookmark'] = $bookmark;
            }
            $res = $this->call($token)->get($api . '/boards', $query);
            if (! $res->successful()) {
                throw $this->pinError($res, 'Pinterest did not list your boards', $sandbox);
            }
            foreach ((array) $res->json('items', []) as $board) {
                $id = (string) data_get($board, 'id', '');
                if ($id !== '') {
                    $boards[$id] = (array) $board;
                }
            }
            $next = (string) $res->json('bookmark', '');
            if ($next === '' || $next === $bookmark) {
                break;
            }
            $bookmark = $next;
        }

        return array_values($boards);
    }

    /** The sandbox shows only boards made in it: an empty one gets a test board to pin to. */
    private function sandboxBoard(string $token, string $api): array
    {
        $res = $this->call($token)->post($api . '/boards', [
            'name' => self::SANDBOX_BOARD,
            'description' => 'Test pins from DS AXIS Studio while the Pinterest app has Trial access. Only you can see them.',
            'privacy' => 'PUBLIC',
        ]);
        if (! $res->successful() || ! $res->json('id')) {
            throw $this->pinError($res, 'Pinterest\'s sandbox (Trial access) shows none of your boards and would not make a test board', true);
        }

        return (array) $res->json();
    }

    private static function boardNote(string $privacy, bool $sandbox): ?string
    {
        if ($sandbox) {
            return 'Made in Pinterest\'s sandbox (Trial access): its pins are seen only by you.';
        }

        return match ($privacy) {
            'SECRET' => 'Secret board: its pins are seen only by you and the board\'s collaborators, not the public.',
            'PROTECTED' => 'Protected board: its pins are not public.',
            default => null,
        };
    }

    private static function refreshEnds(Response $res): ?Carbon
    {
        $at = (int) $res->json('refresh_token_expires_at', 0);
        if ($at > 0) {
            return Carbon::createFromTimestamp($at, 'Asia/Manila');
        }

        return self::expiresIn($res->json('refresh_token_expires_in', 0));
    }

    private function tokenRequest(string $api, array $form): Response
    {
        return $this->http()->asForm()->acceptJson()
            ->withHeaders(['Authorization' => 'Basic ' . base64_encode($this->clientId() . ':' . $this->clientSecret())])
            ->post($api . '/oauth/token', $form);
    }

    /**
     * Renews the Pinterest user's tokens once, for all of that user's boards:
     * the refresh token changes on every renewal, so two renewals at once
     * (the every-minute run and a "post now", or two boards of one profile)
     * would end the sign-in. The second waits, reads its board again and,
     * finding a fresh token, does nothing. (StudioPlatform::renewAlone, with
     * one lock per Pinterest user instead of per account.)
     */
    private function renewOnce(StudioAccount $a): void
    {
        $userId = (string) (((array) $a->meta)['userId'] ?? '');
        $key = 'studio-renew-pinterest-' . ($userId !== '' ? $userId . (self::inSandbox($a) ? '-sandbox' : '') : 'account-' . $a->id);
        if (! Cache::getStore() instanceof LockProvider) {
            $this->renew($a);

            return;
        }
        try {
            Cache::lock($key, 60)->block(30, function () use ($a) {
                if ($a->exists) {
                    $a->refresh();
                }
                if ($a->tokenExpiring(10)) {
                    $this->renew($a);
                }
            });
        } catch (LockTimeoutException $e) {
            throw new RuntimeException('Another renewal of the Pinterest sign-in is still running; trying again shortly.', self::RETRY);
        }
    }

    private function renew(StudioAccount $a): void
    {
        $refresh = (string) $a->refreshToken;
        if ($refresh === '' || ($a->refreshExpiresAt && $a->refreshExpiresAt->isPast())) {
            $this->signInEnded($a, 'The Pinterest sign-in ran out (Pinterest ends it after 60 days without a renewal). Reconnect the board in Studio > Settings, then retry.');
        }

        $res = $this->tokenRequest(self::host(self::inSandbox($a)), ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        if ($res->serverError() || $res->status() === 429) {
            throw new RuntimeException('Pinterest could not renew the sign-in just now (' . $res->status() . ').', self::RETRY);
        }
        if (! $res->successful() || ! $res->json('access_token')) {
            $this->signInEnded($a, 'Pinterest would not renew the sign-in (' . $this->problem($res) . '). Reconnect the board in Studio > Settings, then retry.');
        }

        $fields = [
            'accessToken' => (string) $res->json('access_token'),
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 2592000)),
        ];
        if ($res->json('refresh_token')) {
            $fields['refreshToken'] = (string) $res->json('refresh_token');
            $fields['refreshExpiresAt'] = self::refreshEnds($res) ?? $a->refreshExpiresAt;
        }
        $this->saveTokens($a, $fields);
        foreach ($this->siblings($a) as $board) {
            $this->saveTokens($board, $fields);
        }
    }

    /**
     * After a sign-in is saved: gives the other connected boards of the same
     * Pinterest user (ticked in an earlier sign-in, not this one) the new
     * tokens, so none is left holding an older grant Pinterest may retire.
     * Returns how many boards were updated. (Called by the pick step.)
     */
    public function shareTokens(StudioAccount $a): int
    {
        $fields = [
            'accessToken' => $a->accessToken,
            'refreshToken' => $a->refreshToken,
            'tokenExpiresAt' => $a->tokenExpiresAt,
            'refreshExpiresAt' => $a->refreshExpiresAt,
            'scopes' => $a->scopes,
        ];
        if ((string) $fields['accessToken'] === '') {
            return 0;
        }
        $boards = $this->siblings($a);
        foreach ($boards as $board) {
            $this->saveTokens($board, $fields);
        }

        return $boards->count();
    }

    /** The other connected boards of the same Pinterest user (they share its tokens). */
    private function siblings(StudioAccount $a): Collection
    {
        $userId = (string) (((array) $a->meta)['userId'] ?? '');
        if ($userId === '') {
            return collect();
        }

        return StudioAccount::active()->where('platform', 'pinterest')->where('id', '!=', $a->id)->get()
            ->filter(fn (StudioAccount $s) => (string) (((array) $s->meta)['userId'] ?? '') === $userId && self::inSandbox($s) === self::inSandbox($a))
            ->values();
    }

    // ------------------------------------------------------------------
    // Pins

    /** board_id, title, description, link and alt_text of the pin (the ones there are). */
    private function pinFields(StudioPostTarget $t): array
    {
        $caption = $t->captionText();

        return array_filter([
            'board_id' => (string) $t->account->externalId,
            'title' => $this->title($t, $caption),
            'description' => $caption !== '' ? self::cutAtWord($caption, self::DESCRIPTION_MAX) : null,
            'link' => $this->link($t, $caption),
            'alt_text' => ($alt = trim((string) $this->option($t, 'alt', ''))) !== '' ? self::cutAtWord($alt, self::ALT_MAX) : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * The option title, else (a link post, 2026-12-18) the link's title, else the post's title,
     * else the caption's first line (without links): 100 characters at most.
     */
    private function title(StudioPostTarget $t, string $caption): ?string
    {
        $title = trim((string) $this->option($t, 'title', ''));
        if ($title === '') {
            $title = trim((string) ($t->linkData()['title'] ?? ''));
        }
        if ($title === '') {
            $title = trim((string) optional($t->post)->title);
        }
        if ($title === '') {
            foreach (preg_split('/\R/u', $caption) ?: [] as $line) {
                $line = trim((string) preg_replace('~https?://\S+~iu', '', $line));
                if ($line !== '') {
                    $title = $line;
                    break;
                }
            }
        }
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return $title !== '' ? self::cutAtWord($title, self::TITLE_MAX, false) : null;
    }

    /**
     * Where the pin leads: the option link, else (a link post, 2026-12-18) the link as it goes
     * out, else the caption's first link, else the company website.
     */
    private function link(StudioPostTarget $t, string $caption): ?string
    {
        $own = trim((string) $this->option($t, 'link', ''));
        if ($own !== '') {
            if (! self::isWebLink($own)) {
                throw new RuntimeException('The pin\'s link "' . mb_substr($own, 0, 80) . '" is not a full web address. Write it starting with https:// (at most '
                    . self::LINK_MAX . ' characters) and retry.');
            }

            return $own;
        }
        $link = StudioLinks::linkFor($t);
        if ($link !== null && self::isWebLink($link)) {
            return $link;
        }
        if (preg_match('~https?://[^\s<>"\']+~iu', $caption, $m)) {
            $url = rtrim($m[0], '.,;:!?)]}');
            if (self::isWebLink($url)) {
                return $url;
            }
        }
        $brand = optional($t->post)->brand ?? optional($t->account)->brand;
        $site = trim((string) optional($brand)->website);
        if ($site !== '') {
            $site = preg_match('~^https?://~i', $site) ? $site : 'https://' . ltrim($site, '/');
            if (self::isWebLink($site)) {
                return $site;
            }
        }

        return null;
    }

    private static function isWebLink(string $url): bool
    {
        return strlen($url) <= self::LINK_MAX && preg_match('~^https?://~i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** The second of the video used as its cover: option `coverAt`, else 1 (0 for a video under 2 s). */
    private function coverAt(StudioPostTarget $t): int
    {
        $at = $this->option($t, 'coverAt');
        if (is_numeric($at) && $at >= 0) {
            return (int) $at;
        }
        $ms = optional(optional($t->post)->media)->durationMs;

        return ($ms && $ms < 2000) ? 0 : 1;
    }

    private function createPin(array $pin, string $token, string $api, bool $sandbox, string $what, bool $video): PublishResult
    {
        $res = $this->call($token)->post($api . '/pins', $pin);
        $id = (string) $res->json('id');
        if ($res->successful() && $id !== '') {
            return PublishResult::done($id, 'https://www.pinterest.com/pin/' . $id . '/');
        }
        if ($res->status() === 401) {
            throw $this->writeRefused($res, $what, $token, $api, $sandbox, $video);
        }

        throw $this->pinError($res, $what, $sandbox);
    }

    /**
     * A 401 on a write. When the same token still reads the account, it is
     * not a lost sign-in: Pinterest answers this way to an app with Trial
     * access writing on the live site (and, one developer found, to a video
     * pin without a cover). Otherwise the sign-in really was refused.
     */
    private function writeRefused(Response $res, string $what, string $token, string $api, bool $sandbox, bool $video): RuntimeException
    {
        if (! self::appNotSwitchedOn($res)) {
            $probe = $this->call($token, 20)->get($api . '/user_account');
            if ($probe->successful()) {
                if ($sandbox) {
                    return new RuntimeException($what . ' (' . $this->problem($res) . '), although the sign-in works. Check at developers.pinterest.com/apps that the app still has Trial access, then connect the board again.');
                }

                return new RuntimeException('Your Pinterest app seems to have Trial access: Pinterest still reads the account but refused to make the pin on the live site ('
                    . $this->problem($res) . '). Until Pinterest gives the app Standard access, tick "My app has Trial access" for Pinterest in Studio > Settings and connect the board again '
                    . '(pins are then made in Pinterest\'s sandbox, seen only by you).'
                    . ($video ? ' If the app already has Standard access, Pinterest may not have taken the video\'s cover: retry, or pick another cover second.' : ''));
            }
        }

        return $this->pinError($res, $what, $sandbox);
    }

    /**
     * Sends the video to Pinterest's upload address: a form upload with the
     * fields Pinterest gave, the file last. The file is copied from storage
     * in pieces into a temporary stream first (spilling to disk), so the form
     * has a known length (a bucket's stream has none) and never sits whole
     * in memory.
     */
    private function upload(StudioPostTarget $t, StudioMedia $m, string $url, array $params): void
    {
        if (! preg_match('~^https://~i', $url)) {
            throw new RuntimeException('Pinterest gave no usable upload address for the video. Retry in a few minutes.', self::RETRY);
        }
        $size = $this->fileSize($m);
        $type = strtolower(trim((string) strtok((string) $m->mime, ';')));
        $type = in_array($type, ['video/mp4', 'video/quicktime', 'video/x-m4v'], true) ? $type : 'video/mp4';
        $stream = fopen('php://temp/maxmemory:' . (8 * 1024 * 1024), 'w+b');
        if ($stream === false) {
            throw new RuntimeException('The video could not be made ready for Pinterest on this server. Retry in a few minutes.', self::RETRY);
        }
        try {
            foreach (self::pieces($size, static::$pieceBytes) as [$offset, $length]) {
                fwrite($stream, $this->bytes($m, $offset, $length));
            }
            rewind($stream);
            $parts = [];
            foreach ($params as $name => $value) {
                $parts[] = ['name' => (string) $name, 'contents' => (string) $value];
            }
            $parts[] = ['name' => 'file', 'contents' => $stream, 'filename' => 'video.' . ($m->extension() ?: 'mp4'), 'headers' => ['Content-Type' => $type]];
            $res = $this->http(self::UPLOAD_TIMEOUT)->asMultipart()->post($url, $parts);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if (! $res->successful()) {
            // the upload address is an S3 bucket: its errors are XML
            $said = preg_match('~<Message>(.*?)</Message>~s', $res->body(), $mm) ? trim($mm[1]) : self::snippet($res->body());
            throw new RuntimeException('The video failed to upload to Pinterest (' . $res->status() . ($said !== '' ? ': ' . $said : '') . ').'
                . ($res->status() === 403 ? ' Pinterest\'s upload permission may have run out: retry.' : ''),
                ($res->serverError() || $res->status() === 429) ? self::RETRY : 0);
        }
        $this->stillWorking($t);
    }

    // ------------------------------------------------------------------

    private function call(string $token, int $timeout = self::TIMEOUT): PendingRequest
    {
        return $this->http($timeout)->withToken($token)->acceptJson();
    }

    /** At most $max characters, cut at a word (a description gets "…" at the cut). */
    public static function cutAtWord(string $text, int $max, bool $ellipsis = true): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $room = $ellipsis ? $max - 1 : $max;
        $head = mb_substr($text, 0, $room + 1); // one more: is the cut at the end of a word?
        $out = (preg_match('/^(.*\S)\s/us', $head, $m) && mb_strlen($m[1]) >= (int) floor($room * 0.6)) ? $m[1] : mb_substr($text, 0, $room);
        $out = rtrim($out, " \t\n\r,;:-");

        return $out . ($ellipsis ? '…' : '');
    }

    private static function count($v): ?int
    {
        return is_numeric($v) ? max(0, (int) round((float) $v)) : null;
    }

    /** 401 with code 3 "consumer type is not supported": Pinterest has not switched the app on (Trial access pending or refused). */
    private static function appNotSwitchedOn(Response $res): bool
    {
        return $res->status() === 401
            && ((int) $res->json('code') === 3 || stripos((string) $res->json('message', ''), 'consumer type') !== false);
    }

    private static function trialSaid(Response $res): bool
    {
        $said = strtolower((string) ($res->json('message') ?: ''));

        return str_contains($said, 'trial') || str_contains($said, 'sandbox') || str_contains($said, 'standard access');
    }

    private function problem(Response $res): string
    {
        $code = $res->json('code');
        $error = $res->json('error');
        $message = trim((string) ($res->json('message') ?: $res->json('error_description') ?: (is_string($error) ? $error : '') ?: self::snippet($res->body())));

        return $res->status() . (is_numeric($code) && (int) $code > 0 ? ' code ' . (int) $code : '') . ($message !== '' ? ': ' . $message : '');
    }

    private function pinError(Response $res, string $what, bool $sandbox = false): RuntimeException
    {
        $status = $res->status();
        $kind = 0;
        $hint = '';
        if (self::appNotSwitchedOn($res)) {
            $hint = ' Pinterest has not switched the app on yet ("consumer type is not supported"): its Trial access is still waiting for Pinterest\'s review, or was refused. '
                . 'Check the app at developers.pinterest.com/apps, then try again.';
        } elseif ($status === 429 || $status >= 500) {
            $kind = self::RETRY;
            if ($status === 429) {
                $hint = ' Pinterest limits how often an app may call it (with Trial access: about 300 pins and 1,000 reads a day); the Studio tries again later.';
            }
        } elseif (self::trialSaid($res)) {
            $hint = $sandbox
                ? ' Your Pinterest app has Trial access, and Pinterest\'s sandbox cannot do this. It can once Pinterest gives the app Standard access: then untick "My app has Trial access" in Studio > Settings and connect the board again.'
                : ' Your Pinterest app has Trial access, which cannot do this on the live site: tick "My app has Trial access" for Pinterest in Studio > Settings and connect the board again, or apply for Standard access.';
        } elseif ($status === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The Pinterest sign-in was refused (it ran out, the Pinterest password was changed, or the app\'s access was taken back): reconnect the board in Studio > Settings.';
        } elseif ($status === 403) {
            $hint = ' Pinterest would not let this account do that: the board may be someone else\'s group board, or the sign-in is missing a permission. Reconnect the board and allow everything Pinterest asks for.';
        } elseif ($status === 404) {
            $hint = ' The board (or pin) is not on Pinterest any more: it may have been deleted or archived. Reconnect and tick a board that exists.';
        }

        return new RuntimeException($what . ' (' . $this->problem($res) . ').' . $hint, $kind);
    }
}
