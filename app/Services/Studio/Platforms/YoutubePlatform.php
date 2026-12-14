<?php

namespace App\Services\Studio\Platforms;

use App\Models\StudioAccount;
use App\Models\StudioMedia;
use App\Models\StudioPostTarget;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * YouTube channels, through a Google OAuth client (YouTube Data API v3).
 * Access tokens last an hour and are renewed with the refresh token Google
 * gives on the first consent (prompt=consent makes it give one every time).
 *
 * Uploads use YouTube's resumable protocol in 8 MiB pieces (it wants
 * multiples of 256 KiB). A vertical video of 3 minutes or less becomes a
 * Short by itself. A new Google project's quota is about 100 uploads a day.
 *
 * Target options: `title` (else the caption's first line), `privacy`
 * (public | unlisted | private, default public), `categoryId` (default 22),
 * `tags` (list or comma-separated), `madeForKids`, `aiGenerated`.
 */
class YoutubePlatform extends StudioPlatform
{
    public const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const API = 'https://www.googleapis.com/youtube/v3';

    public const UPLOAD_URL = 'https://www.googleapis.com/upload/youtube/v3/videos';

    public const SCOPES = 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly';

    /** Bytes per upload request: a multiple of 262144. */
    public const CHUNK_BYTES = 8 * 1024 * 1024;

    public static int $chunkBytes = self::CHUNK_BYTES;

    private const PRIVACY = ['public', 'unlisted', 'private'];

    private const SHORTS_MAX_SECONDS = 180;

    public function __construct(string $app = 'google')
    {
        parent::__construct($app);
    }

    public function authorizeUrl(string $state, string $redirect, ?string $codeChallenge = null): string
    {
        $this->requireConfigured();

        return self::AUTHORIZE_URL . '?' . self::query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            'access_type' => 'offline',
            // consent: a refresh token every time; select_account: the account (or Brand Account channel) chooser every time
            'prompt' => 'consent select_account',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);
    }

    public function connect(string $code, string $redirect, ?string $verifier = null): array
    {
        $this->requireConfigured();

        $res = $this->http()->asForm()->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect_uri' => $redirect,
            'grant_type' => 'authorization_code',
        ]);
        if (! $res->successful() || ! $res->json('access_token')) {
            throw $this->googleError($res, 'Google did not give a sign-in token');
        }
        $token = (string) $res->json('access_token');
        // Google lets the admin untick each permission: without both, the channel can't be read or posted to.
        $granted = preg_split('/\s+/', trim((string) $res->json('scope', ''))) ?: [];
        if (trim((string) $res->json('scope', '')) !== '' && array_diff(explode(' ', self::SCOPES), $granted) !== []) {
            throw new RuntimeException('Google was not given every permission the Studio needs. Press Connect again and tick both boxes ("Manage your YouTube videos" and "View your YouTube account").');
        }

        $ch = $this->http()->withToken($token)->get(self::API . '/channels', ['part' => 'snippet', 'mine' => 'true']);
        if (! $ch->successful()) {
            throw $this->googleError($ch, 'YouTube did not say which channel signed in');
        }
        $item = (array) $ch->json('items.0', []);
        if (empty($item['id'])) {
            throw new RuntimeException('This Google account has no YouTube channel. Create one on youtube.com (or sign in with the Google account that owns the channel; for a Brand Account channel, pick the channel itself on Google\'s account chooser), then connect again.');
        }
        $handle = (string) data_get($item, 'snippet.customUrl', '');

        return [$this->candidate('youtube', [
            'externalId' => (string) $item['id'],
            'name' => (string) data_get($item, 'snippet.title', $item['id']),
            'username' => $handle !== '' ? $handle : null,
            'avatarUrl' => data_get($item, 'snippet.thumbnails.default.url'),
            'profileUrl' => $handle !== '' ? 'https://www.youtube.com/' . $handle : 'https://www.youtube.com/channel/' . $item['id'],
            'accessToken' => $token,
            'refreshToken' => $res->json('refresh_token') ?: null,
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 3600)),
            // set when the admin gave Google time-limited access
            'refreshExpiresAt' => self::expiresIn($res->json('refresh_token_expires_in', 0)),
            'scopes' => (string) $res->json('scope', self::SCOPES),
        ])];
    }

    public function refreshIfNeeded(StudioAccount $a): void
    {
        if (! $a->tokenExpiring(10)) {
            return;
        }
        $this->requireConfigured();
        $refresh = (string) $a->refreshToken;
        if ($refresh === '') {
            $this->signInEnded($a, 'The YouTube sign-in ran out and Google gave no way to renew it. Reconnect the channel in Studio > Accounts, then retry.');
        }

        $res = $this->http()->asForm()->post(self::TOKEN_URL, [
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);
        if ($res->serverError() || $res->status() === 429) {
            throw new RuntimeException('Google could not renew the YouTube sign-in just now (' . $res->status() . ').', self::RETRY);
        }
        if (! $res->successful() || ! $res->json('access_token')) {
            $this->signInEnded($a, 'Google would not renew the YouTube sign-in (' . $this->googleProblem($res)
                . '). Reconnect the channel in Studio > Accounts. (If the Google app is still in "Testing", its sign-ins last only 7 days: publish the app.)');
        }

        $fields = [
            'accessToken' => (string) $res->json('access_token'),
            'tokenExpiresAt' => self::expiresIn($res->json('expires_in', 3600)),
        ];
        if ($res->json('refresh_token')) {
            $fields['refreshToken'] = (string) $res->json('refresh_token');
        }
        $this->saveTokens($a, $fields);
    }

    public function publish(StudioPostTarget $t, ?StudioMedia $m): PublishResult
    {
        $files = $m ? self::files($t, $m) : [];
        if (count($files) !== 1 || $files[0]->kind !== 'video') {
            throw new RuntimeException('YouTube only takes videos, one per post. Give YouTube its own video, or take it off this post.');
        }
        $m = $files[0];
        $token = $this->token($t->account);
        $caption = $t->captionText();

        $privacy = strtolower((string) $this->option($t, 'privacy', 'public'));
        if (! in_array($privacy, self::PRIVACY, true)) {
            throw new RuntimeException('YouTube privacy must be public, unlisted or private (it is "' . $privacy . '"). Change it on the post and retry.');
        }
        $snippet = [
            'title' => $this->title($t, $caption, $m),
            // YouTube counts the description's limit in bytes
            'description' => mb_strcut(self::clean($caption), 0, 5000, 'UTF-8'),
            'categoryId' => (string) $this->option($t, 'categoryId', '22'),
        ];
        $tags = $this->tags($t);
        if ($tags !== []) {
            $snippet['tags'] = $tags;
        }
        $body = [
            'snippet' => $snippet,
            'status' => [
                'privacyStatus' => $privacy,
                'selfDeclaredMadeForKids' => $this->flag($t, 'madeForKids', false),
                'containsSyntheticMedia' => $this->flag($t, 'aiGenerated', false),
            ],
            'paidProductPlacementDetails' => ['hasPaidProductPlacement' => false],
        ];

        $size = $this->fileSize($m);
        $type = str_starts_with((string) $m->mime, 'video/') ? (string) $m->mime : 'video/mp4';
        $init = $this->http()->withToken($token)
            ->withHeaders(['X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => $type])
            ->withBody(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json; charset=UTF-8')
            ->post(self::UPLOAD_URL . '?uploadType=resumable&part=snippet,status,paidProductPlacementDetails');
        $session = (string) $init->header('Location');
        if (! $init->successful() || $session === '') {
            throw $this->googleError($init, 'YouTube would not start the upload');
        }

        $video = null;
        $offset = 0;
        $guard = (int) ceil($size / max(1, static::$chunkBytes)) * 3 + 3;
        while ($offset < $size && $guard-- > 0) {
            $length = min(static::$chunkBytes, $size - $offset);
            $res = $this->http(self::UPLOAD_TIMEOUT)->withToken($token)->withoutRedirecting()
                ->withHeaders(['Content-Range' => 'bytes ' . $offset . '-' . ($offset + $length - 1) . '/' . $size])
                ->withBody($this->bytes($m, $offset, $length), $type)
                ->put($session);
            if ($res->status() === 308) {
                // "Resume incomplete": Range says how much YouTube really has
                // (no Range at all: it has nothing yet, start again).
                $offset = preg_match('/bytes=\d+-(\d+)/', (string) $res->header('Range'), $r) ? (int) $r[1] + 1 : 0;
                $this->stillWorking($t);
                continue;
            }
            if ($res->status() === 200 || $res->status() === 201) {
                $video = $res;
                break;
            }

            throw $this->googleError($res, 'The video failed to upload to YouTube');
        }

        if ($video === null) {
            throw new RuntimeException('The upload to YouTube did not finish (it stopped at byte ' . $offset . ' of ' . $size . ').', self::RETRY);
        }
        $id = (string) $video->json('id');
        if ($id === '') {
            throw new RuntimeException('YouTube took the file but did not say the video\'s id. Check the channel\'s videos before retrying.');
        }
        // Shorts are square or vertical videos of up to 3 minutes
        $short = (int) $m->height >= (int) $m->width && (int) $m->width > 0 && $m->durationMs !== null && $m->durationMs <= self::SHORTS_MAX_SECONDS * 1000;

        return PublishResult::done($id, $short ? 'https://www.youtube.com/shorts/' . $id : 'https://www.youtube.com/watch?v=' . $id);
    }

    // ------------------------------------------------------------------

    /** The option title, else the caption's first line, else the file name: at most 100 characters. */
    private function title(StudioPostTarget $t, string $caption, StudioMedia $m): string
    {
        $title = trim((string) $this->option($t, 'title', ''));
        if ($title === '') {
            foreach (preg_split('/\R/u', $caption) ?: [] as $line) {
                if (trim($line) !== '') {
                    $title = trim($line);
                    break;
                }
            }
        }
        if ($title === '') {
            $title = (string) pathinfo((string) $m->name, PATHINFO_FILENAME);
        }
        $title = trim(self::clean(preg_replace('/\s+/u', ' ', $title) ?? $title));

        return mb_substr($title !== '' ? $title : 'New video', 0, 100);
    }

    /** @return list<string> */
    private function tags(StudioPostTarget $t): array
    {
        $tags = $this->option($t, 'tags', []);
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        // 500 characters in all: a comma between tags, and quotes YouTube adds around a tag with a space
        $out = [];
        $length = 0;
        foreach ((array) $tags as $tag) {
            $tag = trim(ltrim(self::clean((string) $tag), '#'));
            $cost = mb_strlen($tag) + (preg_match('/\s/u', $tag) ? 2 : 0) + ($out === [] ? 0 : 1);
            if ($tag === '' || $length + $cost > 500) {
                continue;
            }
            $out[] = $tag;
            $length += $cost;
        }

        return $out;
    }

    /** YouTube refuses titles and descriptions with < or >. */
    private static function clean(string $text): string
    {
        return str_replace(['<', '>'], ['‹', '›'], $text);
    }

    private function googleProblem(Response $res): string
    {
        $message = (string) ($res->json('error.message') ?: $res->json('error_description') ?: (is_string($res->json('error')) ? $res->json('error') : '') ?: self::snippet($res->body()));
        $reason = (string) $res->json('error.errors.0.reason', '');

        return $res->status() . ($message !== '' ? ': ' . $message : '') . ($reason !== '' && ! str_contains($message, $reason) ? ' [' . $reason . ']' : '');
    }

    private function googleError(Response $res, string $what): RuntimeException
    {
        $reason = (string) $res->json('error.errors.0.reason', '');
        $kind = 0;
        $hint = '';
        if (in_array($reason, ['quotaExceeded', 'dailyLimitExceeded'], true)) {
            $hint = ' YouTube\'s daily limit for this app is used up (a Google project gets about 100 uploads a day). Retry tomorrow, after midnight Pacific time.';
        } elseif ($reason === 'uploadLimitExceeded') {
            $hint = ' This channel reached YouTube\'s own daily upload limit. Retry tomorrow.';
        } elseif ($reason === 'insufficientPermissions') {
            $kind = self::SIGNED_OUT;
            $hint = ' The channel was connected without every permission: reconnect it in Studio > Settings and tick both YouTube boxes.';
        } elseif ($reason === 'youtubeSignupRequired') {
            $hint = ' This Google account has no YouTube channel yet: create one on youtube.com.';
        } elseif ($res->status() >= 500 || $res->status() === 429 || in_array($reason, ['backendError', 'rateLimitExceeded', 'userRateLimitExceeded'], true)) {
            $kind = self::RETRY;
        } elseif ($res->status() === 401) {
            $kind = self::SIGNED_OUT;
            $hint = ' The YouTube sign-in was refused: reconnect the channel in Studio > Accounts.';
        }

        return new RuntimeException($what . ' (' . $this->googleProblem($res) . ').' . $hint, $kind);
    }
}
